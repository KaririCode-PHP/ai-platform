<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Exception\InvalidResponseSchemaException;

/**
 * Native integer only. Decimal or exponent tokens decoded as floats never
 * satisfy this schema, even when a JSON Schema oracle treats them as integral.
 *
 * Preconditions: minimum <= maximum.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\ValueObject\IntegerSchema;
 *
 * $quantity = new IntegerSchema(minimum: 1, maximum: 99);
 *
 * assert($quantity->accepts(3));
 * assert(!$quantity->accepts(3.0) && !$quantity->accepts('3') && !$quantity->accepts(100));
 * ```
 *
 * References: KC-AI-010-R05; ADR-004.
 *
 * @api
 */
final readonly class IntegerSchema
{
    /** @throws InvalidResponseSchemaException when the maximum is below the minimum */
    public function __construct(
        public int $minimum,
        public int $maximum,
    ) {
        if ($maximum < $minimum) {
            throw InvalidResponseSchemaException::emptyRange();
        }
    }

    public function accepts(mixed $value): bool
    {
        return \is_int($value) && $value >= $this->minimum && $value <= $this->maximum;
    }
}
