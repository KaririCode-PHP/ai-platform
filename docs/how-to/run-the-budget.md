# Run the budget

This guide is for the work behind the calls: open and change an account, give each process its rights, book the bills,
end the calls of a process that died, and change the key of the billing process.
[Govern the cost of a model call](govern-a-model-call.md) shows the call itself.

Each example goes on from these lines, and not from the example before it. They use SQLite in memory and a clock that
stands still. Your application uses its own database, and
`static fn(): DateTimeImmutable => new DateTimeImmutable()` as the clock.

```php
<?php

use Composer\InstalledVersions;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\RequestDigest;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\ValueObject\ConnectionParams;

if (!class_exists(DatabaseBudgetStore::class)) {
    require_once __DIR__ . '/vendor/autoload.php';
}

// The tables, and an account of one dollar for the tenant "acme".
$db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
$tables = InstalledVersions::getInstallPath('kariricode/ai-platform') . '/resources/database/';
$db->executeStatement((string) file_get_contents($tables . 'budget.sql'));
$db->executeStatement((string) file_get_contents($tables . 'charge-receipts.sql'));
$db->executeStatement(
    'INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES (?, ?, ?, ?)',
    ['acme', 'USD', '2026-12', 1_000_000],
);

// At ten o'clock a process reserves the cost of a call, makes the call and dies. Nobody has booked the bill.
$store = new DatabaseBudgetStore($db, static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-29 10:00 UTC'));
$store->reserve(
    authenticatedTenant: 'acme',
    reservation: new Reservation(
        scope: new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: '2026-12'),
        key: new ReservationKey(id: 'question-7-attempt-1', invocation: 'question-7', attempt: 'attempt-1'),
        ceiling: 5_000,
    ),
    request: RequestDigest::of(new ChatRequest('Is invoice 42 paid?', ChatCapability::StructuredResponse, new ObjectSchema([]))),
);
```

## Open and change an account

An account is one row, and your application writes it. These are the statements for it:

```php
<?php

// Open an account: ten dollars for the tenant "globex", at the prices of December.
$db->executeStatement(
    'INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES (?, ?, ?, ?)',
    ['globex', 'USD', '2026-12', 10_000_000],
);

// Change the limit to fifteen dollars.
$db->executeStatement('UPDATE kc_ai_budget SET limit_micros = ? WHERE tenant_id = ?', [15_000_000, 'globex']);

// Begin a new period.
$db->executeStatement('UPDATE kc_ai_budget SET admission_spent = 0 WHERE tenant_id = ?', ['globex']);

// Take new prices.
$db->executeStatement('UPDATE kc_ai_budget SET price_revision = ? WHERE tenant_id = ?', ['2027-01', 'globex']);

// Open a blocked account again.
$db->executeStatement('UPDATE kc_ai_budget SET blocked = 0 WHERE tenant_id = ?', ['globex']);
```

You can run them while calls are open. Each one waits until the account is free, and changes one column. Never read an
amount and write a sum back: a call can change it in between. Change `currency` only when no call is open: a charge in
the old one is `Denied` until the account has that currency again.

| Statement | What happens to the calls that are open |
|---|---|
| Change the limit | They stay reserved. The database refuses a limit below what is spent and reserved, unless the account is blocked |
| Begin a new period | They stay reserved, and their cost counts in the new period |
| Take new prices | They are settled by the prices that they started with. The `BudgetScope` of a new one must name the new prices, and so must its row in `kc_ai_invocation_budget`, if it has one |
| Open a blocked account | They are settled as before. The database refuses the statement while more is spent and reserved than the limit allows |

A charge above its ceiling blocks the account, because the ceiling was wrong and the next one may be wrong too. Find out
why, and then open the account again. If the charge has used up the limit, give a new limit or begin a new period in the
same statement: `SET blocked = 0, admission_spent = 0`.

`admission_spent` only decides about new calls. An invoice is the sum of the single charges in `kc_ai_reservation`.

