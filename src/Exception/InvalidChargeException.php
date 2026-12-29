<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * What a charge authority or a billing process states cannot be a charge. It is
 * a mistake in its code.
 *
 * When your ChargeAuthority throws it during a governed call, the ceiling stays
 * held, and the exception is the $failure of the result.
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
 * use KaririCode\AI\Platform\Exception\InvalidChargeException;
 * use KaririCode\AI\Platform\Exception\PlatformCode;
 * use KaririCode\AI\Platform\ValueObject\BudgetEntry;
 * use KaririCode\AI\Platform\ValueObject\BudgetScope;
 * use KaririCode\AI\Platform\ValueObject\Reservation;
 * use KaririCode\AI\Platform\ValueObject\ReservationKey;
 *
 * $reservation = new Reservation(new BudgetScope('acme', 'USD', '2026-12'),
 *     new ReservationKey('question-7-attempt-1', 'question-7', 'attempt-1'), 5_000);
 *
 * try {
 *     BudgetEntry::commit($reservation, 0.0012);   // dollars, and not millionths of a dollar
 * } catch (InvalidChargeException $refused) {
 *     assert($refused->errorCode === PlatformCode::InvalidCharge);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KC-AI-010-R09, R10; ADR-006.
 *
 * @experimental
 */
final class InvalidChargeException extends ConfigurationException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: PlatformCode::InvalidCharge, message: $message);
    }

    public static function amount(): self
    {
        return new self('The charge is not an integer from zero up. It counts micro-units.');
    }

    public static function stillOpen(): self
    {
        return new self('A receipt states a charge, or that nothing was charged. This entry is still open.');
    }

    public static function reference(): self
    {
        return new self('The reference of a receipt is not 1 to 255 letters, digits or characters of ". _ : / -".');
    }
}
