<?php

declare(strict_types=1);

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetScope;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\Streaming\StreamBudget;
use KaririCode\AI\Platform\Streaming\StreamUsage;
use KaririCode\AI\Platform\Streaming\TerminalUsage;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\ValueObject\ConnectionParams;
use KaririCode\Serializer\Core\StrictJsonReader;
use KaririCode\Serializer\Exception\MalformedPayloadException;
use KaririCode\Serializer\ValueObject\JsonObject;
use KaririCode\ServiceClient\Core\Interceptor\AuthInterceptor;
use KaririCode\ServiceClient\Core\Interceptor\RetryInterceptor;
use KaririCode\ServiceClient\Core\MapServiceResolver;
use KaririCode\ServiceClient\Core\ServiceClientFactory;
use KaririCode\ServiceClient\Core\Transport\SseTransport;
use KaririCode\ServiceClient\Core\TransportRegistry;
use KaririCode\ServiceClient\Enum\Protocol;
use KaririCode\ServiceClient\Exception\ScCode;
use KaririCode\ServiceClient\Exception\TransportException;
use KaririCode\ServiceClient\ValueObject\ServiceEndpoint;
use KaririCode\ServiceClient\ValueObject\ServiceRequest;

$loader = require dirname(__DIR__, 2) . '/vendor/autoload.php';
[, $source, $port] = $argv;
$loader->addPsr4('KaririCode\\ServiceClient\\', $source . '/src', true);

function checkProbe(bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Unexpected compatibility result.');
    }
}

$resolver = new MapServiceResolver();
$resolver->register('fixture', new ServiceEndpoint(host: '127.0.0.1', port: (int) $port, protocol: Protocol::Sse, tls: false));
$transports = new TransportRegistry();
$transports->registerStreamingTransport(new SseTransport(maxPostResponseBytes: 512));
$client = ServiceClientFactory::create()->withResolver($resolver)->withTransports($transports)
    ->addGlobalInterceptor(AuthInterceptor::custom(static fn(ServiceRequest $unused): array => ['X-Probe-Unary' => 'unexpected']))
    ->addGlobalInterceptor(new RetryInterceptor(maxAttempts: 3))
    ->build();
$request = ServiceRequest::ssePost(service: 'fixture', path: '/stream', payload: ['stream' => true])
    ->withHeaders(['X-Probe-Request' => 'explicit'])
    ->withTimeout(2.0);

$db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
$db->executeStatement(file_get_contents(dirname(__DIR__, 2) . '/resources/database/budget.sql'));
$db->executeStatement("INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES ('a', 'USD', 'one', 100)");
$store = new DatabaseBudgetStore($db);
$scope = new BudgetScope(tenant: 'a', currency: 'USD', priceRevision: 'one');
$reservation = Reservation::create(scope: $scope, id: 'r', invocation: 'call', ceiling: 60);
checkProbe(null !== $reservation && BudgetDecision::Apply === $store->apply('a', BudgetEntry::reserve($reservation)));

$budget = new StreamBudget(maxBytes: 256, maxEvents: 4, deadlineNanoseconds: hrtime(true) + 3_000_000_000);
$usage = new StreamUsage();
$status = 'interrupted';
$done = false;
$reported = false;
try {
    foreach ($client->stream($request) as $event) {
        $budget->observe(strlen($event->body), hrtime(true));
        if ($done || 'message' !== $event->metadata['event_type']) {
            throw InvalidProviderResponseException::rejected();
        }
        if ('[DONE]' === $event->body) {
            $done = true;
            continue;
        }
        $data = StrictJsonReader::read(json: $event->body, depth: 4);
        if (!$data instanceof JsonObject || 'call' !== ($data->members['id'] ?? null)) {
            throw InvalidProviderResponseException::rejected();
        }
        $report = $data->members['usage'] ?? null;
        if ($report instanceof JsonObject) {
            $usage->recordFinal($report->members['input'] ?? null, $report->members['output'] ?? null);
            $reported = true;
        } elseif ($reported || null !== $report || !is_string($data->members['delta'] ?? null)) {
            throw InvalidProviderResponseException::rejected();
        }
    }
    $budget->finish(hrtime(true));
    $status = $done ? 'complete' : 'interrupted';
} catch (TransportException $failure) {
    $status = match (true) {
        ScCode::StreamRejected === $failure->errorCode && 503 === $failure->status => 'unavailable',
        ScCode::ResponseTooLarge === $failure->errorCode && 512 === $failure->limit => 'raw_limit',
        ScCode::TransportError === $failure->errorCode => 'transport_error',
        default => throw $failure,
    };
} catch (InvalidProviderResponseException|MalformedPayloadException) {
    $status = 'invalid';
} finally {
    $budget->cancel();
    // Only an accepted transcript can supply usage. Always retain the ceiling.
    $result = $store->finishStream(authenticatedTenant: 'a', reservation: $reservation, stream: 'complete' === $status ? $usage : new StreamUsage());
}
checkProbe($result instanceof TerminalUsage);
checkProbe(['held_unknown', null] === $db->executeQuery('SELECT state, actual_micros FROM kc_ai_reservation')->fetchNumeric());
checkProbe(60 === $db->executeQuery('SELECT reserved_micros FROM kc_ai_budget')->fetchOne());
checkProbe(BudgetDecision::Replay === $store->apply('a', BudgetEntry::reserve($reservation)));
echo json_encode([$status, $result->inputTokens, $result->outputTokens], JSON_THROW_ON_ERROR);
