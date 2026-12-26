<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Streaming;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidResponsePolicyException;

/**
 * Token observation from a trusted adapter's final correlated usage report.
 * Absence is not consumption of zero; a token count is not a monetary charge.
 * Estimated or intermediate fragments cannot enter this terminal boundary.
 * @internal
 */
final readonly class TerminalUsage
{
    private function __construct(
        public ?int $inputTokens,
        public ?int $outputTokens,
    ) {}

    public static function unknown(): self
    {
        return new self(inputTokens: null, outputTokens: null);
    }

    /**
     * The adapter has identified the final usage block and validated its
     * correlation. Missing counts remain unknown; malformed counts are refused.
     */
    public static function fromFinalReport(mixed $inputTokens, mixed $outputTokens): self
    {
        $inputTokens = self::validatedCount($inputTokens);
        $outputTokens = self::validatedCount($outputTokens);
        if ($inputTokens === null || $outputTokens === null) {
            return self::unknown();
        }

        return new self(inputTokens: $inputTokens, outputTokens: $outputTokens);
    }

    public function isAuthoritative(): bool
    {
        return $this->inputTokens !== null;
    }

    /** Unknown usage or an unspecified ceiling does not establish compliance. */
    public function exceedsOutputCeiling(?int $ceiling): ?bool
    {
        if ($ceiling !== null && $ceiling < 0) {
            throw InvalidResponsePolicyException::invalid();
        }
        if ($this->outputTokens === null || $ceiling === null) {
            return null;
        }

        return $this->outputTokens > $ceiling;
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
