<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Streaming;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidResponsePolicyException;

/**
 * Token observation from a trusted adapter's final correlated usage report.
 * Absence is not consumption of zero; a token count is not a monetary charge.
 * Individually observed final counts are evidence, not authoritative accounting
 * counts. Estimated or intermediate fragments cannot enter this boundary.
 * @internal
 */
final readonly class TerminalUsage
{
    public ?int $inputTokens;
    public ?int $outputTokens;

    private function __construct(
        public ?int $observedInputTokens,
        public ?int $observedOutputTokens,
    ) {
        $complete = $observedInputTokens !== null && $observedOutputTokens !== null;
        $this->inputTokens = $complete ? $observedInputTokens : null;
        $this->outputTokens = $complete ? $observedOutputTokens : null;
    }

    public static function unknown(): self
    {
        return new self(observedInputTokens: null, observedOutputTokens: null);
    }

    /**
     * The adapter has identified the final usage block and validated its
     * correlation. Missing counts remain unknown; malformed counts are refused.
     */
    public static function fromFinalReport(mixed $inputTokens, mixed $outputTokens): self
    {
        return new self(
            observedInputTokens: self::validatedCount($inputTokens),
            observedOutputTokens: self::validatedCount($outputTokens),
        );
    }

    public function isAuthoritative(): bool
    {
        return $this->inputTokens !== null;
    }

    /**
     * A reported output alone establishes its own ceiling comparison, not
     * authoritative usage or monetary settlement. Missing output stays unknown.
     */
    public function exceedsOutputCeiling(?int $ceiling): ?bool
    {
        if ($ceiling !== null && $ceiling < 0) {
            throw InvalidResponsePolicyException::invalid();
        }
        if ($this->observedOutputTokens === null || $ceiling === null) {
            return null;
        }

        return $this->observedOutputTokens > $ceiling;
    }

    private static function validatedCount(mixed $count): ?int
    {
        if ($count === null) {
            return null;
        }
        if (!\is_int($count) || $count < 0) {
            throw InvalidProviderResponseException::rejected();
        }

        return $count;
    }
}
