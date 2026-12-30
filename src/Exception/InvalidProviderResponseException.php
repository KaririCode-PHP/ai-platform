<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\RuntimeException;

/**
 * Fixed failure; untrusted content and dependency diagnostics are not retained.
 * @api
 */
final class InvalidProviderResponseException extends RuntimeException
{
    private function __construct()
    {
        parent::__construct(errorCode: PlatformCode::InvalidProviderResponse, message: 'The provider response could not be admitted.');
    }

    public static function rejected(): self
    {
        return new self();
    }
}
