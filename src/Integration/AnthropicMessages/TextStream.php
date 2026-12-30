<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\AnthropicMessages;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidResponsePolicyException;
use KaririCode\AI\Platform\Provider\ProviderOutcome;
use KaririCode\AI\Platform\Provider\ProviderResponse;
use KaririCode\AI\Platform\Streaming\StreamBudget;
use KaririCode\AI\Platform\Streaming\StreamUsage;
use KaririCode\Serializer\Core\StrictJsonReader;
use KaririCode\Serializer\Exception\MalformedPayloadException;
use KaririCode\Serializer\ValueObject\JsonObject;

/**
 * One normalized Anthropic Messages SSE response, with sequential text blocks.
 * The host selects and authenticates the endpoint, model and version, and
 * owns byte/event bounds, cancellation, credentials, reservation and settlement.
 * @internal
 */
final class TextStream
{
    public const string REVISION = '2026-10-21';

    private TextStreamPhase $phase = TextStreamPhase::AwaitingMessage;
    private int $nextIndex = 0;
    private string $text = '';
    private ?string $stopReason = null;
    private readonly MessageUsage $observations;

    public function __construct(
        private readonly StreamBudget $budget,
        private readonly StreamUsage $usage,
        private readonly string $expectedModel,
    ) {
        if ('' === $expectedModel) {
            throw InvalidResponsePolicyException::invalid();
        }
        $this->observations = new MessageUsage();
    }

