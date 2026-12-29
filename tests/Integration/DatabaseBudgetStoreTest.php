<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Integration;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetScope;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Budget\ReservationKey;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Governance\DispatchOutcome;
use KaririCode\AI\Platform\Governance\GovernedInferenceExecutor;
use KaririCode\AI\Platform\Governance\SettlementStatus;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\Integration\Database\StoredBudget;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DatabaseBudgetStoreTest extends TestCase
{
    /** @var list<array{array<int|string, mixed>, array<int|string, int>}> */
    private array $recordedWrites = [];
    private Connection $db;
    private DatabaseBudgetStore $store;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
        $sql = file_get_contents(\dirname(__DIR__, 2) . '/resources/database/budget.sql');
        self::assertIsString($sql);
        $this->db->executeStatement($sql);
        foreach (['a', 'b'] as $tenant) {
            $this->db->executeStatement('INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES (?, ?, ?, ?)', [$tenant, 'USD', 'one', 100]);
        }
        $this->store = new DatabaseBudgetStore($this->db);
    }

    #[Test]
    public function authorityAndOutermostCommitAreRequired(): void
    {
        $entry = BudgetEntry::reserve(self::request());
        self::assertSame(BudgetDecision::Denied, $this->store->apply('b', $entry));
        self::assertSame(BudgetDecision::Denied, $this->store->apply('missing', BudgetEntry::reserve(self::request(tenant: 'missing'))));
        $this->db->beginTransaction();
        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', $entry));
        self::assertTrue($this->db->isTransactionActive());
        $this->db->rollBack();
        self::assertSame(0, $this->db->executeQuery('SELECT COUNT(*) FROM kc_ai_reservation')->fetchOne());
    }

    #[Test]
    public function heldFundsSurviveReplayAndReleaseAtThePinnedPrice(): void
    {
        $r = self::request();
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($r)));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('b', BudgetEntry::reserve(self::request(tenant: 'b'))));
        self::assertSame(BudgetDecision::Conflict, $this->store->apply('a', BudgetEntry::reserve(self::request(ceiling: 12))));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::hold($r)));
        self::assertSame(BudgetDecision::Replay, $this->store->apply('a', BudgetEntry::hold($r)));
        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve(self::request(id: 'other'))));
        self::assertSame([0, 60, 0], $this->balance('a'));
        $this->db->executeStatement('UPDATE kc_ai_budget SET price_revision = ? WHERE tenant_id = ?', ['two', 'a']);
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::release($r)));
        self::assertSame(BudgetDecision::Replay, $this->store->apply('a', BudgetEntry::release($r)));
        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve(self::request(id: 'other'))));
        self::assertSame([0, 0, 0], $this->balance('a'));
        self::assertSame([0, 60, 0], $this->balance('b'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aSecondAttemptWaitsForEvidenceAboutTheFirst(): void
    {
        $first = self::request(id: 'r1', ceiling: 40, invocation: 'inv-1', attempt: 'a1');
        $sameAttempt = self::request(id: 'r2', ceiling: 40, invocation: 'inv-1', attempt: 'a1');
        $second = self::request(id: 'r2', ceiling: 40, invocation: 'inv-1', attempt: 'a2');

        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($first)));
        self::assertSame(BudgetDecision::Replay, $this->store->apply('a', BudgetEntry::reserve($first)));
        self::assertSame(BudgetDecision::Conflict, $this->store->apply('a', BudgetEntry::reserve($sameAttempt)));
        self::assertSame(BudgetDecision::Conflict, $this->store->apply('a', BudgetEntry::reserve($second)));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::hold($first)));
        self::assertSame(BudgetDecision::Conflict, $this->store->apply('a', BudgetEntry::reserve($second)));
        self::assertSame([0, 40, 0], $this->balance('a'));

        $this->charge($first, 5);
        self::assertSame(BudgetDecision::Conflict, $this->store->apply('a', BudgetEntry::reserve($sameAttempt)));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($second)));
        self::assertSame([5, 40, 0], $this->balance('a'));
    }

    #[Test]
    public function anAttemptFollowsAReleasedOne(): void
    {
        $first = self::request(id: 'r1', ceiling: 40, invocation: 'inv-1', attempt: 'a1');
        $second = self::request(id: 'r2', ceiling: 40, invocation: 'inv-1', attempt: 'a2');

        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($first)));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::release($first)));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($second)));
        self::assertSame([0, 40, 0], $this->balance('a'));
    }

    #[Test]
    public function anOpenAttemptHoldsBackNeitherOtherInvocationsNorOtherTenants(): void
    {
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve(self::request(id: 'r1', ceiling: 40, invocation: 'inv-1'))));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve(self::request(id: 'r2', ceiling: 40, invocation: 'inv-2'))));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('b', BudgetEntry::reserve(self::request(tenant: 'b', id: 'r1', ceiling: 40, invocation: 'inv-1'))));
        self::assertSame([0, 80, 0], $this->balance('a'));
        self::assertSame([0, 40, 0], $this->balance('b'));
    }

    #[Test]
    public function overrunBlocksNewCallsWithoutLosingLaterCharges(): void
    {
        $first = self::request();
        $second = self::request(id: 'second', ceiling: 40);
        foreach ([$first, $second] as $request) {
            self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($request)));
        }
        $charge = BudgetEntry::commit($first, PHP_INT_MAX);
        self::assertNotNull($charge);
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', $charge));
        self::assertSame(BudgetDecision::Replay, $this->store->apply('a', $charge));
        self::assertSame([PHP_INT_MAX, 40, 1], $this->balance('a'));
        $last = BudgetEntry::commit($second, 1);
        self::assertNotNull($last);
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', $last));
        self::assertSame([PHP_INT_MAX, 0, 1], $this->balance('a'));
        self::assertSame([PHP_INT_MAX, 1], $this->db->executeQuery('SELECT actual_micros FROM kc_ai_reservation WHERE tenant_id = ? ORDER BY reservation_id', ['a'])->fetchFirstColumn());
        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve(self::request(id: 'next', ceiling: 0))));
    }

    #[Test]
    public function exactMaximumBalanceDoesNotBlockZeroCostReservation(): void
    {
        $this->db->executeStatement('UPDATE kc_ai_budget SET limit_micros = ? WHERE tenant_id = ?', [PHP_INT_MAX, 'a']);
        $maximum = self::request(ceiling: PHP_INT_MAX);
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($maximum)));
        $charge = BudgetEntry::commit($maximum, PHP_INT_MAX);
        self::assertNotNull($charge);
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', $charge));
        self::assertSame([PHP_INT_MAX, 0, 0], $this->balance('a'));
        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve(self::request(id: 'paid', ceiling: 1))));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve(self::request(id: 'free', ceiling: 0))));
        self::assertSame([PHP_INT_MAX, 0, 0], $this->balance('a'));
    }

    #[Test]
    public function failedHoldAfterDispatchKeepsCeilingAndPreventsRedispatch(): void
    {
        $request = self::request();
        $this->db->executeStatement("CREATE TRIGGER abort_hold BEFORE UPDATE OF state ON kc_ai_reservation BEGIN SELECT RAISE(ABORT, 'hold failed'); END");
        $calls = 0;
        $dispatch = static function () use (&$calls): DispatchOutcome {
            ++$calls;

            return DispatchOutcome::uncertainCharge();
        };

        try {
            (new GovernedInferenceExecutor($this->store))->execute(authenticatedTenant: 'a', reservation: $request, dispatch: $dispatch);
            self::fail('Expected unconfirmed settlement.');
        } catch (BudgetStorageException $error) {
            self::assertSame(5705, $error->getCode());
        }

        self::assertFalse($this->db->isTransactionActive());
        self::assertSame(['reserved', null], $this->db->executeQuery('SELECT state, actual_micros FROM kc_ai_reservation')->fetchNumeric());
        $this->db->executeStatement('DROP TRIGGER abort_hold');
        $retry = new GovernedInferenceExecutor(new DatabaseBudgetStore($this->db));
        $result = $retry->execute(authenticatedTenant: 'a', reservation: $request, dispatch: $dispatch);
        self::assertSame(SettlementStatus::NotDispatched, $result->status);
        self::assertSame(BudgetDecision::Replay, $result->decision);
        self::assertSame(1, $calls);
        self::assertSame([0, 60, 0], $this->balance('a'));
    }

    #[Test]
    public function failedAccountWriteRollsBackReservationWithoutExposingSql(): void
    {
        $this->db->executeStatement("CREATE TRIGGER abort_balance BEFORE UPDATE OF reserved_micros ON kc_ai_budget BEGIN SELECT RAISE(ABORT, 'private'); END");

        try {
            $this->store->apply('a', BudgetEntry::reserve(self::request()));
            self::fail('Expected rollback.');
        } catch (BudgetStorageException $error) {
            self::assertSame(5705, $error->getCode());
            self::assertNull($error->getPrevious());
            self::assertStringNotContainsString('private', $error->getMessage());
        }

        self::assertFalse($this->db->isTransactionActive());
        self::assertSame([0, 0, 0], $this->balance('a'));
        self::assertSame(0, $this->db->executeQuery('SELECT COUNT(*) FROM kc_ai_reservation')->fetchOne());
    }

    #[Test]
    public function ledgerWritesBindExactIntegerAndNullTypes(): void
    {
        $writer = $this->createMock(Connection::class);
        $writer->method('isTransactionActive')->willReturn(false);
        $writer->method('transactional')->willReturnCallback(
            fn(callable $work): mixed => $this->db->transactional(static fn(): mixed => $work($writer)),
        );
        $writer->method('executeQuery')->willReturnCallback($this->db->executeQuery(...));
        $writer->method('executeStatement')->willReturnCallback($this->recordStatement(...));
        $store = new DatabaseBudgetStore($writer);
        $request = self::request();
        $charge = BudgetEntry::commit($request, 61);
        self::assertNotNull($charge);
        foreach ([BudgetEntry::reserve($request), BudgetEntry::hold($request), $charge] as $entry) {
            self::assertSame(BudgetDecision::Apply, $store->apply('a', $entry));
        }
        $int = ParameterType::INTEGER->value;
        $writes = $this->recordedWrites;
        self::assertCount(8, $writes);
        self::assertSame([6 => $int], $writes[1][1]);
        self::assertSame([1 => ParameterType::NULL->value], $writes[4][1]);
        self::assertSame([1 => $int], $writes[6][1]);
        self::assertSame([[0, 60, 0, 'a'], [$int, $int, $int]], $writes[2]);
        // Holding a reservation changes only its state. The next write locks the tenant.
        self::assertSame($writes[0], $writes[5]);
        self::assertSame([[61, 0, 1, 'a'], [$int, $int, $int]], $writes[7]);
    }

    #[Test]
    public function blockedAccountRefusesEvenFreeDispatch(): void
    {
        $this->db->executeStatement('UPDATE kc_ai_budget SET blocked = 1 WHERE tenant_id = ?', ['a']);
        $free = BudgetEntry::reserve(self::request(ceiling: 0));
        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', $free));
        self::assertSame([0, 0, 1], $this->balance('a'));
        self::assertSame(0, $this->db->executeQuery('SELECT COUNT(*) FROM kc_ai_reservation')->fetchOne());
    }

    #[Test]
    public function nonUniqueAccountLockCannotAuthorizeAWrite(): void
    {
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve(self::request())));
        $this->db->executeStatement('ALTER TABLE kc_ai_budget RENAME TO original_budget');
        $this->db->executeStatement('CREATE TABLE kc_ai_budget AS SELECT * FROM original_budget');
        $this->db->executeStatement('INSERT INTO kc_ai_budget SELECT * FROM original_budget');
        $this->expectException(BudgetStorageException::class);
        $this->store->apply('a', BudgetEntry::reserve(self::request()));
    }

    #[Test]
    public function missingChargeCannotBecomeZero(): void
    {
        $this->expectException(BudgetStorageException::class);
        StoredBudget::entry([
            'tenant_id' => 'a', 'reservation_id' => 'r', 'invocation_id' => 'i', 'attempt_id' => 'attempt-1',
            'currency' => 'USD', 'price_revision' => 'one', 'ceiling_micros' => 60,
            'state' => 'committed', 'actual_micros' => null,
        ]);
    }

    #[Test]
    #[Group('fail-closed')]
    public function theLimitOfAnInvocationCountsWhatItsEarlierAttemptsCost(): void
    {
        $this->limitInvocation('inv-1', 60);
        $attempt = static fn(int $number, int $ceiling): Reservation => self::request(id: "r{$number}", ceiling: $ceiling, invocation: 'inv-1', attempt: "a{$number}");

        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve($attempt(1, 61))));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($attempt(1, 60))));
        $this->charge($attempt(1, 60), 15);
        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve($attempt(2, 46))));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($attempt(2, 45))));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::release($attempt(2, 45))));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($attempt(3, 20))));
        $this->charge($attempt(3, 20), 20);
        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve($attempt(4, 26))));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($attempt(4, 25))));
        self::assertSame([35, 25, 0], $this->balance('a'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function theLimitOfAnInvocationHoldsInItsOwnCurrencyAndPriceRevision(): void
    {
        $this->limitInvocation('inv-euro', 100, currency: 'EUR');
        $this->limitInvocation('inv-old', 100, priceRevision: 'zero');
        $this->limitInvocation('inv-1', 10, tenant: 'b');

        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve(self::request(id: 'r1', ceiling: 10, invocation: 'inv-euro'))));
        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve(self::request(id: 'r2', ceiling: 10, invocation: 'inv-old'))));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve(self::request(id: 'r3', ceiling: 60, invocation: 'inv-1'))));
        self::assertSame([0, 60, 0], $this->balance('a'));
    }

    #[Test]
    public function aLowerLimitStillLetsAnOpenAttemptEnd(): void
    {
        $this->limitInvocation('inv-1', 60);
        $open = self::request(id: 'r1', ceiling: 50, invocation: 'inv-1', attempt: 'a1');
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($open)));
        $this->db->executeStatement('UPDATE kc_ai_invocation_budget SET limit_micros = 10');

        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::hold($open)));
        $this->charge($open, 11);
        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve(self::request(id: 'r2', ceiling: 0, invocation: 'inv-1', attempt: 'a2'))));
        self::assertSame([11, 0, 0], $this->balance('a'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function chargesThatDoNotFitIntoAnIntegerTogetherExceedEveryLimit(): void
    {
        $this->limitInvocation('inv-1', PHP_INT_MAX);
        foreach (['r1', 'r2'] as $id) {
            $this->db->executeStatement("INSERT INTO kc_ai_reservation (tenant_id, reservation_id, invocation_id, attempt_id, currency, price_revision, ceiling_micros, state, actual_micros) VALUES ('a', ?, 'inv-1', ?, 'USD', 'one', 1, 'committed', ?)", [$id, $id, PHP_INT_MAX]);
        }

        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve(self::request(id: 'r3', ceiling: 0, invocation: 'inv-1', attempt: 'a3'))));
    }

    private function limitInvocation(string $invocation, int $limit, string $tenant = 'a', string $currency = 'USD', string $priceRevision = 'one'): void
    {
        $this->db->executeStatement('INSERT INTO kc_ai_invocation_budget (tenant_id, invocation_id, currency, price_revision, limit_micros) VALUES (?, ?, ?, ?, ?)', [$tenant, $invocation, $currency, $priceRevision, $limit]);
    }

    private function charge(Reservation $reservation, int $actual): void
    {
        $charge = BudgetEntry::commit($reservation, $actual);
        self::assertNotNull($charge);
        self::assertSame(BudgetDecision::Apply, $this->store->apply($reservation->scope->tenant, $charge));
    }

    /**
     * @return array<int, mixed>|false
     *
     * @phpstan-impure
     */
    private function balance(string $tenant): array|false
    {
        return $this->db->executeQuery('SELECT admission_spent, reserved_micros, blocked FROM kc_ai_budget WHERE tenant_id = ?', [$tenant])->fetchNumeric();
    }

    /**
     * @param array<int|string, mixed> $params
     * @param array<int|string, int> $types
     */
    private function recordStatement(string $sql, array $params = [], array $types = []): int
    {
        $this->recordedWrites[] = [$params, $types];

        return $this->db->executeStatement(sql: $sql, params: $params, types: $types);
    }

    private static function request(
        string $tenant = 'a',
        string $id = 'first',
        int $ceiling = 60,
        string $invocation = '',
        string $attempt = 'attempt-1',
    ): Reservation {
        $scope = new BudgetScope(tenant: $tenant, currency: 'USD', priceRevision: 'one');
        $key = new ReservationKey(id: $id, invocation: '' === $invocation ? 'call-' . $id : $invocation, attempt: $attempt);
        $request = Reservation::create(scope: $scope, key: $key, ceiling: $ceiling);
        self::assertNotNull($request);

        return $request;
    }
}
