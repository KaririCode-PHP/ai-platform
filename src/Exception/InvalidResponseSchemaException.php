<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * A caller supplied a definition outside the closed P1 vocabulary.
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
 *     new ObjectSchema(['total' => 'number']);   // only the three P1 schema types are fields
 * } catch (InvalidResponseSchemaException $refused) {
 *     assert($refused->getCode() === PlatformCode::InvalidResponseSchema->value);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KC-AI-010-R05; ADR-004.
 *
 * @api
 */
final class InvalidResponseSchemaException extends ConfigurationException
{
    private function __construct()
    {
        parent::__construct(
            errorCode: PlatformCode::InvalidResponseSchema,
            message: 'The response schema definition is invalid or unsupported.',
        );
    }

    public static function unsupported(): self
    {
        return new self();
    }
}
