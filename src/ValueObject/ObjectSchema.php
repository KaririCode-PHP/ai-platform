<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Exception\InvalidResponseSchemaException;
use KaririCode\Serializer\ValueObject\JsonObject;

/**
 * An object with named fields. An answer that fits has every field and no other
 * one.
 *
 * A field is one of the three schema types of this library. A class of your own is
 * refused, so nothing can let an answer through that the schema forbids.
 *
 * Preconditions: every field has a name that is UTF-8 text and no number. Objects
 * are nested in at most 512 levels, like an answer.
 *
 * Thread-safety: immutable, so safe to share. The fields are copied one by one, so
 * a reference to them changes nothing.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\ValueObject\IntegerSchema;
 * use KaririCode\AI\Platform\ValueObject\ObjectSchema;
 * use KaririCode\AI\Platform\ValueObject\StringSchema;
 * use KaririCode\Serializer\ValueObject\JsonObject;
 *
 * $order = new ObjectSchema([
 *     'sku' => new StringSchema(1, 20),
 *     'quantity' => new IntegerSchema(1, 99),
 * ]);
 *
 * assert($order->accepts(new JsonObject(['sku' => 'A-1', 'quantity' => 3])));
 * assert(!$order->accepts(new JsonObject(['sku' => 'A-1'])));   // every field is required
 * assert(!$order->accepts(new JsonObject(['sku' => 'A-1', 'quantity' => 3, 'free' => 1])));
 * ```
 *
 * References: KC-AI-010-R05; ADR-004.
 *
 * @experimental
 */
final readonly class ObjectSchema
{
    /** @var array<string, self|StringSchema|IntegerSchema> */
    public array $fields;
    /** @var int<1, 512> */
    private int $depth;

    /**
     * @param array<array-key, mixed> $fields the schema of each field, by its name
     *
     * @throws InvalidResponseSchemaException when a field has no name or no known type, or the nesting is too deep
     */
    public function __construct(array $fields)
    {
        $copy = [];
        $depth = 1;
        foreach ($fields as $name => $field) {
            if (!\is_string($name) || '' === $name || !mb_check_encoding($name, 'UTF-8')) {
                throw InvalidResponseSchemaException::unnamedField();
            }
            if (!$field instanceof self && !$field instanceof StringSchema && !$field instanceof IntegerSchema) {
                throw InvalidResponseSchemaException::unknownFieldType();
            }
            $copy[$name] = $field;
            if ($field instanceof self) {
                $depth = max($depth, $field->depth + 1);
            }
        }
        if ($depth > ResponsePolicy::MAX_DEPTH) {
            throw InvalidResponseSchemaException::tooDeep();
        }

        $this->fields = $copy;
        $this->depth = $depth;
    }

    /**
     * How many levels of objects an answer that fits has. A schema without another object in it has one.
     *
     * @return int<1, 512>
     */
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
        /** @var list<array{ObjectSchema,mixed}> $pending */
        $pending = [[$this, $value]];
        while ([] !== $pending) {
            $frame = array_pop($pending);
            $schema = $frame[0];
            $object = $schema->matchingObject($frame[1]);
            if (null === $object) {
                return false;
            }
            foreach ($schema->fields as $name => $field) {
                // A child is either scheduled or checked immediately, never both.
                if ($field instanceof self) {
                    $pending[] = [$field, $object->members[$name] ?? null];
                } elseif (!$field->accepts($object->members[$name] ?? null)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Return a child only if it is an object with the required member count. */
    private function matchingObject(mixed $value): ?JsonObject
    {
        return $value instanceof JsonObject && \count($value->members) === \count($this->fields)
            ? $value
            : null;
    }
}
