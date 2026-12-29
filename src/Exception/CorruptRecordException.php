<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\RuntimeException;

/**
 * A row of the budget tables cannot be right.
 *
 * Nobody can say any more what the account has, so nothing is reserved and nothing is settled with it. Calling again
 * does not help: a person has to look at the rows of this tenant.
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
 * use KaririCode\AI\Platform\Exception\CorruptRecordException;
 * use KaririCode\AI\Platform\Exception\PlatformCode;
 *
 * assert(CorruptRecordException::severalAccounts()->errorCode === PlatformCode::CorruptRecord);
 * ```
 *
 * References: KC-AI-010-R06, R10; ADR-006.
 *
 * @experimental
 */
final class CorruptRecordException extends RuntimeException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: PlatformCode::CorruptRecord, message: $message, previous: $previous);
    }

    /** Another type, an empty text, a negative amount, or a state that nobody knows. */
    public static function unexpectedValue(): self
    {
        return new self('A column of the budget tables holds a value that this library never writes.');
    }

    public static function impossibleName(\Throwable $previous): self
    {
        return new self(message: 'A row of the budget tables has a name that no account and no reservation can have. The previous exception says which one.', previous: $previous);
    }

    /** A charge without an amount, or an amount without a charge. */
    public static function amountOfAnotherState(): self
    {
        return new self('The amount of a reservation in the database does not fit its state.');
    }

    public static function sumBelowAReservation(): self
    {
        return new self('The reserved sum of an account is smaller than one of its open reservations.');
    }

    public static function severalAccounts(): self
    {
        return new self('A tenant has more than one account.');
    }
}