A row in `kc_ai_invocation_budget` limits what all attempts of one question may cost together. Your application writes
it before the first attempt, with the currency and the prices of the account:

```php
// The question "question-7" of "acme" may cost two cents in all.
$db->executeStatement(
    'INSERT INTO kc_ai_invocation_budget (tenant_id, invocation_id, currency, price_revision, limit_micros) VALUES (?, ?, ?, ?, ?)',
    ['acme', 'question-7', 'USD', '2026-12', 20_000],
);
```

Without such a row only the limit of the account counts. An attempt that does not fit is `Denied`.

## Give each process its rights

A web application that asks a model does not have to change a limit or a price, and only the billing process has to
write receipts. Give each of them a login of its own. These rights are enough for the library:

```sql
GRANT SELECT ON kc_ai_budget TO web;
GRANT UPDATE (admission_spent, reserved_micros, blocked) ON kc_ai_budget TO web;
GRANT SELECT, INSERT ON kc_ai_reservation TO web;
GRANT UPDATE (state, actual_micros) ON kc_ai_reservation TO web;
GRANT SELECT ON kc_ai_invocation_budget TO web;
GRANT SELECT ON kc_ai_charge_receipt TO web;

GRANT SELECT ON kc_ai_reservation TO billing;
GRANT SELECT, INSERT ON kc_ai_charge_receipt TO billing;
```

A third login opens and changes the accounts with the statements above. PostgreSQL, MySQL and MariaDB keep to these
rights in the same way. SQLite has none: whoever may write to the file may change everything.

The library counts with the login `web`, so whoever takes that login over can still change what is spent and reserved.
The limits, the prices and the receipts are out of reach.

## Book the bills

Your billing process can find out what a call cost. It signs that with a key that nobody else has, and
`DatabaseChargeAuthority` keeps the signed receipt and checks it. This needs ext-sodium.

```php
<?php

use KaririCode\AI\Platform\Core\ChargeReceiptJson;
use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Integration\Database\DatabaseChargeAuthority;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\ChargeReceipt;

// Once: the billing process keeps the secret key, and your application gets the public one.
$pair = sodium_crypto_sign_keypair();
$secretKey = sodium_crypto_sign_secretkey($pair);
$authority = new DatabaseChargeAuthority($db, source: 'billing', publicKey: sodium_crypto_sign_publickey($pair));

// The billing process, for the calls older than ten minutes that nobody has settled. One that has its receipt already
// gives Replay.
$before = new DateTimeImmutable('2026-12-29 10:10 UTC');
for ($seen = 0; [] !== $open = $store->unresolved('acme', $before, limit: 100, skip: $seen); $seen += count($open)) {
    foreach ($open as $reservation) {
        // Here it looks for the record of this call. The record "2026-12-0042" says 1,200 micro-units.
        $charge = BudgetEntry::commit($reservation, 1_200);
        $receipt = ChargeReceipt::forEntry($charge, reference: '2026-12-0042');
        $signature = sodium_crypto_sign_detached(ChargeReceiptJson::write($receipt, 'billing'), $secretKey);

        $kept = $authority->record('acme', $receipt, $signature);
        if ($kept !== BudgetDecision::Apply && $kept !== BudgetDecision::Replay) {
            throw new RuntimeException('A person has to look at ' . $reservation->key->id . ': ' . $kept->name);
        }
    }
}
```

The receipt is stored, and the call is not settled yet. The process that still has the answer does that with `settle()`
of its executor. The job of the next section does it for all others.

- If the provider charged nothing, sign `BudgetEntry::release($reservation)`. If it has no record yet, sign nothing.
- `Replay` says that the same receipt was there already. `Conflict` says that this call has another receipt, or that the
  record was used for another call: a person has to look at it. `Denied` says that the signature, the tenant or the
  reservation is not right.
