<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\Exception\ConfigurationException;

/**
 * A response policy that cannot protect the application. It is a mistake of the set-up.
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
 * @experimental
 */
final class InvalidResponsePolicyException extends ConfigurationException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: PlatformCode::InvalidResponsePolicy, message: $message);
    }

    public static function unnamedProvider(): self
    {
        return new self('The response policy names no provider or no revision.');
    }

    public static function bytesOutOfRange(): self
    {
        return new self('maxBytes is not from 1 to ' . ResponsePolicy::MAX_BYTES . '.');
    }

    public static function depthOutOfRange(): self
    {
        return new self('maxDepth is not from 1 to ' . ResponsePolicy::MAX_DEPTH . '.');
    }
}
