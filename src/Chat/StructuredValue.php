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
        return self::copy($value);
    }

    /** Depth-first post-order traversal: one suspended parent per open object. */
    private static function copy(#[\SensitiveParameter] JsonObject $value): self
    {
        /** @var list<array{array<array-key,mixed>,list<array-key>,int<0,max>,array<string,StructuredValue|string|int>,string}> $parents */
        $parents = [];
        $members = $value->members;
        $names = array_keys($members);
        $index = 0;
        $fields = [];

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
                throw InvalidStructuredResponseException::rejected();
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
        // The current object occupies one level before a child is opened.
        if ($suspendedParents + 1 >= ResponsePolicy::MAX_DEPTH) {
            throw InvalidStructuredResponseException::rejected();
        }
    }

    private static function copyScalar(#[\SensitiveParameter] mixed $member): string|int
    {
        return match (true) {
            \is_int($member), \is_string($member) => $member,
            default => throw InvalidStructuredResponseException::rejected(),
        };
    }
}