- The billing process has to know which record belongs to which call. `ChatCompletionsProvider` does not send the name
  of the reservation, and does not pass on the id of a response. If your provider or your gateway keeps a name that
  comes in a header, build the client for the provider yourself and add the header there.

## End the calls of a process that died

A process can end at any moment, and its answer is lost with it. Its reservation stays: the ceiling is held, and no
other attempt of the same question can begin. A job finds it and settles it. The model is not called.

```php
<?php

use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\Reservation;

// In your application: the authority that your executor has too.
$authority = new class implements ChargeAuthority {
    public function confirmed(Reservation $reservation): ?BudgetEntry
    {
        return $reservation->key->id === 'question-7-attempt-1' ? BudgetEntry::commit($reservation, 1_200) : null;
    }
};

$before = new DateTimeImmutable('2026-12-29 10:30 UTC');
$waiting = [];
while ([] !== $open = $store->unresolved('acme', $before, limit: 100, skip: count($waiting))) {
    foreach ($open as $reservation) {
        $store->hold('acme', $reservation);   // this call is over
        $booked = $store->settle('acme', $reservation, $authority);
        if (!$booked instanceof BudgetEntry || !$booked->isFinal()) {
            $waiting[] = $reservation->key->id;   // nobody knows its cost yet
        }
    }
}

assert($waiting === []);
```

- **Choose the time with care.** A reservation from before that moment must belong to a call that is over, and its bill
  must have had the time to arrive. `hold()` says that the call is over. The library cannot know that.
- **Without `hold()` a charge is booked as well**, but "nothing was charged" is refused, because a call that is still
  running can still cost money.
- **The oldest come first**, and a call whose cost nobody ever finds out stays at the front of the list. `skip` takes
  the job past those that it could not settle. When the same ones come back each time, a person decides: nothing was
  charged, if the provider says so for this call, and the whole ceiling otherwise.

After that the question is free. Ask it again as a new attempt, with a new reservation id.

## Change the key of the billing process

A receipt is checked with the key of its time, also when it is read much later. So keep the old authority beside the new
one:

```php
<?php

use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Core\ChargeReceiptJson;
use KaririCode\AI\Platform\Integration\Database\DatabaseChargeAuthority;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\ChargeReceipt;
use KaririCode\AI\Platform\ValueObject\Reservation;

[$oldPair, $newPair] = [sodium_crypto_sign_keypair(), sodium_crypto_sign_keypair()];
$old = new DatabaseChargeAuthority($db, source: 'billing', publicKey: sodium_crypto_sign_publickey($oldPair));
$new = new DatabaseChargeAuthority($db, source: 'billing', publicKey: sodium_crypto_sign_publickey($newPair));

// Before the change the billing process has signed this receipt, and nobody has settled the call.
[$reservation] = $store->unresolved('acme', new DateTimeImmutable('2026-12-29 10:10 UTC'), limit: 1);
$receipt = ChargeReceipt::forEntry(BudgetEntry::commit($reservation, 1_200), reference: '2026-12-0042');
$text = ChargeReceiptJson::write($receipt, 'billing');
$old->record('acme', $receipt, sodium_crypto_sign_detached($text, sodium_crypto_sign_secretkey($oldPair)));

// After the change the executor and the job get both.
$authority = new readonly class ($new, $old) implements ChargeAuthority {
    public function __construct(private ChargeAuthority $new, private ChargeAuthority $old) {}

    public function confirmed(Reservation $reservation): ?BudgetEntry
    {
        return $this->new->confirmed($reservation) ?? $this->old->confirmed($reservation);
    }
};

$booked = $store->settle('acme', $reservation, $authority);

assert($booked instanceof BudgetEntry && $booked->actual === 1_200);
```

New receipts go to `$new->record()`. The old authority can go when `unresolved()` finds nothing from before the change.

If somebody has stolen the old key, do not keep it. Delete the receipts of the calls that are still open with the login
that owns the tables, because neither `web` nor `billing` may do it. Then let the billing process sign them again with
the new key.
