<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Core;

use KaririCode\AI\Platform\Contract\BudgetStore;
use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Contract\ChatModel;
use KaririCode\AI\Platform\Core\GovernedInferenceExecutor;
use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Enum\GovernedOperation;
use KaririCode\AI\Platform\Enum\SettlementStatus;
use KaririCode\AI\Platform\Event\GovernedCallFinished;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Exception\CorruptRecordException;
use KaririCode\AI\Platform\Tests\Double\FixedChargeAuthority;
use KaririCode\AI\Platform\Tests\Double\RecordingBudgetStore;
use KaririCode\AI\Platform\Tests\Double\ScriptedChatModel;
use KaririCode\AI\Platform\Tests\Support\Shown;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ChatResult;
use KaririCode\AI\Platform\ValueObject\GovernedResult;
use KaririCode\AI\Platform\ValueObject\IntegerSchema;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\RequestDigest;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class GovernedInferenceExecutorTest extends TestCase
{
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('refusedReservations')]
    public function withoutAReservationNoModelIsCalled(BudgetDecision $decision): void
    {
        $model = new ScriptedChatModel(ChatResult::refused());
        $store = new RecordingBudgetStore(reserved: $decision);

        $result = self::executor($model, $store, self::charged(25))->execute('acme', self::reservation(), self::request());

        self::assertSame([], $model->requests);
        self::assertSame(['reserve acme'], $store->calls);
        self::assertSame(SettlementStatus::NotDispatched, $result->status);
        self::assertSame($decision, $result->decision);
        self::assertNull($result->result);
        self::assertNull($result->withheld);
    }

    /** @return iterable<string, array{BudgetDecision}> */
    public static function refusedReservations(): iterable
    {
        yield 'no room' => [BudgetDecision::Denied];
        yield 'another open attempt' => [BudgetDecision::Conflict];
        yield 'reserved before' => [BudgetDecision::Replay];
    }

    #[Test]
    #[Group('fail-closed')]
    public function aStoreThatFailsAtTheReservationThrowsAndNoModelIsCalled(): void
    {
        $model = new ScriptedChatModel(ChatResult::refused());
        $failure = BudgetStorageException::unconfirmed(new \RuntimeException('gone'));

        try {
            self::executor($model, new RecordingBudgetStore(failsAt: 'reserve', failure: $failure), self::charged(25))->execute('acme', self::reservation(), self::request());
            self::fail('Expected the failure of the store.');
        } catch (BudgetStorageException $caught) {
            self::assertSame($failure, $caught);
            self::assertSame([], $model->requests);
        }
    }

    #[Test]
    public function aConfirmedChargeGivesTheAnswerOut(): void
    {
        $answer = ChatResult::refused();
        $model = new ScriptedChatModel($answer);
        $store = new RecordingBudgetStore();
        $request = self::request();

        $result = self::executor($model, $store, self::charged(25))->execute('acme', self::reservation(), $request);

        self::assertSame(SettlementStatus::Committed, $result->status);
        self::assertSame($answer, $result->result);
        self::assertSame(25, $result->actualMicros);
        self::assertNull($result->withheld);
        self::assertNull($result->decision);
        self::assertNull($result->failure);
        self::assertSame([$request], $model->requests);
        self::assertSame(['reserve acme', 'hold acme', 'settle acme'], $store->calls);
    }

    #[Test]
    #[Group('fail-closed')]
    public function theReservationIsBoundToTheRequestThatIsSent(): void
    {
        $model = new ScriptedChatModel(ChatResult::refused());
        $store = new RecordingBudgetStore();

        self::executor($model, $store, self::charged(25))->execute('acme', self::reservation(), self::request());

        self::assertCount(1, $model->requests);
        self::assertEquals([RequestDigest::of($model->requests[0])], $store->requests);
    }

    #[Test]
    public function aConfirmedReleaseGivesTheAnswerOutToo(): void
    {
        $answer = ChatResult::incomplete();
        $free = new FixedChargeAuthority(BudgetEntry::release(self::reservation()));

        $result = self::executor(new ScriptedChatModel($answer), new RecordingBudgetStore(), $free)->execute('acme', self::reservation(), self::request());

        self::assertSame(SettlementStatus::Released, $result->status);
        self::assertSame($answer, $result->result);
        self::assertNull($result->actualMicros);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('silentAuthorities')]
    public function withoutEvidenceTheAnswerIsWithheld(FixedChargeAuthority $authority, ?\Throwable $failure): void
    {
        $answer = ChatResult::refused();

        $result = self::executor(new ScriptedChatModel($answer), new RecordingBudgetStore(), $authority)->execute('acme', self::reservation(), self::request());

        self::assertSame(SettlementStatus::HeldUnknown, $result->status);
        self::assertNull($result->result);
        self::assertNull($result->actualMicros);
        self::assertSame($failure, $result->failure);
        self::assertEquals(self::reservation(), $result->withheld?->reservation);
    }

    /** @return iterable<string, array{FixedChargeAuthority, ?\Throwable}> */
    public static function silentAuthorities(): iterable
    {
        $failure = new \RuntimeException('The billing service is down.');
        yield 'no bill yet' => [new FixedChargeAuthority(null), null];
        yield 'no way to ask' => [new FixedChargeAuthority(null, $failure), $failure];
    }

    #[Test]
    #[Group('fail-closed')]
    public function aStoreThatStillShowsARunningCallWithholdsTheAnswerToo(): void
    {
        $store = new RecordingBudgetStore(settled: BudgetEntry::reserve(self::reservation()));

        $result = self::executor(new ScriptedChatModel(ChatResult::refused()), $store, self::charged(25))->execute('acme', self::reservation(), self::request());

        self::assertSame(SettlementStatus::HeldUnknown, $result->status);
        self::assertNull($result->result);
        self::assertNotNull($result->withheld);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('failures')]
    public function whateverTheModelThrowsTheCeilingIsHeld(\Throwable $failure): void
    {
        $store = new RecordingBudgetStore();

        $result = self::executor(new ScriptedChatModel($failure), $store, new FixedChargeAuthority(null))->execute('acme', self::reservation(), self::request());

        self::assertSame(SettlementStatus::HeldUnknown, $result->status);
        self::assertSame($failure, $result->failure);
        self::assertNull($result->result);
        self::assertNull($result->withheld);
        self::assertSame(['reserve acme', 'hold acme', 'settle acme'], $store->calls);
    }

    /** @return iterable<string, array{\Throwable}> */
    public static function failures(): iterable
    {
        yield 'a timeout' => [new \RuntimeException('timeout')];
        yield 'what PHP throws for an answer of a wrong type' => [new \TypeError('chat(): Return value must be of type ChatResult, string returned')];
    }

    #[Test]
    public function aChargeForACallWithoutAnAnswerIsStillBooked(): void
    {
        $timeout = new \RuntimeException('timeout');

        $result = self::executor(new ScriptedChatModel($timeout), new RecordingBudgetStore(), self::charged(33))->execute('acme', self::reservation(), self::request());

        self::assertSame(SettlementStatus::CommittedRejected, $result->status);
        self::assertSame(33, $result->actualMicros);
        self::assertSame($timeout, $result->failure);
        self::assertNull($result->result);
    }

    #[Test]
    public function aReleaseAfterAFailedCallKeepsTheReason(): void
    {
        $timeout = new \RuntimeException('timeout');
        $free = new FixedChargeAuthority(BudgetEntry::release(self::reservation()));

        $result = self::executor(new ScriptedChatModel($timeout), new RecordingBudgetStore(), $free)->execute('acme', self::reservation(), self::request());

        self::assertSame(SettlementStatus::Released, $result->status);
        self::assertSame($timeout, $result->failure);
        self::assertNull($result->result);
    }

    #[Test]
    public function theFirstFailureIsTheReason(): void
    {
        $timeout = new \RuntimeException('timeout');
        $silent = new FixedChargeAuthority(null, new \RuntimeException('The billing service is down.'));
        $stores = [
            new RecordingBudgetStore(),
            new RecordingBudgetStore(failsAt: 'hold'),
            new RecordingBudgetStore(failsAt: 'settle', failure: BudgetStorageException::unconfirmed(new \RuntimeException('gone'))),
        ];
        foreach ($stores as $store) {
            $result = self::executor(new ScriptedChatModel($timeout), $store, $silent)->execute('acme', self::reservation(), self::request());

            self::assertSame($timeout, $result->failure);
            self::assertNull($result->withheld);
        }
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('failingSteps')]
    public function aStoreThatFailsAfterTheCallWithholdsTheAnswer(string $step, \Throwable $failure): void
    {
        $store = new RecordingBudgetStore(failsAt: $step, failure: $failure);

        $result = self::executor(new ScriptedChatModel(ChatResult::refused()), $store, self::charged(25))->execute('acme', self::reservation(), self::request());

        self::assertSame(SettlementStatus::SettlementUnconfirmed, $result->status);
        self::assertNull($result->decision);
        self::assertSame($failure, $result->failure);
        self::assertNull($result->result);
        self::assertNull($result->actualMicros);
        self::assertNotNull($result->withheld);
    }

    /** @return iterable<string, array{string, \Throwable}> */
    public static function failingSteps(): iterable
    {
        foreach (['hold', 'settle'] as $step) {
            yield "{$step}, and the database is gone" => [$step, BudgetStorageException::unconfirmed(new \RuntimeException('gone'))];
            yield "{$step}, and the row cannot be right" => [$step, CorruptRecordException::unexpectedValue()];
        }
        yield 'hold, in a store of the application' => ['hold', new \RuntimeException('Nobody knows whether the ceiling is held.')];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('refusingStores')]
    public function aStoreThatRefusesAfterTheCallWithholdsTheAnswer(RecordingBudgetStore $store, BudgetDecision $decision): void
    {
        $result = self::executor(new ScriptedChatModel(ChatResult::refused()), $store, new FixedChargeAuthority(null))->execute('acme', self::reservation(), self::request());

        self::assertSame(SettlementStatus::SettlementUnconfirmed, $result->status);
        self::assertSame($decision, $result->decision);
        self::assertNull($result->result);
        self::assertNotNull($result->withheld);
    }

    /** @return iterable<string, array{RecordingBudgetStore, BudgetDecision}> */
    public static function refusingStores(): iterable
    {
        foreach ([BudgetDecision::Denied, BudgetDecision::Conflict] as $decision) {
            yield "hold {$decision->name}" => [new RecordingBudgetStore(held: $decision), $decision];
            yield "settle {$decision->name}" => [new RecordingBudgetStore(settled: $decision), $decision];
        }
    }

    /** The store has refused to hold the ceiling, and the authority cannot say why: nobody may claim that it is held. */
    #[Test]
    #[Group('fail-closed')]
    public function anAuthorityThatFailsDoesNotHideARefusedHold(): void
    {
        $failure = new \RuntimeException('The billing service is down.');
        $store = new RecordingBudgetStore(held: BudgetDecision::Conflict);

        $result = self::executor(new ScriptedChatModel(ChatResult::refused()), $store, new FixedChargeAuthority(null, $failure))->execute('acme', self::reservation(), self::request());

        self::assertSame(SettlementStatus::SettlementUnconfirmed, $result->status);
        self::assertSame(BudgetDecision::Conflict, $result->decision);
        self::assertSame($failure, $result->failure);
        self::assertNotNull($result->withheld);
    }

    #[Test]
    public function aCallThatAnotherProcessHasSettledIsOver(): void
    {
        // The hold is refused, because the account has the final entry already.
        $charge = BudgetEntry::commit(self::reservation(), 25);
        $store = new RecordingBudgetStore(held: BudgetDecision::Conflict, settled: $charge);
        $answer = ChatResult::refused();

        $result = self::executor(new ScriptedChatModel($answer), $store, new FixedChargeAuthority(null))->execute('acme', self::reservation(), self::request());

        self::assertSame(SettlementStatus::Committed, $result->status);
        self::assertSame($answer, $result->result);
    }

    #[Test]
    public function settlingLaterGivesTheAnswerOutWithoutASecondCall(): void
    {
        $answer = ChatResult::refused();
        $model = new ScriptedChatModel($answer);
        $store = new RecordingBudgetStore(held: BudgetDecision::Replay);
        $withheld = self::executor($model, $store, new FixedChargeAuthority(null))->execute('acme', self::reservation(), self::request())->withheld;
        self::assertNotNull($withheld);

        $still = self::executor($model, $store, new FixedChargeAuthority(null))->settle('acme', $withheld);
        self::assertSame(SettlementStatus::HeldUnknown, $still->status);
        self::assertSame($withheld, $still->withheld);
        self::assertNull($still->result);

        $settled = self::executor($model, $store, self::charged(25))->settle('acme', $withheld);
        self::assertSame(SettlementStatus::Committed, $settled->status);
        self::assertSame($answer, $settled->result);
        self::assertSame(25, $settled->actualMicros);
        self::assertNull($settled->withheld);
        self::assertCount(1, $model->requests);
    }

    /** @param array{?SettlementStatus, ?BudgetDecision, ?int, ?class-string<\Throwable>} $end */
    #[Test]
    #[DataProvider('ends')]
    public function theListenerHearsHowACallEnded(ScriptedChatModel $model, RecordingBudgetStore $store, FixedChargeAuthority $authority, array $end): void
    {
        $events = [];
        $executor = new GovernedInferenceExecutor(
            model: $model,
            store: $store,
            authority: $authority,
            listener: static function (object $event) use (&$events): void {
                $events[] = $event;
            },
        );
        $failure = null;

        try {
            $executor->execute('acme', self::reservation(), self::request());
        } catch (BudgetStorageException $failure) {
        }

        self::assertCount(1, $events);
        self::assertInstanceOf(GovernedCallFinished::class, $events[0]);
        self::assertSame(GovernedOperation::Execute, $events[0]->operation);
        self::assertSame('acme', $events[0]->tenantId);
        self::assertEquals(self::reservation(), $events[0]->reservation);
        self::assertSame($end, [$events[0]->status, $events[0]->decision, $events[0]->actualMicros, $events[0]->failureClass]);
        self::assertSame(null === $end[0], null !== $failure, 'An event without a status belongs to an exception.');
    }

    /** @return iterable<string, array{ScriptedChatModel, RecordingBudgetStore, FixedChargeAuthority, array{?SettlementStatus, ?BudgetDecision, ?int, ?class-string<\Throwable>}}> */
    public static function ends(): iterable
    {
        $answer = new ScriptedChatModel(ChatResult::refused());
        $silent = new FixedChargeAuthority(null);

        yield 'the charge is booked' => [$answer, new RecordingBudgetStore(), self::charged(25), [SettlementStatus::Committed, null, 25, null]];
        yield 'the cost is not known' => [$answer, new RecordingBudgetStore(), $silent, [SettlementStatus::HeldUnknown, null, null, null]];
        yield 'the account has no room' => [$answer, new RecordingBudgetStore(reserved: BudgetDecision::Denied), $silent, [SettlementStatus::NotDispatched, BudgetDecision::Denied, null, null]];
        yield 'the model failed' => [new ScriptedChatModel(new \DomainException('What it said.')), new RecordingBudgetStore(), $silent, [SettlementStatus::HeldUnknown, null, null, \DomainException::class]];
        yield 'the store failed before the call' => [
            $answer,
            new RecordingBudgetStore(failsAt: 'reserve', failure: BudgetStorageException::unconfirmed(new \RuntimeException('gone'))),
            $silent,
            [null, null, null, BudgetStorageException::class],
        ];
    }

    #[Test]
    public function theListenerHearsOfALaterSettlementTooAndTheTimeIsThatOfTheCall(): void
    {
        $events = [];
        $listener = static function (object $event) use (&$events): void {
            self::assertInstanceOf(GovernedCallFinished::class, $event);
            $events[] = $event;
        };
        $slow = new class implements ChatModel {
            #[\Override]
            public function chat(ChatRequest $request): ChatResult
            {
                usleep(2_000);

                return ChatResult::refused();
            }
        };

        $start = hrtime(true);
        $withheld = new GovernedInferenceExecutor(model: $slow, store: new RecordingBudgetStore(), authority: new FixedChargeAuthority(null), listener: $listener)
            ->execute('acme', self::reservation(), self::request())->withheld;
        $whole = hrtime(true) - $start;
        self::assertNotNull($withheld);
        new GovernedInferenceExecutor(model: $slow, store: new RecordingBudgetStore(), authority: self::charged(25), listener: $listener)->settle('acme', $withheld);

        self::assertCount(2, $events);
        self::assertGreaterThanOrEqual(2_000_000, $events[0]->nanoseconds);
        self::assertLessThanOrEqual($whole, $events[0]->nanoseconds);
        self::assertSame(
            [GovernedOperation::Settle, 'acme', SettlementStatus::Committed, 25],
            [$events[1]->operation, $events[1]->tenantId, $events[1]->status, $events[1]->actualMicros],
        );
        self::assertEquals(self::reservation(), $events[1]->reservation);
    }

    /** The call is paid for, so a log that cannot be written must not take the answer away. */
    #[Test]
    #[Group('fail-closed')]
    public function aListenerThatFailsChangesNothing(): void
    {
        $answer = ChatResult::refused();
        $listener = static fn(object $event): never => throw new \RuntimeException('The disk is full.');

        $result = new GovernedInferenceExecutor(model: new ScriptedChatModel($answer), store: new RecordingBudgetStore(), authority: self::charged(25), listener: $listener)
            ->execute('acme', self::reservation(), self::request());

        self::assertSame(SettlementStatus::Committed, $result->status);
        self::assertSame($answer, $result->result);
    }

    /** A handler of errors that dumps a trace finds every object in it, also what a closure holds. */
    #[Test]
    #[Group('fail-closed')]
    public function aFailureThatLeavesTheCallDoesNotShowTheQuestion(): void
    {
        $store = new class implements BudgetStore {
            #[\Override]
            public function reserve(string $authenticatedTenant, Reservation $reservation, RequestDigest $request): BudgetDecision
            {
                throw BudgetStorageException::unconfirmed(new \RuntimeException('gone'));
            }

            #[\Override]
            public function hold(string $authenticatedTenant, Reservation $reservation): never
            {
                throw new \LogicException('Nothing was reserved.');
            }

            #[\Override]
            public function settle(string $authenticatedTenant, Reservation $reservation, ChargeAuthority $authority): never
            {
                throw new \LogicException('Nothing was reserved.');
            }
        };
        $executor = new GovernedInferenceExecutor(new ScriptedChatModel(ChatResult::refused()), $store, self::charged(25));

        try {
            Shown::withArguments(static fn(): GovernedResult => $executor->execute('acme', self::reservation(), self::request()));
            self::fail('Expected the failure of the store.');
        } catch (BudgetStorageException $failure) {
            $shown = Shown::failure($failure);
            self::assertStringContainsString('GovernedInferenceExecutor::execute', $shown);
            self::assertStringNotContainsString('invoice 42', $shown);
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function theListenerIsToldNoText(): void
    {
        $events = [];
        $listener = static function (object $event) use (&$events): void {
            $events[] = $event;
        };
        $model = new ScriptedChatModel(new \DomainException('The answer said: call 555-0100.'));

        new GovernedInferenceExecutor(model: $model, store: new RecordingBudgetStore(), authority: new FixedChargeAuthority(null), listener: $listener)
            ->execute('acme', self::reservation(), self::request());

        $shown = print_r($events, true) . var_export($events, true) . serialize($events);
        self::assertStringContainsString('question-7-attempt-1', $shown);
        self::assertStringNotContainsString('invoice 42', $shown);
        self::assertStringNotContainsString('555-0100', $shown);
    }

    private static function executor(ScriptedChatModel $model, RecordingBudgetStore $store, ChargeAuthority $authority): GovernedInferenceExecutor
    {
        return new GovernedInferenceExecutor($model, $store, $authority);
    }

    private static function charged(int $actual): FixedChargeAuthority
    {
        return new FixedChargeAuthority(BudgetEntry::commit(self::reservation(), $actual));
    }

    private static function request(): ChatRequest
    {
        return new ChatRequest('Is invoice 42 paid?', ChatCapability::StructuredResponse, new ObjectSchema(['invoice' => new IntegerSchema(1, 999)]));
    }

    private static function reservation(): Reservation
    {
        return new Reservation(
            scope: new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: 'v1'),
            key: new ReservationKey(id: 'question-7-attempt-1', invocation: 'question-7', attempt: 'a1'),
            ceiling: 40,
        );
    }
}
