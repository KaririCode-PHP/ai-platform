<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Governance;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetScope;
use KaririCode\AI\Platform\Budget\BudgetState;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Budget\ReservationKey;
use KaririCode\AI\Platform\Chat\ChatResult;
use KaririCode\AI\Platform\Contract\BudgetStore;
use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Governance\DispatchOutcome;
use KaririCode\AI\Platform\Governance\GovernedInferenceExecutor;
use KaririCode\AI\Platform\Governance\SettlementStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GovernedInferenceExecutorTest extends TestCase
{
    #[DataProvider('nonApplyDecisions')]
    public function testNonApplyReservationNeverCallsProvider(BudgetDecision $decision): void
    {
        $store = new RecordingBudgetStore([$decision]);
        $executor = new GovernedInferenceExecutor($store);
        $called = false;

        $result = $executor->execute('a', self::reservation(), static function () use (&$called): DispatchOutcome {
            $called = true;

            return DispatchOutcome::noChargeConfirmed();
        });

        self::assertFalse($called);
        self::assertSame(SettlementStatus::NotDispatched, $result->status);
        self::assertSame($decision, $result->decision);
        self::assertNull($result->result);
        self::assertNull($result->actualMicros);
        self::assertCount(1, $store->entries);
        self::assertSame(BudgetState::Reserved, $store->entries[0]->state);
    }

    /** @return iterable<string, array{BudgetDecision}> */
    public static function nonApplyDecisions(): iterable
    {
        yield 'denied' => [BudgetDecision::Denied];
        yield 'conflict' => [BudgetDecision::Conflict];
        yield 'replay' => [BudgetDecision::Replay];
    }

    #[DataProvider('rejectedSettlementDecisions')]
    public function testDeniedOrConflictSettlementNeverReportsSuccess(BudgetDecision $settlementDecision): void
    {
        $store = new RecordingBudgetStore([BudgetDecision::Apply, $settlementDecision]);
        $executor = new GovernedInferenceExecutor($store, new FixedChargeAuthority(BudgetEntry::commit(self::reservation(), 25)));

        $result = $executor->execute('a', self::reservation(), static fn(): DispatchOutcome => DispatchOutcome::knownCharge(ChatResult::refused(), 25));

        self::assertSame(SettlementStatus::SettlementUnconfirmed, $result->status);
        self::assertSame($settlementDecision, $result->decision);
        self::assertNull($result->result);
        self::assertNull($result->actualMicros);
        self::assertCount(2, $store->entries);
    }

    /** @return iterable<string, array{BudgetDecision}> */
    public static function rejectedSettlementDecisions(): iterable
    {
        yield 'denied settlement' => [BudgetDecision::Denied];
        yield 'conflict settlement' => [BudgetDecision::Conflict];
    }

    public function testReplayOnSettlementPreservesReplayDecision(): void
    {
        $store = new RecordingBudgetStore([BudgetDecision::Apply, BudgetDecision::Replay]);
        $executor = new GovernedInferenceExecutor($store, new FixedChargeAuthority(BudgetEntry::commit(self::reservation(), 25)));
        $chatResult = ChatResult::refused();

        $result = $executor->execute('a', self::reservation(), static fn(): DispatchOutcome => DispatchOutcome::knownCharge($chatResult, 25));

        self::assertSame(SettlementStatus::Committed, $result->status);
        self::assertSame(BudgetDecision::Replay, $result->decision);
        self::assertSame($chatResult, $result->result);
        self::assertSame(25, $result->actualMicros);
    }

    public function testKnownChargeCommitsAndReturnsResult(): void
    {
        $store = new RecordingBudgetStore([BudgetDecision::Apply, BudgetDecision::Apply]);
        $executor = new GovernedInferenceExecutor($store, new FixedChargeAuthority(BudgetEntry::commit(self::reservation(), 25)));
        $chatResult = ChatResult::refused();

        $result = $executor->execute('a', self::reservation(), static fn(): DispatchOutcome => DispatchOutcome::knownCharge($chatResult, 25));

        self::assertSame(SettlementStatus::Committed, $result->status);
        self::assertSame(BudgetDecision::Apply, $result->decision);
        self::assertSame($chatResult, $result->result);
        self::assertSame(25, $result->actualMicros);
        self::assertCount(2, $store->entries);
        self::assertSame(BudgetState::Reserved, $store->entries[0]->state);
        self::assertSame(BudgetState::Committed, $store->entries[1]->state);
        self::assertSame(25, $store->entries[1]->actual);
    }

    public function testInvalidResponseWithKnownChargeCommitsCostAndRejectsResult(): void
    {
        $store = new RecordingBudgetStore([BudgetDecision::Apply, BudgetDecision::Apply]);
        $executor = new GovernedInferenceExecutor($store, new FixedChargeAuthority(BudgetEntry::commit(self::reservation(), 33)));

        $result = $executor->execute('a', self::reservation(), static fn(): DispatchOutcome => DispatchOutcome::rejectedWithKnownCharge(33));

        self::assertSame(SettlementStatus::CommittedRejected, $result->status);
        self::assertSame(BudgetDecision::Apply, $result->decision);
        self::assertNull($result->result);
        self::assertSame(33, $result->actualMicros);
        self::assertSame(BudgetState::Committed, $store->entries[1]->state);
        self::assertSame(33, $store->entries[1]->actual);
    }

    public function testConfirmedNoChargeReleasesReservation(): void
    {
        $store = new RecordingBudgetStore([BudgetDecision::Apply, BudgetDecision::Apply]);
        $executor = new GovernedInferenceExecutor($store, new FixedChargeAuthority(BudgetEntry::release(self::reservation())));

        $result = $executor->execute('a', self::reservation(), static fn(): DispatchOutcome => DispatchOutcome::noChargeConfirmed());

        self::assertSame(SettlementStatus::Released, $result->status);
        self::assertSame(BudgetDecision::Apply, $result->decision);
        self::assertNull($result->result);
        self::assertNull($result->actualMicros);
        self::assertSame(BudgetState::Released, $store->entries[1]->state);
    }

    public function testUncertainChargeAndDispatchExceptionHoldReservation(): void
    {
        foreach ([
            static fn(): DispatchOutcome => DispatchOutcome::uncertainCharge(),
            static fn(): DispatchOutcome => throw new \RuntimeException('timeout'),
        ] as $dispatch) {
            $store = new RecordingBudgetStore([BudgetDecision::Apply, BudgetDecision::Apply]);
            $executor = new GovernedInferenceExecutor($store);

            $result = $executor->execute('a', self::reservation(), $dispatch);

            self::assertSame(SettlementStatus::HeldUnknown, $result->status);
            self::assertSame(BudgetDecision::Apply, $result->decision);
            self::assertNull($result->result);
            self::assertNull($result->actualMicros);
            self::assertSame(BudgetState::HeldUnknown, $store->entries[1]->state);
            self::assertNull($store->entries[1]->actual);
        }
    }

    public function testNegativeChargeFailsClosedToHold(): void
    {
        $store = new RecordingBudgetStore([BudgetDecision::Apply, BudgetDecision::Apply]);
        $executor = new GovernedInferenceExecutor($store);

        $result = $executor->execute('a', self::reservation(), static fn(): DispatchOutcome => DispatchOutcome::rejectedWithKnownCharge(-1));

        self::assertSame(SettlementStatus::HeldUnknown, $result->status);
        self::assertSame(BudgetDecision::Apply, $result->decision);
        self::assertNull($result->actualMicros);
        self::assertSame(BudgetState::HeldUnknown, $store->entries[1]->state);
    }

    public function testSettlementStorageFailurePropagatesWithoutReleasing(): void
    {
        $store = new RecordingBudgetStore([BudgetDecision::Apply], throwOnSecond: true);
        $executor = new GovernedInferenceExecutor($store, new FixedChargeAuthority(BudgetEntry::commit(self::reservation(), 10)));

        $this->expectException(BudgetStorageException::class);
        try {
            $executor->execute('a', self::reservation(), static fn(): DispatchOutcome => DispatchOutcome::knownCharge(ChatResult::refused(), 10));
        } finally {
            self::assertCount(2, $store->entries);
            self::assertSame(BudgetState::Reserved, $store->entries[0]->state);
            self::assertSame(BudgetState::Committed, $store->entries[1]->state);
        }
    }

    public function testMissingConflictingOrUnavailableEvidenceHolds(): void
    {
        $reservation = self::reservation();
        $other = Reservation::create($reservation->scope, new ReservationKey('r1', 'inv-1', 'a2'), 40);
        self::assertNotNull($other);
        $charge = DispatchOutcome::knownCharge(ChatResult::refused(), 0);
        $release = DispatchOutcome::noChargeConfirmed();
        foreach ([
            [$charge, null],
            [$release, null],
            [$charge, new FixedChargeAuthority(null)],
            [$release, new FixedChargeAuthority(null, true)],
            [$charge, new FixedChargeAuthority(BudgetEntry::commit($other, 0))],
            [$charge, new FixedChargeAuthority(BudgetEntry::commit($reservation, 1))],
            [$charge, new FixedChargeAuthority(BudgetEntry::release($reservation))],
            [$release, new FixedChargeAuthority(BudgetEntry::commit($reservation, 0))],
        ] as [$claim, $authority]) {
            $store = new RecordingBudgetStore([BudgetDecision::Apply, BudgetDecision::Apply]);
            $executor = new GovernedInferenceExecutor($store, $authority);
            $result = $executor->execute('a', $reservation, static fn(): DispatchOutcome => $claim);
            self::assertSame(SettlementStatus::HeldUnknown, $result->status);
            self::assertNull($result->result);
            self::assertSame(BudgetState::HeldUnknown, $store->entries[1]->state);
        }
    }

    private static function reservation(): Reservation
    {
        $reservation = Reservation::create(
            scope: new BudgetScope(tenant: 'a', currency: 'USD', priceRevision: 'v1'),
            key: new ReservationKey(id: 'r1', invocation: 'inv-1', attempt: 'a1'),
            ceiling: 40,
        );
        self::assertNotNull($reservation);

        return $reservation;
    }
}

final class RecordingBudgetStore implements BudgetStore
{
    /** @var list<BudgetEntry> */
    public array $entries = [];

    /** @param list<BudgetDecision> $decisions */
    public function __construct(
        private array $decisions,
        private readonly bool $throwOnSecond = false,
    ) {}

    #[\Override]
    public function apply(string $authenticatedTenant, #[\SensitiveParameter] BudgetEntry $next): BudgetDecision
    {
        $this->entries[] = $next;
        if ($this->throwOnSecond && 2 === \count($this->entries)) {
            throw BudgetStorageException::unconfirmed();
        }

        return array_shift($this->decisions) ?? BudgetDecision::Denied;
    }
}

final readonly class FixedChargeAuthority implements ChargeAuthority
{
    public function __construct(private ?BudgetEntry $proof, private bool $unavailable = false) {}

    public function confirmed(Reservation $reservation): ?BudgetEntry
    {
        if ($this->unavailable) {
            throw new \RuntimeException();
        }

        return $this->proof;
    }
}
