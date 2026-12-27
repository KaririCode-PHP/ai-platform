<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Budget;

/** Immutable identity for a trusted, tenant-scoped charge ceiling. @internal */
final readonly class Reservation
{
    private function __construct(
        public BudgetScope $scope,
        public ReservationKey $key,
        public int $ceiling,
    ) {}

    /** Currency membership and the price catalog are checked by the host. */
    public static function create(BudgetScope $scope, ReservationKey $key, mixed $ceiling): ?self
    {
        if (!\is_int($ceiling) || $ceiling < 0 || 1 !== preg_match('/^[A-Z]{3}$/D', $scope->currency)) {
            return null;
        }

        foreach ([$scope->tenant, $key->id, $key->invocation, $key->attempt, $scope->priceRevision] as $identifier) {
            if ('' === $identifier || str_contains($identifier, "\0") || !mb_check_encoding($identifier, 'UTF-8') || mb_strlen($identifier, 'UTF-8') > 128) {
                return null;
            }
        }

        return new self(scope: $scope, key: $key, ceiling: $ceiling);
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
