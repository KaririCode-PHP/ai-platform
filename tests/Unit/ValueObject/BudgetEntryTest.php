<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\ValueObject;

use KaririCode\AI\Platform\Exception\InvalidChargeException;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\ChargeReceipt;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BudgetEntryTest extends TestCase
{
    #[Test]
    public function onlyACommitHasAnAmountAndOnlyEvidenceIsFinal(): void
    {
        $r = self::reservation();
        $entries = [BudgetEntry::reserve($r), BudgetEntry::hold($r), BudgetEntry::release($r), BudgetEntry::commit($r, 0)];

        self::assertSame([null, null, null, 0], array_map(static fn(BudgetEntry $entry): ?int => $entry->actual, $entries));
        self::assertSame([false, false, true, true], array_map(static fn(BudgetEntry $entry): bool => $entry->isFinal(), $entries));
    }

    #[Test]
    public function onlyAChargeAboveTheCeilingExceedsIt(): void
    {
        $r = self::reservation();
        $entries = [BudgetEntry::hold($r), BudgetEntry::release($r), BudgetEntry::commit($r, 5_000), BudgetEntry::commit($r, 5_001)];

        self::assertSame([false, false, false, true], array_map(static fn(BudgetEntry $entry): bool => $entry->exceedsCeiling(), $entries));
    }

    /** An authority that gives null instead would keep the ceiling held for ever, and nobody would be told why. */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('otherAmounts')]
    public function aChargeIsAWholeNumberOfMicroUnits(mixed $amount): void
    {
        $this->expectException(InvalidChargeException::class);
        $this->expectExceptionMessage('[AIP_5717] The charge is not an integer from zero up. It counts micro-units.');

        BudgetEntry::commit(self::reservation(), $amount);
    }

    /** @return iterable<string, array{mixed}> */
    public static function otherAmounts(): iterable
    {
        yield from ReservationTest::otherAmounts();
    }

    #[Test]
    #[Group('fail-closed')]
    public function aReceiptIsNotMadeOfAnOpenEntry(): void
    {
        foreach ([BudgetEntry::reserve(self::reservation()), BudgetEntry::hold(self::reservation())] as $open) {
            try {
                ChargeReceipt::forEntry($open, 'receipt-42');
                self::fail($open->state->name);
            } catch (InvalidChargeException $refused) {
                self::assertSame('[AIP_5717] A receipt states a charge, or that nothing was charged. This entry is still open.', $refused->getMessage());
            }
        }
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('otherReferences')]
    public function aReceiptIsNotFoundAgainByAnotherReference(string $reference): void
    {
        $this->expectException(InvalidChargeException::class);
        $this->expectExceptionMessage('[AIP_5717] The reference of a receipt is not 1 to 255 letters, digits or characters of ". _ : / -".');

        ChargeReceipt::forEntry(BudgetEntry::commit(self::reservation(), 1_200), $reference);
    }

    /** @return iterable<string, array{string}> */
    public static function otherReferences(): iterable
    {
        yield 'empty' => [''];
        yield 'a space before' => [' bill-42'];
        yield 'a line break after' => ["bill-42\n"];
        yield 'a letter outside of ASCII' => ['cobrança'];
        yield 'too long' => [str_repeat('b', 256)];
    }

    #[Test]
    public function theLongestReferenceIsTaken(): void
    {
        self::assertSame(255, \strlen(ChargeReceipt::forEntry(BudgetEntry::release(self::reservation()), str_repeat('r', 255))->reference));
    }

    private static function reservation(): Reservation
    {
        return new Reservation(
            scope: new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: '2026-12'),
            key: new ReservationKey(id: 'question-7-attempt-1', invocation: 'question-7', attempt: 'attempt-1'),
            ceiling: 5_000,
        );
    }
}
