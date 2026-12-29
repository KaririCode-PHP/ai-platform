<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

/** Host-supplied account and price coordinates. Never a grant of authority. @internal */
final readonly class BudgetScope
{
    public function __construct(
        public string $tenant,
        public string $currency,
        public string $priceRevision,
    ) {}
}
