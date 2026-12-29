<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\ValueObject;

use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ReservationTest extends TestCase
{
    #[Test]
    #[DataProvider('ids')]
    public function anIdempotencyKeyIsAnId(string $id): void
    {
        self::assertSame($id, self::reservation(id: $id)?->key->id);
    }

    /** @return iterable<string, array{string}> */
    public static function ids(): iterable
    {
        yield 'the shortest' => [str_repeat('k', 16)];
        yield 'the longest' => [str_repeat('k', 255)];
        yield 'every kind of character' => ['AZ-az_09.~-invoice-42'];
        yield 'a UUID' => ['0194f0c2-7a51-7c3e-9d42-5b8f1e6a2c10'];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('otherIds')]
    public function anIdOfAnotherFormIsRefused(string $id): void
    {
        self::assertNull(self::reservation(id: $id));
    }

    /** @return iterable<string, array{string}> */
    public static function otherIds(): iterable
    {
        yield 'none' => [''];
        yield 'too short' => [str_repeat('k', 15)];
        yield 'too long' => [str_repeat('k', 256)];
        yield 'a space' => ['question 7 attempt 1'];
        yield 'a slash' => ['question/7/attempt/1'];
        yield 'a letter outside of ASCII' => ['cobrança-7-attempt-1'];
        yield 'a line break at the end' => ["question-7-attempt-1\n"];
        yield 'a NUL' => ["question-7-attempt-1\0"];
    }

    #[Test]
    #[DataProvider('names')]
    public function aNameIsShortTextInAnyLanguage(string $name): void
    {
        foreach (self::named($name) as $reservation) {
            self::assertNotNull($reservation);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function names(): iterable
    {
        yield 'one character' => ['0'];
        yield '128 characters, 256 bytes' => [str_repeat('é', 128)];
        yield 'with a space' => ['Größe 42'];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('otherNames')]
    public function aNameOfAnotherFormIsRefused(string $name): void
    {
        self::assertSame([null, null, null, null], self::named($name));
    }

    /** @return iterable<string, array{string}> */
    public static function otherNames(): iterable
    {
        yield 'none' => [''];
        yield 'too long' => [str_repeat('é', 129)];
        yield 'a NUL, where one database cuts the text' => ["acme\0globex"];
        yield 'a line break at the end' => ["acme\n"];
        yield 'a control character of Unicode' => ["acme\u{85}"];
        yield 'not UTF-8' => ["acme\xFF"];
    }

    #[Test]
    #[Group('fail-closed')]
    public function aCurrencyIsThreeCapitalLetters(): void
    {
        self::assertNotNull(self::reservation(currency: 'BRL'));
        foreach (['', 'usd', 'US', 'EURO', "USD\n", 'ÜSD'] as $currency) {
            self::assertNull(self::reservation(currency: $currency));
        }
    }

    /**
     * The same name in each of the four places.
     *
     * @return list<?Reservation>
     */
    private static function named(string $name): array
    {
        return [
            self::reservation(tenant: $name),
            self::reservation(invocation: $name),
            self::reservation(attempt: $name),
            self::reservation(priceRevision: $name),
        ];
    }

    private static function reservation(
        string $id = 'question-7-attempt-1',
        string $tenant = 'acme',
        string $invocation = 'question-7',
        string $attempt = 'attempt-1',
        string $currency = 'USD',
        string $priceRevision = '2026-12',
    ): ?Reservation {
        return Reservation::create(
            scope: new BudgetScope(tenant: $tenant, currency: $currency, priceRevision: $priceRevision),
            key: new ReservationKey(id: $id, invocation: $invocation, attempt: $attempt),
            ceiling: 5_000,
        );
    }
}
