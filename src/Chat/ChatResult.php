<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Chat;

/**
 * Immutable typed outcome. Only success contains validated data; expected
 * refusals and unsupported capabilities never expose a partial result.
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
