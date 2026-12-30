<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Enum\ChatStatus;

/**
 * What a model answered, after every check.
 *
 * - $status says whether there is an answer, and if not, why.
 * - $value is the answer. Only a success has one: a refusal or a part of an
 *   answer never comes out as a value.
 * - $inputTokens and $outputTokens are the counts that the provider reports.
 *   They are information and settle no charge. Null means that it reports none.
 *   It never means zero.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Enum\ChatStatus;
 * use KaririCode\AI\Platform\ValueObject\ChatResult;
 *
 * $result = ChatResult::refused(inputTokens: 38, outputTokens: 5);
 *
 * // only a success carries a value, so test the status first
 * assert($result->status === ChatStatus::Refused && $result->value === null);
 * assert($result->outputTokens === 5);                     // a refusal can cost something too
 * assert(ChatResult::incomplete()->outputTokens === null); // not reported
 * ```
 *
 * References: KC-AI-010-R03, R05, R12; ADR-004.
 *
 * @experimental
 */
final readonly class ChatResult
{
    private function __construct(
        public ChatStatus $status,
        public ?StructuredValue $value = null,
        public ?int $inputTokens = null,
        public ?int $outputTokens = null,
    ) {}

    /** Only for an answer that has passed every check. Whoever writes a ChatModel vouches for that. */
    public static function completed(StructuredValue $value, ?int $inputTokens = null, ?int $outputTokens = null): self
    {
        return new self(status: ChatStatus::Succeeded, value: $value, inputTokens: $inputTokens, outputTokens: $outputTokens);
    }

    /** Nothing was sent, so there is no count. */
    public static function unsupported(): self
    {
        return new self(ChatStatus::UnsupportedCapability);
    }

    public static function refused(?int $inputTokens = null, ?int $outputTokens = null): self
    {
        return new self(status: ChatStatus::Refused, inputTokens: $inputTokens, outputTokens: $outputTokens);
    }

    public static function incomplete(?int $inputTokens = null, ?int $outputTokens = null): self
    {
        return new self(status: ChatStatus::Incomplete, inputTokens: $inputTokens, outputTokens: $outputTokens);
    }
}
