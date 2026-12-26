<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Integration\AnthropicMessages;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidResponsePolicyException;
use KaririCode\AI\Platform\Integration\AnthropicMessages\TextStream;
use KaririCode\AI\Platform\Provider\ProviderOutcome;
use KaririCode\AI\Platform\Streaming\StreamBudget;
use KaririCode\AI\Platform\Streaming\StreamUsage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('fail-closed')]
final class TextStreamTest extends TestCase
{
    private const string MESSAGE = '{"type":"message_start","message":{"id":"fixture","model":"test-small","type":"message","role":"assistant","content":[],"stop_reason":null,"usage":{"input_tokens":2,"output_tokens":1,"cache_creation_input_tokens":0,"cache_read_input_tokens":0,"cache_creation":{"ephemeral_5m_input_tokens":0},"server_tool_use":{"web_search_requests":0},"output_tokens_details":{"thinking_tokens":0}}}}';
    private const string START = '{"type":"content_block_start","index":0,"content_block":{"type":"text","text":""}}';
    private const string TEXT = '{"type":"content_block_delta","index":0,"delta":{"type":"text_delta","text":"São "}}';
    private const string STOP = '{"type":"content_block_stop","index":0}';
    private const string DELTA = '{"type":"message_delta","delta":{"stop_reason":"end_turn"},"usage":{"output_tokens":3}}';
    private const string DONE = '{"type":"message_stop"}';
    private const string PING = '{"type":"ping"}';

    private static function stream(StreamUsage $usage, ?StreamBudget $budget = null): TextStream
    {
        return new TextStream(
            budget: $budget ?? new StreamBudget(maxBytes: 8192, maxEvents: 30, deadlineNanoseconds: 100),
            usage: $usage,
            expectedModel: 'test-small',
        );
    }

    /** @param list<array{string, string}> $events */
    private static function feed(TextStream $stream, array $events): void
    {
        foreach ($events as [$type, $data]) {
            $stream->accept(eventType: $type, data: $data, now: 1);
        }
    }

    /** @return list<array{string, string}> */
    private static function prefix(): array
    {
        return [
            ['message_start', self::MESSAGE],
            ['content_block_start', self::START],
            ['content_block_delta', self::TEXT],
            ['content_block_stop', self::STOP],
        ];
    }

    public function testPayloadAndCumulativeSequentialText(): void
    {
        self::assertSame([
            'model' => 'test-small',
            'max_tokens' => 32,
            'messages' => [['role' => 'user', 'content' => 'Olá']],
            'stream' => true,
        ], TextStream::payload(model: 'test-small', prompt: 'Olá', maxOutputTokens: 32));
        $usage = new StreamUsage();
        $stream = self::stream($usage);
        self::feed($stream, [['ping', self::PING], ...self::prefix(),
            ['content_block_start', '{"type":"content_block_start","index":1,"content_block":{"type":"text","text":"Lu","citations":[]}}'],
            ['ping', self::PING],
            ['content_block_delta', '{"type":"content_block_delta","index":1,"delta":{"type":"text_delta","text":"ís"}}'],
            ['content_block_stop', '{"type":"content_block_stop","index":1,"incomplete":false}'],
            ['message_delta', '{"type":"message_delta","delta":{},"usage":{"input_tokens":2,"output_tokens":2}}'],
            ['message_delta', self::DELTA],
            ['message_stop', self::DONE],
        ]);
        $response = $stream->finish(2);
        self::assertSame('anthropic-messages', $response->provider);
        self::assertSame('2026-10-21', $response->revision);
        self::assertSame(ProviderOutcome::Completed, $response->outcome);
        self::assertSame('São Luís', $response->body);
        $counts = $usage->finish();
        self::assertSame(2, $counts->inputTokens);
        self::assertSame(3, $counts->outputTokens);
    }

    /** @return iterable<array{string, int}> */
    public static function invalidPayloads(): iterable
    {
        yield ['', 32];
        yield ['test', 0];
        yield ['test', -1];
    }

    #[DataProvider('invalidPayloads')]
    public function testInvalidPayloadRefused(string $model, int $maxTokens): void
    {
        $this->expectException(InvalidResponsePolicyException::class);
        TextStream::payload(model: $model, prompt: 'x', maxOutputTokens: $maxTokens);
    }

    public function testMinimumOutputCeilingIsAccepted(): void
    {
        self::assertSame(1, TextStream::payload(model: 'test-small', prompt: 'x', maxOutputTokens: 1)['max_tokens']);
    }

