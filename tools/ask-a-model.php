<?php

declare(strict_types=1);

/*
 * Asks a real model through the whole library, and says for each call whether it ended as it must. Run it before you
 * trust a new server.
 *
 *     php tools/ask-a-model.php http://127.0.0.1:11434/v1 qwen2.5-coder:7b [max_completion_tokens]
 *
 * The third argument is the name of the output limit, max_tokens without it. A key comes from the environment variable
 * CHAT_COMPLETIONS_KEY, and nothing prints it.
 *
 * It sends five small requests, which a remote provider bills. The account is in memory and ends with the script, so
 * the charge is always zero here. The tests of the library do not run this script, because they need no model.
 */

use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Contract\SemanticRule;
use KaririCode\AI\Platform\Core\BoundedChatModel;
use KaririCode\AI\Platform\Core\GovernedInferenceExecutor;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Enum\ProviderOutcome;
use KaririCode\AI\Platform\Enum\SettlementStatus;
use KaririCode\AI\Platform\Exception\ProviderRefusedException;
use KaririCode\AI\Platform\Exception\ProviderTimeoutException;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\Integration\ServiceClient\ChatCompletionsEndpoint;
use KaririCode\AI\Platform\Integration\ServiceClient\ChatCompletionsProvider;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\GovernedResult;
use KaririCode\AI\Platform\ValueObject\IntegerSchema;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\OutputLimit;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\AI\Platform\ValueObject\StringSchema;
use KaririCode\AI\Platform\ValueObject\StructuredValue;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\ValueObject\ConnectionParams;

require dirname(__DIR__) . '/vendor/autoload.php';

if (!isset($argv[2]) || !in_array($argv[3] ?? 'max_tokens', ['max_tokens', 'max_completion_tokens'], true)) {
    fwrite(STDERR, "Usage: php tools/ask-a-model.php <url> <model> [max_completion_tokens]\n");
    exit(64);
}

[, $url, $name] = $argv;
$atMost = 'max_completion_tokens' === ($argv[3] ?? '') ? OutputLimit::maxCompletionTokens(...) : OutputLimit::maxTokens(...);
$key = getenv('CHAT_COMPLETIONS_KEY');
$client = (new ChatCompletionsEndpoint($url, false === $key ? null : $key))->client();

$invoice = new ChatRequest(
    prompt: 'Invoice 42 was due on 2026-12-20. The bank shows no payment for it. Is it paid?',
    capability: ChatCapability::StructuredResponse,
    schema: new ObjectSchema(['invoice' => new IntegerSchema(1, 999_999), 'status' => new StringSchema(1, 16)]),
    system: 'Give the number of the invoice and its status. The status is one of these words: paid, unpaid, unknown.',
);
$numbers = new ChatRequest(
    prompt: 'Write the numbers from 1 to 50.',
    capability: ChatCapability::StructuredResponse,
    schema: new ObjectSchema(['numbers' => new StringSchema(1, 1_000)]),
);
$rule = new class implements SemanticRule {
    public function accepts(StructuredValue $value): bool
    {
        return 42 === $value->fields['invoice'] && in_array($value->fields['status'], ['paid', 'unpaid', 'unknown'], true);
    }
};

$db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
$db->executeStatement((string) file_get_contents(dirname(__DIR__) . '/resources/database/budget.sql'));
$db->executeStatement("INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES ('acme', 'USD', '2026-12', 1000000)");
$store = new DatabaseBudgetStore($db, static fn(): DateTimeImmutable => new DateTimeImmutable());

/** A call on the account. Without a charge its cost stays unknown. */
$govern = static function (string $attempt, ChatCompletionsProvider $provider, string $revision, ?int $charge) use ($store, $rule, $invoice): GovernedResult {
    $authority = new class ($charge) implements ChargeAuthority {
        public function __construct(private ?int $charge) {}

        public function confirmed(Reservation $reservation): ?BudgetEntry
        {
            return null === $this->charge ? null : BudgetEntry::commit($reservation, $this->charge);
        }
    };
    $model = new BoundedChatModel($provider, new ResponsePolicy(ChatCompletionsProvider::NAME, $revision, maxBytes: 4_096, maxDepth: 8), $rule);
    $key = new ReservationKey(id: 'reservation-of-' . $attempt, invocation: 'question-of-' . $attempt, attempt: $attempt);
    $reservation = Reservation::create(new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: '2026-12'), $key, ceiling: 5_000);
    assert(null !== $reservation);

    return (new GovernedInferenceExecutor($model, $store, $authority))->execute('acme', $reservation, $invoice);
};

$revision = '';
$cases = [
    'The server names its model' => static function () use (&$revision, $client, $name, $atMost, $invoice): array {
        $response = (new ChatCompletionsProvider($client, $name, $atMost(64), timeoutSeconds: 300.0))->complete($invoice);
        $revision = $response->revision;

        return [ProviderOutcome::Completed === $response->outcome, "revision \"{$revision}\" for the ResponsePolicy"];
    },
    'A checked answer comes out' => static function () use (&$revision, $client, $name, $atMost, $govern): array {
        $governed = $govern('answer', new ChatCompletionsProvider($client, $name, $atMost(64), timeoutSeconds: 300.0), $revision, 0);
        $detail = null === $governed->result
            ? $governed->failure?->getMessage()
            : json_encode($governed->result->value?->fields) . ', tokens ' . json_encode([$governed->result->inputTokens, $governed->result->outputTokens]);

        return [SettlementStatus::Committed === $governed->status && null !== $governed->result?->value, $detail];
    },
    'The output limit holds' => static function () use ($client, $name, $atMost, $numbers): array {
        $response = (new ChatCompletionsProvider($client, $name, $atMost(5), timeoutSeconds: 300.0))->complete($numbers);

        return [ProviderOutcome::Incomplete === $response->outcome, $response->outcome->name . ' after ' . json_encode($response->outputTokens) . ' tokens'];
    },
    'A model that is not there' => static function () use ($client, $name, $atMost, $invoice): array {
        try {
            (new ChatCompletionsProvider($client, $name . '-not-there', $atMost(5), timeoutSeconds: 300.0))->complete($invoice);
        } catch (ProviderRefusedException $failure) {
            return [true, "status {$failure->status}: {$failure->getMessage()}"];
        }

        return [false, 'the server answered all the same'];
    },
    'An answer that comes too late' => static function () use (&$revision, $client, $name, $atMost, $govern): array {
        $governed = $govern('late', new ChatCompletionsProvider($client, $name, $atMost(64), timeoutSeconds: 0.01), $revision, null);

        return [
            SettlementStatus::HeldUnknown === $governed->status && $governed->failure instanceof ProviderTimeoutException,
            $governed->status->name . ': ' . $governed->failure?->getMessage(),
        ];
    },
    'The account holds what is not known' => static function () use ($store): array {
        $open = $store->unresolved('acme', new DateTimeImmutable('+1 second'), 10);

        return [1 === count($open) && 'late' === $open[0]->key->attempt, count($open) . ' open reservation, ceiling ' . ($open[0]->ceiling ?? 0)];
    },
];

$failed = 0;
foreach ($cases as $case => $run) {
    $start = hrtime(true);
    try {
        [$passed, $detail] = $run();
    } catch (Throwable $failure) {
        [$passed, $detail] = [false, $failure->getMessage()];
    }
    $failed += $passed ? 0 : 1;
    printf("%s  %-36s %6.2f s  %s\n", $passed ? 'PASS' : 'FAIL', $case, (hrtime(true) - $start) / 1e9, $detail);
}

exit(0 === $failed ? 0 : 1);
