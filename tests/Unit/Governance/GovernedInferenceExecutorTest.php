<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Governance;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetScope;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Budget\ReservationKey;
use KaririCode\AI\Platform\Chat\ChatResult;
use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Governance\DispatchOutcome;
use KaririCode\AI\Platform\Governance\GovernedInferenceExecutor;
use KaririCode\AI\Platform\Governance\GovernedResult;
use KaririCode\AI\Platform\Governance\SettlementStatus;
use KaririCode\AI\Platform\Tests\Double\FixedChargeAuthority;
use KaririCode\AI\Platform\Tests\Double\RecordingBudgetStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class GovernedInferenceExecutorTest extends TestCase
{
    #[Test]
    #[DataProvider('nonApplyDecisions')]
    public function nonApplyReservationNeverCallsProvider(BudgetDecision $decision): void
    {
        $store = new RecordingBudgetStore(reserved: $decision);
        $called = false;

        $result = (new GovernedInferenceExecutor($store))->execute('acme', self::reservation(), static function () use (&$called): DispatchOutcome {
            $called = true;

            return DispatchOutcome::noChargeConfirmed();
        });

        self::assertFalse($called);
        self::assertSame(SettlementStatus::NotDispatched, $result->status);
        self::assertSame($decision, $result->decision);
        self::assertNull($result->result);
        self::assertNull($result->actualMicros);
        self::assertSame(['reserve acme'], $store->calls);
    }

    /** @return iterable<string, array{BudgetDecision}> */
    public static function nonApplyDecisions(): iterable
    {
        yield 'denied' => [BudgetDecision::Denied];
        yield 'conflict' => [BudgetDecision::Conflict];
        yield 'replay' => [BudgetDecision::Replay];
    }

    #[Test]
    public function aConfirmedChargeReturnsTheAnswer(): void
    {
        $store = new RecordingBudgetStore();
        $answer = ChatResult::refused();

        // The evidence decides. What the calling code claims to have paid does not count.
        $result = $this->call($store, self::charged(25), DispatchOutcome::knownCharge($answer, 24));

        self::assertSame(SettlementStatus::Committed, $result->status);
        self::assertSame($answer, $result->result);
        self::assertSame(25, $result->actualMicros);
        self::assertSame(['reserve acme', 'hold acme', 'settle acme'], $store->calls);
    }

    #[Test]
    public function aConfirmedChargeWithoutAnAnswerIsStillACharge(): void
    {
        foreach ([DispatchOutcome::rejectedWithKnownCharge(33), DispatchOutcome::uncertainCharge(), new \RuntimeException('timeout')] as $outcome) {
            $result = $this->call(new RecordingBudgetStore(), self::charged(33), $outcome);

            self::assertSame(SettlementStatus::CommittedRejected, $result->status);
            self::assertNull($result->result);
            self::assertSame(33, $result->actualMicros);
        }
    }

    #[Test]
    public function aConfirmedReleaseFreesTheReservation(): void
    {
        $authority = new FixedChargeAuthority(BudgetEntry::release(self::reservation()));

        $result = $this->call(new RecordingBudgetStore(), $authority, DispatchOutcome::noChargeConfirmed());

        self::assertSame(SettlementStatus::Released, $result->status);
        self::assertNull($result->actualMicros);
    }

    #[Test]
    public function withoutEvidenceTheReservationIsHeld(): void
    {
        $authorities = [null, new FixedChargeAuthority(null), new FixedChargeAuthority(null, new \RuntimeException('no billing service'))];
        $outcomes = [DispatchOutcome::knownCharge(ChatResult::refused(), 0), DispatchOutcome::noChargeConfirmed(), new \RuntimeException('timeout')];
        foreach ($authorities as $authority) {
            foreach ($outcomes as $outcome) {
                $result = $this->call(new RecordingBudgetStore(), $authority, $outcome);

                self::assertSame(SettlementStatus::HeldUnknown, $result->status);
                self::assertSame(BudgetDecision::Apply, $result->decision);
                self::assertNull($result->result);
                self::assertNull($result->actualMicros);
            }
        }
    }

    #[Test]
    public function aRefusedSettlementIsNeverASuccess(): void
    {
        foreach ([BudgetDecision::Denied, BudgetDecision::Conflict] as $refusal) {
            foreach ([new RecordingBudgetStore(settled: $refusal), new RecordingBudgetStore(held: $refusal)] as $store) {
                $result = $this->call($store, new FixedChargeAuthority(null), DispatchOutcome::knownCharge(ChatResult::refused(), 25));

                self::assertSame(SettlementStatus::SettlementUnconfirmed, $result->status);
                self::assertSame($refusal, $result->decision);
                self::assertNull($result->result);
                self::assertNull($result->actualMicros);
            }
        }
    }

    #[Test]
    #[DataProvider('stepsAfterTheCall')]
    public function settlementStorageFailurePropagatesWithoutReleasing(string $step): void
    {
        $this->expectException(BudgetStorageException::class);
        $this->call(new RecordingBudgetStore(failsAt: $step), self::charged(10), DispatchOutcome::knownCharge(ChatResult::refused(), 10));
    }

    /** @return iterable<string, array{string}> */
    public static function stepsAfterTheCall(): iterable
    {
        yield 'hold' => ['hold'];
        yield 'settle' => ['settle'];
    }

    private function call(RecordingBudgetStore $store, ?ChargeAuthority $authority, DispatchOutcome|\Throwable $outcome): GovernedResult
    {
        return (new GovernedInferenceExecutor($store, $authority))->execute(
            'acme',
            self::reservation(),
            static fn(): DispatchOutcome => $outcome instanceof \Throwable ? throw $outcome : $outcome,
        );
    }

    private static function charged(int $actual): FixedChargeAuthority
    {
        return new FixedChargeAuthority(BudgetEntry::commit(self::reservation(), $actual));
    }

    private static function reservation(): Reservation
    {
        $reservation = Reservation::create(
            scope: new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: 'v1'),
            key: new ReservationKey(id: 'invoice-42-is-it-paid', invocation: 'invoice-42', attempt: 'a1'),
            ceiling: 40,
        );
        self::assertNotNull($reservation);

        return $reservation;
    }
}
