<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Integration;

use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Enum\BudgetState;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Exception\CorruptRecordException;
use KaririCode\AI\Platform\Exception\InvalidLimitException;
use KaririCode\AI\Platform\Exception\OpenTransactionException;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\Integration\Database\StoredBudget;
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
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\Exception\DatabaseException;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DatabaseBudgetStoreTest extends TestCase
{
    private const string IMPOSSIBLE_NAME = 'A row of the budget tables has a name that no account and no reservation can have. The previous exception says which one.';

    /** @var list<array{array<int|string, mixed>, array<int|string, int>}> */
    private array $recordedWrites = [];
    private Connection $db;
    private DatabaseBudgetStore $store;
    private \DateTimeImmutable $now;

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
        $this->now = new \DateTimeImmutable('2026-12-29 12:00:00 UTC');
        $this->store = $this->storeOn($this->db);
    }

    #[Test]
    #[Group('fail-closed')]
    public function anotherTenantAndAnUnknownAccountReserveNothing(): void
    {
        self::assertSame(BudgetDecision::Denied, $this->reserve('globex', self::request()));
        self::assertSame(BudgetDecision::Denied, $this->reserve('initech', self::request(tenant: 'initech')));
        self::assertSame(0, $this->reservations());
    }

    #[Test]
    #[Group('fail-closed')]
    public function whatWasNeverReservedIsNeitherHeldNorSettled(): void
    {
        foreach (['acme', 'initech'] as $tenant) {
            $unknown = self::request(tenant: $tenant);

            self::assertSame(BudgetDecision::Denied, $this->store->hold($tenant, $unknown));
            self::assertSame(BudgetDecision::Denied, $this->settle(BudgetEntry::release($unknown)));
        }
        self::assertSame([0, 0, 0], $this->balance('acme'));
        self::assertSame(0, $this->reservations());
    }

    #[Test]
    #[Group('fail-closed')]
    #[TestWith([true])]
    #[TestWith([false])]
    public function anOpenTransactionOfTheCallerIsRefusedAndLeftAlone(bool $isBegunByTheConnection): void
    {
        $r = self::request();
        $authority = new FixedChargeAuthority(null, new \LogicException('The authority must not be asked.'));
        $isBegunByTheConnection ? $this->db->beginTransaction() : $this->db->executeStatement('BEGIN');

        foreach ([
            'reserve' => fn(): mixed => $this->reserve('acme', $r),
            'hold' => fn(): mixed => $this->store->hold('acme', $r),
            'settle' => fn(): mixed => $this->store->settle('acme', $r, $authority),
        ] as $name => $step) {
            try {
                $step();
                self::fail("{$name}() has worked inside a transaction that its caller can still undo.");
            } catch (OpenTransactionException $refused) {
                self::assertSame('[AIP_5708] The budget store was called while its connection has an open transaction.', $refused->getMessage());
            }
        }
        self::assertSame($isBegunByTheConnection, $this->db->isTransactionActive());

        $isBegunByTheConnection ? $this->db->rollBack() : $this->db->executeStatement('ROLLBACK');
        self::assertSame(0, $this->reservations());
    }

    #[Test]
    public function aHeldCeilingStaysReservedUntilItsReleaseIsProven(): void
    {
        $r = self::request();
        $release = BudgetEntry::release($r);
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $r));
        self::assertSame(BudgetDecision::Apply, $this->reserve('globex', self::request(tenant: 'globex')));
        self::assertSame(BudgetDecision::Conflict, $this->reserve('acme', self::request(ceiling: 12)));
        self::assertSame(BudgetDecision::Apply, $this->store->hold('acme', $r));
        self::assertSame(BudgetDecision::Replay, $this->store->hold('acme', $r));
        self::assertSame(BudgetDecision::Denied, $this->reserve('acme', self::request('other')));
        self::assertSame([0, 60, 0], $this->balance('acme'));

        // A new price list does not change what was reserved under the old one.
        $this->db->executeStatement('UPDATE kc_ai_budget SET price_revision = ? WHERE tenant_id = ?', ['two', 'acme']);
        self::assertSame($release, $this->settle($release));
        self::assertSame($release, $this->settle($release));
        self::assertSame(BudgetDecision::Denied, $this->reserve('acme', self::request('other')));
        self::assertSame([0, 0, 0], $this->balance('acme'));
        self::assertSame([0, 60, 0], $this->balance('globex'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aReservationBelongsToOneRequest(): void
    {
        $r = self::request();
        $other = self::question('Is invoice 43 paid?');
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $r));
        self::assertSame(BudgetDecision::Conflict, $this->reserve('acme', $r, $other));
        self::assertSame(BudgetDecision::Replay, $this->reserve('acme', $r));

        $this->store->hold('acme', $r);
        self::assertSame(BudgetDecision::Conflict, $this->reserve('acme', $r, $other));
        $this->charge($r, 25);
        self::assertSame(BudgetDecision::Conflict, $this->reserve('acme', $r, $other));
        self::assertSame(BudgetDecision::Replay, $this->reserve('acme', $r));
        self::assertSame([25, 0, 0], $this->balance('acme'));

        // The same name is another reservation in the account of another tenant.
        self::assertSame(BudgetDecision::Apply, $this->reserve('globex', self::request(tenant: 'globex'), $other));
    }

    #[Test]
    #[Group('fail-closed')]
    public function noCeilingIsFreedWhileItsCallMayStillRun(): void
    {
        $running = self::request('running', ceiling: 100);
        $next = self::request('next', ceiling: 100);
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $running));

        self::assertSame(BudgetDecision::Denied, $this->settle(BudgetEntry::release($running)));
        self::assertSame(BudgetDecision::Denied, $this->reserve('acme', $next));

        $this->charge($running, 100);
        self::assertSame(BudgetDecision::Denied, $this->reserve('acme', $next));
        self::assertSame([100, 0, 0], $this->balance('acme'));
    }

    #[Test]
    public function aChargeSettlesACallWhoseProcessDied(): void
    {
        $r = self::request();
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $r));

        $this->charge($r, 25);
        self::assertSame([25, 0, 0], $this->balance('acme'));
        self::assertSame(BudgetDecision::Conflict, $this->store->hold('acme', $r));
        self::assertSame(BudgetDecision::Replay, $this->reserve('acme', $r));
    }

    #[Test]
    public function withoutEvidenceSettlingShowsWhatTheAccountHas(): void
    {
        $r = self::request();
        $nothing = new FixedChargeAuthority(null);
        self::assertSame(BudgetDecision::Denied, $this->store->settle('acme', $r, $nothing));

        $this->reserve('acme', $r);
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
        $this->reserve('acme', $r);
        $this->store->hold('acme', $r);
        $foreign = BudgetEntry::commit(self::request('other'), 1);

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
        $this->reserve('acme', $r);
        $charge = $this->charge($r, 25);
        $higher = BudgetEntry::commit($r, 26);

        self::assertSame($charge, $this->settle($charge));
        self::assertSame(BudgetDecision::Conflict, $this->settle($higher));
        self::assertSame(BudgetDecision::Conflict, $this->settle(BudgetEntry::release($r)));
        self::assertSame([25, 0, 0], $this->balance('acme'));
    }

    #[Test]
    public function aFailureOfTheAuthorityPassesThroughAndChangesNothing(): void
    {
        $r = self::request();
        $this->reserve('acme', $r);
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
    public function aRowThatCannotBeRightIsAFailureAndNotAnOpenReservation(): void
    {
        $r = self::request();
        $charge = BudgetEntry::commit($r, 25);
        $this->reserve('acme', $r);
        $this->db->executeStatement("UPDATE kc_ai_reservation SET currency = 'usd'");

        $steps = [
            fn(): mixed => $this->reserve('acme', $r),
            fn(): mixed => $this->store->hold('acme', $r),
            fn(): mixed => $this->settle($charge),
            fn(): mixed => $this->store->settle('acme', $r, new FixedChargeAuthority(null)),
        ];
        foreach ($steps as $step) {
            self::assertCorrupt(self::IMPOSSIBLE_NAME, $step);
        }
        self::assertSame([0, 60, 0], $this->balance('acme'));
    }

    /** Your application writes the accounts, so a slip of the pen gets a name too. It would look like an empty account. */
    #[Test]
    #[Group('fail-closed')]
    public function anAccountWithAnImpossibleCurrencyIsAFailureAndNotARefusal(): void
    {
        $this->db->executeStatement("UPDATE kc_ai_budget SET currency = 'usd' WHERE tenant_id = 'acme'");

        self::assertCorrupt(self::IMPOSSIBLE_NAME, fn(): mixed => $this->reserve('acme', self::request()));
        self::assertSame(0, $this->reservations());
    }

    /** The sum of an account counts every open reservation, so it cannot be smaller than one of them. */
    #[Test]
    #[Group('fail-closed')]
    public function aSumThatDoesNotCountAReservationIsNotCorrectedSilently(): void
    {
        $r = self::request();
        $charge = BudgetEntry::commit($r, 25);
        $this->reserve('acme', $r);
        $this->db->executeStatement("UPDATE kc_ai_budget SET reserved_micros = 59 WHERE tenant_id = 'acme'");

        foreach ([fn(): mixed => $this->store->hold('acme', $r), fn(): mixed => $this->settle($charge)] as $step) {
            self::assertCorrupt('The reserved sum of an account is smaller than one of its open reservations.', $step);
        }
        self::assertSame([0, 59, 0], $this->balance('acme'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function anAccountThatCannotBeReadIsAFailureWithItsCause(): void
    {
        $r = self::request();
        $this->reserve('acme', $r);
        $this->db->executeStatement('ALTER TABLE kc_ai_reservation RENAME TO moved');

        try {
            $this->store->settle('acme', $r, new FixedChargeAuthority(null));
            self::fail('The missing table was not noticed.');
        } catch (BudgetStorageException $failure) {
            self::assertSame('[AIP_5705] The budget could not be read.', $failure->getMessage());
            self::assertInstanceOf(DatabaseException::class, $failure->getPrevious());
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function aWriteThatTheDatabaseDidNotKeepIsAFailureAndUndoesTheRest(): void
    {
        $this->db->executeStatement('CREATE TRIGGER forget BEFORE INSERT ON kc_ai_reservation BEGIN SELECT RAISE(IGNORE); END');

        try {
            $this->reserve('acme', self::request());
            self::fail('The lost write was not noticed.');
        } catch (BudgetStorageException $failure) {
            self::assertSame('[AIP_5705] The database did not keep a write of the budget.', $failure->getMessage());
        }
        self::assertSame([0, 0, 0], $this->balance('acme'));
    }

    /** A connection may be wrapped by code of the application. */
    #[Test]
    #[Group('fail-closed')]
    public function aConnectionThatHidesTheDecisionConfirmsNothing(): void
    {
        $silent = self::createStub(Connection::class);
        $silent->method('isTransactionActive')->willReturn(false);
        $silent->method('transactional')->willReturn(true);

        try {
            $this->storeOn($silent)->hold('acme', self::request());
            self::fail('Nobody knows what the transaction has decided.');
        } catch (BudgetStorageException $failure) {
            self::assertSame('[AIP_5705] The transaction of the budget could not be confirmed.', $failure->getMessage());
            self::assertNull($failure->getPrevious(), 'The database has not failed.');
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function aSecondAttemptWaitsForEvidenceAboutTheFirst(): void
    {
        $first = self::request('r1', ceiling: 40, invocation: 'inv-1', attempt: 'a1');
        $sameAttempt = self::request('r2', ceiling: 40, invocation: 'inv-1', attempt: 'a1');
        $second = self::request('r2', ceiling: 40, invocation: 'inv-1', attempt: 'a2');

        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $first));
        self::assertSame(BudgetDecision::Replay, $this->reserve('acme', $first));
        self::assertSame(BudgetDecision::Conflict, $this->reserve('acme', $sameAttempt));
        self::assertSame(BudgetDecision::Conflict, $this->reserve('acme', $second));
        self::assertSame(BudgetDecision::Apply, $this->store->hold('acme', $first));
        self::assertSame(BudgetDecision::Conflict, $this->reserve('acme', $second));
        self::assertSame([0, 40, 0], $this->balance('acme'));

        $this->charge($first, 5);
        self::assertSame(BudgetDecision::Conflict, $this->reserve('acme', $sameAttempt));
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $second));
        self::assertSame([5, 40, 0], $this->balance('acme'));
    }

    #[Test]
    public function anAttemptFollowsAReleasedOne(): void
    {
        $first = self::request('r1', ceiling: 40, invocation: 'inv-1', attempt: 'a1');
        $second = self::request('r2', ceiling: 40, invocation: 'inv-1', attempt: 'a2');

        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $first));
        $this->release($first);
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $second));
        self::assertSame([0, 40, 0], $this->balance('acme'));
    }

    #[Test]
    public function anOpenAttemptHoldsBackNeitherOtherInvocationsNorOtherTenants(): void
    {
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', self::request('r1', ceiling: 40, invocation: 'inv-1')));
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', self::request('r2', ceiling: 40, invocation: 'inv-2')));
        self::assertSame(BudgetDecision::Apply, $this->reserve('globex', self::request('r1', ceiling: 40, invocation: 'inv-1', tenant: 'globex')));
        self::assertSame([0, 80, 0], $this->balance('acme'));
        self::assertSame([0, 40, 0], $this->balance('globex'));
    }

    #[Test]
    public function overrunBlocksNewCallsWithoutLosingLaterCharges(): void
    {
        $first = self::request('first');
        $second = self::request('second', ceiling: 40);
        foreach ([$first, $second] as $request) {
            self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $request));
        }
        $charge = $this->charge($first, PHP_INT_MAX);
        self::assertSame($charge, $this->settle($charge));
        self::assertSame([PHP_INT_MAX, 40, 1], $this->balance('acme'));
        $this->charge($second, 1);
        self::assertSame([PHP_INT_MAX, 0, 1], $this->balance('acme'));
        self::assertSame([PHP_INT_MAX, 1], $this->db->executeQuery('SELECT actual_micros FROM kc_ai_reservation WHERE tenant_id = ? ORDER BY reservation_id', ['acme'])->fetchFirstColumn());
        self::assertSame(BudgetDecision::Denied, $this->reserve('acme', self::request('next', ceiling: 0)));
    }

    #[Test]
    public function exactMaximumBalanceDoesNotBlockZeroCostReservation(): void
    {
        $this->db->executeStatement('UPDATE kc_ai_budget SET limit_micros = ? WHERE tenant_id = ?', [PHP_INT_MAX, 'acme']);
        $maximum = self::request(ceiling: PHP_INT_MAX);
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $maximum));
        $this->charge($maximum, PHP_INT_MAX);
        self::assertSame([PHP_INT_MAX, 0, 0], $this->balance('acme'));
        self::assertSame(BudgetDecision::Denied, $this->reserve('acme', self::request('paid', ceiling: 1)));
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', self::request('free', ceiling: 0)));
        self::assertSame([PHP_INT_MAX, 0, 0], $this->balance('acme'));
    }

    #[Test]
    public function failedAccountWriteRollsBackTheReservationAndKeepsTheCauseApart(): void
    {
        $this->db->executeStatement("CREATE TRIGGER abort_balance BEFORE UPDATE OF reserved_micros ON kc_ai_budget BEGIN SELECT RAISE(ABORT, 'private'); END");

        try {
            $this->reserve('acme', self::request());
            self::fail('Expected rollback.');
        } catch (BudgetStorageException $error) {
            self::assertSame('[AIP_5705] The transaction of the budget could not be confirmed.', $error->getMessage());
            $cause = $error->getPrevious();
            self::assertInstanceOf(DatabaseException::class, $cause);
            self::assertStringContainsString('private', (string) $cause->getPrevious()?->getMessage());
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
        $store = $this->storeOn($writer);
        $request = self::request();
        $charge = BudgetEntry::commit($request, 61);
        self::assertSame(BudgetDecision::Apply, $store->reserve('acme', $request, self::question()));
        self::assertSame(BudgetDecision::Apply, $store->hold('acme', $request));
        self::assertSame($charge, $store->settle('acme', $request, new FixedChargeAuthority($charge)));

        $int = ParameterType::INTEGER->value;
        $writes = $this->recordedWrites;
        self::assertCount(8, $writes);
        self::assertSame([7 => $int, 9 => $int], $writes[1][1]);
        self::assertSame(1_798_545_600_000_000, $writes[1][0][9] ?? null);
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
        self::assertSame(BudgetDecision::Denied, $this->reserve('acme', self::request(ceiling: 0)));
        self::assertSame([0, 0, 1], $this->balance('acme'));
        self::assertSame(0, $this->reservations());
    }

    #[Test]
    public function nonUniqueAccountLockCannotAuthorizeAWrite(): void
    {
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', self::request()));
        $this->db->executeStatement('ALTER TABLE kc_ai_budget RENAME TO original_budget');
        $this->db->executeStatement('CREATE TABLE kc_ai_budget AS SELECT * FROM original_budget');
        $this->db->executeStatement('INSERT INTO kc_ai_budget SELECT * FROM original_budget');

        self::assertCorrupt('A tenant has more than one account.', fn(): mixed => $this->reserve('acme', self::request()));
    }

    #[Test]
    public function missingChargeCannotBecomeZero(): void
    {
        $this->expectException(CorruptRecordException::class);
        StoredBudget::entry([
            'tenant_id' => 'a', 'reservation_id' => 'reservation-of-1', 'invocation_id' => 'i', 'attempt_id' => 'attempt-1',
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

        self::assertSame(BudgetDecision::Denied, $this->reserve('acme', $attempt(1, 61)));
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $attempt(1, 60)));
        $this->charge($attempt(1, 60), 15);
        self::assertSame(BudgetDecision::Denied, $this->reserve('acme', $attempt(2, 46)));
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $attempt(2, 45)));
        $this->release($attempt(2, 45));
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $attempt(3, 20)));
        $this->charge($attempt(3, 20), 20);
        self::assertSame(BudgetDecision::Denied, $this->reserve('acme', $attempt(4, 26)));
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $attempt(4, 25)));
        self::assertSame([35, 25, 0], $this->balance('acme'));

        // Nothing is left, and a call that costs nothing needs nothing.
        $this->charge($attempt(4, 25), 25);
        self::assertSame(BudgetDecision::Denied, $this->reserve('acme', $attempt(5, 1)));
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $attempt(5, 0)));
    }

    #[Test]
    #[Group('fail-closed')]
    public function theLimitOfAnInvocationHoldsInItsOwnCurrencyAndPriceRevision(): void
    {
        $this->limitInvocation('inv-euro', 100, currency: 'EUR');
        $this->limitInvocation('inv-old', 100, priceRevision: 'zero');
        $this->limitInvocation('inv-1', 10, tenant: 'globex');

        self::assertSame(BudgetDecision::Denied, $this->reserve('acme', self::request('r1', ceiling: 10, invocation: 'inv-euro')));
        self::assertSame(BudgetDecision::Denied, $this->reserve('acme', self::request('r2', ceiling: 10, invocation: 'inv-old')));
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', self::request('r3', ceiling: 60, invocation: 'inv-1')));
        self::assertSame([0, 60, 0], $this->balance('acme'));
    }

    #[Test]
    public function aLowerLimitStillLetsAnOpenAttemptEnd(): void
    {
        $this->limitInvocation('inv-1', 60);
        $open = self::request('r1', ceiling: 50, invocation: 'inv-1', attempt: 'a1');
        self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $open));
        $this->db->executeStatement('UPDATE kc_ai_invocation_budget SET limit_micros = 10');

        self::assertSame(BudgetDecision::Apply, $this->store->hold('acme', $open));
        $this->charge($open, 11);
        self::assertSame(BudgetDecision::Denied, $this->reserve('acme', self::request('r2', ceiling: 0, invocation: 'inv-1', attempt: 'a2')));
        self::assertSame([11, 0, 0], $this->balance('acme'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function chargesThatDoNotFitIntoAnIntegerTogetherExceedEveryLimit(): void
    {
        $this->limitInvocation('inv-1', PHP_INT_MAX);
        foreach (['a1', 'a2', 'a3'] as $attempt) {
            $this->insertCharge($attempt, PHP_INT_MAX);
        }

        self::assertSame(BudgetDecision::Denied, $this->reserve('acme', self::request('r4', ceiling: 0, invocation: 'inv-1', attempt: 'a4')));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aNegativeChargeInTheDatabaseGivesNoRoom(): void
    {
        $this->limitInvocation('inv-1', 60);
        $this->db->executeStatement('PRAGMA ignore_check_constraints = ON');
        $this->insertCharge('a1', -40);
        $next = self::request('r2', ceiling: 100, invocation: 'inv-1', attempt: 'a2');

        self::assertCorrupt('A column of the budget tables holds a value that this library never writes.', fn(): mixed => $this->reserve('acme', $next));
    }

    #[Test]
    public function whatIsStillOpenIsFoundTheOldestFirst(): void
    {
        // The names are in another order than the times.
        $open = [];
        foreach (['c-running', 'd-charged', 'e-released', 'b-waiting', 'a-waiting', 'f-new'] as $name) {
            $open[$name] = self::request($name, ceiling: 10);
            self::assertSame(BudgetDecision::Apply, $this->reserve('acme', $open[$name]));
            $this->now = $this->now->modify('+1 microsecond');
        }
        self::assertSame(BudgetDecision::Apply, $this->reserve('globex', self::request('c-running', tenant: 'globex')));
        $this->store->hold('acme', $open['b-waiting']);
        $this->store->hold('acme', $open['a-waiting']);
        $this->charge($open['d-charged'], 5);
        $this->release($open['e-released']);

        $before = $this->now->modify('-1 microsecond');   // the moment of f-new
        $found = [$open['c-running'], $open['b-waiting'], $open['a-waiting']];
        self::assertEquals($found, $this->store->unresolved('acme', $before, 1_000));
        self::assertEquals($found, $this->store->unresolved('acme', $before->setTimezone(new \DateTimeZone('Asia/Tokyo')), 3));
        self::assertEquals([$open['c-running']], $this->store->unresolved('acme', $before, 1));
        self::assertEquals([$open['b-waiting']], $this->store->unresolved('acme', $before, 1, skip: 1));
        self::assertEquals([$open['a-waiting']], $this->store->unresolved('acme', $before, 1_000, skip: 2));
        self::assertSame([], $this->store->unresolved('acme', $before, 1_000, skip: 3));
        self::assertEquals([...$found, $open['f-new']], $this->store->unresolved('acme', $this->now, 10));
        self::assertSame([], $this->store->unresolved('acme', new \DateTimeImmutable('2026-12-29 12:00:00 UTC'), 10));
        self::assertSame([], $this->store->unresolved('initech', $this->now, 10));
    }

    #[Test]
    public function reservationsOfOneMomentHaveOneOrder(): void
    {
        [$second, $first] = [self::request('b', ceiling: 10), self::request('a', ceiling: 10)];
        $this->reserve('acme', $second);
        $this->reserve('acme', $first);

        self::assertEquals([$first, $second], $this->store->unresolved('acme', $this->now->modify('+1 second'), 10));
    }

    #[Test]
    #[DataProvider('limitsOutOfRange')]
    public function aListWithoutAnEndIsRefused(int $limit): void
    {
        $this->expectException(InvalidLimitException::class);
        $this->expectExceptionMessage('[AIP_5710] The limit is not from 1 to 1000 reservations.');
        $this->store->unresolved('acme', $this->now, $limit);
    }

    /** @return iterable<string, array{int}> */
    public static function limitsOutOfRange(): iterable
    {
        yield 'negative' => [-1];
        yield 'none' => [0];
        yield 'too many' => [1_001];
    }

    #[Test]
    public function aListCannotBeginBeforeItsFirstReservation(): void
    {
        $this->expectException(InvalidLimitException::class);
        $this->expectExceptionMessage('[AIP_5710] The number of reservations to skip is below zero.');
        $this->store->unresolved('acme', $this->now, 1, skip: -1);
    }

    /** More calls than one list holds, and nobody will ever know what they cost. */
    #[Test]
    #[Group('fail-closed')]
    public function callsThatNobodyCanSettleDoNotHideALaterOne(): void
    {
        foreach (['1', '2', '3', 'paid'] as $name) {
            $this->reserve('acme', self::request($name, ceiling: 10));
            $this->now = $this->now->modify('+1 second');
        }
        $bill = new FixedChargeAuthority(BudgetEntry::commit(self::request('paid', ceiling: 10), 5));

        $waiting = 0;
        while ([] !== $open = $this->store->unresolved('acme', $this->now, limit: 2, skip: $waiting)) {
            foreach ($open as $reservation) {
                $booked = $this->store->settle('acme', $reservation, $bill);
                $waiting += $booked instanceof BudgetEntry && $booked->isFinal() ? 0 : 1;
            }
        }

        self::assertSame(3, $waiting);
        self::assertSame([5, 30, 0], $this->balance('acme'));
    }

    /** A list without the row would say that nothing is open. */
    #[Test]
    #[Group('fail-closed')]
    public function anOpenRowThatCannotBeRightIsNotLeftOut(): void
    {
        $this->reserve('acme', self::request());
        $this->db->executeStatement("UPDATE kc_ai_reservation SET currency = 'usd'");

        self::assertCorrupt(self::IMPOSSIBLE_NAME, fn(): mixed => $this->store->unresolved('acme', $this->now->modify('+1 second'), 10));
    }

    #[Test]
    #[Group('fail-closed')]
    public function reservationsThatCannotBeReadAreAFailureWithItsCause(): void
    {
        $this->db->executeStatement('ALTER TABLE kc_ai_reservation RENAME TO moved');

        try {
            $this->store->unresolved('acme', $this->now, 10);
            self::fail('The missing table was not noticed.');
        } catch (BudgetStorageException $failure) {
            self::assertSame('[AIP_5705] The budget could not be read.', $failure->getMessage());
            self::assertInstanceOf(DatabaseException::class, $failure->getPrevious());
        }
    }

    private function storeOn(Connection $connection): DatabaseBudgetStore
    {
        return new DatabaseBudgetStore($connection, fn(): \DateTimeImmutable => $this->now);
    }

    /** @param \Closure(): mixed $step */
    private static function assertCorrupt(string $rule, \Closure $step): void
    {
        try {
            $step();
            self::fail('The corrupt row was accepted.');
        } catch (CorruptRecordException $failure) {
            self::assertSame('[AIP_5707] ' . $rule, $failure->getMessage());
        }
    }

    private function limitInvocation(string $invocation, int $limit, string $tenant = 'acme', string $currency = 'USD', string $priceRevision = 'one'): void
    {
        $this->db->executeStatement('INSERT INTO kc_ai_invocation_budget (tenant_id, invocation_id, currency, price_revision, limit_micros) VALUES (?, ?, ?, ?, ?)', [$tenant, $invocation, $currency, $priceRevision, $limit]);
    }

    /**
     * Reserves the way the executor does. All tests ask one question, unless they are about another one.
     *
     * @phpstan-impure
     */
    private function reserve(string $tenant, Reservation $reservation, ?RequestDigest $request = null): BudgetDecision
    {
        return $this->store->reserve($tenant, $reservation, $request ?? self::question());
    }

    /** A charge of the invocation "inv-1" that the store did not write. */
    private function insertCharge(string $attempt, int $actual): void
    {
        $this->db->executeStatement(
            sql: "INSERT INTO kc_ai_reservation (tenant_id, reservation_id, invocation_id, attempt_id, request_digest, currency, price_revision, ceiling_micros, state, actual_micros, reserved_at) VALUES ('acme', ?, 'inv-1', ?, ?, 'USD', 'one', 1, 'committed', ?, 1)",
            params: ['reservation-of-' . $attempt, $attempt, self::question()->value, $actual],
        );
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

    private static function question(string $prompt = 'Is invoice 42 paid?'): RequestDigest
    {
        return RequestDigest::of(new ChatRequest($prompt, ChatCapability::StructuredResponse, new ObjectSchema([])));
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
        return new Reservation(scope: $scope, key: $key, ceiling: $ceiling);
    }
}
