<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\RuntimeException;

/**
 * Fixed failure; untrusted content and dependency diagnostics are not retained.
 * @api
 */
final class InvalidSemanticResponseException extends RuntimeException
{
    private function __construct()
    {
        parent::__construct(errorCode: PlatformCode::InvalidSemanticResponse, message: 'The model response violates a semantic invariant.');
    }

    public static function rejected(): self
    {
        return new self();
    }
}
