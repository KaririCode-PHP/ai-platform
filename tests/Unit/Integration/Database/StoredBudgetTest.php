<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Integration\Database;

use KaririCode\AI\Platform\Enum\BudgetState;
use KaririCode\AI\Platform\Exception\CorruptRecordException;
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
    public function malformedPersistedRowsAreRejected(string $rule, array $changes, ?string $missing = null): void
    {
        $row = array_replace(self::validRow(), $changes);
        if (null !== $missing) {
            unset($row[$missing]);
        }

        $this->expectException(CorruptRecordException::class);
        $this->expectExceptionMessage('[AIP_5707] ' . $rule);
        StoredBudget::entry($row);
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>, 2?: string}> */
    public static function invalidRows(): iterable
    {
        $value = 'A column of the budget tables holds a value that this library never writes.';
        yield 'empty tenant' => [$value, ['tenant_id' => '']];
        yield 'non-string tenant' => [$value, ['tenant_id' => 42]];
        yield 'empty reservation' => [$value, ['reservation_id' => '']];
        yield 'empty attempt' => [$value, ['attempt_id' => '']];
        yield 'missing attempt' => [$value, [], 'attempt_id'];
        yield 'unknown state' => [$value, ['state' => 'invented']];
        yield 'missing state' => [$value, [], 'state'];
        yield 'coerced ceiling' => [$value, ['ceiling_micros' => '60']];

        $name = 'A row of the budget tables has a name that no account and no reservation can have. The previous exception says which one.';
        yield 'invalid UTF-8 tenant' => [$name, ['tenant_id' => "\xFF"]];
        yield 'reservation that is no idempotency key' => [$name, ['reservation_id' => 'r']];
        yield 'invalid price revision' => [$name, ['price_revision' => "v\0one"]];

        $amount = 'The amount of a reservation in the database does not fit its state.';
        yield 'missing amount' => [$amount, [], 'actual_micros'];
        yield 'noncommitted charge' => [$amount, ['actual_micros' => 0]];
        yield 'unknown held charge' => [$amount, ['state' => 'held_unknown', 'actual_micros' => 1]];
        yield 'unknown committed charge' => [$amount, ['state' => 'committed']];
        yield 'coerced committed charge' => [$value, ['state' => 'committed', 'actual_micros' => '0']];
        yield 'fractional committed charge' => [$value, ['state' => 'committed', 'actual_micros' => 1.0]];
        yield 'negative committed charge' => [$value, ['state' => 'committed', 'actual_micros' => -1]];
    }

    #[Test]
    #[DataProvider('impossibleNames')]
    public function theCauseSaysWhichNameIsWrong(string $column, string $rule): void
    {
        try {
            StoredBudget::entry([$column => 'x'] + self::validRow());
            self::fail($column);
        } catch (CorruptRecordException $refused) {
            self::assertStringContainsString($rule, (string) $refused->getPrevious()?->getMessage());
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function impossibleNames(): iterable
    {
        yield 'currency' => ['currency', 'The currency is'];
        yield 'reservation' => ['reservation_id', 'The reservation id is'];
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
            } catch (CorruptRecordException $refused) {
                self::assertSame(5707, $refused->getCode());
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
