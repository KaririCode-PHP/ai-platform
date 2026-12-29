<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Core;

use KaririCode\AI\Platform\ValueObject\IntegerSchema;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\StringSchema;

/**
 * Writes a schema as the JSON Schema that goes to a provider: the fields, their
 * types and their order. The limits of a field stay out of it (ADR-008).
 *
 * @internal
 */
final readonly class JsonSchema
{
    private function __construct() {}

    /** @return array<string, mixed> */
    public static function structure(ObjectSchema $schema): array
    {
        $properties = [];
        foreach ($schema->fields as $name => $field) {
            $properties[$name] = match (true) {
                $field instanceof ObjectSchema => self::structure($field),
                $field instanceof StringSchema => ['type' => 'string'],
                $field instanceof IntegerSchema => ['type' => 'integer'],
            };
        }

        return [
            'type' => 'object',
            // An empty array would become a list. An object of PHP would lose a name that begins with a zero byte.
            'properties' => [] === $properties ? new \stdClass() : $properties,
            'required' => array_keys($schema->fields),
            'additionalProperties' => false,
        ];
    }
}
