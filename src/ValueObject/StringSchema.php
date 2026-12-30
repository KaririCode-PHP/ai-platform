<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Exception\InvalidResponseSchemaException;

/**
 * A text with a shortest and a longest length. Both limits are allowed.
 *
 * A length counts code points of Unicode. A letter with an accent is one of them,
 * or two when the accent is written on its own.
 *
 * Preconditions: 0 <= minLength <= maxLength.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\ValueObject\StringSchema;
 *
 * $name = new StringSchema(minLength: 2, maxLength: 4);
 *
 * assert($name->accepts('José'));   // four code points, five bytes
 * assert(!$name->accepts('J') && !$name->accepts('Joana'));
 * ```
 *
 * References: KC-AI-010-R05; ADR-004.
 *
 * @experimental
 */
final readonly class StringSchema
{
    /** @throws InvalidResponseSchemaException when a length is negative, or the maximum is below the minimum */
    public function __construct(
        public int $minLength,
        public int $maxLength,
    ) {
        if ($minLength < 0) {
            throw InvalidResponseSchemaException::negativeLength();
        }
        if ($maxLength < $minLength) {
            throw InvalidResponseSchemaException::emptyRange();
        }
    }

    public function accepts(mixed $value): bool
    {
        if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return false;
        }

        $length = mb_strlen($value, 'UTF-8');

        return $length >= $this->minLength && $length <= $this->maxLength;
    }
}
