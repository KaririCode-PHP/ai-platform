<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Schema;

use KaririCode\AI\Platform\Exception\InvalidResponseSchemaException;

/**
 * Required string field with inclusive Unicode code-point bounds.
 *
 * @api
 */
final readonly class StringSchema
{
    public function __construct(
        public int $minLength,
        public int $maxLength,
    ) {
        if ($minLength < 0 || $maxLength < $minLength) {
            throw InvalidResponseSchemaException::unsupported();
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
