<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Exception\InvalidStructuredResponseException;
use KaririCode\Serializer\ValueObject\JsonObject;

/**
 * The checked answer of a model: a tree of read-only values.
 *
 * $fields has a text, an integer or another StructuredValue under each name. It is
 * a copy, so nobody who has the decoded answer can change it.
 *
 * It is data. It gives nobody a right, names no tenant, and calls no tool.
 *
 * Preconditions: every member is an object, a text or an integer, under a name
 * that is no number.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\ValueObject\StructuredValue;
 * use KaririCode\Serializer\ValueObject\JsonObject;
 *
 * $value = StructuredValue::fromDecoded(new JsonObject([
 *     'order' => new JsonObject(['sku' => 'A-1', 'quantity' => 3]),
 * ]));
 *
 * assert($value->fields['order'] instanceof StructuredValue);
 * assert($value->fields['order']->fields['quantity'] === 3);
 * ```
 *
 * References: KC-AI-010-R03, R05; ADR-004.
 *
 * @experimental
 */
final readonly class StructuredValue
{
    /** @param array<string, self|string|int> $fields */
    private function __construct(public array $fields) {}

    /**
     * Copies a decoded object. BoundedChatModel does it after the schema has accepted the answer.
     *
     * @throws InvalidStructuredResponseException when a member is no object, text or integer, or the nesting is too deep
     */
    public static function fromDecoded(#[\SensitiveParameter] JsonObject $value): self
    {
        $fields = [];
        foreach (array_keys($value->members) as $name) {
            if (!\is_string($name)) {
                throw InvalidStructuredResponseException::notDescribable();
            }
            $fields[$name] = self::copyRootMember($value->members[$name]);
        }

        return new self($fields);
    }

    private static function copyRootMember(#[\SensitiveParameter] mixed $member): self|string|int
    {
        return match (true) {
            $member instanceof JsonObject => self::copy($member),
            \is_int($member), \is_string($member) => $member,
            default => throw InvalidStructuredResponseException::notDescribable(),
        };
    }

    private static function copy(#[\SensitiveParameter] JsonObject $value): self
    {
        $names = array_keys($value->members);
        $fields = [];
        foreach ($names as $index => $name) {
            if (!\is_string($name)) {
                throw InvalidStructuredResponseException::notDescribable();
            }
            if ($value->members[$name] instanceof JsonObject) {
                return self::copyTree(value: $value, names: $names, index: $index, fields: $fields);
            }
            $fields[$name] = self::copyScalar($value->members[$name]);
        }

        return new self($fields);
    }

    /**
     * Copies an object with other objects in it, from the first of them on. The objects around it wait in a list, so
     * that 512 levels are not 512 calls inside of each other.
     *
     * @param list<array-key> $names
     * @param int<0,max> $index
     * @param array<string,self|string|int> $fields
     */
    private static function copyTree(#[\SensitiveParameter] JsonObject $value, array $names, int $index, array $fields): self
    {
        /** @var list<array{array<array-key,mixed>,list<array-key>,int<0,max>,array<string,StructuredValue|string|int>,string}> $parents */
        $parents = [];
        $members = $value->members;

        while (true) {
            $name = $names[$index] ?? null;
            if (null === $name) {
                $copy = new self($fields);
                $parent = array_pop($parents);
                if (null === $parent) {
                    return $copy;
                }
                [$members, $names, $index, $fields, $key] = $parent;
                $fields[$key] = $copy;
                continue;
            }
            if (!\is_string($name)) {
                throw InvalidStructuredResponseException::notDescribable();
            }
            ++$index;
            if ($members[$name] instanceof JsonObject) {
                self::checkChildDepth(\count($parents));
                $parents[] = [$members, $names, $index, $fields, $name];
                $members = $members[$name]->members;
                $names = array_keys($members);
                $index = 0;
                $fields = [];
                continue;
            }
            $fields[$name] = self::copyScalar($members[$name]);
        }
    }

    private static function checkChildDepth(int $suspendedParents): void
    {
        // The root and the current object are two levels already.
        if ($suspendedParents + 2 >= ResponsePolicy::MAX_DEPTH) {
            throw InvalidStructuredResponseException::tooDeep();
        }
    }

    private static function copyScalar(#[\SensitiveParameter] mixed $member): string|int
    {
        return match (true) {
            \is_int($member), \is_string($member) => $member,
            default => throw InvalidStructuredResponseException::notDescribable(),
        };
    }
}
