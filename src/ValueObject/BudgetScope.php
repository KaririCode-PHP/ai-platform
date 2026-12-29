<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Core\Name;
use KaririCode\AI\Platform\Exception\InvalidReservationException;

/** Host-supplied account and price coordinates. Never a grant of authority. @internal */
final readonly class BudgetScope
{
    /** @throws InvalidReservationException one of the names has another form, and the message says which one */
    public function __construct(
        public string $tenant,
        public string $currency,
        public string $priceRevision,
    ) {
        if (!Name::isValid($tenant)) {
            throw InvalidReservationException::tenant();
        }
        if (1 !== preg_match('/\A[A-Z]{3}\z/', $currency)) {
            throw InvalidReservationException::currency();
        }
        if (!Name::isValid($priceRevision)) {
            throw InvalidReservationException::priceRevision();
        }
    }
}
