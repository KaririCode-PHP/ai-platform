<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Budget;

/** Immutable identity for a trusted, tenant-scoped charge ceiling. @internal */
final readonly class Reservation
{
    private function __construct(
        public string $tenant,
        public string $id,
        public string $invocation,
        public string $currency,
        public string $priceRevision,
        public int $ceiling,
    ) {}

    /** Currency membership and the price catalog are checked by the host. */
    public static function create(string $tenant, string $id, string $invocation, string $currency, string $priceRevision, mixed $ceiling): ?self
    {
        if (!\is_int($ceiling) || $ceiling < 0 || 1 !== preg_match('/^[A-Z]{3}$/D', $currency)) {
            return null;
        }

        foreach ([$tenant, $id, $invocation, $priceRevision] as $identifier) {
            if ('' === $identifier || !mb_check_encoding($identifier, 'UTF-8') || mb_strlen($identifier, 'UTF-8') > 128) {
                return null;
            }
        }

        return new self(tenant: $tenant, id: $id, invocation: $invocation, currency: $currency, priceRevision: $priceRevision, ceiling: $ceiling);
    }

    public function matches(self $other): bool
    {
        return $this->tenant === $other->tenant && $this->id === $other->id
            && $this->invocation === $other->invocation && $this->currency === $other->currency
            && $this->priceRevision === $other->priceRevision && $this->ceiling === $other->ceiling;
    }
}
