<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Exception\InvalidReservationException;

/**
 * The most that one call may cost, stated before it is made.
 *
 * $ceiling counts micro-units, one millionth of the currency unit: 5_000 are 0.005
 * dollars. It covers everything that the provider may bill for the call at the
 * prices of the scope: the input, the longest output, cached tokens and tokens of
 * reasoning. Without such an upper bound, do not make the call.
 *
 * Preconditions: the ceiling is an integer from zero up. Zero fits a model of your
 * own that costs nothing.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none. A BudgetStore sets the amount aside.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\ValueObject\BudgetScope;
 * use KaririCode\AI\Platform\ValueObject\Reservation;
 * use KaririCode\AI\Platform\ValueObject\ReservationKey;
 *
 * // at most 2,000 tokens of input at 0.15 dollars and 512 of output at 0.60 dollars for a million
 * $ceiling = (int) ceil(2_000 * 0.15 + 512 * 0.60);
 *
 * $reservation = new Reservation(
 *     scope: new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: '2026-12'),
 *     key: new ReservationKey(id: 'question-7-attempt-1', invocation: 'question-7', attempt: 'attempt-1'),
 *     ceiling: $ceiling,
 * );
 *
 * assert($reservation->ceiling === 608);   // 0.000608 dollars
 * ```
 *
 * References: KC-AI-010-R06, R10; ADR-005.
 *
 * @experimental
 */
final readonly class Reservation
{
    public int $ceiling;

    /**
     * @param mixed $ceiling an integer. For a parameter of that type, PHP would cut 1.5 to 1 in a file without strict types
     *
     * @throws InvalidReservationException the ceiling is no integer, or it is below zero
     */
    public function __construct(public BudgetScope $scope, public ReservationKey $key, mixed $ceiling)
    {
        if (!\is_int($ceiling) || $ceiling < 0) {
            throw InvalidReservationException::ceiling();
        }
        $this->ceiling = $ceiling;
    }

    /** Every name and the ceiling are the same, byte by byte. */
    public function matches(self $other): bool
    {
        return $this->scope->tenant === $other->scope->tenant
            && $this->key->id === $other->key->id
            && $this->key->invocation === $other->key->invocation
            && $this->key->attempt === $other->key->attempt
            && $this->scope->currency === $other->scope->currency
            && $this->scope->priceRevision === $other->scope->priceRevision
            && $this->ceiling === $other->ceiling;
    }
}
