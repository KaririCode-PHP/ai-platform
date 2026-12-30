# Govern the cost of a model call

This guide takes one question from the reservation of its cost to the bill. You need `kariricode/database` and one of
its four databases. The examples run without a server, a model or a key. [Run the budget](run-the-budget.md) shows the
work behind the calls: the accounts, the bills that come later, and the calls of a process that died.

## The whole way

```php
<?php

use Composer\InstalledVersions;
use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Contract\ChatProvider;
use KaririCode\AI\Platform\Contract\SemanticRule;
use KaririCode\AI\Platform\Core\BoundedChatModel;
use KaririCode\AI\Platform\Core\GovernedInferenceExecutor;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Enum\ProviderOutcome;
use KaririCode\AI\Platform\Enum\SettlementStatus;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\CapabilitySet;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\ProviderResponse;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\AI\Platform\ValueObject\StringSchema;
use KaririCode\AI\Platform\ValueObject\StructuredValue;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\ValueObject\ConnectionParams;

if (!class_exists(BoundedChatModel::class)) {
    require_once __DIR__ . '/vendor/autoload.php';
}

// 1. The tables, and an account of one dollar for the tenant "acme".
$db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
$tables = InstalledVersions::getInstallPath('kariricode/ai-platform') . '/resources/database/budget.sql';
$db->executeStatement((string) file_get_contents($tables));
$db->executeStatement(
    'INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES (?, ?, ?, ?)',
    ['acme', 'USD', '2026-12', 1_000_000],
);

// 2. The model behind its four gates, as in the README.
$provider = new class implements ChatProvider {
    public function capabilities(): CapabilitySet
    {
        return new CapabilitySet(ChatCapability::StructuredResponse);
    }

    public function complete(ChatRequest $request): ProviderResponse
    {
        return new ProviderResponse('demo', '1', ProviderOutcome::Completed, '{"status":"unpaid"}');
    }
};
$rule = new class implements SemanticRule {
    public function accepts(StructuredValue $value): bool
    {
        return in_array($value->fields['status'], ['paid', 'unpaid', 'unknown'], true);
    }
};
$model = new BoundedChatModel($provider, new ResponsePolicy('demo', '1', maxBytes: 4_096, maxDepth: 8), $rule);

// 3. Who confirms a cost. Here the bill arrives later.
$bill = new class implements ChargeAuthority {
    public ?int $micros = null;

    public function confirmed(Reservation $reservation): ?BudgetEntry
    {
        return $this->micros === null ? null : BudgetEntry::commit($reservation, $this->micros);
    }
};

// 4. The call. It may cost half a cent at most.
$reservation = new Reservation(
    scope: new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: '2026-12'),
    key: new ReservationKey(id: 'question-7-attempt-1', invocation: 'question-7', attempt: 'attempt-1'),
    ceiling: 5_000,
);
$request = new ChatRequest(
    prompt: 'Invoice 42 was due on 2026-12-20. The bank shows no payment for it. Is it paid?',
    capability: ChatCapability::StructuredResponse,
    schema: new ObjectSchema(['status' => new StringSchema(minLength: 1, maxLength: 16)]),
);
$store = new DatabaseBudgetStore($db, static fn(): DateTimeImmutable => new DateTimeImmutable());
$executor = new GovernedInferenceExecutor($model, $store, $bill);
$governed = $executor->execute('acme', $reservation, $request);

assert($governed->status === SettlementStatus::HeldUnknown);
assert($governed->result === null && $governed->withheld !== null);   // the answer waits for its cost

// 5. The bill arrives, and the answer comes out. The model is not called again.
$bill->micros = 1_200;
$governed = $executor->settle('acme', $governed->withheld);

assert($governed->status === SettlementStatus::Committed && $governed->actualMicros === 1_200);
echo $governed->result?->value?->fields['status'], "\n";
```

It prints `unpaid`.

## Ask a real model

`ChatCompletionsProvider` asks every server that answers in the Chat Completions format. It needs
`kariricode/service-client`. Build the `$model` of the example above like this:

