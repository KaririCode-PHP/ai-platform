<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Schema;

use KaririCode\AI\Platform\Exception\InvalidResponseSchemaException;

/**
 * Native integer only. Decimal or exponent tokens decoded as floats never
 * satisfy this schema, even when a JSON Schema oracle treats them as integral.
 *
 * @api
 */
final readonly class IntegerSchema
{
    public function __construct(
        public int $minimum,
        public int $maximum,
    ) {
        if ($maximum < $minimum) {
            throw InvalidResponseSchemaException::unsupported();
        }
    }

    public function accepts(mixed $value): bool
    {
        return \is_int($value) && $value >= $this->minimum && $value <= $this->maximum;
    }
}
