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
            if (!\array_key_exists($name, $value->members)) {
                return false;
            }
            if ($field instanceof self
                ? !$field->acceptsChild($value->members[$name])
                : !$field->accepts($value->members[$name])) {
                return false;
            }
        }

        return true;
    }

    private function acceptsChild(mixed $value): bool
    {
        if (!$value instanceof JsonObject || \count($value->members) !== \count($this->fields)) {
            return false;
        }
        if (1 !== $this->depth) {
            return $this->acceptsObject($value);
        }
        foreach ($this->fields as $name => $field) {
            if (!\array_key_exists($name, $value->members) || $field instanceof self || !$field->accepts($value->members[$name])) {
                return false;
            }
        }

        return true;
    }

    /** Traverse the closed object schema without consuming one PHP call frame per level. */
    private function acceptsObject(JsonObject $value): bool
    {
        /** @var list<array{ObjectSchema,JsonObject,list<string>,int<0,max>}> $parents */
        $parents = [];
        $schema = $this;
        $names = array_keys($schema->fields);
        $index = 0;

        while (true) {
            $name = $names[$index] ?? null;
            if (null === $name) {
                if ([] === $parents) {
                    return true;
                }
                [$schema, $value, $names, $index] = array_pop($parents);
                continue;
            }
            if (!\array_key_exists($name, $value->members)) {
                return false;
            }
            ++$index;
            $field = $schema->fields[$name];
            if ($field instanceof self) {
                $child = $field->matchingObject($value->members[$name]);
                if (null === $child) {
                    return false;
                }
                $parents[] = [$schema, $value, $names, $index];
                $schema = $field;
                $value = $child;
                $names = array_keys($schema->fields);
                $index = 0;
                continue;
            }
            if (!$field->accepts($value->members[$name])) {
                return false;
            }
        }
    }

    /** Return a child only if it is an object with the required member count. */
    private function matchingObject(mixed $value): ?JsonObject
    {
        return $value instanceof JsonObject && \count($value->members) === \count($this->fields)
            ? $value
            : null;
    }
}
