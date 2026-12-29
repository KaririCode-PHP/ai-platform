<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\Exception\ConfigurationException;

/**
 * A response schema that the application cannot use. It is a mistake in the code that built the schema.
 *
 * Preconditions: none.
 *
 * Thread-safety: belongs to the request that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Exception\InvalidResponseSchemaException;
 * use KaririCode\AI\Platform\Exception\PlatformCode;
 * use KaririCode\AI\Platform\ValueObject\ObjectSchema;
 *
 * try {
 *     new ObjectSchema(['total' => 'number']);   // a type of PHP is not a schema
 * } catch (InvalidResponseSchemaException $refused) {
 *     assert($refused->getCode() === PlatformCode::InvalidResponseSchema->value);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KC-AI-010-R05; ADR-004.
 *
 * @experimental
 */
final class InvalidResponseSchemaException extends ConfigurationException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: PlatformCode::InvalidResponseSchema, message: $message);
    }

    public static function unnamedField(): self
    {
        return new self('The name of a field is empty, a number or not UTF-8 text.');
    }

    public static function unknownFieldType(): self
    {
        return new self('A field is neither an ObjectSchema nor a StringSchema nor an IntegerSchema.');
    }

    public static function emptyRange(): self
    {
        return new self('The smallest value of a field is above its largest one.');
    }

    public static function negativeLength(): self
    {
        return new self('The smallest length of a text is negative.');
    }

    public static function tooDeep(): self
    {
        return new self('The response schema has more than ' . ResponsePolicy::MAX_DEPTH . ' levels.');
    }

    /** No answer that fits this schema would pass the first gate, so the model is not called. */
    public static function deeperThanThePolicy(): self
    {
        return new self('The response schema is deeper than the response policy admits.');
    }
}
