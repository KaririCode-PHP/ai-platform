<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\AnthropicMessages;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Streaming\StreamUsage;
use KaririCode\Serializer\ValueObject\JsonObject;

/**
 * Correlated, cumulative observations for one non-cached text request.
 * No intermediate output count is promoted to terminal accounting.
 * @internal
 */
final class MessageUsage
{
    private ?int $input = null;
    private ?int $lastOutput = null;
    private ?int $finalInput = null;
    private ?int $finalOutput = null;
    private bool $finalReport = false;

    public function observeStart(?JsonObject $usage): void
    {
        $this->merge($usage);
    }

    public function observeDelta(?JsonObject $usage): void
    {
        $this->merge($usage);
        $this->finalReport = null !== $usage;
        $this->finalOutput = self::count($usage?->members['output_tokens'] ?? null);
        // Start input is stable in this bounded profile. If a terminal output
        // count never arrives, do not promote start-only input to final evidence.
        $this->finalInput = null !== $this->finalOutput
            ? $this->input
            : self::count($usage?->members['input_tokens'] ?? null);
    }

    public function publish(StreamUsage $collector): void
    {
        if ($this->finalReport) {
            $collector->recordFinal($this->finalInput, $this->finalOutput);
        }
    }

    private function merge(?JsonObject $usage): void
    {
        if (null === $usage) {
            return;
        }
        self::assertPlainTextAccounting($usage);
        $this->retainInput(self::count($usage->members['input_tokens'] ?? null));
        $this->retainOutput(self::count($usage->members['output_tokens'] ?? null));
    }

    private function retainInput(?int $input): void
    {
        if (null !== $input && null !== $this->input && $this->input !== $input) {
            throw InvalidProviderResponseException::rejected();
        }
        $this->input ??= $input;
    }

    private function retainOutput(?int $output): void
    {
        if (null !== $output && null !== $this->lastOutput && $this->lastOutput > $output) {
            throw InvalidProviderResponseException::rejected();
        }
        $this->lastOutput = $output ?? $this->lastOutput;
    }

    private static function assertPlainTextAccounting(JsonObject $usage): void
    {
        // Prompt-cache tokens are separate from uncached input tokens.
        // This profile requests no caching, thinking or server tools.
        foreach (['cache_creation_input_tokens', 'cache_read_input_tokens'] as $field) {
            if (0 !== (self::count($usage->members[$field] ?? null) ?? 0)) {
                throw InvalidProviderResponseException::rejected();
            }
        }
        foreach (['cache_creation', 'server_tool_use', 'output_tokens_details'] as $field) {
            self::assertZeroCounters($usage->members[$field] ?? null);
        }
    }

    private static function assertZeroCounters(mixed $counters): void
    {
        if (null === $counters) {
            return;
        }
        if (!$counters instanceof JsonObject) {
            throw InvalidProviderResponseException::rejected();
        }
        foreach ($counters->members as $count) {
            if (0 !== $count) {
                throw InvalidProviderResponseException::rejected();
            }
        }
    }

    private static function count(mixed $value): ?int
    {
        if (null === $value) {
            return null;
        }
        if (!\is_int($value) || $value < 0) {
            throw InvalidProviderResponseException::rejected();
        }

        return $value;
    }
}
