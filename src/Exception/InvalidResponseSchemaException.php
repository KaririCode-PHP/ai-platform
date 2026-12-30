<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * A caller supplied a definition outside the closed P1 vocabulary.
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