    public function testCumulativeOutputMayRepeatAndBeOmittedTemporarily(): void
    {
        $usage = new StreamUsage();
        $stream = self::stream($usage);
        self::feed($stream, [...self::prefix(),
            ['message_delta', '{"type":"message_delta","delta":{},"usage":{"output_tokens":1}}'],
            ['message_delta', '{"type":"message_delta","delta":{},"usage":{"input_tokens":2}}'],
            ['message_delta', self::DELTA],
            ['message_stop', self::DONE],
        ]);
        self::assertSame(ProviderOutcome::Completed, $stream->finish(2)->outcome);
        $counts = $usage->finish();
        self::assertSame(2, $counts->inputTokens);
        self::assertSame(3, $counts->outputTokens);
    }

    public function testParserDepthBoundaryClosesOriginalHostBudgetOnRejection(): void
    {
        $budget = new StreamBudget(maxBytes: 8192, maxEvents: 30, deadlineNanoseconds: 100);
        $stream = self::stream(new StreamUsage(), $budget);
        $accepted = '{"type":"ping","metadata":' . str_repeat('[', 15) . '0' . str_repeat(']', 15) . '}';
        $rejected = '{"type":"ping","metadata":' . str_repeat('[', 16) . '0' . str_repeat(']', 16) . '}';
        $stream->accept(eventType: 'ping', data: $accepted, now: 1);
        try {
            $stream->accept(eventType: 'ping', data: $rejected, now: 2);
            self::fail('Over-depth event accepted.');
        } catch (InvalidProviderResponseException) {
            $this->expectException(InvalidProviderResponseException::class);
            $budget->observe(0, 3);
        }
    }

    public function testEmptyExpectedModelRefused(): void
    {
        $this->expectException(InvalidResponsePolicyException::class);
        new TextStream(
            budget: new StreamBudget(maxBytes: 2, maxEvents: 2, deadlineNanoseconds: 2),
            usage: new StreamUsage(),
            expectedModel: '',
        );
    }

    /** @return iterable<array{string, bool, ProviderOutcome}> */
    public static function endings(): iterable
    {
        yield ['end_turn', false, ProviderOutcome::Incomplete];
        yield ['end_turn', true, ProviderOutcome::Completed];
        yield ['max_tokens', true, ProviderOutcome::Incomplete];
        yield ['model_context_window_exceeded', true, ProviderOutcome::Incomplete];
        yield ['refusal', true, ProviderOutcome::Refused];
    }

    #[DataProvider('endings')]
    public function testOnlyCompleteUnrefusedTextExposed(string $reason, bool $done, ProviderOutcome $expected): void
    {
        $usage = new StreamUsage();
        $stream = self::stream($usage);
        self::feed($stream, [...self::prefix(), ['message_delta', str_replace('end_turn', $reason, self::DELTA)]]);
        if ($done) {
            $stream->accept(eventType: 'message_stop', data: self::DONE, now: 2);
        }
        $response = $stream->finish(3);
        self::assertSame($expected, $response->outcome);
        self::assertSame(ProviderOutcome::Completed === $expected ? 'São ' : '', $response->body);
        $report = $usage->finish();
        self::assertSame($done ? 2 : null, $report->inputTokens);
        self::assertSame($done ? 3 : null, $report->outputTokens);
    }

    public function testMissingFinalUsageDoesNotPromoteAnEarlierSnapshot(): void
    {
        $usage = new StreamUsage();
        $stream = self::stream($usage);
        self::feed($stream, [...self::prefix(),
            ['message_delta', '{"type":"message_delta","delta":{},"usage":{"output_tokens":2}}'],
            ['message_delta', '{"type":"message_delta","delta":{"stop_reason":"end_turn"}}'],
            ['message_stop', self::DONE],
        ]);
        self::assertSame(ProviderOutcome::Completed, $stream->finish(2)->outcome);
        $counts = $usage->finish();
        self::assertNull($counts->observedInputTokens);
        self::assertNull($counts->observedOutputTokens);
    }

    public function testPartialFinalUsageAndRealZeroRemainDistinct(): void
    {
        $usage = new StreamUsage();
        $stream = self::stream($usage);
        $start = str_replace('"input_tokens":2,"output_tokens":1,', '', self::MESSAGE);
        self::feed($stream, [['message_start', $start], ['message_delta', str_replace('"output_tokens":3', '"output_tokens":0', self::DELTA)], ['message_stop', self::DONE]]);
        self::assertSame('', $stream->finish(2)->body);
        $counts = $usage->finish();
        self::assertSame(0, $counts->observedOutputTokens);
        self::assertNull($counts->inputTokens);
        self::assertNull($counts->outputTokens);
    }

