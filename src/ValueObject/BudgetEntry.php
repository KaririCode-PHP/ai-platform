<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Enum\BudgetState;
use KaririCode\AI\Platform\Exception\InvalidChargeException;

/**
 * What an account says about one reservation: its state, and the charge when there
 * is one.
 *
 * - A ChargeAuthority states what it knows with commit() or release(). Both are
 *   final.
 * - A BudgetStore writes reserve() and hold() before that.
 * - $actual is the charge in micro-units, one millionth of the currency unit. Null
 *   means that no charge is known. It never means zero.
 *
 * An entry is a statement and no proof. Making one changes no account: a store
 * books it when a ChargeAuthority confirms it.
 *
 * Preconditions: a charge is an integer from zero up. It can be above the ceiling.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\ValueObject\BudgetEntry;
 * use KaririCode\AI\Platform\ValueObject\BudgetScope;
 * use KaririCode\AI\Platform\ValueObject\Reservation;
 * use KaririCode\AI\Platform\ValueObject\ReservationKey;
 *
 * $reservation = new Reservation(new BudgetScope('acme', 'USD', '2026-12'),
 *     new ReservationKey('question-7-attempt-1', 'question-7', 'attempt-1'), 5_000);
 *
 * $charged = BudgetEntry::commit($reservation, 5_400);   // 0.0054 dollars
 * $nothing = BudgetEntry::release($reservation);         // proven, and not only likely
 *
 * assert($charged->isFinal() && $charged->exceedsCeiling());
 * assert($nothing->isFinal() && $nothing->actual === null);
 * assert(!BudgetEntry::hold($reservation)->isFinal());   // the cost is not known yet
 * ```
 *
 * References: KC-AI-010-R09, R10; ADR-006.
 *
 * @experimental
 */
final readonly class BudgetEntry
{
    private function __construct(
        public Reservation $reservation,
        public BudgetState $state,
        public ?int $actual,
    ) {}

    /** The ceiling is set aside, and the call may be running. */
    public static function reserve(Reservation $reservation): self
    {
        return new self(reservation: $reservation, state: BudgetState::Reserved, actual: null);
    }

    /** The call is over, and its cost is not known. */
    public static function hold(Reservation $reservation): self
    {
        return new self(reservation: $reservation, state: BudgetState::HeldUnknown, actual: null);
    }

    /** The provider charged nothing. A timeout or an error does not prove that. */
    public static function release(Reservation $reservation): self
    {
        return new self(reservation: $reservation, state: BudgetState::Released, actual: null);
    }

    /**
     * The provider charged this amount. Zero is an amount too.
     *
     * @param mixed $actual an integer. For a parameter of that type, PHP would cut 1.5 to 1 in a file without strict types
     *
     * @throws InvalidChargeException the amount is no integer, or it is below zero
     */
    public static function commit(Reservation $reservation, mixed $actual): self
    {
        if (!\is_int($actual) || $actual < 0) {
            throw InvalidChargeException::amount();
        }

        return new self(reservation: $reservation, state: BudgetState::Committed, actual: $actual);
    }

    public function isFinal(): bool
    {
        return BudgetState::Committed === $this->state || BudgetState::Released === $this->state;
    }

    public function exceedsCeiling(): bool
    {
        return null !== $this->actual && $this->actual > $this->reservation->ceiling;
    }
}
