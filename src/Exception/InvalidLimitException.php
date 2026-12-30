<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * A limit that is out of its range. It is a mistake in the calling code.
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
 * use KaririCode\AI\Platform\Exception\InvalidLimitException;
 * use KaririCode\AI\Platform\Exception\PlatformCode;
 *
 * assert(InvalidLimitException::unresolvedOutOfRange()->errorCode === PlatformCode::InvalidLimit);
 * ```
 *
 * References: KC-AI-010-R09; ADR-006.
 *
 * @experimental
 */
final class InvalidLimitException extends ConfigurationException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: PlatformCode::InvalidLimit, message: $message);
    }

    /** An empty list has to mean that nothing is open, so a limit of zero is no answer. */
    public static function unresolvedOutOfRange(): self
    {
        return new self('The limit is not from 1 to 1000 reservations.');
    }

    public static function skipBelowZero(): self
    {
        return new self('The number of reservations to skip is below zero.');
    }
}
