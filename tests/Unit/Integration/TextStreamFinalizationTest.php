<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Integration;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Integration\AnthropicMessages\TextStream as AnthropicStream;
use KaririCode\AI\Platform\Integration\ChatCompletions\TextStream as CompletionsStream;
use KaririCode\AI\Platform\Provider\ProviderOutcome;
use KaririCode\AI\Platform\Streaming\StreamBudget;
use KaririCode\AI\Platform\Streaming\StreamUsage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('fail-closed')]
final class TextStreamFinalizationTest extends TestCase
{
    /** @return iterable<array{bool, int, bool, bool}> */
    public static function rejectedFinalizations(): iterable
    {
        foreach ([false, true] as $anthropic) {
            yield [$anthropic, 10, false, false];
            yield [$anthropic, 11, false, false];
            yield [$anthropic, 0, false, false];
            yield [$anthropic, 2, true, false];
            yield [$anthropic, 3, false, true];
        }
    }

    #[DataProvider('rejectedFinalizations')]
    public function testRejectedFinalizationRevokesPreviouslyReportedUsage(
        bool $anthropic,
        int $now,
        bool $cancelled,
        bool $alreadyFinished,
    ): void {
        $budget = new StreamBudget(maxBytes: 4096, maxEvents: 10, deadlineNanoseconds: 10);
        $usage = new StreamUsage();
        $stream = self::complete($anthropic, $budget, $usage);
        if ($cancelled) {
            $budget->cancel();
        }
        if ($alreadyFinished) {
            self::assertSame(ProviderOutcome::Completed, $stream->finish(2)->outcome);
        }
        try {
            $stream->finish($now);
            self::fail('Invalid finalization completed.');
        } catch (InvalidProviderResponseException) {
            // No authoritative usage may escape a rejected stream; settlement
            // requires reconciliation, not a replacement or guessed report.
            $this->expectException(InvalidProviderResponseException::class);
            $usage->finish();
        }
    }

    /** @return iterable<array{bool}> */
    public static function adapters(): iterable
    {
        yield [false];
        yield [true];
    }

    #[DataProvider('adapters')]
    public function testValidFinalizationPreservesRealReportedUsage(bool $anthropic): void
    {
        $budget = new StreamBudget(maxBytes: 4096, maxEvents: 10, deadlineNanoseconds: 10);
        $usage = new StreamUsage();
        $stream = self::complete($anthropic, $budget, $usage);
        $response = $stream->finish(9);
        self::assertSame(ProviderOutcome::Completed, $response->outcome);
        self::assertSame('hello', $response->body);
        $counts = $usage->finish();
        self::assertTrue($counts->isAuthoritative());
        self::assertSame(0, $counts->inputTokens);
        self::assertSame(3, $counts->outputTokens);
    }

    private static function complete(bool $anthropic, StreamBudget $budget, StreamUsage $usage): AnthropicStream|CompletionsStream
    {
        if ($anthropic) {
            $stream = new AnthropicStream(budget: $budget, usage: $usage, expectedModel: 'm');
            foreach ([
                'message_start' => '{"type":"message_start","message":{"id":"a","model":"m","type":"message","role":"assistant","content":[],"usage":{"input_tokens":0,"output_tokens":0}}}',
                'content_block_start' => '{"type":"content_block_start","index":0,"content_block":{"type":"text","text":"hello"}}',
                'content_block_stop' => '{"type":"content_block_stop","index":0}',
                'message_delta' => '{"type":"message_delta","delta":{"stop_reason":"end_turn"},"usage":{"output_tokens":3}}',
                'message_stop' => '{"type":"message_stop"}',
            ] as $type => $data) {
                $stream->accept(eventType: $type, data: $data, now: 1);
            }

            return $stream;
        }
        $stream = new CompletionsStream($budget, $usage);
        foreach ([
            '{"id":"a","model":"m","object":"chat.completion.chunk","choices":[{"index":0,"delta":{"content":"hello"},"finish_reason":"stop"}]}',
            '{"id":"a","model":"m","object":"chat.completion.chunk","choices":[],"usage":{"prompt_tokens":0,"completion_tokens":3,"total_tokens":3}}',
            '[DONE]',
        ] as $data) {
            $stream->accept($data, 1);
        }

        return $stream;
    }
}