```php
<?php

use KaririCode\AI\Platform\Contract\SemanticRule;
use KaririCode\AI\Platform\Core\BoundedChatModel;
use KaririCode\AI\Platform\Integration\ServiceClient\ChatCompletionsEndpoint;
use KaririCode\AI\Platform\Integration\ServiceClient\ChatCompletionsProvider;
use KaririCode\AI\Platform\ValueObject\OutputLimit;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\AI\Platform\ValueObject\StructuredValue;

$rule = new class implements SemanticRule {
    public function accepts(StructuredValue $value): bool
    {
        return in_array($value->fields['status'], ['paid', 'unpaid', 'unknown'], true);
    }
};

// A model on your own computer needs no key: new ChatCompletionsEndpoint('http://127.0.0.1:11434/v1')
$endpoint = new ChatCompletionsEndpoint('https://models.example/v1', key: 'demo-key');
$model = new BoundedChatModel(
    provider: new ChatCompletionsProvider(
        client: $endpoint->client(),
        model: 'small:7b',
        limit: OutputLimit::maxTokens(512),
        timeoutSeconds: 60.0,
    ),
    policy: new ResponsePolicy(ChatCompletionsProvider::NAME, 'small:7b', maxBytes: 4_096, maxDepth: 8),
    semantics: $rule,
);
```

- The name of the model is there twice. The provider asks for it, and the policy says which name has to come back. Some
  servers answer with a longer one, for example with a date. Look at `model` in a response of your server, and write
  that name into the policy.
- A call that reaches the timeout holds its ceiling, because the provider may have worked and may bill it. Take the
  longest time that a good answer needs.
- Try a new server with `$model->chat($request)` first. It needs no account, so a wrong address holds no ceiling.

## Compute the ceiling

The ceiling is the most that one call can cost: every token that goes in, and every token that the output limit allows.
A price of 0.60 dollars for a million tokens is 0.60 micro-dollars for one token.

```php
<?php

$tokensIn = 2_000;   // the most that the prompt, the system text and the schema can have
$tokensOut = 512;    // OutputLimit::maxTokens(512)

// 0.15 dollars for a million tokens in, 0.60 dollars for a million tokens out
$ceiling = (int) ceil($tokensIn * 0.15 + $tokensOut * 0.60);

assert($ceiling === 608);
```

- You do not need an exact count of the input. With the usual tokenizers a token is at least one byte of the text, so
  the length in bytes is an upper bound. Add a few hundred for what the server puts around your texts. After some calls
  `$governed->result->inputTokens` shows how many there really are.
