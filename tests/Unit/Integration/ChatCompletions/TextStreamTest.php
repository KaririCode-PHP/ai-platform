<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Integration\ChatCompletions;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Integration\ChatCompletions\TextStream;
use KaririCode\AI\Platform\Provider\ProviderOutcome;
use KaririCode\AI\Platform\Streaming\StreamBudget;
use KaririCode\AI\Platform\Streaming\StreamUsage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextStreamTest extends TestCase
{
    private const string HEAD = '{"id":"a","model":"m","object":"chat.completion.chunk","choices":';
    private const string STOP = self::HEAD . '[{"index":0,"delta":{},"finish_reason":"stop"}]}';
    private const string REPORT = self::HEAD . '[],"usage":{"prompt_tokens":1,"completion_tokens":2,"total_tokens":3}}';

    private static function stream(StreamUsage $usage): TextStream
    {
        return new TextStream(new StreamBudget(maxBytes: 4096, maxEvents: 10, deadlineNanoseconds: 10), $usage);
    }

    public function testRequestProfilesAndOneCompleteText(): void
    {
        $expected = ['model' => 'm', 'messages' => [['role' => 'user', 'content' => 'hi']], 'stream' => true];
        self::assertSame($expected, TextStream::payload(model: 'm', prompt: 'hi', includeUsage: false));
        $expected['stream_options'] = ['include_usage' => true];
        self::assertSame($expected, TextStream::payload(model: 'm', prompt: 'hi', includeUsage: true));
        $usage = new StreamUsage();
        $stream = self::stream($usage);
        foreach (['São ', 'Luís'] as $text) {
            $stream->accept(self::HEAD . '[{"index":0,"delta":{"role":"assistant","audio":null,"refusal":null,"content":"' . $text . '"}}]}', 1);
        }
        $stream->accept(self::STOP, 2);
        $stream->accept(self::REPORT, 3);
        $stream->accept('[DONE]', 4);
        $reply = $stream->finish(5);
        self::assertSame('chat-completions', $reply->provider);
        self::assertSame('v1', $reply->revision);
        self::assertSame(ProviderOutcome::Completed, $reply->outcome);
        self::assertSame('São Luís', $reply->body);
        $counts = $usage->finish();
        self::assertSame(1, $counts->inputTokens);
        self::assertSame(2, $counts->outputTokens);
        $this->expectException(InvalidProviderResponseException::class);
        $stream->finish(6);
    }

    /** @return iterable<array{string, bool, ProviderOutcome}> */
    public static function endings(): iterable
    {
        yield [self::STOP, false, ProviderOutcome::Incomplete];
        yield [str_replace('stop', 'length', self::STOP), true, ProviderOutcome::Incomplete];
        yield [str_replace('stop', 'content_filter', self::STOP), true, ProviderOutcome::Refused];
        yield [str_replace('{}', '{"refusal":"no"}', self::STOP), true, ProviderOutcome::Refused];
    }

    #[DataProvider('endings')]
    public function testNoPartialText(string $last, bool $done, ProviderOutcome $expected): void
    {
        $stream = self::stream(new StreamUsage());
        $stream->accept(self::HEAD . '[{"index":0,"delta":{"content":"private"}}]}', 0);
        $stream->accept($last, 1);
        if ($done) {
            $stream->accept('[DONE]', 2);
        }
        $reply = $stream->finish(3);
        self::assertSame($expected, $reply->outcome);
        self::assertSame('', $reply->body);
    }

    /** @return iterable<array{list<string>, string}> */
    public static function invalid(): iterable
    {
        foreach (['{', '[]', '[DONE]', self::REPORT, self::HEAD . 'null}', self::HEAD . '[null]}', self::HEAD . '[{},{}]}'] as $bad) {
            yield [[], $bad];
        }
        foreach (['"id":"a"' => '"id":""', '"model":"m"' => '"model":1', '"index":0' => '"index":1', 'stop' => 'unknown', 'chat.completion.chunk' => 'other', '"delta":{}' => '"delta":null', '"id"' => '"error":{},"id"'] as $from => $to) {
            yield [[], str_replace($from, $to, self::STOP)];
        }
        foreach (['{"role":"user"}', '{"content":1}', '{"function_call":{}}', '{"tool_calls":[]}',
            '{"audio":{"id":"a"}}', '{"audio":{}}', '{"audio":false}', '{"refusal":false}',
            '{"refusal":1}', '{"refusal":[]}', '{"refusal":{}}'] as $bad) {
            yield [[], str_replace('{}', $bad, self::STOP)];
        }
        foreach (['"a"' => '"b"', '"m"' => '"n"', '":3' => '":4', '":2' => '":5', '":1' => '":true'] as $from => $to) {
            yield [[self::STOP], str_replace($from, $to, self::REPORT)];
        }
        foreach (['-1', 'false'] as $bad) {
            yield [[self::STOP], self::HEAD . '[],"usage":{"total_tokens":' . $bad . '}}'];
        }
        yield [[self::STOP, '[DONE]'], '[DONE]'];
        yield [[self::STOP], self::HEAD . '[],"usage":{"prompt_tokens":4,"total_tokens":3}}'];
        yield [[self::STOP], self::HEAD . '[],"usage":{"completion_tokens":4,"total_tokens":3}}'];
        yield [[], self::withMetadata(16)];
        yield [[self::STOP], self::STOP];
        yield [[self::STOP, self::REPORT], self::REPORT];
        yield [[self::STOP, '[DONE]'], self::REPORT];
    }

    private static function withMetadata(int $levels): string
    {
        $metadata = str_repeat('[', $levels) . '0' . str_repeat(']', $levels);

        return '{"metadata":' . $metadata . ',' . substr(self::STOP, 1);
    }

    public function testRootAndFifteenNestedArraysFitTheDepthLimit(): void
    {
        $stream = self::stream(new StreamUsage());
        $stream->accept(self::withMetadata(15), 1);
        $stream->accept('[DONE]', 2);
        self::assertSame(ProviderOutcome::Completed, $stream->finish(3)->outcome);
    }

    public function testTotalDoesNotSupplyTheMissingTokenCount(): void
    {
        $usage = new StreamUsage();
        $stream = self::stream($usage);
        $stream->accept(self::STOP, 1);
        $stream->accept(self::HEAD . '[],"usage":{"completion_tokens":2,"total_tokens":3}}', 2);
        $stream->accept('[DONE]', 3);
        self::assertSame(ProviderOutcome::Completed, $stream->finish(4)->outcome);
        $report = $usage->finish();
        self::assertNull($report->observedInputTokens);
        self::assertSame(2, $report->observedOutputTokens);
        self::assertNull($report->inputTokens);
        self::assertNull($report->outputTokens);
    }

    public function testRefusalSurvivesLaterPlainTextAndStop(): void
    {
        $stream = self::stream(new StreamUsage());
        $stream->accept(self::HEAD . '[{"index":0,"delta":{"refusal":"no"}}]}', 1);
        $stream->accept(self::HEAD . '[{"index":0,"delta":{"content":"private"}}]}', 2);
        $stream->accept(self::STOP, 3);
        $stream->accept('[DONE]', 4);
        $response = $stream->finish(5);
        self::assertSame(ProviderOutcome::Refused, $response->outcome);
        self::assertSame('', $response->body);
    }

    public function testDuplicateFinalReportInvalidatesTheOriginalCollector(): void
    {
        $usage = new StreamUsage();
        $stream = self::stream($usage);
        $stream->accept(self::STOP, 0);
        $stream->accept(self::REPORT, 1);
        try {
            $stream->accept(self::REPORT, 2);
            self::fail('Duplicate report accepted.');
        } catch (InvalidProviderResponseException) {
            $this->expectException(InvalidProviderResponseException::class);
            $usage->finish();
        }
    }

    public function testMalformedFinalReportCannotBeReplacedThroughTheCollector(): void
    {
        $usage = new StreamUsage();
        $stream = self::stream($usage);
        $stream->accept(self::STOP, 0);
        try {
            $stream->accept(str_replace('":3', '":4', self::REPORT), 1);
            self::fail('Malformed report accepted.');
        } catch (InvalidProviderResponseException) {
            $this->expectException(InvalidProviderResponseException::class);
            $usage->recordFinal(1, 2);
        }
    }

    /** @param list<string> $before */
    #[DataProvider('invalid')]
    public function testRejectionClosesTheStream(array $before, string $bad): void
    {
        $stream = self::stream(new StreamUsage());
        foreach ($before as $chunk) {
            $stream->accept($chunk, 0);
        }
        try {
            $stream->accept($bad, 1);
            self::fail('Invalid chunk accepted.');
        } catch (InvalidProviderResponseException) {
            $this->expectException(InvalidProviderResponseException::class);
            $stream->finish(2);
        }
    }
}
