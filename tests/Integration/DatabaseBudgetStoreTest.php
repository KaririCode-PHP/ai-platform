<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Integration;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetScope;
use KaririCode\AI\Platform\Budget\BudgetState;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Budget\ReservationKey;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Governance\DispatchOutcome;
use KaririCode\AI\Platform\Governance\GovernedInferenceExecutor;
use KaririCode\AI\Platform\Governance\SettlementStatus;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\Integration\Database\StoredBudget;
use KaririCode\AI\Platform\Tests\Double\FixedChargeAuthority;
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
        foreach (['acme', 'globex'] as $tenant) {
            $this->db->executeStatement('INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES (?, ?, ?, ?)', [$tenant, 'USD', 'one', 100]);
        }
        $this->store = new DatabaseBudgetStore($this->db);
    }

    #[Test]
    #[Group('fail-closed')]
    public function anotherTenantAndAnUnknownAccountReserveNothing(): void
    {
        self::assertSame(BudgetDecision::Denied, $this->store->reserve('globex', self::request()));
        self::assertSame(BudgetDecision::Denied, $this->store->reserve('initech', self::request(tenant: 'initech')));
        self::assertSame(0, $this->reservations());
    }

    #[Test]
    #[Group('fail-closed')]
    public function anOpenTransactionOfTheCallerIsRefusedAndLeftAlone(): void
    {
        $r = self::request();
        $authority = new FixedChargeAuthority(null, new \LogicException('The authority must not be asked.'));
        $this->db->beginTransaction();

        self::assertSame(BudgetDecision::Denied, $this->store->reserve('acme', $r));
        self::assertSame(BudgetDecision::Denied, $this->store->hold('acme', $r));
        self::assertSame(BudgetDecision::Denied, $this->store->settle('acme', $r, $authority));
        self::assertTrue($this->db->isTransactionActive());

        $this->db->rollBack();
        self::assertSame(0, $this->reservations());
    }

    #[Test]
    public function aHeldCeilingStaysReservedUntilItsReleaseIsProven(): void
    {
        $r = self::request();
        $release = BudgetEntry::release($r);
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', $r));
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('globex', self::request(tenant: 'globex')));
        self::assertSame(BudgetDecision::Conflict, $this->store->reserve('acme', self::request(ceiling: 12)));
        self::assertSame(BudgetDecision::Apply, $this->store->hold('acme', $r));
        self::assertSame(BudgetDecision::Replay, $this->store->hold('acme', $r));
        self::assertSame(BudgetDecision::Denied, $this->store->reserve('acme', self::request('other')));
        self::assertSame([0, 60, 0], $this->balance('acme'));

        // A new price list does not change what was reserved under the old one.
        $this->db->executeStatement('UPDATE kc_ai_budget SET price_revision = ? WHERE tenant_id = ?', ['two', 'acme']);
        self::assertSame($release, $this->settle($release));
        self::assertSame($release, $this->settle($release));
        self::assertSame(BudgetDecision::Denied, $this->store->reserve('acme', self::request('other')));
        self::assertSame([0, 0, 0], $this->balance('acme'));
        self::assertSame([0, 60, 0], $this->balance('globex'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function noCeilingIsFreedWhileItsCallMayStillRun(): void
    {
        $running = self::request('running', ceiling: 100);
        $next = self::request('next', ceiling: 100);
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', $running));

        self::assertSame(BudgetDecision::Denied, $this->settle(BudgetEntry::release($running)));
        self::assertSame(BudgetDecision::Denied, $this->store->reserve('acme', $next));

        $this->charge($running, 100);
        self::assertSame(BudgetDecision::Denied, $this->store->reserve('acme', $next));
        self::assertSame([100, 0, 0], $this->balance('acme'));
    }

    #[Test]
    public function aChargeSettlesACallWhoseProcessDied(): void
    {
        $r = self::request();
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', $r));

        $this->charge($r, 25);
        self::assertSame([25, 0, 0], $this->balance('acme'));
        self::assertSame(BudgetDecision::Conflict, $this->store->hold('acme', $r));
        self::assertSame(BudgetDecision::Replay, $this->store->reserve('acme', $r));
    }

    #[Test]
    public function withoutEvidenceSettlingShowsWhatTheAccountHas(): void
    {
        $r = self::request();
        $nothing = new FixedChargeAuthority(null);
        self::assertSame(BudgetDecision::Denied, $this->store->settle('acme', $r, $nothing));

        $this->store->reserve('acme', $r);
        self::assertEquals(BudgetEntry::reserve($r), $this->store->settle('acme', $r, $nothing));
        $this->store->hold('acme', $r);
        self::assertEquals(BudgetEntry::hold($r), $this->store->settle('acme', $r, $nothing));
        self::assertSame([0, 60, 0], $this->balance('acme'));

        // Another process has booked the charge, and this one learns of it.
        $charge = $this->charge($r, 25);
        self::assertEquals($charge, $this->store->settle('acme', $r, $nothing));
        self::assertSame(BudgetDecision::Conflict, $this->store->settle('acme', self::request(ceiling: 61), $nothing));
        self::assertSame(BudgetDecision::Denied, $this->store->settle('globex', $r, $nothing));
    }

    #[Test]
    #[Group('fail-closed')]
    public function evidenceForAnotherReservationOrWithoutAnEndSettlesNothing(): void
    {
        $r = self::request();
        $this->store->reserve('acme', $r);
        $this->store->hold('acme', $r);
        $foreign = BudgetEntry::commit(self::request('other'), 1);
        self::assertNotNull($foreign);

        foreach ([$foreign, BudgetEntry::reserve($r), BudgetEntry::hold($r)] as $answer) {
            $entry = $this->store->settle('acme', $r, new FixedChargeAuthority($answer));
            self::assertEquals(BudgetEntry::hold($r), $entry);
        }
        self::assertSame([0, 60, 0], $this->balance('acme'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function theFirstEvidenceIsBookedAndAnotherOneIsAConflict(): void
    {
        $r = self::request();
        $this->store->reserve('acme', $r);
        $charge = $this->charge($r, 25);
        $higher = BudgetEntry::commit($r, 26);
        self::assertNotNull($higher);

        self::assertSame($charge, $this->settle($charge));
        self::assertSame(BudgetDecision::Conflict, $this->settle($higher));
        self::assertSame(BudgetDecision::Conflict, $this->settle(BudgetEntry::release($r)));
        self::assertSame([25, 0, 0], $this->balance('acme'));
    }

    #[Test]
    public function aFailureOfTheAuthorityPassesThroughAndChangesNothing(): void
    {
        $r = self::request();
        $this->store->reserve('acme', $r);
        $failure = new \RuntimeException('The billing service is down.');

        try {
            $this->store->settle('acme', $r, new FixedChargeAuthority(null, $failure));
            self::fail('Expected the failure of the authority.');
        } catch (\RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertSame([0, 60, 0], $this->balance('acme'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aRowThatCannotBeReadIsAFailureAndNotAnOpenReservation(): void
    {
        $r = self::request();
        $this->store->reserve('acme', $r);
        $this->db->executeStatement("UPDATE kc_ai_reservation SET currency = 'usd'");

        $this->expectException(BudgetStorageException::class);
        $this->store->settle('acme', $r, new FixedChargeAuthority(null));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aSecondAttemptWaitsForEvidenceAboutTheFirst(): void
    {
        $first = self::request('r1', ceiling: 40, invocation: 'inv-1', attempt: 'a1');
        $sameAttempt = self::request('r2', ceiling: 40, invocation: 'inv-1', attempt: 'a1');
        $second = self::request('r2', ceiling: 40, invocation: 'inv-1', attempt: 'a2');

        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', $first));
        self::assertSame(BudgetDecision::Replay, $this->store->reserve('acme', $first));
        self::assertSame(BudgetDecision::Conflict, $this->store->reserve('acme', $sameAttempt));
        self::assertSame(BudgetDecision::Conflict, $this->store->reserve('acme', $second));
        self::assertSame(BudgetDecision::Apply, $this->store->hold('acme', $first));
        self::assertSame(BudgetDecision::Conflict, $this->store->reserve('acme', $second));
        self::assertSame([0, 40, 0], $this->balance('acme'));

        $this->charge($first, 5);
        self::assertSame(BudgetDecision::Conflict, $this->store->reserve('acme', $sameAttempt));
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', $second));
        self::assertSame([5, 40, 0], $this->balance('acme'));
    }

    #[Test]
    public function anAttemptFollowsAReleasedOne(): void
    {
        $first = self::request('r1', ceiling: 40, invocation: 'inv-1', attempt: 'a1');
        $second = self::request('r2', ceiling: 40, invocation: 'inv-1', attempt: 'a2');

        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', $first));
        $this->release($first);
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', $second));
        self::assertSame([0, 40, 0], $this->balance('acme'));
    }

    #[Test]
    public function anOpenAttemptHoldsBackNeitherOtherInvocationsNorOtherTenants(): void
    {
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', self::request('r1', ceiling: 40, invocation: 'inv-1')));
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', self::request('r2', ceiling: 40, invocation: 'inv-2')));
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('globex', self::request('r1', ceiling: 40, invocation: 'inv-1', tenant: 'globex')));
        self::assertSame([0, 80, 0], $this->balance('acme'));
        self::assertSame([0, 40, 0], $this->balance('globex'));
    }

    #[Test]
    public function overrunBlocksNewCallsWithoutLosingLaterCharges(): void
    {
        $first = self::request('first');
        $second = self::request('second', ceiling: 40);
        foreach ([$first, $second] as $request) {
            self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', $request));
        }
        $charge = $this->charge($first, PHP_INT_MAX);
        self::assertSame($charge, $this->settle($charge));
        self::assertSame([PHP_INT_MAX, 40, 1], $this->balance('acme'));
        $this->charge($second, 1);
        self::assertSame([PHP_INT_MAX, 0, 1], $this->balance('acme'));
        self::assertSame([PHP_INT_MAX, 1], $this->db->executeQuery('SELECT actual_micros FROM kc_ai_reservation WHERE tenant_id = ? ORDER BY reservation_id', ['acme'])->fetchFirstColumn());
        self::assertSame(BudgetDecision::Denied, $this->store->reserve('acme', self::request('next', ceiling: 0)));
    }

    #[Test]
    public function exactMaximumBalanceDoesNotBlockZeroCostReservation(): void
    {
        $this->db->executeStatement('UPDATE kc_ai_budget SET limit_micros = ? WHERE tenant_id = ?', [PHP_INT_MAX, 'acme']);
        $maximum = self::request(ceiling: PHP_INT_MAX);
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', $maximum));
        $this->charge($maximum, PHP_INT_MAX);
        self::assertSame([PHP_INT_MAX, 0, 0], $this->balance('acme'));
        self::assertSame(BudgetDecision::Denied, $this->store->reserve('acme', self::request('paid', ceiling: 1)));
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', self::request('free', ceiling: 0)));
        self::assertSame([PHP_INT_MAX, 0, 0], $this->balance('acme'));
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
            (new GovernedInferenceExecutor($this->store))->execute(authenticatedTenant: 'acme', reservation: $request, dispatch: $dispatch);
            self::fail('Expected unconfirmed settlement.');
        } catch (BudgetStorageException $error) {
            self::assertSame(5705, $error->getCode());
        }

        self::assertFalse($this->db->isTransactionActive());
        self::assertSame(['reserved', null], $this->db->executeQuery('SELECT state, actual_micros FROM kc_ai_reservation')->fetchNumeric());
        $this->db->executeStatement('DROP TRIGGER abort_hold');
        $retry = new GovernedInferenceExecutor(new DatabaseBudgetStore($this->db));
        $result = $retry->execute(authenticatedTenant: 'acme', reservation: $request, dispatch: $dispatch);
        self::assertSame(SettlementStatus::NotDispatched, $result->status);
        self::assertSame(BudgetDecision::Replay, $result->decision);
        self::assertSame(1, $calls);
        self::assertSame([0, 60, 0], $this->balance('acme'));
    }

    #[Test]
    public function failedAccountWriteRollsBackReservationWithoutExposingSql(): void
    {
        $this->db->executeStatement("CREATE TRIGGER abort_balance BEFORE UPDATE OF reserved_micros ON kc_ai_budget BEGIN SELECT RAISE(ABORT, 'private'); END");

        try {
            $this->store->reserve('acme', self::request());
            self::fail('Expected rollback.');
        } catch (BudgetStorageException $error) {
            self::assertSame(5705, $error->getCode());
            self::assertNull($error->getPrevious());
            self::assertStringNotContainsString('private', $error->getMessage());
        }

        self::assertFalse($this->db->isTransactionActive());
        self::assertSame([0, 0, 0], $this->balance('acme'));
        self::assertSame(0, $this->reservations());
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
        self::assertSame(BudgetDecision::Apply, $store->reserve('acme', $request));
        self::assertSame(BudgetDecision::Apply, $store->hold('acme', $request));
        self::assertSame($charge, $store->settle('acme', $request, new FixedChargeAuthority($charge)));

        $int = ParameterType::INTEGER->value;
        $writes = $this->recordedWrites;
        self::assertCount(8, $writes);
        self::assertSame([6 => $int], $writes[1][1]);
        self::assertSame([1 => ParameterType::NULL->value], $writes[4][1]);
        self::assertSame([1 => $int], $writes[6][1]);
        self::assertSame([[0, 60, 0, 'acme'], [$int, $int, $int]], $writes[2]);
        // Holding a reservation changes only its state. The next write locks the tenant.
        self::assertSame($writes[0], $writes[5]);
        self::assertSame([[61, 0, 1, 'acme'], [$int, $int, $int]], $writes[7]);
    }

    #[Test]
    public function blockedAccountRefusesEvenFreeDispatch(): void
    {
        $this->db->executeStatement('UPDATE kc_ai_budget SET blocked = 1 WHERE tenant_id = ?', ['acme']);
        self::assertSame(BudgetDecision::Denied, $this->store->reserve('acme', self::request(ceiling: 0)));
        self::assertSame([0, 0, 1], $this->balance('acme'));
        self::assertSame(0, $this->reservations());
    }

    #[Test]
    public function nonUniqueAccountLockCannotAuthorizeAWrite(): void
    {
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', self::request()));
        $this->db->executeStatement('ALTER TABLE kc_ai_budget RENAME TO original_budget');
        $this->db->executeStatement('CREATE TABLE kc_ai_budget AS SELECT * FROM original_budget');
        $this->db->executeStatement('INSERT INTO kc_ai_budget SELECT * FROM original_budget');
        $this->expectException(BudgetStorageException::class);
        $this->store->reserve('acme', self::request());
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
        $attempt = static fn(int $number, int $ceiling): Reservation => self::request("r{$number}", ceiling: $ceiling, invocation: 'inv-1', attempt: "a{$number}");

        self::assertSame(BudgetDecision::Denied, $this->store->reserve('acme', $attempt(1, 61)));
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', $attempt(1, 60)));
        $this->charge($attempt(1, 60), 15);
        self::assertSame(BudgetDecision::Denied, $this->store->reserve('acme', $attempt(2, 46)));
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', $attempt(2, 45)));
        $this->release($attempt(2, 45));
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', $attempt(3, 20)));
        $this->charge($attempt(3, 20), 20);
        self::assertSame(BudgetDecision::Denied, $this->store->reserve('acme', $attempt(4, 26)));
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', $attempt(4, 25)));
        self::assertSame([35, 25, 0], $this->balance('acme'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function theLimitOfAnInvocationHoldsInItsOwnCurrencyAndPriceRevision(): void
    {
        $this->limitInvocation('inv-euro', 100, currency: 'EUR');
        $this->limitInvocation('inv-old', 100, priceRevision: 'zero');
        $this->limitInvocation('inv-1', 10, tenant: 'globex');

        self::assertSame(BudgetDecision::Denied, $this->store->reserve('acme', self::request('r1', ceiling: 10, invocation: 'inv-euro')));
        self::assertSame(BudgetDecision::Denied, $this->store->reserve('acme', self::request('r2', ceiling: 10, invocation: 'inv-old')));
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', self::request('r3', ceiling: 60, invocation: 'inv-1')));
        self::assertSame([0, 60, 0], $this->balance('acme'));
    }

    #[Test]
    public function aLowerLimitStillLetsAnOpenAttemptEnd(): void
    {
        $this->limitInvocation('inv-1', 60);
        $open = self::request('r1', ceiling: 50, invocation: 'inv-1', attempt: 'a1');
        self::assertSame(BudgetDecision::Apply, $this->store->reserve('acme', $open));
        $this->db->executeStatement('UPDATE kc_ai_invocation_budget SET limit_micros = 10');

        self::assertSame(BudgetDecision::Apply, $this->store->hold('acme', $open));
        $this->charge($open, 11);
        self::assertSame(BudgetDecision::Denied, $this->store->reserve('acme', self::request('r2', ceiling: 0, invocation: 'inv-1', attempt: 'a2')));
        self::assertSame([11, 0, 0], $this->balance('acme'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function chargesThatDoNotFitIntoAnIntegerTogetherExceedEveryLimit(): void
    {
        $this->limitInvocation('inv-1', PHP_INT_MAX);
        foreach (['r1', 'r2'] as $id) {
            $this->db->executeStatement("INSERT INTO kc_ai_reservation (tenant_id, reservation_id, invocation_id, attempt_id, currency, price_revision, ceiling_micros, state, actual_micros) VALUES ('acme', ?, 'inv-1', ?, 'USD', 'one', 1, 'committed', ?)", [$id, $id, PHP_INT_MAX]);
        }

        self::assertSame(BudgetDecision::Denied, $this->store->reserve('acme', self::request('r3', ceiling: 0, invocation: 'inv-1', attempt: 'a3')));
    }

    private function limitInvocation(string $invocation, int $limit, string $tenant = 'acme', string $currency = 'USD', string $priceRevision = 'one'): void
    {
        $this->db->executeStatement('INSERT INTO kc_ai_invocation_budget (tenant_id, invocation_id, currency, price_revision, limit_micros) VALUES (?, ?, ?, ?, ?)', [$tenant, $invocation, $currency, $priceRevision, $limit]);
    }

    /** Settles the way a billing process does: with the evidence for one reservation. */
    private function settle(BudgetEntry $evidence): BudgetEntry|BudgetDecision
    {
        $reservation = $evidence->reservation;

        return $this->store->settle($reservation->scope->tenant, $reservation, new FixedChargeAuthority($evidence));
    }

    private function charge(Reservation $reservation, int $actual): BudgetEntry
    {
        $charge = BudgetEntry::commit($reservation, $actual);
        self::assertNotNull($charge);
        self::assertSame(BudgetState::Committed, $charge->state);
        self::assertSame($charge, $this->settle($charge));

        return $charge;
    }

    private function release(Reservation $reservation): void
    {
        $release = BudgetEntry::release($reservation);
        self::assertSame(BudgetDecision::Apply, $this->store->hold($reservation->scope->tenant, $reservation));
        self::assertSame($release, $this->settle($release));
    }

    private function reservations(): mixed
    {
        return $this->db->executeQuery('SELECT COUNT(*) FROM kc_ai_reservation')->fetchOne();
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
        string $name = 'first',
        int $ceiling = 60,
        string $invocation = '',
        string $attempt = 'attempt-1',
        string $tenant = 'acme',
    ): Reservation {
        $scope = new BudgetScope(tenant: $tenant, currency: 'USD', priceRevision: 'one');
        $key = new ReservationKey(id: 'reservation-of-' . $name, invocation: '' === $invocation ? 'call-' . $name : $invocation, attempt: $attempt);
        $request = Reservation::create(scope: $scope, key: $key, ceiling: $ceiling);
        self::assertNotNull($request);

        return $request;
    }
}
