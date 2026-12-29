<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Enum\BudgetState;
use KaririCode\AI\Platform\Exception\InvalidChargeException;

/** Candidate or stored row. Settlement evidence is verified by the host. @internal */
final readonly class BudgetEntry
{
    private function __construct(
        public Reservation $reservation,
        public BudgetState $state,
        public ?int $actual,
    ) {}

    public static function reserve(Reservation $reservation): self
    {
        return new self(reservation: $reservation, state: BudgetState::Reserved, actual: null);
    }

    public static function hold(Reservation $reservation): self
    {
        return new self(reservation: $reservation, state: BudgetState::HeldUnknown, actual: null);
    }

    /** Only after confirmed absence of a charge or authorized reconciliation. */
    public static function release(Reservation $reservation): self
    {
        return new self(reservation: $reservation, state: BudgetState::Released, actual: null);
    }

    /**
     * Only authoritative charges, including real zero and amounts above the ceiling.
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
