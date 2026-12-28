<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Integration;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetScope;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Budget\ReservationKey;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Governance\DispatchOutcome;
use KaririCode\AI\Platform\Governance\GovernedInferenceExecutor;
use KaririCode\AI\Platform\Governance\SettlementStatus;
use KaririCode\AI\Platform\Integration\ChatCompletions\TextStream;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\Integration\Database\StoredBudget;
use KaririCode\AI\Platform\Streaming\StreamBudget;
use KaririCode\AI\Platform\Streaming\StreamUsage;
use KaririCode\AI\Platform\Streaming\TerminalUsage;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\ValueObject\ConnectionParams;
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

    public function testStreamHoldPrecedesUsageAndCannotEmitTwice(): void
    {
        $request = self::request();
        $stream = new StreamUsage();
        $stream->recordFinal(0, 0);
        self::assertSame(BudgetDecision::Denied, $this->store->finishStream(authenticatedTenant: 'a', reservation: $request, stream: $stream));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($request)));
        self::assertSame(BudgetDecision::Denied, $this->store->finishStream(authenticatedTenant: 'b', reservation: $request, stream: $stream));
        $usage = $this->store->finishStream(authenticatedTenant: 'a', reservation: $request, stream: $stream);
        self::assertInstanceOf(TerminalUsage::class, $usage);
        self::assertSame(0, $usage->inputTokens);
        self::assertSame(0, $usage->outputTokens);
        self::assertSame(BudgetDecision::Replay, $this->store->finishStream(authenticatedTenant: 'a', reservation: $request, stream: $stream));
        self::assertSame([0, 60, 0], $this->balance('a'));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::release($request)));
        self::assertSame(BudgetDecision::Conflict, $this->store->finishStream(authenticatedTenant: 'a', reservation: $request, stream: new StreamUsage()));
        self::assertSame([0, 0, 0], $this->balance('a'));
    }

    public function testInterruptedStreamKeepsTheCeilingReserved(): void
    {
        $request = self::request();
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($request)));
        $usage = $this->store->finishStream(authenticatedTenant: 'a', reservation: $request, stream: new StreamUsage());
        self::assertInstanceOf(TerminalUsage::class, $usage);
        self::assertFalse($usage->isAuthoritative());
        self::assertSame(BudgetDecision::Replay, $this->store->apply('a', BudgetEntry::hold($request)));
        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve(self::request(id: 'next'))));
    }

    public function testExpiredFinalizationKeepsFundsEvenAfterReportedZero(): void
    {
        $request = self::request();
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($request)));
        $usage = new StreamUsage();
        $stream = new TextStream(new StreamBudget(maxBytes: 4096, maxEvents: 3, deadlineNanoseconds: 4), $usage);
        $head = '{"id":"a","model":"m","object":"chat.completion.chunk","choices":';
        $stream->accept($head . '[{"index":0,"delta":{},"finish_reason":"stop"}]}', 1);
        $stream->accept($head . '[],"usage":{"prompt_tokens":0,"completion_tokens":0,"total_tokens":0}}', 2);
        $stream->accept('[DONE]', 3);
        try {
            $stream->finish(4);
            self::fail('Expired finalization accepted.');
        } catch (InvalidProviderResponseException) {
            $this->expectException(InvalidProviderResponseException::class);
            try {
                $this->store->finishStream(authenticatedTenant: 'a', reservation: $request, stream: $usage);
            } finally {
                self::assertSame(BudgetDecision::Replay, $this->store->apply('a', BudgetEntry::hold($request)));
                self::assertSame([0, 60, 0], $this->balance('a'));
                self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve(self::request(id: 'second'))));
            }
        }
    }

    public function testRejectedReportCannotRollBackTheHold(): void
    {
        $request = self::request();
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($request)));
        $stream = new StreamUsage();
        $stream->recordFinal(1, 2);
        try {
            $stream->recordFinal(1, 2);
            self::fail('Duplicate accepted.');
        } catch (InvalidProviderResponseException) {
            $this->expectException(InvalidProviderResponseException::class);
            try {
                $this->store->finishStream(authenticatedTenant: 'a', reservation: $request, stream: $stream);
            } finally {
                self::assertSame(BudgetDecision::Replay, $this->store->apply('a', BudgetEntry::hold($request)));
                self::assertSame([0, 60, 0], $this->balance('a'));
            }
        }
    }

    public function testAuthorityAndOutermostCommitAreRequired(): void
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

    public function testHeldFundsSurviveReplayAndReleaseAtThePinnedPrice(): void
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

    public function testInvocationAllowsMultipleAttemptsButRejectsDuplicateAttempt(): void
    {
        $first = self::request(id: 'r1', ceiling: 40, invocation: 'inv-1', attempt: 'a1');
        $duplicateAttempt = self::request(id: 'r2', ceiling: 40, invocation: 'inv-1', attempt: 'a1');
        $secondAttempt = self::request(id: 'r2', ceiling: 40, invocation: 'inv-1', attempt: 'a2');

        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($first)));
        self::assertSame(BudgetDecision::Replay, $this->store->apply('a', BudgetEntry::reserve($first)));
        self::assertSame(BudgetDecision::Conflict, $this->store->apply('a', BudgetEntry::reserve($duplicateAttempt)));
        self::assertSame([0, 40, 0], $this->balance('a'));
        self::assertSame(1, $this->db->executeQuery('SELECT COUNT(*) FROM kc_ai_reservation')->fetchOne());

        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($secondAttempt)));
        self::assertSame([0, 80, 0], $this->balance('a'));
        self::assertSame(2, $this->db->executeQuery('SELECT COUNT(*) FROM kc_ai_reservation')->fetchOne());
    }

    public function testOverrunBlocksNewCallsWithoutLosingLaterCharges(): void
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

    public function testExactMaximumBalanceDoesNotBlockZeroCostReservation(): void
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

    public function testFailedHoldAfterDispatchKeepsCeilingAndPreventsRedispatch(): void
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

    public function testFailedAccountWriteRollsBackReservationWithoutExposingSql(): void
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

    public function testLedgerWritesBindExactIntegerAndNullTypes(): void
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

    public function testBlockedAccountRefusesEvenFreeDispatch(): void
    {
        $this->db->executeStatement('UPDATE kc_ai_budget SET blocked = 1 WHERE tenant_id = ?', ['a']);
        $free = BudgetEntry::reserve(self::request(ceiling: 0));
        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', $free));
        self::assertSame([0, 0, 1], $this->balance('a'));
        self::assertSame(0, $this->db->executeQuery('SELECT COUNT(*) FROM kc_ai_reservation')->fetchOne());
    }

    public function testNonUniqueAccountLockCannotAuthorizeAWrite(): void
    {
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve(self::request())));
        $this->db->executeStatement('ALTER TABLE kc_ai_budget RENAME TO original_budget');
        $this->db->executeStatement('CREATE TABLE kc_ai_budget AS SELECT * FROM original_budget');
        $this->db->executeStatement('INSERT INTO kc_ai_budget SELECT * FROM original_budget');
        $this->expectException(BudgetStorageException::class);
        $this->store->apply('a', BudgetEntry::reserve(self::request()));
    }

    public function testMissingChargeCannotBecomeZero(): void
    {
        $this->expectException(BudgetStorageException::class);
        StoredBudget::entry([
            'tenant_id' => 'a', 'reservation_id' => 'r', 'invocation_id' => 'i', 'attempt_id' => 'attempt-1',
            'currency' => 'USD', 'price_revision' => 'one', 'ceiling_micros' => 60,
            'state' => 'committed', 'actual_micros' => null,
        ]);
    }

    public function testInvocationBudgetEnforcesCumulativeCapAcrossRetries(): void
    {
        $this->db->executeStatement(
            "INSERT INTO kc_ai_invocation_budget (tenant_id, invocation_id, currency, price_revision, limit_micros) VALUES ('a', 'inv-1', 'USD', 'one', 70)",
        );
        $a1 = self::request(id: 'r1', ceiling: 40, invocation: 'inv-1', attempt: 'a1');
        $a2 = self::request(id: 'r2', ceiling: 40, invocation: 'inv-1', attempt: 'a2');
        $a3 = self::request(id: 'r3', ceiling: 30, invocation: 'inv-1', attempt: 'a3');
        $otherTenant = self::request(tenant: 'b', id: 'rb', ceiling: 80, invocation: 'inv-1', attempt: 'a1');

        // Fits both tenant (100) and invocation (70).
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($a1)));
        // Fits tenant (60 remaining) but exceeds invocation (40 + 40 > 70).
        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve($a2)));
        // Fits remaining invocation budget (40 + 30 <= 70).
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($a3)));
        // Same invocation_id on tenant 'b' is isolated from tenant 'a'.
        self::assertSame(BudgetDecision::Apply, $this->store->apply('b', BudgetEntry::reserve($otherTenant)));
    }

    public function testInvocationBudgetKeepsUnknownHoldCommittedAndAccountsActualOnCommitAndRelease(): void
    {
        $this->db->executeStatement(
            "INSERT INTO kc_ai_invocation_budget (tenant_id, invocation_id, currency, price_revision, limit_micros) VALUES ('a', 'inv-2', 'USD', 'one', 60)",
        );
        $a1 = self::request(id: 'r1', ceiling: 40, invocation: 'inv-2', attempt: 'a1');
        $a2 = self::request(id: 'r2', ceiling: 30, invocation: 'inv-2', attempt: 'a2');
        $a3 = self::request(id: 'r3', ceiling: 20, invocation: 'inv-2', attempt: 'a3');

        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($a1)));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::hold($a1)));
        // HeldUnknown stays committed at ceiling 40 -> 40 + 30 > 60.
        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve($a2)));
        // Under-ceiling commit at 15 frees 25 -> 15 + 30 <= 60.
        $committed = BudgetEntry::commit($a1, 15);
        self::assertNotNull($committed);
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', $committed));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($a2)));
        // Release frees 30 -> 15 + 20 <= 60.
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::release($a2)));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($a3)));
    }

    public function testInvocationBudgetPolicyTighteningStillAllowsExistingTransitions(): void
    {
        $this->db->executeStatement(
            "INSERT INTO kc_ai_invocation_budget (tenant_id, invocation_id, currency, price_revision, limit_micros) VALUES ('a', 'inv-3', 'USD', 'one', 60)",
        );
        $a1 = self::request(id: 'r1', ceiling: 50, invocation: 'inv-3', attempt: 'a1');
        $a2 = self::request(id: 'r2', ceiling: 10, invocation: 'inv-3', attempt: 'a2');

        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($a1)));
        // Operator tightens limit below already-admitted reservation.
        $this->db->executeStatement(
            "UPDATE kc_ai_invocation_budget SET limit_micros = 10 WHERE tenant_id = 'a' AND invocation_id = 'inv-3'",
        );
        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve($a2)));
        // Existing reservation can still be held and released.
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::hold($a1)));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::release($a1)));
    }

    public function testInvocationBudgetDeniesOnScopeMismatchAndOverflow(): void
    {
        $this->db->executeStatement(
            "INSERT INTO kc_ai_invocation_budget (tenant_id, invocation_id, currency, price_revision, limit_micros) VALUES ('a', 'inv-mismatch', 'EUR', 'one', 100)",
        );
        $mismatch = self::request(id: 'rm', ceiling: 10, invocation: 'inv-mismatch', attempt: 'a1');
        self::assertSame(BudgetDecision::Denied, $this->store->apply('a', BudgetEntry::reserve($mismatch)));

        // Tenant has room for ceiling=1 (admission_spent=0, reserved_micros=0), while synthetic
        // reservation rows sum past PHP_INT_MAX so DatabaseBudgetStore::exposureOf() is exercised directly.
        $this->db->executeStatement(
            "INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros, reserved_micros) VALUES ('big', 'USD', 'one', ?, 0)",
            [PHP_INT_MAX],
        );
        $this->db->executeStatement(
            "INSERT INTO kc_ai_invocation_budget (tenant_id, invocation_id, currency, price_revision, limit_micros) VALUES ('big', 'inv-ovf', 'USD', 'one', ?)",
            [PHP_INT_MAX],
        );
        $this->db->executeStatement(
            "INSERT INTO kc_ai_reservation (tenant_id, reservation_id, invocation_id, attempt_id, currency, price_revision, ceiling_micros, state) VALUES ('big', 'b1', 'inv-ovf', 'a1', 'USD', 'one', ?, 'reserved')",
            [PHP_INT_MAX],
        );
        $this->db->executeStatement(
            "INSERT INTO kc_ai_reservation (tenant_id, reservation_id, invocation_id, attempt_id, currency, price_revision, ceiling_micros, state) VALUES ('big', 'b2', 'inv-ovf', 'a2', 'USD', 'one', 1, 'held_unknown')",
        );
        $big3 = self::request(tenant: 'big', id: 'b3', ceiling: 1, invocation: 'inv-ovf', attempt: 'a3');
        self::assertSame(BudgetDecision::Denied, $this->store->apply('big', BudgetEntry::reserve($big3)));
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
