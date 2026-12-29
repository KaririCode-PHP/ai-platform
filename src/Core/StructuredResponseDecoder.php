<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Core;

use KaririCode\AI\Platform\Exception\InvalidStructuredResponseException;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\Serializer\Core\StrictJsonReader;
use KaririCode\Serializer\Exception\MalformedPayloadException;
use KaririCode\Serializer\ValueObject\JsonObject;

/**
 * Gate three only: strict input and the closed schema. Transport, terminal
 * status and semantics belong to the surrounding admission pipeline.
 *
 * @internal
 */
final readonly class StructuredResponseDecoder
{
    /**
     * @param int<1, 2147483647> $depth
     *
     * @throws InvalidStructuredResponseException when the text is no strict JSON, or does not fit the schema
     */
    public function decode(#[\SensitiveParameter] string $json, ObjectSchema $schema, int $depth): JsonObject
    {
        try {
            $value = StrictJsonReader::read(json: $json, depth: $depth);
        } catch (MalformedPayloadException) {
            throw InvalidStructuredResponseException::notStrictJson();
        }

        if (!$value instanceof JsonObject || !$schema->accepts($value)) {
            throw InvalidStructuredResponseException::outsideTheSchema();
        }

        return $value;
    }
}
