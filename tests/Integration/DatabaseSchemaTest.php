<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Integration;

use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\Exception\DatabaseException;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The rules that the tables of resources/database/ keep by themselves, whoever writes to them. */
final class DatabaseSchemaTest extends TestCase
{
    private Connection $db;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
        $this->db->executeStatement('PRAGMA foreign_keys = ON');
        foreach (self::scripts() as $sql) {
            $this->db->executeStatement($sql);
        }
        $this->db->executeStatement("INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES ('acme', 'USD', 'one', 100)");
    }

    /** @param literal-string $sql */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('rowsWithoutTheirParent')]
    public function noRowIsThereWithoutTheOneThatItBelongsTo(string $sql): void
    {
        $this->expectException(DatabaseException::class);
        $this->db->executeStatement($sql);
    }

    /** @return iterable<string, array{literal-string}> */
    public static function rowsWithoutTheirParent(): iterable
    {
        yield 'a reservation without an account' => ["INSERT INTO kc_ai_reservation (tenant_id, reservation_id, invocation_id, attempt_id, request_digest, currency, price_revision, ceiling_micros, state, reserved_at) VALUES ('globex', 'r', 'i', 'a', 'd', 'USD', 'one', 1, 'reserved', 1)"];
        yield 'the limit of an invocation without an account' => ["INSERT INTO kc_ai_invocation_budget (tenant_id, invocation_id, currency, price_revision, limit_micros) VALUES ('globex', 'i', 'USD', 'one', 1)"];
        yield 'a receipt without a reservation' => ["INSERT INTO kc_ai_charge_receipt (tenant_id, reservation_id, source_key, receipt_id, receipt_key, outcome, amount_micros, signature_hex) VALUES ('acme', 'r', 's', 'r', 'k', 'committed', 1, 'x')"];
    }

    /** MySQL reads REFERENCES at a column, says nothing and makes no key. */
    #[Test]
    public function everyForeignKeyBelongsToItsTable(): void
    {
        foreach (self::scripts() as $name => $sql) {
            $keys = preg_match_all('/^    FOREIGN KEY \([a-z_, ]+\) REFERENCES /m', $sql);

            self::assertGreaterThan(0, $keys, $name);
            self::assertSame(substr_count($sql, ' REFERENCES '), $keys, $name);
        }
    }

    /** A tool that runs these files statement by statement splits them at the semicolons. */
    #[Test]
    public function noCommentHasASemicolon(): void
    {
        foreach (self::scripts() as $name => $sql) {
            self::assertDoesNotMatchRegularExpression('/^ *--.*;/m', $sql, $name);
        }
    }

    /** @return array<string, string> */
    private static function scripts(): array
    {
        $folder = \dirname(__DIR__, 2) . '/resources/database/';

        return [
            'budget.sql' => (string) file_get_contents($folder . 'budget.sql'),
            'charge-receipts.sql' => (string) file_get_contents($folder . 'charge-receipts.sql'),
        ];
    }
}
