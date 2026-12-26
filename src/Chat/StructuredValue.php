<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Chat;

use KaririCode\AI\Platform\Exception\InvalidStructuredResponseException;
use KaririCode\AI\Platform\Provider\ResponsePolicy;
use KaririCode\Serializer\ValueObject\JsonObject;

/**
 * A closed, immutable data tree. Copies member values to prevent caller
 * references or a mutable arbitrary object from escaping into the result.
 * Contains data, not authority or a tool invocation.
 * @api
 */
final readonly class StructuredValue
{
    /** @param array<string, self|string|int> $fields */
    private function __construct(public array $fields) {}

    /** @internal Produced by the strict schema gate. */
    public static function fromDecoded(#[\SensitiveParameter] JsonObject $value): self
    {
        return self::copy($value, ResponsePolicy::MAX_DEPTH);
    }

    private static function copy(#[\SensitiveParameter] JsonObject $value, int $remaining): self
    {
        if ($remaining < 1) {
            throw InvalidStructuredResponseException::rejected();
        }
        $fields = [];
        foreach (array_keys($value->members) as $name) {
            if (!\is_string($name)) {
                throw InvalidStructuredResponseException::rejected();
            }
            $fields[$name] = self::copyMember($value->members[$name], $remaining);
        }

        return new self($fields);
    }

    private static function copyMember(#[\SensitiveParameter] mixed $member, int $remaining): self|string|int
    {
        return match (true) {
            $member instanceof JsonObject => self::copy($member, $remaining - 1),
            \is_int($member), \is_string($member) => $member,
            default => throw InvalidStructuredResponseException::rejected(),
        };
    }
}
