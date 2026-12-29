<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * Fixed failure; untrusted content and dependency diagnostics are not retained.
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
 * use KaririCode\AI\Platform\Exception\InvalidResponsePolicyException;
 * use KaririCode\AI\Platform\Exception\PlatformCode;
 * use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
 *
 * try {
 *     new ResponsePolicy('local', '2026-01', maxBytes: 2_000_000, maxDepth: 8);   // above one MiB
 * } catch (InvalidResponsePolicyException $refused) {
 *     assert($refused->getCode() === PlatformCode::InvalidResponsePolicy->value);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KC-AI-010-R08; ADR-004.
 *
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