    public function testAuthoritativeZeroAndMaximumInteger(): void
    {
        $usage = new StreamUsage();
        $stream = self::stream($usage);
        self::feed($stream, [
            ['message_start', str_replace('"input_tokens":2,"output_tokens":1', '"input_tokens":0,"output_tokens":0', self::MESSAGE)],
            ['message_delta', str_replace('"output_tokens":3', '"output_tokens":' . PHP_INT_MAX, self::DELTA)],
            ['message_stop', self::DONE],
        ]);
        $stream->finish(2);
        $counts = $usage->finish();
        self::assertSame(0, $counts->inputTokens);
        self::assertSame(PHP_INT_MAX, $counts->outputTokens);
    }

    /** @return iterable<string, array{list<array{string, string}>, string, string}> */
    public static function invalid(): iterable
    {
        yield 'malformed JSON' => [[], 'message_start', '{'];
        yield 'JSON list' => [[], 'message_start', '[]'];
        yield 'duplicate key' => [[], 'message_start', str_replace('"id":"fixture"', '"id":"fixture","id":"other"', self::MESSAGE)];
        yield 'named event mismatch' => [[], 'ping', self::MESSAGE];
        yield 'unknown event' => [[], 'future_event', '{"type":"future_event"}'];
        yield 'provider error' => [[], 'error', '{"type":"error","error":{"type":"overloaded_error"}}'];
        yield 'premature completion' => [[], 'message_stop', self::DONE];
        yield 'premature block' => [[], 'content_block_start', self::START];
        yield 'duplicate message' => [[['message_start', self::MESSAGE]], 'message_start', self::MESSAGE];
        foreach (['"role":"assistant"' => '"role":"user"', '"id":"fixture"' => '"id":""',
            '"model":"test-small"' => '"model":"other-model"', '"type":"message"' => '"type":"tool"',
            '"content":[]' => '"content":[{}]', '"stop_reason":null' => '"stop_reason":"end_turn"',
            '"output_tokens":1' => '"output_tokens":-1', '"input_tokens":2' => '"input_tokens":"2"',
            '"cache_creation_input_tokens":0' => '"cache_creation_input_tokens":1',
            '"cache_read_input_tokens":0' => '"cache_read_input_tokens":1',
            '"ephemeral_5m_input_tokens":0' => '"ephemeral_5m_input_tokens":1',
            '"web_search_requests":0' => '"web_search_requests":1',
            '"thinking_tokens":0' => '"thinking_tokens":1',
            '"cache_creation":{"ephemeral_5m_input_tokens":0}' => '"cache_creation":[]',
        ] as $from => $to) {
            yield 'invalid start ' . $from => [[], 'message_start', str_replace($from, $to, self::MESSAGE)];
        }
        $started = [['message_start', self::MESSAGE]];
        $open = [...$started, ['content_block_start', self::START]];
        foreach (['"index":0' => '"index":1', '"type":"text"' => '"type":"tool_use"', '"text":""' => '"text":false',
        ] as $from => $to) {
            yield 'invalid block ' . $from => [$started, 'content_block_start', str_replace($from, $to, self::START)];
        }
        yield 'block citations' => [$started, 'content_block_start', str_replace('"text":""', '"text":"","citations":[{}]', self::START)];
        yield 'thinking' => [$started, 'content_block_start', str_replace('"type":"text"', '"type":"thinking"', self::START)];
        yield 'interleaved block' => [$open, 'content_block_start', self::START];
        yield 'delta before block' => [$started, 'content_block_delta', self::TEXT];
        yield 'delta index' => [$open, 'content_block_delta', str_replace('"index":0', '"index":false', self::TEXT)];
        yield 'unsupported delta' => [$open, 'content_block_delta', str_replace('text_delta', 'input_json_delta', self::TEXT)];
        yield 'invalid delta text' => [$open, 'content_block_delta', str_replace('"São "', '7', self::TEXT)];
        yield 'model drift' => [$open, 'content_block_delta', str_replace('"index":0', '"index":0,"model":"other"', self::TEXT)];
        yield 'open block message delta' => [$open, 'message_delta', self::DELTA];
        yield 'incomplete block' => [$open, 'content_block_stop', str_replace('"index":0', '"index":0,"incomplete":true', self::STOP)];
        yield 'stop without block' => [$started, 'content_block_stop', self::STOP];
        yield 'message stop before delta' => [self::prefix(), 'message_stop', self::DONE];
        yield 'message stop without reason' => [[...self::prefix(), ['message_delta', '{"type":"message_delta","delta":{}}']], 'message_stop', self::DONE];
        foreach (['tool_use', 'pause_turn', 'stop_sequence', 'unknown'] as $reason) {
            yield 'unsupported reason ' . $reason => [self::prefix(), 'message_delta', str_replace('end_turn', $reason, self::DELTA)];
        }
        yield 'changed input' => [self::prefix(), 'message_delta', str_replace('"output_tokens":3', '"input_tokens":4,"output_tokens":3', self::DELTA)];
        yield 'changed model' => [self::prefix(), 'message_delta', str_replace('"stop_reason":"end_turn"', '"stop_reason":"end_turn","model":"other"', self::DELTA)];
        yield 'stop sequence' => [self::prefix(), 'message_delta', str_replace('"stop_reason":"end_turn"', '"stop_reason":"end_turn","stop_sequence":"x"', self::DELTA)];
        yield 'decreasing cumulative output' => [[...self::prefix(), ['message_delta', str_replace('end_turn', 'max_tokens', self::DELTA)]], 'message_delta', str_replace('"output_tokens":3', '"output_tokens":2', str_replace('end_turn', 'max_tokens', self::DELTA))];
        yield 'contradictory reason' => [[...self::prefix(), ['message_delta', self::DELTA]], 'message_delta', str_replace('end_turn', 'refusal', self::DELTA)];
        yield 'block after delta' => [[...self::prefix(), ['message_delta', self::DELTA]], 'content_block_start', self::START];
        foreach (['false', '"3"', '-1', '3.0'] as $invalid) {
            yield 'bad output ' . $invalid => [self::prefix(), 'message_delta', str_replace('"output_tokens":3', '"output_tokens":' . $invalid, self::DELTA)];
        }
        yield 'non-object usage' => [self::prefix(), 'message_delta', str_replace('{"output_tokens":3}', '[]', self::DELTA)];
        yield 'non-object delta' => [self::prefix(), 'message_delta', str_replace('{"stop_reason":"end_turn"}', '[]', self::DELTA)];
        yield 'cache after report' => [[...self::prefix(), ['message_delta', self::DELTA]], 'message_delta', str_replace('"output_tokens":3', '"output_tokens":4,"cache_read_input_tokens":1', self::DELTA)];
        $done = [...self::prefix(), ['message_delta', self::DELTA], ['message_stop', self::DONE]];
        yield 'late ping' => [$done, 'ping', self::PING];
        yield 'duplicate stop' => [$done, 'message_stop', self::DONE];
    }

