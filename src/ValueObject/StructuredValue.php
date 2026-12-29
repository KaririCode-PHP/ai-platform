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
        return self::copy($value, level: 1);
    }

    private static function copy(#[\SensitiveParameter] JsonObject $value, int $level): self
    {
        if ($level > ResponsePolicy::MAX_DEPTH) {
            throw InvalidStructuredResponseException::tooDeep();
        }
        $fields = [];
        foreach (array_keys($value->members) as $name) {
            if (!\is_string($name)) {
                throw InvalidStructuredResponseException::notDescribable();
            }
            $fields[$name] = self::copyMember($value->members[$name], $level);
        }

        return new self($fields);
    }

    private static function copyMember(#[\SensitiveParameter] mixed $member, int $level): self|string|int
    {
        return match (true) {
            $member instanceof JsonObject => self::copy($member, $level + 1),
            \is_int($member), \is_string($member) => $member,
            default => throw InvalidStructuredResponseException::notDescribable(),
        };
    }
}
