<?php

declare(strict_types=1);

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetScope;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Budget\ReservationKey;
use KaririCode\AI\Platform\Integration\ChatCompletions\TextStream;
use KaririCode\AI\Platform\Integration\AnthropicMessages\TextStream as AnthropicTextStream;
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
use KaririCode\ServiceClient\Core\Interceptor\LoggingInterceptor;
use KaririCode\ServiceClient\Core\Interceptor\RetryInterceptor;
use KaririCode\ServiceClient\Core\Interceptor\TimeoutInterceptor;
use KaririCode\ServiceClient\Core\Interceptor\TracingInterceptor;
use KaririCode\ServiceClient\Core\MapServiceResolver;
use KaririCode\ServiceClient\Core\ServiceClientFactory;
use KaririCode\ServiceClient\Core\TransportRegistry;
use KaririCode\ServiceClient\Core\Transport\SseTransport;
use KaririCode\ServiceClient\Enum\Protocol;
use KaririCode\ServiceClient\Exception\CircuitOpenException;
use KaririCode\ServiceClient\Exception\ResponseTooLargeException;
use KaririCode\ServiceClient\Exception\StreamRejectedException;
use KaririCode\ServiceClient\Exception\TransportErrorException;
use KaririCode\ServiceClient\Exception\TransportException;
use KaririCode\ServiceClient\Integration\RateLimiterBridge;
use KaririCode\ServiceClient\Integration\StreamCircuitBreakerBridge;
use KaririCode\ServiceClient\Tests\Unit\Double\FakeCircuitBreaker;
use KaririCode\ServiceClient\Tests\Unit\Double\FakeRateLimiter;
use KaririCode\ServiceClient\Tests\Unit\Double\Rejection;
use KaririCode\ServiceClient\ValueObject\ServiceEndpoint;
use KaririCode\ServiceClient\ValueObject\ServiceRequest;

$loader = require dirname(__DIR__, 2) . '/vendor/autoload.php';
[, $source, $port, $scenario] = $argv;
$loader->addPsr4('KaririCode\\ServiceClient\\', $source . '/src', true);

$loader->addPsr4('KaririCode\\ServiceClient\\Tests\\', $source . '/tests', true);

function checkProbe(bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Unexpected compatibility result.');
    }
}

$chat = str_starts_with($scenario, 'chat_');
$anthropic = str_starts_with($scenario, 'anthropic_');
$provider = $chat || $anthropic;
$wireLimit = $provider ? 8192 : 512;
$reply = null;
$resolver = new MapServiceResolver();
$resolver->register('fixture', new ServiceEndpoint(host: '127.0.0.1', port: (int) $port, protocol: Protocol::Sse, tls: false));
$transports = new TransportRegistry();
$transports->registerStreamingTransport(new SseTransport(maxPostResponseBytes: $wireLimit));
$limiter = new FakeRateLimiter(in_array($scenario, ['local_limit', 'anthropic_local_limit'], true) ? 0 : 1);
$breaker = new FakeCircuitBreaker(in_array($scenario, ['local_open', 'anthropic_local_open'], true) ? new Rejection(7) : null);
$logs = [];
$client = ServiceClientFactory::create()->withResolver($resolver)->withTransports($transports)
    ->addGlobalInterceptor(AuthInterceptor::custom(static fn(ServiceRequest $unused): array => ['X-Probe-Unary' => 'unexpected']))
    ->addGlobalInterceptor(new RetryInterceptor(maxAttempts: 3))
    ->addGlobalStreamInterceptor(new LoggingInterceptor(static function (string $message, array $fields) use (&$logs): void {
        $logs[] = $fields;
    }))
    ->addGlobalStreamInterceptor(new RateLimiterBridge($limiter))
    ->addGlobalStreamInterceptor(AuthInterceptor::apiKey('explicit', 'X-Probe-Request'))
    ->addGlobalStreamInterceptor(new TimeoutInterceptor(2.0))
    ->addGlobalStreamInterceptor(TracingInterceptor::w3c())
    ->addGlobalStreamInterceptor(new StreamCircuitBreakerBridge($breaker))
    ->build();
$request = match (true) {
    $chat => ServiceRequest::ssePost(service: 'fixture', path: '/v1/chat/completions', payload: TextStream::payload(model: 'test-small', prompt: 'Olá', includeUsage: 'chat_local' !== $scenario)),
    $anthropic => ServiceRequest::ssePost(service: 'fixture', path: '/v1/messages', payload: AnthropicTextStream::payload(model: 'test-small', prompt: 'Olá', maxOutputTokens: 32))
        ->withHeaders(['anthropic-version' => AnthropicTextStream::REVISION]),
    default => ServiceRequest::ssePost(service: 'fixture', path: '/stream', payload: ['stream' => true]),
};

$db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
$db->executeStatement(file_get_contents(dirname(__DIR__, 2) . '/resources/database/budget.sql'));
$db->executeStatement("INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES ('a', 'USD', 'one', 100)");
$db->executeStatement("INSERT INTO kc_ai_invocation_budget (tenant_id, invocation_id, currency, price_revision, limit_micros) VALUES ('a', 'call', 'USD', 'one', 60)");
$store = new DatabaseBudgetStore($db);
$scope = new BudgetScope(tenant: 'a', currency: 'USD', priceRevision: 'one');
$reservation = Reservation::create(scope: $scope, key: new ReservationKey(id: 'r', invocation: 'call', attempt: 'attempt-1'), ceiling: 60);
checkProbe(null !== $reservation && BudgetDecision::Apply === $store->apply('a', BudgetEntry::reserve($reservation)));

