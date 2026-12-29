<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Exception\InvalidReservationException;

/** Immutable identity for a trusted, tenant-scoped charge ceiling. @internal */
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
