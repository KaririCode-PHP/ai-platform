<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Integration\Database;

use KaririCode\AI\Platform\Budget\BudgetState;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Integration\Database\StoredBudget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StoredBudgetTest extends TestCase
{
    /** @param array<string, mixed> $changes */
    #[Test]
    #[DataProvider('invalidRows')]
    public function malformedPersistedRowsAreRejected(array $changes, ?string $missing = null): void
    {
        $row = array_replace(self::validRow(), $changes);
        if (null !== $missing) {
            unset($row[$missing]);
        }

        $this->expectException(BudgetStorageException::class);
        $this->expectExceptionCode(5705);
        StoredBudget::entry($row);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1?: string}> */
    public static function invalidRows(): iterable
    {
        yield 'empty tenant' => [['tenant_id' => '']];
        yield 'non-string tenant' => [['tenant_id' => 42]];
        yield 'invalid UTF-8 tenant' => [['tenant_id' => "\xFF"]];
        yield 'empty reservation' => [['reservation_id' => '']];
        yield 'reservation that is no idempotency key' => [['reservation_id' => 'r']];
        yield 'empty attempt' => [['attempt_id' => '']];
        yield 'missing attempt' => [[], 'attempt_id'];
        yield 'invalid price revision' => [['price_revision' => "v\0one"]];
        yield 'unknown state' => [['state' => 'invented']];
        yield 'missing state' => [[], 'state'];
        yield 'missing amount' => [[], 'actual_micros'];
        yield 'noncommitted charge' => [['actual_micros' => 0]];
        yield 'unknown held charge' => [['state' => 'held_unknown', 'actual_micros' => 1]];
        yield 'unknown committed charge' => [['state' => 'committed']];
        yield 'coerced committed charge' => [['state' => 'committed', 'actual_micros' => '0']];
        yield 'fractional committed charge' => [['state' => 'committed', 'actual_micros' => 1.0]];
        yield 'negative committed charge' => [['state' => 'committed', 'actual_micros' => -1]];
        yield 'coerced ceiling' => [['ceiling_micros' => '60']];
    }

    #[Test]
    public function actualZeroAndUnknownRemainDifferent(): void
    {
        $reserved = StoredBudget::entry(self::validRow());
        $committed = StoredBudget::entry(array_replace(self::validRow(), ['state' => 'committed', 'actual_micros' => 0]));

        self::assertSame(BudgetState::Reserved, $reserved->state);
        self::assertNull($reserved->actual);
        self::assertSame(BudgetState::Committed, $committed->state);
        self::assertSame(0, $committed->actual);
    }

    #[Test]
    #[Group('fail-closed')]
    public function anAccountIsBlockedOrNotAndNothingElse(): void
    {
        self::assertFalse(StoredBudget::flag(0));
        self::assertTrue(StoredBudget::flag(1));
        foreach ([null, '0', '1', 2, -1, false, true] as $other) {
            try {
                StoredBudget::flag($other);
                self::fail('Accepted ' . var_export($other, true));
            } catch (BudgetStorageException $refused) {
                self::assertSame(5705, $refused->getCode());
            }
        }
    }

    /** @return array<string, mixed> */
    private static function validRow(): array
    {
        return [
            'tenant_id' => 'a',
            'reservation_id' => 'reservation-of-1',
            'invocation_id' => 'i',
            'attempt_id' => 'attempt-1',
            'currency' => 'USD',
            'price_revision' => 'one',
            'ceiling_micros' => 60,
            'state' => 'reserved',
            'actual_micros' => null,
        ];
    }
}