    /** @param list<array{string, string}> $events */
    #[DataProvider('invalid')]
    public function testRejectPermanentlyInvalidatesOriginalUsage(array $events, string $event, string $data): void
    {
        $usage = new StreamUsage();
        $stream = self::stream($usage);
        self::feed($stream, $events);
        try {
            $stream->accept(eventType: $event, data: $data, now: 2);
            self::fail('Unsupported event accepted.');
        } catch (InvalidProviderResponseException) {
            $this->expectException(InvalidProviderResponseException::class);
            $usage->finish();
        }
    }

    /** @return iterable<array{int, int, int, int}> */
    public static function bounds(): iterable
    {
        yield [1, 2, 20, 1];
        yield [100, 1, 20, 1];
        yield [100, 2, 2, 2];
    }

    #[DataProvider('bounds')]
    public function testEveryEventCountsAgainstHostBounds(int $bytes, int $events, int $deadline, int $now): void
    {
        $usage = new StreamUsage();
        $stream = self::stream($usage, new StreamBudget(maxBytes: $bytes, maxEvents: $events, deadlineNanoseconds: $deadline));
        if ($events === 1) {
            $stream->accept(eventType: 'ping', data: self::PING, now: 0);
        }
        try {
            $stream->accept(eventType: 'ping', data: self::PING, now: $now);
            self::fail('Host budget not enforced.');
        } catch (InvalidProviderResponseException) {
            $this->expectException(InvalidProviderResponseException::class);
            $usage->finish();
        }
    }

    public function testDeadlineAtExhaustionInvalidatesEvenPreviouslyCollectedUsage(): void
    {
        $usage = new StreamUsage();
        $stream = self::stream($usage);
        self::feed($stream, [...self::prefix(), ['message_delta', self::DELTA], ['message_stop', self::DONE]]);
        try {
            $stream->finish(100);
            self::fail('Expired stream completed.');
        } catch (InvalidProviderResponseException) {
            $this->expectException(InvalidProviderResponseException::class);
            $usage->finish();
        }
    }
}
