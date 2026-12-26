<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Development;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Provider\ProviderOutcome;
use KaririCode\AI\Platform\Provider\ProviderResponse;
use KaririCode\AI\Platform\Streaming\StreamBudget;
use KaririCode\AI\Platform\Streaming\StreamUsage;
use KaririCode\Serializer\Core\StrictJsonReader;
use KaririCode\Serializer\ValueObject\JsonObject;
use KaririCode\ServiceClient\ValueObject\ServiceRequest;

/** Single text choice. The host owns endpoint selection, credentials and reservation. */
final class ChatCompletionsStream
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

    public static function request(
        string $service,
        string $model,
        #[\SensitiveParameter]
        string $prompt,
        bool $includeUsage,
    ): ServiceRequest {
        $payload = [
            'model' => $model,
            'messages' => [['role' => 'user', 'content' => $prompt]],
            'stream' => true,
        ];
        if ($includeUsage) {
            $payload['stream_options'] = ['include_usage' => true];
        }

        return ServiceRequest::ssePost(service: $service, path: '/v1/chat/completions', payload: $payload);
    }

    public function accept(#[\SensitiveParameter] string $data, int $now): void
    {
        try {
            $this->budget->observe(strlen($data), $now);
            self::requireValid(!$this->done);
            if ('[DONE]' === $data) {
                self::requireValid(null !== $this->outcome);
                $this->done = true;

                return;
            }
            $chunk = StrictJsonReader::read(json: $data, depth: 16);
            self::requireValid($chunk instanceof JsonObject);
            $this->consume($chunk);
        } catch (\Throwable $failure) {
            $this->budget->cancel();
            $this->text = '';

            throw $failure;
        }
    }

    public function finish(int $now): ProviderResponse
    {
        $this->budget->finish($now);
        $outcome = $this->done ? $this->outcome : ProviderOutcome::Incomplete;

        return new ProviderResponse(
            provider: 'chat-completions',
            revision: 'v1',
            outcome: $outcome ?? ProviderOutcome::Incomplete,
            body: ProviderOutcome::Completed === $outcome ? $this->text : '',
        );
    }

    private function consume(JsonObject $chunk): void
    {
        $fields = $chunk->members;
        self::requireValid(!$this->reported && !isset($fields['error']) && 'chat.completion.chunk' === ($fields['object'] ?? null));
        foreach (['id', 'model'] as $key) {
            self::requireValid(is_string($fields[$key] ?? null) && '' !== $fields[$key]);
        }
        $this->id ??= $fields['id'];
        $this->model ??= $fields['model'];
        self::requireValid($this->id === $fields['id'] && $this->model === $fields['model']);
        $choices = $fields['choices'] ?? null;
        $usage = $fields['usage'] ?? null;
        if ([] === $choices) {
            self::requireValid(null !== $this->outcome && $usage instanceof JsonObject);
            $input = $usage->members['prompt_tokens'] ?? null;
            $output = $usage->members['completion_tokens'] ?? null;
            $total = $usage->members['total_tokens'] ?? null;
            if (null !== $total) {
                self::requireValid(is_int($total) && $total >= 0);
                self::requireValid(null === $input || (is_int($input) && $input >= 0 && $input <= $total));
                self::requireValid(null === $output || (is_int($output) && $output >= 0 && $output <= $total));
                self::requireValid(null === $input || null === $output || $input === $total - $output);
            }
            $this->usage->recordFinal($input, $output);
            $this->reported = true;

            return;
        }
        self::requireValid(null === $this->outcome && null === $usage && is_array($choices) && 1 === count($choices));
        self::requireValid($choices[0] instanceof JsonObject);
        $choice = $choices[0]->members;
        $delta = $choice['delta'] ?? null;
        self::requireValid(0 === ($choice['index'] ?? null) && $delta instanceof JsonObject);
        $parts = $delta->members;
        self::requireValid(!isset($parts['tool_calls']) && !isset($parts['function_call']));
        self::requireValid('assistant' === ($parts['role'] ?? 'assistant'));
        $content = $parts['content'] ?? '';
        self::requireValid(is_string($content));
        $this->text .= $content;
        $this->refused = $this->refused || isset($parts['refusal']);
        $this->outcome = match ($choice['finish_reason'] ?? null) {
            null => null,
            'stop' => $this->refused ? ProviderOutcome::Refused : ProviderOutcome::Completed,
            'length' => ProviderOutcome::Incomplete,
            'content_filter' => ProviderOutcome::Refused,
            default => throw InvalidProviderResponseException::rejected(),
        };
    }

    private static function requireValid(bool $valid): void
    {
        if (!$valid) {
            throw InvalidProviderResponseException::rejected();
        }
    }
}
