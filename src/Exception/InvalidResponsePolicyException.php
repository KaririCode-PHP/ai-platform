<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * Fixed failure; untrusted content and dependency diagnostics are not retained.
 * @api
 */
final class InvalidResponsePolicyException extends ConfigurationException
{
    private function __construct()
    {
        parent::__construct(errorCode: PlatformCode::InvalidResponsePolicy, message: 'The response policy is invalid.');
    }

    public static function invalid(): self
    {
        return new self();
    }
}
