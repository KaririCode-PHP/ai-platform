<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\ValueObject;

use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\ChatResult;
use KaririCode\AI\Platform\ValueObject\GovernedResult;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use KaririCode\AI\Platform\ValueObject\StructuredValue;
use KaririCode\AI\Platform\ValueObject\WithheldAnswer;
use KaririCode\Serializer\ValueObject\JsonObject;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class WithheldAnswerTest extends TestCase
{
    #[Test]
    #[Group('fail-closed')]
    public function nothingThatShowsAnObjectShowsTheAnswer(): void
    {
        $withheld = new WithheldAnswer(self::reservation(), self::answer());
        // The result that carries it must not show it either.
        $governed = GovernedResult::accounted(BudgetEntry::hold(self::reservation()), $withheld);
        foreach ([$withheld, $governed] as $object) {
            ob_start();
            var_dump($object);
            $shown = ob_get_clean() . print_r($object, true) . var_export($object, true) . json_encode($object, JSON_PARTIAL_OUTPUT_ON_ERROR);

            self::assertStringContainsString('question-7', $shown);
            self::assertStringNotContainsString('unpaid', $shown);
            self::assertStringNotContainsString('StructuredValue', $shown);
            self::assertStringNotContainsString('Succeeded', $shown);
        }
        self::assertSame(['reservation'], array_keys(get_object_vars($withheld)));
    }

    #[Test]
    #[Group('fail-closed')]
    public function itCannotBeWrittenAway(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('SensitiveParameterValue');
        serialize(new WithheldAnswer(self::reservation(), self::answer()));
    }

    #[Test]
    #[Group('fail-closed')]
    public function onlyAConfirmedCostOfTheSameCallGivesTheAnswer(): void
    {
        $answer = self::answer();
        $withheld = new WithheldAnswer(self::reservation(), $answer);
        $other = self::reservation('attempt-2');

        foreach ([BudgetEntry::reserve(self::reservation()), BudgetEntry::hold(self::reservation()), BudgetEntry::release($other)] as $entry) {
            self::assertNull($withheld->confirmedBy($entry));
        }
        self::assertSame($answer, $withheld->confirmedBy(BudgetEntry::release(self::reservation())));
    }

    private static function answer(): ChatResult
    {
        return ChatResult::completed(StructuredValue::fromDecoded(new JsonObject(['status' => 'unpaid'])));
    }

    private static function reservation(string $attempt = 'attempt-1'): Reservation
    {
        $reservation = Reservation::create(
            scope: new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: '2026-12'),
            key: new ReservationKey(id: 'question-7-attempt-1', invocation: 'question-7', attempt: $attempt),
            ceiling: 5_000,
        );
        self::assertNotNull($reservation);

        return $reservation;
    }
}
