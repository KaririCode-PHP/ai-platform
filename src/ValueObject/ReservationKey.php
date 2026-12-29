<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Core\Name;
use KaririCode\AI\Platform\Exception\InvalidReservationException;

/** Reservation, invocation, and attempt identifiers for 1:N retry accounting. @internal */
final readonly class ReservationKey
{
    /** @throws InvalidReservationException one of the names has another form, and the message says which one */
    public function __construct(
        public string $id,
        public string $invocation,
        public string $attempt,
    ) {
        if (1 !== preg_match('/\A[A-Za-z0-9._~-]{16,255}\z/', $id)) {
            throw InvalidReservationException::id();
        }
        if (!Name::isValid($invocation)) {
            throw InvalidReservationException::invocation();
        }
        if (!Name::isValid($attempt)) {
            throw InvalidReservationException::attempt();
        }
    }
}
