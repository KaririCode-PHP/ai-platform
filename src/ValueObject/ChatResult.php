<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Enum\ChatStatus;

/**
 * Immutable typed outcome. Only success contains validated data; expected
 * refusals and unsupported capabilities never expose a partial result.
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
 * $result = ChatResult::refused();
 *
 * // only a success carries a value, so test the status first
 * assert($result->status === ChatStatus::Refused && $result->value === null);
 * assert(ChatResult::incomplete()->value === null);
 * ```
 *
 * References: KC-AI-010-R03, R05; ADR-004.
 *
 * @api
 */
final readonly class ChatResult
{
    private function __construct(public ChatStatus $status, public ?StructuredValue $value) {}

    /** @internal Called after all four gates. */
    public static function completed(StructuredValue $value): self
    {
        return new self(ChatStatus::Succeeded, $value);
    }

    public static function unsupported(): self
    {
        return new self(ChatStatus::UnsupportedCapability, null);
    }

    public static function refused(): self
    {
        return new self(ChatStatus::Refused, null);
    }

    public static function incomplete(): self
    {
        return new self(ChatStatus::Incomplete, null);
    }
}