    /** @return array<string, mixed> */
    public static function payload(string $model, #[\SensitiveParameter] string $prompt, int $maxOutputTokens): array
    {
        if ('' === $model || $maxOutputTokens < 1) {
            throw InvalidResponsePolicyException::invalid();
        }

        return [
            'model' => $model,
            'max_tokens' => $maxOutputTokens,
            'messages' => [['role' => 'user', 'content' => $prompt]],
            'stream' => true,
        ];
    }

    public function accept(string $eventType, #[\SensitiveParameter] string $data, int $now): void
    {
        try {
            $this->budget->observe(\strlen($data), $now);
            $event = self::object(StrictJsonReader::read(json: $data, depth: 16));
            if ($this->phase === TextStreamPhase::Done || $eventType !== ($event->members['type'] ?? null)) {
                throw InvalidProviderResponseException::rejected();
            }
            if ('message_start' !== $eventType && (isset($event->members['id']) || isset($event->members['model']))) {
                throw InvalidProviderResponseException::rejected();
            }
            $this->consume($eventType, $event);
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
        $outcome = TextStreamPhase::Done === $this->phase && null !== $this->stopReason
            ? self::outcome($this->stopReason)
            : ProviderOutcome::Incomplete;

        return new ProviderResponse(
            provider: 'anthropic-messages',
            revision: self::REVISION,
            outcome: $outcome,
            body: ProviderOutcome::Completed === $outcome ? $this->text : '',
        );
    }

    private function consume(string $eventType, JsonObject $event): void
    {
        switch ($eventType) {
            case 'message_start':
                $this->startMessage($event);
                break;
            case 'content_block_start':
                $this->startBlock($event);
                break;
            case 'content_block_delta':
                $this->append($event);
                break;
            case 'content_block_stop':
                $this->stopBlock($event);
                break;
            case 'message_delta':
                $this->messageDelta($event);
                break;
            case 'message_stop':
                $this->stopMessage();
                break;
            case 'ping':
                break;
            default:
                // Unknown events, errors and unsupported feature variants
                // fail closed rather than being treated as text or usage.
                throw InvalidProviderResponseException::rejected();
        }
    }

    private function startMessage(JsonObject $event): void
    {
        $message = self::object($event->members['message'] ?? null);
        self::assertMessage($message);
        if (TextStreamPhase::AwaitingMessage !== $this->phase || $this->expectedModel !== $message->members['model']) {
            throw InvalidProviderResponseException::rejected();
        }
        $this->observations->observeStart(self::optionalObject($message->members['usage'] ?? null));
        $this->phase = TextStreamPhase::BetweenBlocks;
    }

    private static function assertMessage(JsonObject $value): void
    {
        $message = $value->members;
        if ('message' !== ($message['type'] ?? null) || 'assistant' !== ($message['role'] ?? null)
            || [] !== ($message['content'] ?? null) || isset($message['stop_reason']) || isset($message['stop_sequence'])
        ) {
            throw InvalidProviderResponseException::rejected();
        }
        self::assertLabels($value);
    }

    private static function assertLabels(JsonObject $message): void
    {
        foreach (['id', 'model'] as $field) {
            if (!\is_string($message->members[$field] ?? null) || '' === $message->members[$field]) {
                throw InvalidProviderResponseException::rejected();
            }
        }
    }

    private function startBlock(JsonObject $event): void
    {
        $this->requireBlock($event, TextStreamPhase::BetweenBlocks);
        $block = self::object($event->members['content_block'] ?? null)->members;
        if ('text' !== ($block['type'] ?? null) || isset($block['citations']) && [] !== $block['citations']) {
            throw InvalidProviderResponseException::rejected();
        }
        $this->text .= self::text($block['text'] ?? null);
        $this->phase = TextStreamPhase::InBlock;
    }

    private function append(JsonObject $event): void
    {
        $this->requireBlock($event, TextStreamPhase::InBlock);
        $delta = self::object($event->members['delta'] ?? null)->members;
        if ('text_delta' !== ($delta['type'] ?? null)) {
            throw InvalidProviderResponseException::rejected();
        }
        $this->text .= self::text($delta['text'] ?? null);
    }

    private function stopBlock(JsonObject $event): void
    {
        $this->requireBlock($event, TextStreamPhase::InBlock);
        if (false !== ($event->members['incomplete'] ?? false)) {
            throw InvalidProviderResponseException::rejected();
        }
        ++$this->nextIndex;
        $this->phase = TextStreamPhase::BetweenBlocks;
    }

    private function requireBlock(JsonObject $event, TextStreamPhase $phase): void
    {
        if ($phase !== $this->phase || $this->nextIndex !== ($event->members['index'] ?? null)) {
            throw InvalidProviderResponseException::rejected();
        }
    }

    private function messageDelta(JsonObject $event): void
    {
        if (TextStreamPhase::BetweenBlocks !== $this->phase && TextStreamPhase::MessageDelta !== $this->phase) {
            throw InvalidProviderResponseException::rejected();
        }
        $delta = self::object($event->members['delta'] ?? null)->members;
        $this->retainStopReason($delta['stop_reason'] ?? null);
        if (isset($delta['stop_sequence']) || isset($delta['model'])) {
            throw InvalidProviderResponseException::rejected();
        }
        $this->observations->observeDelta(self::optionalObject($event->members['usage'] ?? null));
        $this->phase = TextStreamPhase::MessageDelta;
    }

    private function retainStopReason(mixed $reason): void
    {
        if (null === $reason) {
            return;
        }
        if (!\is_string($reason) || null !== $this->stopReason && $this->stopReason !== $reason) {
            throw InvalidProviderResponseException::rejected();
        }
        self::outcome($reason);
        $this->stopReason = $reason;
    }

    private function stopMessage(): void
    {
        if (TextStreamPhase::MessageDelta !== $this->phase || null === $this->stopReason) {
            throw InvalidProviderResponseException::rejected();
        }
        $this->observations->publish($this->usage);
        $this->phase = TextStreamPhase::Done;
    }

    private function reject(): never
    {
        $this->budget->cancel();
        $this->usage->invalidate();
        $this->text = '';

        throw InvalidProviderResponseException::rejected();
    }

    private static function outcome(string $reason): ProviderOutcome
    {
        return match ($reason) {
            'end_turn' => ProviderOutcome::Completed,
            'max_tokens', 'model_context_window_exceeded' => ProviderOutcome::Incomplete,
            'refusal' => ProviderOutcome::Refused,
            default => throw InvalidProviderResponseException::rejected(),
        };
    }

    private static function optionalObject(mixed $value): ?JsonObject
    {
        return null === $value ? null : self::object($value);
    }

    private static function object(mixed $value): JsonObject
    {
        return $value instanceof JsonObject ? $value : throw InvalidProviderResponseException::rejected();
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : throw InvalidProviderResponseException::rejected();
    }
}
