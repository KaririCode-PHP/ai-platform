<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

/** Reservation, invocation, and attempt identifiers for 1:N retry accounting. @internal */
final readonly class ReservationKey
{
    public function __construct(
        public string $id,
        public string $invocation,
        public string $attempt,
    ) {}
}
