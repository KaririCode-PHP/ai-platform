<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Streaming;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidResponsePolicyException;
use KaririCode\AI\Platform\Provider\ProviderOutcome;
use KaririCode\AI\Platform\Streaming\ToolProposalLimits;
use KaririCode\AI\Platform\Streaming\ToolProposalStream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolProposalStreamTest extends TestCase
{
    public function testInterleavingUsesSeparateBuffersAndCountsWholeStream(): void
    {
        $stream = new ToolProposalStream(maxBytes: 22, maxEvents: 6, proposalLimits: new ToolProposalLimits(count: 2, argumentBytes: 7), deadlineNanoseconds: 10);
        $stream->append(slot: 1, fragment: '{"b"', bytes: 5, nowNanoseconds: 0);
        $stream->append(slot: 0, fragment: '{"a"', bytes: 5, nowNanoseconds: 1);
        $stream->observe(3, 2);
        $stream->append(slot: 1, fragment: ':2}', bytes: 4, nowNanoseconds: 3);
        $stream->append(slot: 0, fragment: ':1}', bytes: 4, nowNanoseconds: 4);
        $proposals = $stream->finish(outcome: ProviderOutcome::Completed, bytes: 1, nowNanoseconds: 9);
        self::assertSame([1, 0], array_keys($proposals));
        self::assertSame(['a' => 1], $proposals[0]->members);
        self::assertSame(['b' => 2], $proposals[1]->members);
        self::assertBuffersReleased($stream);
        $this->expectException(InvalidProviderResponseException::class);
        $stream->finish(outcome: ProviderOutcome::Completed, bytes: 0, nowNanoseconds: 9);
    }

    #[DataProvider('limits')]
    public function testOneInvalidFragmentClosesAllProposals(int $maxBytes, int $maxEvents, int $slot, string $fragment, int $bytes, int $now): void
    {
        $stream = new ToolProposalStream(maxBytes: $maxBytes, maxEvents: $maxEvents, proposalLimits: new ToolProposalLimits(count: 2, argumentBytes: 2), deadlineNanoseconds: 10);
        $stream->append(slot: 0, fragment: '{}', bytes: 2, nowNanoseconds: 5);
        try {
            $stream->append(slot: $slot, fragment: $fragment, bytes: $bytes, nowNanoseconds: $now);
            self::fail('Invalid event admitted.');
        } catch (InvalidProviderResponseException) {
            $this->expectException(InvalidProviderResponseException::class);
            $stream->finish(outcome: ProviderOutcome::Completed, bytes: 0, nowNanoseconds: 9);
        }
    }

    /** @return iterable<string, array{int, int, int, string, int, int}> */
    public static function limits(): iterable
    {
        yield 'total bytes' => [3, 4, 1, '{}', 2, 5];
        yield 'total events' => [8, 1, 1, '', 0, 5];
        yield 'slot negative' => [8, 4, -1, '{}', 2, 5];
        yield 'slot upper limit' => [8, 4, 2, '{}', 2, 5];
        yield 'underreported bytes' => [8, 4, 1, '{}', 1, 5];
        yield 'per-proposal bytes' => [8, 4, 0, ' ', 1, 5];
        yield 'exact deadline' => [8, 4, 1, '{}', 2, 10];
        yield 'regressing time across slots' => [8, 4, 1, '{}', 2, 4];
    }

    public function testMalformedSecondProposalDoesNotReleaseFirst(): void
    {
        $stream = self::stream();
        $stream->append(slot: 0, fragment: '{}', bytes: 2, nowNanoseconds: 1);
        $stream->append(slot: 1, fragment: '{', bytes: 1, nowNanoseconds: 2);
        try {
            $stream->finish(outcome: ProviderOutcome::Completed, bytes: 0, nowNanoseconds: 3);
            self::fail('Partial completion admitted.');
        } catch (InvalidProviderResponseException) {
            self::assertBuffersReleased($stream);
            $this->expectException(InvalidProviderResponseException::class);
            $stream->finish(outcome: ProviderOutcome::Completed, bytes: 0, nowNanoseconds: 4);
        }
    }

    #[DataProvider('interrupted')]
    public function testInterruptedStreamReturnsNoProposals(ProviderOutcome $outcome): void
    {
        $stream = self::stream();
        $stream->append(slot: 0, fragment: '{}', bytes: 2, nowNanoseconds: 1);
        $stream->append(slot: 1, fragment: '{', bytes: 1, nowNanoseconds: 2);
        self::assertSame([], $stream->finish(outcome: $outcome, bytes: 0, nowNanoseconds: 3));
        $this->expectException(InvalidProviderResponseException::class);
        $stream->append(slot: 1, fragment: '}', bytes: 1, nowNanoseconds: 4);
    }

    /** @return iterable<array{ProviderOutcome}> */
    public static function interrupted(): iterable
    {
        yield [ProviderOutcome::Incomplete];
        yield [ProviderOutcome::Refused];
    }

    public function testTerminalEventHasNoSpecialExemption(): void
    {
        $stream = new ToolProposalStream(maxBytes: 2, maxEvents: 1, proposalLimits: new ToolProposalLimits(count: 1, argumentBytes: 2), deadlineNanoseconds: 10);
        $stream->append(slot: 0, fragment: '{}', bytes: 2, nowNanoseconds: 1);
        $this->expectException(InvalidProviderResponseException::class);
        $stream->finish(outcome: ProviderOutcome::Completed, bytes: 0, nowNanoseconds: 2);
    }

    public function testInvalidNonArgumentEventClosesStream(): void
    {
        $stream = self::stream();
        $stream->append(slot: 0, fragment: '{}', bytes: 2, nowNanoseconds: 1);
        try {
            $stream->observe(100, 2);
            self::fail('Oversized event admitted.');
        } catch (InvalidProviderResponseException) {
            self::assertBuffersReleased($stream);
            $this->expectException(InvalidProviderResponseException::class);
            $stream->finish(outcome: ProviderOutcome::Completed, bytes: 0, nowNanoseconds: 3);
        }
    }

    public function testExplicitCancellationReleasesProposalsAndIsAbsorbing(): void
    {
        $stream = self::stream();
        $stream->append(slot: 0, fragment: '{', bytes: 1, nowNanoseconds: 0);
        $stream->cancel();
        $stream->cancel();
        self::assertBuffersReleased($stream);
        $this->expectException(InvalidProviderResponseException::class);
        $stream->finish(outcome: ProviderOutcome::Completed, bytes: 0, nowNanoseconds: 0);
    }

    public function testNoProposalIsValid(): void
    {
        $stream = self::stream();
        self::assertSame([], $stream->finish(outcome: ProviderOutcome::Completed, bytes: 1, nowNanoseconds: 0));
    }

    #[DataProvider('invalidPolicy')]
    public function testInvalidPolicy(int $slots, int $arguments): void
    {
        $this->expectException(InvalidResponsePolicyException::class);
        new ToolProposalStream(maxBytes: 8, maxEvents: 4, proposalLimits: new ToolProposalLimits(count: $slots, argumentBytes: $arguments), deadlineNanoseconds: 10);
    }

    /** @return iterable<array{int, int}> */
    public static function invalidPolicy(): iterable
    {
        yield [0, 2];
        yield [2, 0];
        yield [-1, 2];
        yield [2, -1];
    }

    public function testMinimumArgumentLimitIsValidForInterruptedProposal(): void
    {
        $stream = new ToolProposalStream(maxBytes: 1, maxEvents: 2, proposalLimits: new ToolProposalLimits(count: 1, argumentBytes: 1), deadlineNanoseconds: 1);
        $stream->append(slot: 0, fragment: '{', bytes: 1, nowNanoseconds: 0);
        self::assertSame([], $stream->finish(outcome: ProviderOutcome::Incomplete, bytes: 0, nowNanoseconds: 0));
        self::assertBuffersReleased($stream);
    }

    /** Logical retention is a security invariant despite private ownership. */
    private static function assertBuffersReleased(ToolProposalStream $stream): void
    {
        $property = new \ReflectionProperty(ToolProposalStream::class, 'proposals');
        self::assertSame([], $property->getValue($stream));
    }

    private static function stream(): ToolProposalStream
    {
        return new ToolProposalStream(maxBytes: 8, maxEvents: 4, proposalLimits: new ToolProposalLimits(count: 2, argumentBytes: 2), deadlineNanoseconds: 10);
    }

    public function testEveryByteSplitPreservesUnicodeAndSlotIsolation(): void
    {
        $json = '{"city":"São Luís","symbol":"\uD83D\uDE80"}';
        $size = strlen($json);
        for ($cut = 1; $cut < $size; ++$cut) {
            $stream = new ToolProposalStream(
                maxBytes: $size + 3,
                maxEvents: 4,
                proposalLimits: new ToolProposalLimits(count: 2, argumentBytes: $size),
                deadlineNanoseconds: 4,
            );
            $stream->append(slot: 0, fragment: substr($json, 0, $cut), bytes: $cut, nowNanoseconds: 0);
            $stream->append(slot: 1, fragment: '{}', bytes: 2, nowNanoseconds: 1);
            $stream->append(slot: 0, fragment: substr($json, $cut), bytes: $size - $cut, nowNanoseconds: 2);
            $result = $stream->finish(outcome: ProviderOutcome::Completed, bytes: 1, nowNanoseconds: 3);

            self::assertSame(['city' => 'São Luís', 'symbol' => "\u{1F680}"], $result[0]->members);
            self::assertSame([], $result[1]->members);
            self::assertBuffersReleased($stream);
        }
    }
}
