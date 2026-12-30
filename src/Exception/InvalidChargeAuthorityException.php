<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * A charge authority that could never confirm a receipt. It is a mistake of the set-up.
 *
 * Without this refusal every signature would look forged, every ceiling would stay held, and nobody would be told why.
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
 * use KaririCode\AI\Platform\Exception\InvalidChargeAuthorityException;
 * use KaririCode\AI\Platform\Exception\PlatformCode;
 *
 * assert(InvalidChargeAuthorityException::keyOfAnotherLength()->errorCode === PlatformCode::InvalidChargeAuthority);
 * ```
 *
 * References: KC-AI-010-R09; ADR-006.
 *
 * @experimental
 */
final class InvalidChargeAuthorityException extends ConfigurationException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: PlatformCode::InvalidChargeAuthority, message: $message);
    }

    public static function unnamedSource(): self
    {
        return new self('The name of the source is not 1 to 255 letters, digits or characters of ". _ : / -".');
    }

    public static function keyOfAnotherLength(): self
    {
        return new self('The public key is not the 32 raw bytes of an Ed25519 key.');
    }

    public static function withoutSodium(): self
    {
        return new self('The PHP extension sodium is missing, so no signature can be checked.');
    }
}
