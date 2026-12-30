<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Streaming;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Streaming\StreamUsage;
use PHPUnit\Framework\TestCase;

final class StreamUsageTest extends TestCase
{
    public function testMissingReportClosesWithoutInventingZero(): void
    {
        $stream = new StreamUsage();
        $usage = $stream->finish();
        self::assertNull($usage->inputTokens);
        self::assertNull($usage->outputTokens);
        $this->expectException(InvalidProviderResponseException::class);
        $stream->recordFinal(0, 0);
    }

    public function testOneReportCanBeConsumedOnlyOnce(): void
    {
        $stream = new StreamUsage();
        $stream->recordFinal(0, 7);
        $usage = $stream->finish();
        self::assertSame(0, $usage->inputTokens);
        self::assertSame(7, $usage->outputTokens);
        $this->expectException(InvalidProviderResponseException::class);
        $stream->finish();
    }

    public function testPartialOverrunSurvivesClosure(): void
    {
        $stream = new StreamUsage();
        $stream->recordFinal(null, 9);
        $usage = $stream->finish();
        self::assertFalse($usage->isAuthoritative());
        self::assertTrue($usage->exceedsOutputCeiling(8));
    }

    public function testDuplicateInvalidatesTheEntireReport(): void
    {
        foreach ([[0, 7], [1, 8], [null, null]] as [$input, $output]) {
            $stream = new StreamUsage();
            $stream->recordFinal($input, $output);
            try {
                $stream->recordFinal(0, 7);
                self::fail('Duplicate report accepted.');
            } catch (InvalidProviderResponseException) {
                $this->assertClosed($stream);
            }
        }
    }

    public function testMalformedReportCannotBeReplaced(): void
    {
        $stream = new StreamUsage();
        try {
            $stream->recordFinal('0', 7);
            self::fail('Malformed report accepted.');
        } catch (InvalidProviderResponseException) {
            $this->assertClosed($stream);
        }
    }

    private function assertClosed(StreamUsage $stream): void
    {
        try {
            $stream->finish();
            self::fail('Invalid stream returned usage.');
        } catch (InvalidProviderResponseException) {
            $this->addToAssertionCount(1);
        }
    }
}
