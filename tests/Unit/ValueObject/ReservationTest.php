<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\ValueObject;

use KaririCode\AI\Platform\Exception\InvalidReservationException;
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
        self::assertSame($id, (new ReservationKey(id: $id, invocation: 'question-7', attempt: 'attempt-1'))->id);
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
        $this->expectException(InvalidReservationException::class);
        $this->expectExceptionMessage('[AIP_5716] The reservation id is not an idempotency key: 16 to 255 letters, digits, dots, underscores, tildes or hyphens.');

        new ReservationKey(id: $id, invocation: 'question-7', attempt: 'attempt-1');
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
        $scope = new BudgetScope(tenant: $name, currency: 'USD', priceRevision: $name);
        $key = new ReservationKey(id: 'question-7-attempt-1', invocation: $name, attempt: $name);

        self::assertSame([$name, $name, $name, $name], [$scope->tenant, $scope->priceRevision, $key->invocation, $key->attempt]);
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
    public function aNameOfAnotherFormIsRefusedAndTheFailureSaysWhichOne(string $name): void
    {
        $places = [
            'tenant' => static fn(): object => new BudgetScope(tenant: $name, currency: 'USD', priceRevision: '2026-12'),
            'price revision' => static fn(): object => new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: $name),
            'invocation' => static fn(): object => new ReservationKey(id: 'question-7-attempt-1', invocation: $name, attempt: 'attempt-1'),
            'attempt' => static fn(): object => new ReservationKey(id: 'question-7-attempt-1', invocation: 'question-7', attempt: $name),
        ];

        foreach ($places as $place => $build) {
            try {
                $build();
                self::fail($place);
            } catch (InvalidReservationException $refused) {
                self::assertSame("[AIP_5716] The {$place} is not 1 to 128 characters of UTF-8 text without a control character.", $refused->getMessage());
            }
        }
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
    #[DataProvider('otherCurrencies')]
    public function aCurrencyIsThreeCapitalLetters(string $currency): void
    {
        $this->expectException(InvalidReservationException::class);
        $this->expectExceptionMessage('[AIP_5716] The currency is not three capital letters.');

        new BudgetScope(tenant: 'acme', currency: $currency, priceRevision: '2026-12');
    }

    /** @return iterable<string, array{string}> */
    public static function otherCurrencies(): iterable
    {
        yield 'none' => [''];
        yield 'small letters' => ['usd'];
        yield 'two' => ['US'];
        yield 'four' => ['EURO'];
        yield 'a line break at the end' => ["USD\n"];
        yield 'a letter outside of ASCII' => ['ÜSD'];
    }

    /** For an int, PHP would cut 1.5 to 1 in a file without strict types. */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('otherAmounts')]
    public function aCeilingIsAWholeNumberOfMicroUnits(mixed $ceiling): void
    {
        $this->expectException(InvalidReservationException::class);
        $this->expectExceptionMessage('[AIP_5716] The ceiling is not an integer from zero up. It counts micro-units.');

        new Reservation(scope: new BudgetScope('acme', 'USD', '2026-12'), key: new ReservationKey('question-7-attempt-1', 'question-7', 'attempt-1'), ceiling: $ceiling);
    }

    /** @return iterable<string, array{mixed}> */
    public static function otherAmounts(): iterable
    {
        yield 'below zero' => [-1];
        yield 'a fraction' => [0.001];
        yield 'a whole number that is no integer' => [1.0];
        yield 'a text' => ['0'];
        yield 'nothing' => [null];
        yield 'true or false' => [false];
    }

    /** A model of your own can cost nothing. */
    #[Test]
    public function aCeilingCanBeZero(): void
    {
        self::assertSame(0, (new Reservation(new BudgetScope('acme', 'USD', '2026-12'), new ReservationKey('question-7-attempt-1', 'question-7', 'attempt-1'), 0))->ceiling);
    }
}
