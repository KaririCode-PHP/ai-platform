<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Streaming;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidResponsePolicyException;
use KaririCode\AI\Platform\Streaming\StreamBudget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StreamBudgetTest extends TestCase
{
    public function testCumulativeByteAndEventLimitsAcceptExactBoundary(): void
    {
        $budget = new StreamBudget(maxBytes: 3, maxEvents: 3, deadlineNanoseconds: 10);
        $budget->observe(1, 0);
        $budget->observe(0, 0);
        $budget->observe(2, 9);
        $budget->finish(9);
        $this->expectException(InvalidProviderResponseException::class);
        $budget->observe(0, 9);
    }

    public function testMinimumPositivePolicyAllowsAnObservationAndCompletion(): void
    {
        $budget = new StreamBudget(maxBytes: 1, maxEvents: 1, deadlineNanoseconds: 1);
        $budget->observe(1, 0);
        $budget->finish(0);
        $this->expectException(InvalidProviderResponseException::class);
        $budget->finish(0);
    }

    public function testEmptyEventsConsumeCapacity(): void
    {
        $budget = new StreamBudget(maxBytes: 1, maxEvents: 1, deadlineNanoseconds: 10);
        $budget->observe(0, 1);
        $this->expectException(InvalidProviderResponseException::class);
        $budget->observe(0, 1);
    }

    public function testBytesCannotBeReusedAcrossEvents(): void
    {
        $budget = new StreamBudget(maxBytes: 2, maxEvents: 4, deadlineNanoseconds: 10);
        $budget->observe(1, 1);
        $budget->observe(1, 2);
        try {
            $budget->observe(1, 3);
            self::fail('Cumulative limit was exceeded.');
        } catch (InvalidProviderResponseException) {
            $this->expectException(InvalidProviderResponseException::class);
            $budget->finish(4);
        }
    }

    public function testMaximumIntegerCannotOverflowCounter(): void
    {
        $budget = new StreamBudget(maxBytes: PHP_INT_MAX, maxEvents: PHP_INT_MAX, deadlineNanoseconds: 10);
        $budget->observe(PHP_INT_MAX, 1);
        $budget->observe(0, 2);
        $this->expectException(InvalidProviderResponseException::class);
        $budget->observe(1, 3);
    }

    #[DataProvider('invalidObservations')]
    public function testInvalidObservationIsAbsorbing(int $bytes, int $now): void
    {
        $budget = new StreamBudget(maxBytes: 2, maxEvents: 4, deadlineNanoseconds: 10);
        $budget->observe(1, 5);
        try {
            $budget->observe($bytes, $now);
            self::fail('Invalid observation was accepted.');
        } catch (InvalidProviderResponseException) {
            $this->expectException(InvalidProviderResponseException::class);
            $budget->observe(0, 6);
        }
    }

    /** @return iterable<string, array{int, int}> */
    public static function invalidObservations(): iterable
    {
        yield 'negative bytes' => [-1, 5];
        yield 'time regression' => [0, 4];
        yield 'negative time' => [0, -1];
        yield 'deadline' => [0, 10];
        yield 'expired' => [0, 11];
    }

    public function testCancellationPrecludesCompletion(): void
    {
        $budget = new StreamBudget(maxBytes: 1, maxEvents: 1, deadlineNanoseconds: 10);
        $budget->cancel();
        $budget->cancel();
        $this->expectException(InvalidProviderResponseException::class);
        $budget->finish(0);
    }

    public function testDuplicateCompletionRejected(): void
    {
        $budget = new StreamBudget(maxBytes: 1, maxEvents: 1, deadlineNanoseconds: 10);
        $budget->finish(0);
        $this->expectException(InvalidProviderResponseException::class);
        $budget->finish(0);
    }

    public function testCompletionAtDeadlineRejected(): void
    {
        $budget = new StreamBudget(maxBytes: 1, maxEvents: 1, deadlineNanoseconds: 10);
        $this->expectException(InvalidProviderResponseException::class);
        $budget->finish(10);
    }

    #[DataProvider('invalidPolicies')]
    public function testInvalidPolicies(int $bytes, int $events, int $deadline): void
    {
        $this->expectException(InvalidResponsePolicyException::class);
        new StreamBudget(maxBytes: $bytes, maxEvents: $events, deadlineNanoseconds: $deadline);
    }

    /** @return iterable<array{int, int, int}> */
    public static function invalidPolicies(): iterable
    {
        yield [0, 1, 1];
        yield [1, 0, 1];
        yield [1, 1, 0];
        yield [-1, 1, 1];
        yield [1, -1, 1];
        yield [1, 1, -1];
    }
}