$budget = new StreamBudget(maxBytes: $provider ? 4096 : 256, maxEvents: $provider ? 16 : 4, deadlineNanoseconds: hrtime(true) + 3_000_000_000);
$usage = new StreamUsage();
$adapter = match (true) {
    $chat => new TextStream($budget, $usage),
    $anthropic => new AnthropicTextStream(budget: $budget, usage: $usage, expectedModel: 'test-small'),
    default => null,
};
$status = 'interrupted';
$done = false;
$reported = false;
$localDenial = false;
$trace = null;
try {
    foreach ($client->stream($request) as $event) {
        if (429 === $event->statusCode && true === ($event->metadata['rate_limited'] ?? false)) {
            $localDenial = true;
            break;
        }
        $trace ??= $event->metadata['trace_id'] ?? null;
        checkProbe(is_string($trace) && $trace === $event->metadata['trace_id']);
        if ($adapter instanceof AnthropicTextStream) {
            $type = $event->metadata['event_type'] ?? null;
            if (!is_string($type)) {
                throw InvalidProviderResponseException::rejected();
            }
            $adapter->accept(eventType: $type, data: $event->body, now: hrtime(true));
            continue;
        }
        if (null !== $adapter) {
            checkProbe('message' === $event->metadata['event_type']);
            $adapter->accept($event->body, hrtime(true));
            continue;
        }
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
    if (null !== $adapter && !$localDenial) {
        $reply = $adapter->finish(hrtime(true));
        $done = true;
    } else {
        $budget->finish(hrtime(true));
    }
    $status = $localDenial ? 'local_limit' : ($done ? 'complete' : 'interrupted');
} catch (CircuitOpenException $failure) {
    checkProbe(7 === $failure->retryAfterSeconds);
    $localDenial = true;
    $status = 'local_open';
} catch (TransportException $failure) {
    $status = match (true) {
        $failure instanceof StreamRejectedException && 429 === $failure->status => 'remote_limit',
        $failure instanceof StreamRejectedException && 401 === $failure->status => 'unauthorized',
        $failure instanceof StreamRejectedException && 503 === $failure->status => 'unavailable',
        $failure instanceof ResponseTooLargeException && $wireLimit === $failure->limit => 'raw_limit',
        $failure instanceof TransportErrorException => 'transport_error',
        default => throw $failure,
    };
} catch (InvalidProviderResponseException|MalformedPayloadException) {
    $status = 'invalid';
} finally {
    $budget->cancel();
    // Only trusted local refusal proves no dispatch in this single-attempt fixture.
    if ($localDenial) {
        checkProbe(BudgetDecision::Apply === $store->apply('a', BudgetEntry::release($reservation)));
        $result = TerminalUsage::unknown();
    } else {
        // Both provider adapters must invalidate the original collector,
        // rather than relying on its caller to replace rejected observations.
        $collector = null !== $adapter || 'complete' === $status ? $usage : new StreamUsage();
        try {
            $result = $store->finishStream(authenticatedTenant: 'a', reservation: $reservation, stream: $collector);
            checkProbe(null === $adapter || 'invalid' !== $status);
        } catch (InvalidProviderResponseException) {
            checkProbe(null !== $adapter && 'invalid' === $status);
            $result = TerminalUsage::unknown();
        }
    }
}
checkProbe($result instanceof TerminalUsage);
checkProbe(1 === count($logs) && ['service', 'outcome', 'duration_ms'] === array_keys($logs[0]));
checkProbe('fixture' === $logs[0]['service']);
checkProbe(($localDenial ? 0 : 1) === $breaker->successes + count($breaker->failures));
checkProbe([($localDenial ? 'released' : 'held_unknown'), null] === $db->executeQuery('SELECT state, actual_micros FROM kc_ai_reservation')->fetchNumeric());
checkProbe(($localDenial ? 0 : 60) === $db->executeQuery('SELECT reserved_micros FROM kc_ai_budget')->fetchOne());
checkProbe(BudgetDecision::Replay === $store->apply('a', BudgetEntry::reserve($reservation)));
// The tenant still has room for one micro-unit. A held attempt consumes the entire invocation cap.
$retry = Reservation::create(scope: $scope, key: new ReservationKey(id: 'r2', invocation: 'call', attempt: 'attempt-2'), ceiling: 1);
checkProbe(null !== $retry);
$retryDecision = $store->apply('a', BudgetEntry::reserve($retry));
checkProbe(($localDenial ? BudgetDecision::Apply : BudgetDecision::Denied) === $retryDecision);
if ($localDenial) {
    // This second attempt is only a ledger control. It never reaches the transport.
    checkProbe(BudgetDecision::Apply === $store->apply('a', BudgetEntry::release($retry)));
}
checkProbe(($localDenial ? 0 : 60) === $db->executeQuery('SELECT reserved_micros FROM kc_ai_budget')->fetchOne());
$summary = [$status, $result->inputTokens, $result->outputTokens, $logs[0]['outcome']];
if ('anthropic_overrun' === $scenario) {
    checkProbe(true === $result->exceedsOutputCeiling(32));
}
if ($provider) {
    $summary[] = $reply?->outcome->value;
    $summary[] = $reply?->body;
}
echo json_encode($summary, JSON_THROW_ON_ERROR);
