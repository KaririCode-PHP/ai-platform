<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Integration;

use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\Tests\Double\FixedChargeAuthority;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\RequestDigest;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\Exception\DatabaseException;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** What docs/how-to/run-the-budget.md says about the statements that an application runs on an account. */
final class AccountStatementsTest extends TestCase
{
    private Connection $db;
    private DatabaseBudgetStore $store;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
        $sql = file_get_contents(\dirname(__DIR__, 2) . '/resources/database/budget.sql');
        self::assertIsString($sql);
        $this->db->executeStatement($sql);
        $this->db->executeStatement("INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES ('acme', 'USD', '2026-12', 100)");
        $this->store = new DatabaseBudgetStore($this->db, static fn(): \DateTimeImmutable => new \DateTimeImmutable());
    }

    #[Test]
    public function aHigherLimitMakesRoomWhileACallIsOpen(): void
    {
        self::assertSame(BudgetDecision::Apply, $this->reserve(self::call(1)));
        self::assertSame(BudgetDecision::Denied, $this->reserve(self::call(2)));

        $this->db->executeStatement('UPDATE kc_ai_budget SET limit_micros = ? WHERE tenant_id = ?', [120, 'acme']);

        self::assertSame(BudgetDecision::Apply, $this->reserve(self::call(2)));
        self::assertSame([0, 120, 0], $this->account());
    }

    #[Test]
    #[Group('fail-closed')]
    public function aLimitBelowWhatIsSpentAndReservedIsRefused(): void
    {
        $this->reserve(self::call(1));

        $this->expectException(DatabaseException::class);
        $this->db->executeStatement('UPDATE kc_ai_budget SET limit_micros = ? WHERE tenant_id = ?', [59, 'acme']);
    }

    #[Test]
    public function aNewPeriodForgetsWhatWasSpentAndKeepsWhatIsReserved(): void
    {
        $this->reserve(self::call(1));
        $this->charge(self::call(1), 60);
        $this->reserve(self::call(2, ceiling: 40));

        $this->db->executeStatement('UPDATE kc_ai_budget SET admission_spent = 0 WHERE tenant_id = ?', ['acme']);
        self::assertSame([0, 40, 0], $this->account());

        $this->charge(self::call(2, ceiling: 40), 30);
        self::assertSame([30, 0, 0], $this->account());
    }

    #[Test]
    public function aCallThatIsOpenIsSettledByThePricesThatItStartedWith(): void
    {
        $this->reserve(self::call(1));

        $this->db->executeStatement('UPDATE kc_ai_budget SET price_revision = ? WHERE tenant_id = ?', ['2027-01', 'acme']);

        $this->charge(self::call(1), 30);
        self::assertSame(BudgetDecision::Denied, $this->reserve(self::call(2)));
        self::assertSame(BudgetDecision::Apply, $this->reserve(self::call(2, prices: '2027-01')));
        self::assertSame([30, 60, 0], $this->account());
    }

    #[Test]
    #[Group('fail-closed')]
    public function anAccountOpensAgainWhenThereIsRoomForWhatItHasSpent(): void
    {
        $this->reserve(self::call(1));
        $this->charge(self::call(1), 101);
        self::assertSame([101, 0, 1], $this->account());

        try {
            $this->db->executeStatement('UPDATE kc_ai_budget SET blocked = 0 WHERE tenant_id = ?', ['acme']);
            self::fail('An account is open that has spent more than its limit.');
        } catch (DatabaseException) {
            self::assertSame(BudgetDecision::Denied, $this->reserve(self::call(2)));
        }

        $this->db->executeStatement('UPDATE kc_ai_budget SET blocked = 0, admission_spent = 0 WHERE tenant_id = ?', ['acme']);
        self::assertSame(BudgetDecision::Apply, $this->reserve(self::call(2)));
    }

    private static function call(int $number, int $ceiling = 60, string $prices = '2026-12'): Reservation
    {
        return new Reservation(
            scope: new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: $prices),
            key: new ReservationKey(id: "reservation-of-{$number}", invocation: "question-{$number}", attempt: 'attempt-1'),
            ceiling: $ceiling,
        );
    }

    /** @phpstan-impure */
    private function reserve(Reservation $reservation): BudgetDecision
    {
        $question = RequestDigest::of(new ChatRequest('Is invoice 42 paid?', ChatCapability::StructuredResponse, new ObjectSchema([])));

        return $this->store->reserve('acme', $reservation, $question);
    }

    private function charge(Reservation $reservation, int $actual): void
    {
        $charge = BudgetEntry::commit($reservation, $actual);

        self::assertSame($charge, $this->store->settle('acme', $reservation, new FixedChargeAuthority($charge)));
    }

    /**
     * @return array<int, mixed>|false what is spent, what is reserved, and whether the account is blocked
     *
     * @phpstan-impure
     */
    private function account(): array|false
    {
        return $this->db->executeQuery("SELECT admission_spent, reserved_micros, blocked FROM kc_ai_budget WHERE tenant_id = 'acme'")->fetchNumeric();
    }
}
