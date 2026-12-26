<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Streaming;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidResponsePolicyException;
use KaririCode\AI\Platform\Provider\ProviderOutcome;
use KaririCode\AI\Platform\Streaming\ToolArgumentBuffer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolArgumentBufferTest extends TestCase
{
    public function testExactByteLimitAndSplitUtf8AreAcceptedWithoutExecuting(): void
    {
        $text = '{"name":"é"}';
        $buffer = new ToolArgumentBuffer(maxBytes: strlen($text), deadlineNanoseconds: 100);
        foreach (str_split($text) as $byte) {
            $buffer->append($byte, 99);
        }

        $value = $buffer->finish(ProviderOutcome::Completed, 99);
        self::assertNotNull($value);
        self::assertSame(['name' => 'é'], $value->members);
        $this->expectException(InvalidProviderResponseException::class);
        $buffer->finish(ProviderOutcome::Completed, 99);
    }

    public function testOverLimitCannotBeResumed(): void
    {
        $buffer = new ToolArgumentBuffer(maxBytes: 2, deadlineNanoseconds: 100);
        $buffer->append('{', 1);
        try {
            $buffer->append('}x', 2);
            self::fail('A fragment above the ceiling was accepted.');
        } catch (InvalidProviderResponseException) {
            $this->expectException(InvalidProviderResponseException::class);
            $buffer->append('}', 3);
        }
    }

    #[DataProvider('invalidPayloads')]
    public function testMalformedOrNonObjectCompletionIsRejected(string $text): void
    {
        $buffer = new ToolArgumentBuffer(maxBytes: 128, deadlineNanoseconds: 100);
        $buffer->append($text, 1);
        try {
            $buffer->finish(ProviderOutcome::Completed, 2);
            self::fail('Untrusted invalid arguments were accepted.');
        } catch (InvalidProviderResponseException $failure) {
            self::assertNull($failure->getPrevious());
            self::assertSame('[AIP_5702] The provider response could not be admitted.', $failure->getMessage());
        }
        $this->expectException(InvalidProviderResponseException::class);
        $buffer->finish(ProviderOutcome::Completed, 3);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidPayloads(): iterable
    {
        yield 'partial' => ['{"arg":'];
        yield 'duplicate' => ['{"arg":1,"arg":2}'];
        yield 'escaped duplicate' => ['{"arg":1,"\\u0061rg":2}'];
        yield 'malformed Unicode' => ['{"arg":"\\ud800"}'];
        yield 'array' => ['[]'];
        yield 'scalar' => ['1'];
        yield 'null' => ['null'];
    }

    #[DataProvider('nonCompletedOutcomes')]
    public function testNonCompletedOutcomesDiscardEvenCompleteJson(ProviderOutcome $outcome): void
    {
        $buffer = new ToolArgumentBuffer(maxBytes: 2, deadlineNanoseconds: 100);
        $buffer->append('{}', 1);
        self::assertNull($buffer->finish($outcome, 2));
        $this->expectException(InvalidProviderResponseException::class);
        $buffer->finish(ProviderOutcome::Completed, 3);
    }

    /** @return iterable<array{ProviderOutcome}> */
    public static function nonCompletedOutcomes(): iterable
    {
        yield [ProviderOutcome::Refused];
        yield [ProviderOutcome::Incomplete];
    }

    #[DataProvider('invalidTimes')]
    public function testInvalidTimeDiscardsWithoutCompletion(int $now): void
    {
        $buffer = new ToolArgumentBuffer(maxBytes: 2, deadlineNanoseconds: 100);
        $buffer->append('{}', 0);
        try {
            $buffer->finish(ProviderOutcome::Completed, $now);
            self::fail('An invalid timestamp was accepted.');
        } catch (InvalidProviderResponseException) {
            $this->expectException(InvalidProviderResponseException::class);
            $buffer->finish(ProviderOutcome::Completed, 99);
        }
    }

    /** @return iterable<array{int}> */
    public static function invalidTimes(): iterable
    {
        yield [-1];
        yield [100];
        yield [101];
    }

    public function testClockRegressionClosesTheBuffer(): void
    {
        $buffer = new ToolArgumentBuffer(maxBytes: 2, deadlineNanoseconds: 100);
        $buffer->append('{', 50);
        try {
            $buffer->append('}', 49);
            self::fail('An earlier timestamp was accepted.');
        } catch (InvalidProviderResponseException) {
            $this->expectException(InvalidProviderResponseException::class);
            $buffer->finish(ProviderOutcome::Completed, 51);
        }
    }

    public function testCancellationMakesValidDataUnavailable(): void
    {
        $buffer = new ToolArgumentBuffer(maxBytes: 2, deadlineNanoseconds: 100);
        $buffer->append('{}', 1);
        $buffer->discard();
        $buffer->discard();
        $this->expectException(InvalidProviderResponseException::class);
        $buffer->finish(ProviderOutcome::Completed, 2);
    }

    public function testMinimumPositiveHostBoundsPermitOneByteBeforeDeadline(): void
    {
        $buffer = new ToolArgumentBuffer(maxBytes: 1, deadlineNanoseconds: 1);
        $buffer->append('{', 0);
        self::assertNull($buffer->finish(ProviderOutcome::Incomplete, 0));
    }

    #[DataProvider('invalidPolicies')]
    public function testInvalidHostPolicy(int $bytes, int $deadline): void
    {
        $this->expectException(InvalidResponsePolicyException::class);
        new ToolArgumentBuffer(maxBytes: $bytes, deadlineNanoseconds: $deadline);
    }

    /** @return iterable<array{int, int}> */
    public static function invalidPolicies(): iterable
    {
        yield [0, 100];
        yield [-1, 100];
        yield [1, 0];
        yield [1, -1];
    }
}
