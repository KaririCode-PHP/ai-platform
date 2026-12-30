<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\ChatCompletions;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Provider\ProviderOutcome;
use KaririCode\AI\Platform\Provider\ProviderResponse;
use KaririCode\AI\Platform\Streaming\StreamBudget;
use KaririCode\AI\Platform\Streaming\StreamUsage;
use KaririCode\Serializer\Core\StrictJsonReader;
use KaririCode\Serializer\Exception\MalformedPayloadException;
use KaririCode\Serializer\ValueObject\JsonObject;

/**
 * One bounded text choice per request. Input is normalized SSE message data.
 * The host owns endpoint selection, request limits, credentials and settlement.
 * @internal
 */
final class TextStream
{
    private ?string $id = null;
    private ?string $model = null;
    private string $text = '';
    private bool $done = false;
    private bool $reported = false;
    private bool $refused = false;
    private ?ProviderOutcome $outcome = null;

    public function __construct(
        private readonly StreamBudget $budget,
        private readonly StreamUsage $usage,
    ) {}

    /** @return array<string, mixed> */
    public static function payload(string $model, #[\SensitiveParameter] string $prompt, bool $includeUsage): array
    {
        $payload = [
            'model' => $model,
            'messages' => [['role' => 'user', 'content' => $prompt]],
            'stream' => true,
        ];
        if ($includeUsage) {
            $payload['stream_options'] = ['include_usage' => true];
        }

        return $payload;
    }

    public function accept(#[\SensitiveParameter] string $data, int $now): void
    {
        try {
            $this->budget->observe(\strlen($data), $now);
            if ($this->done || $this->reported && '[DONE]' !== $data) {
                throw InvalidProviderResponseException::rejected();
            }
            if ('[DONE]' === $data) {
                if (null === $this->outcome) {
                    throw InvalidProviderResponseException::rejected();
                }
                $this->done = true;

                return;
            }
            $this->consume(self::object(StrictJsonReader::read(json: $data, depth: 16)));
        } catch (MalformedPayloadException|InvalidProviderResponseException) {
            $this->reject();
        }
    }

    public function finish(int $now): ProviderResponse
    {
        try {
            $this->budget->finish($now);
        } catch (InvalidProviderResponseException) {
            $this->reject();
        }
        $outcome = $this->done && null !== $this->outcome ? $this->outcome : ProviderOutcome::Incomplete;

        return new ProviderResponse(
            provider: 'chat-completions',
            revision: 'v1',
            outcome: $outcome,
            body: ProviderOutcome::Completed === $outcome ? $this->text : '',
        );
    }

    private function reject(): never
    {
        $this->budget->cancel();
        $this->usage->invalidate();
        $this->text = '';

        throw InvalidProviderResponseException::rejected();
    }

    private function consume(JsonObject $chunk): void
    {
        $fields = $chunk->members;
        $this->correlate($chunk);
        $choices = $fields['choices'] ?? null;
        if ([] === $choices && null !== $this->outcome) {
            $this->report(self::object($fields['usage'] ?? null));

            return;
        }
        if (null !== $this->outcome || isset($fields['usage']) || !\is_array($choices) || 1 !== \count($choices)) {
            throw InvalidProviderResponseException::rejected();
        }
        $this->choice(self::object($choices[0] ?? null));
    }

    private function correlate(JsonObject $chunk): void
    {
        $fields = $chunk->members;
        if (isset($fields['error']) || 'chat.completion.chunk' !== ($fields['object'] ?? null)) {
            throw InvalidProviderResponseException::rejected();
        }
        $id = self::label($fields['id'] ?? null);
        $model = self::label($fields['model'] ?? null);
        $this->id ??= $id;
        $this->model ??= $model;
        if ($this->id !== $id || $this->model !== $model) {
            throw InvalidProviderResponseException::rejected();
        }

    }

    private function choice(JsonObject $choice): void
    {
        if (0 !== ($choice->members['index'] ?? null)) {
            throw InvalidProviderResponseException::rejected();
        }
        $this->append(self::object($choice->members['delta'] ?? null));
        $this->outcome = match ($choice->members['finish_reason'] ?? null) {
            null => null,
            'stop' => $this->refused ? ProviderOutcome::Refused : ProviderOutcome::Completed,
            'length' => ProviderOutcome::Incomplete,
            'content_filter' => ProviderOutcome::Refused,
            default => throw InvalidProviderResponseException::rejected(),
        };
    }

    private function append(JsonObject $delta): void
    {
        $parts = $delta->members;
        self::assertTextDelta($delta);
        $content = $parts['content'] ?? '';
        $refusal = $parts['refusal'] ?? null;
        if (!\is_string($content) || null !== $refusal && !\is_string($refusal)) {
            throw InvalidProviderResponseException::rejected();
        }
        $this->text .= $content;
        $this->refused = $this->refused || null !== $refusal;
    }

    private static function assertTextDelta(JsonObject $delta): void
    {
        $parts = $delta->members;
        if (isset($parts['tool_calls']) || isset($parts['function_call']) || isset($parts['audio']) || 'assistant' !== ($parts['role'] ?? 'assistant')) {
            throw InvalidProviderResponseException::rejected();
        }
    }

    private function report(JsonObject $report): void
    {
        $fields = $report->members;
        if (isset($fields['total_tokens'])) {
            $this->verifyTotal($report, $fields['total_tokens']);
        }
        $this->usage->recordFinal($fields['prompt_tokens'] ?? null, $fields['completion_tokens'] ?? null);
        $this->reported = true;
    }

    private function verifyTotal(JsonObject $report, mixed $total): void
    {
        $fields = $report->members;
        if (!\is_int($total) || $total < 0) {
            throw InvalidProviderResponseException::rejected();
        }
        $input = self::boundedCount($fields['prompt_tokens'] ?? null, $total);
        $output = self::boundedCount($fields['completion_tokens'] ?? null, $total);
        if (null !== $input && null !== $output && $input !== $total - $output) {
            throw InvalidProviderResponseException::rejected();
        }
    }

    private static function boundedCount(mixed $count, int $total): ?int
    {
        if (null === $count) {
            return null;
        }
        if (!\is_int($count) || $count < 0 || $count > $total) {
            throw InvalidProviderResponseException::rejected();
        }

        return $count;
    }

    private static function label(mixed $value): string
    {
        return \is_string($value) && '' !== $value ? $value : throw InvalidProviderResponseException::rejected();
    }

    private static function object(mixed $value): JsonObject
    {
        return $value instanceof JsonObject ? $value : throw InvalidProviderResponseException::rejected();
    }
}
