<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

/** Immutable identity for a trusted, tenant-scoped charge ceiling. @internal */
final readonly class Reservation
{
    private const string IDEMPOTENCY_KEY = '/\A[A-Za-z0-9._~-]{16,255}\z/';
    private const string NAME = '/\A[^\p{Cc}]{1,128}\z/u';
    private const string CURRENCY = '/\A[A-Z]{3}\z/';

    private function __construct(
        public BudgetScope $scope,
        public ReservationKey $key,
        public int $ceiling,
    ) {}

    /**
     * Returns null for a name of another form (KC-AI-010, Names) and for a
     * ceiling that is not a count of micro-units. Whether the currency exists
     * and what the price revision means is knowledge of the application.
     */
    public static function create(BudgetScope $scope, ReservationKey $key, mixed $ceiling): ?self
    {
        if (!\is_int($ceiling) || $ceiling < 0) {
            return null;
        }
        if (1 !== preg_match(self::IDEMPOTENCY_KEY, $key->id) || 1 !== preg_match(self::CURRENCY, $scope->currency)) {
            return null;
        }
        foreach ([$scope->tenant, $key->invocation, $key->attempt, $scope->priceRevision] as $name) {
            if (1 !== preg_match(self::NAME, $name)) {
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