- Count everything that your provider bills, also what a model writes before its answer.
- Round up. A charge above the ceiling is booked as it is, and the account takes no new call until a person has
  [opened it again](run-the-budget.md#open-and-change-an-account).

## Choose who confirms a cost

Only you know who can prove what a call cost. The executor asks your `ChargeAuthority`:

| Your model | The authority confirms | What the account limits |
|---|---|---|
| runs on a computer of your own | zero, at once | nothing. One question still has one open attempt |
| is paid, and nobody can tell what one call cost | the whole ceiling, at once | the sum of the ceilings |
| is paid, and your billing process finds the cost of each call | what the signed receipt says, later | the sum of the bills |

The first two are a few lines of your own. With them the answer comes out of `execute()` at once:

```php
<?php

use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;

$free = new class implements ChargeAuthority {
    public function confirmed(Reservation $reservation): BudgetEntry
    {
        return BudgetEntry::commit($reservation, 0);
    }
};
$wholeCeiling = new class implements ChargeAuthority {
    public function confirmed(Reservation $reservation): BudgetEntry
    {
        return BudgetEntry::commit($reservation, $reservation->ceiling);
    }
};

$reservation = new Reservation(
    scope: new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: '2026-12'),
    key: new ReservationKey(id: 'question-7-attempt-1', invocation: 'question-7', attempt: 'attempt-1'),
    ceiling: 5_000,
);

assert($free->confirmed($reservation)->actual === 0);
assert($wholeCeiling->confirmed($reservation)->actual === 5_000);
```

Without a record of the call, never confirm less than the ceiling. A cost that you compute from tokens is an estimate,
and it frees money that may be spent.

The third one is `DatabaseChargeAuthority`. [Run the budget](run-the-budget.md#book-the-bills) shows it together with
the billing process.

## Choose the identifiers

A reservation needs three names:

- **The reservation id** is an idempotency key: 16 to 255 letters, digits, dots, underscores, tildes or hyphens. Take
  one that is the same when the same job runs twice, for example the id of the message in your queue. A second worker
  with the same key gets `Replay` and calls no model. A key is good for one question: with another prompt or another
  schema the answer is `Conflict`.
- **The invocation** is the question. All attempts to answer it share the name, and only one of them can be open.
- **The attempt** is one try. A new try needs a new attempt name and a new reservation id.

The invocation and the attempt have 1 to 128 characters and no control character. A name of another form throws an
`InvalidReservationException` that says which one it is.

The tenant is the first parameter of `execute()` as well. Take it from your authenticated context, never from the
request of a user.

## Read the result

| You see | It means | What to do |
|---|---|---|
| `$governed->result` | The model has answered, and the cost is settled | Look at its `status`. `Refused` and `Incomplete` have no value |
| `$governed->withheld` | There is an answer, and its cost is not confirmed | Keep the object, and call `settle()` when the bill may be there |
| `$governed->failure` and no answer | The model failed, or a gate refused its answer | Look at the exception. The ceiling stays held until the cost is confirmed |
| `NotDispatched` with `Denied` | The account has no room, or it is blocked | Tell the tenant. No model was called |
| `NotDispatched` with `Replay` | The same question came with this reservation before | Do not call again. The worker that came first has the answer. If it died, the ceiling waits for evidence |
| `NotDispatched` with `Conflict` | Another attempt of this invocation is open, or the reservation id belongs to another question | Wait until the attempt is settled, or correct the id. No model was called |

`execute()` throws `BudgetStorageException` when the database fails at the reservation. No model was called. You can
make the same call again: it goes on, or it answers `Replay`, because the database had stored the reservation before it
failed. In that case nobody makes the call, and the ceiling stays reserved until evidence says that nothing was charged.
The library does not decide that alone, since it cannot know which of its processes has made the call. A
[job for the calls of a dead process](run-the-budget.md#end-the-calls-of-a-process-that-died) settles such a reservation
too.

A connection that the server has closed does not come back. Then `settle()` fails each time as well: build the connection,
the store and the executor again, and give the new executor the withheld answer.

The message of that exception is always the same. What the database said is in `getPrevious()`. Write it to your log,
because it can name a tenant or a reservation, and give a client neither of them.

`execute()` throws `OpenTransactionException` when the connection of the store is inside a transaction of your
application, because a rollback would undo the reservation of a call that was made. A session with autocommit off is
inside one after its first statement. End the transaction first and leave autocommit on, or give the store a connection
of its own.

`execute()` throws `CorruptRecordException` when a row of the budget cannot be right, for example after somebody changed
it by hand. Calling again does not help. Look at the rows of this tenant. If every call of every tenant ends like this,
look at the connection: `PDO::ATTR_STRINGIFY_FETCHES` has to be off, because an amount has to come back as an integer.

## Watch the calls

The last argument of the executor is a closure. It gets a `GovernedCallFinished` after each `execute()` and each
`settle()`, also when the call was refused or an exception left it:

```php
use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Enum\GovernedOperation;
use KaririCode\AI\Platform\Enum\SettlementStatus;
use KaririCode\AI\Platform\Event\GovernedCallFinished;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;

$log = [];                      // your logger
$milliseconds = [];             // your metrics, by the name of the status
$listener = static function (object $event) use (&$log, &$milliseconds): void {
    if (!$event instanceof GovernedCallFinished) {
        return;
    }
    $end = $event->status->name ?? 'Failed';
    $log[] = "{$event->operation->name} {$event->tenantId} {$event->reservation->key->id}: {$end}";
    if ($event->operation === GovernedOperation::Execute) {
        $milliseconds[$end][] = intdiv($event->nanoseconds, 1_000_000);
    }
};

// The executor gets it as $listener: new GovernedInferenceExecutor($model, $store, $authority, $listener).
// This is what arrives after a call that the account had no room for:
$listener(new GovernedCallFinished(
    operation: GovernedOperation::Execute,
    tenantId: 'acme',
    reservation: new Reservation(
        new BudgetScope('acme', 'USD', '2026-12'),
        new ReservationKey('question-7-attempt-1', 'question-7', 'attempt-1'),
        5_000,
    ),
    status: SettlementStatus::NotDispatched,
    decision: BudgetDecision::Denied,
    actualMicros: null,
    nanoseconds: 2_000_000,
    failureClass: null,
));

assert($log === ['Execute acme question-7-attempt-1: NotDispatched']);
assert($milliseconds === ['NotDispatched' => [2]]);
```

- **The event has names and numbers.** The question, the answer and the message of an exception are not in it.
- **Do not make a label of a metric from the names of the reservation.** They are different for every question. The
  tenant and the status are labels, if you have few tenants.
- **A listener that throws changes nothing.** The call is over and paid for by then. A slow listener makes the call
  slower, so hand the event to a queue if writing it takes long.
- **The bill of a call that your job settles** with `DatabaseBudgetStore::settle()` does not come through the executor.
  The table `kc_ai_reservation` has the cost of every call.

## Keep an answer

A withheld answer lives in the memory of its process, and nothing writes it down. When the process ends before the bill
arrives, the answer is gone. The reservation stays in the database and is settled as soon as evidence arrives, but the
answer does not come back. If you cannot wait that long in one process, use an authority that
[confirms at once](#choose-who-confirms-a-cost).
