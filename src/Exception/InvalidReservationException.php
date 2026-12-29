<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * A name of a reservation or its ceiling has a form that no reservation can
 * have. It is a mistake in the calling code. Nothing was reserved or sent.
 *
 * The message says which of them is wrong, and does not repeat it.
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
 * use KaririCode\AI\Platform\Exception\InvalidReservationException;
 * use KaririCode\AI\Platform\Exception\PlatformCode;
 * use KaririCode\AI\Platform\ValueObject\ReservationKey;
 *
 * try {
 *     new ReservationKey(id: 'question-7', invocation: 'question-7', attempt: 'attempt-1');
 * } catch (InvalidReservationException $refused) {
 *     assert($refused->errorCode === PlatformCode::InvalidReservation);
 *     assert(str_contains($refused->getMessage(), 'The reservation id'));   // it needs 16 characters
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KC-AI-010-R10; ADR-005.
 *
 * @experimental
 */
final class InvalidReservationException extends ConfigurationException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: PlatformCode::InvalidReservation, message: $message);
    }

    public static function id(): self
    {
        return new self('The reservation id is not an idempotency key: 16 to 255 letters, digits, dots, underscores, tildes or hyphens.');
    }

    public static function tenant(): self
    {
        return new self('The tenant is not 1 to 128 characters of UTF-8 text without a control character.');
    }

    public static function invocation(): self
    {
        return new self('The invocation is not 1 to 128 characters of UTF-8 text without a control character.');
    }

    public static function attempt(): self
    {
        return new self('The attempt is not 1 to 128 characters of UTF-8 text without a control character.');
    }

    public static function priceRevision(): self
    {
        return new self('The price revision is not 1 to 128 characters of UTF-8 text without a control character.');
    }

    public static function currency(): self
    {
        return new self('The currency is not three capital letters.');
    }

    public static function ceiling(): self
    {
        return new self('The ceiling is not an integer from zero up. It counts micro-units.');
    }
}
