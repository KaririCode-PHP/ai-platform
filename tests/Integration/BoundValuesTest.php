<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Integration;

use KaririCode\AI\Platform\Core\ChargeReceiptJson;
use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\Integration\Database\DatabaseChargeAuthority;
use KaririCode\AI\Platform\Tests\Double\StatementLog;
use KaririCode\AI\Platform\Tests\Support\SourceTree;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\ChargeReceipt;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\RequestDigest;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** What the library sends to a database: a fixed text, and each value beside it. */
final class BoundValuesTest extends TestCase
{
    #[Test]
    #[Group('fail-closed')]
    public function everyStatementIsAFixedTextAndEachValueIsBoundAsWhatItIs(): void
    {
        $log = new StatementLog();
        $db = (new ConnectionFactory(eventDispatcher: $log))->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
        self::install($db);
        $log->take();

        self::useEveryStatement($db);
        $statements = $log->take();

        self::assertEqualsCanonicalizing(SourceTree::sql(), array_values(array_unique(array_column($statements, 'sql'))));
        foreach ($statements as $statement) {
            // Database binds a text when nobody says otherwise.
            $types = array_replace(array_fill_keys(array_keys($statement->params), ParameterType::STRING->value), $statement->types);
            self::assertSame(array_map(self::typeOf(...), $statement->params), $types, $statement->sql);
        }
    }

    private static function typeOf(mixed $value): int
    {
        return (match (true) {
            \is_int($value) => ParameterType::INTEGER,
            null === $value => ParameterType::NULL,
            default => ParameterType::STRING,
        })->value;
    }

    private static function install(Connection $db): void
    {
        foreach (['budget', 'charge-receipts'] as $name) {
            $db->executeStatement(SourceTree::read("resources/database/{$name}.sql"));
        }
        $db->executeStatement("INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES ('acme', 'USD', '2026-12', 1000)");
        $db->executeStatement("INSERT INTO kc_ai_invocation_budget (tenant_id, invocation_id, currency, price_revision, limit_micros) VALUES ('acme', 'question-7', 'USD', '2026-12', 1000)");
    }

    /** One call that costs something, and one that costs nothing. */
    private static function useEveryStatement(Connection $db): void
    {
        $keys = sodium_crypto_sign_keypair();
        $store = new DatabaseBudgetStore($db, static fn(): \DateTimeImmutable => new \DateTimeImmutable('2026-12-29 10:00:00 UTC'));
        $authority = new DatabaseChargeAuthority(connection: $db, source: 'billing', publicKey: sodium_crypto_sign_publickey($keys));
        $request = RequestDigest::of(new ChatRequest('Is invoice 42 paid?', ChatCapability::StructuredResponse, new ObjectSchema([])));

        foreach ([1 => 60, 2 => null] as $attempt => $charge) {
            $reservation = new Reservation(
                scope: new BudgetScope('acme', 'USD', '2026-12'),
                key: new ReservationKey("question-7-attempt-{$attempt}", 'question-7', "attempt-{$attempt}"),
                ceiling: 100,
            );
            self::assertSame(BudgetDecision::Apply, $store->reserve('acme', $reservation, $request));
            self::assertEquals([$reservation], $store->unresolved('acme', new \DateTimeImmutable('2026-12-29 10:00:01 UTC'), 10));
            self::assertSame(BudgetDecision::Apply, $store->hold('acme', $reservation));

            $entry = null === $charge ? BudgetEntry::release($reservation) : BudgetEntry::commit($reservation, $charge);
            $receipt = ChargeReceipt::forEntry($entry, "bill-{$attempt}");
            $signature = sodium_crypto_sign_detached(ChargeReceiptJson::write($receipt, 'billing'), sodium_crypto_sign_secretkey($keys));
            self::assertSame(BudgetDecision::Apply, $authority->record('acme', $receipt, $signature));
            self::assertEquals($entry, $store->settle('acme', $reservation, $authority));
        }
    }
}
