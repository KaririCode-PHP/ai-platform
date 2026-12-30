<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\RuntimeException;

/**
 * A dependency returned malformed or schema-invalid output. Neither its
 * text nor the parser's diagnostic is retained (ADR-004, R08, Spec §8.4).
 *
 * @api
 */
final class InvalidStructuredResponseException extends RuntimeException
{
    private function __construct()
    {
        parent::__construct(
            errorCode: PlatformCode::InvalidStructuredResponse,
            message: 'The model response violates the structured response schema.',
        );
    }

    public static function rejected(): self
    {
        return new self();
    }
}
