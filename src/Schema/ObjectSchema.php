<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Schema;

use KaririCode\AI\Platform\Exception\InvalidResponseSchemaException;
use KaririCode\Serializer\ValueObject\JsonObject;

/**
 * A closed object; every field is required. Only the final P1 schema types
 * are accepted, so caller-supplied validators cannot relax the gate.
 *
 * Thread-safety: immutable; fields are copied individually to remove aliases.
 *
 * @api
 */
final readonly class ObjectSchema
{
    /** @var array<string, self|StringSchema|IntegerSchema> */
    private array $fields;
    private int $depth;

    /** @param array<array-key, mixed> $fields Validated and copied at construction. */
    public function __construct(array $fields)
    {
        $copy = [];
        $depth = 1;
        foreach ($fields as $name => $field) {
            if (!\is_string($name) || '' === $name || !mb_check_encoding($name, 'UTF-8')) {
                throw InvalidResponseSchemaException::unsupported();
            }
            if (!$field instanceof self && !$field instanceof StringSchema && !$field instanceof IntegerSchema) {
                throw InvalidResponseSchemaException::unsupported();
            }
            $copy[$name] = $field;
            if ($field instanceof self) {
                $depth = max($depth, $field->depth + 1);
            }
        }

        $this->fields = $copy;
        $this->depth = $depth;
    }

    /** Minimum JSON container depth required by this closed schema. */
    public function depth(): int
    {
        return $this->depth;
    }

    public function accepts(mixed $value): bool
    {
        if (!$value instanceof JsonObject || \count($value->members) !== \count($this->fields)) {
            return false;
        }

        foreach ($this->fields as $name => $field) {
            if (!\array_key_exists($name, $value->members) || !$field->accepts($value->members[$name])) {
                return false;
            }
        }

        return true;
    }
}
