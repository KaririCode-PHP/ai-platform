<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Core\Name;
use KaririCode\AI\Platform\Exception\InvalidReservationException;

/**
 * Which call a reservation belongs to.
 *
 * - $id is an idempotency key. Take one that is the same when the same job runs
 *   again, for example the id of a message in a queue. Then a message that is
 *   delivered twice makes one call.
 * - $invocation is the question. All attempts to answer it share this name, and
 *   only one of them can be open.
 * - $attempt is one try. The next try has another name and another id.
 *
 * Preconditions: the id has 16 to 255 letters, digits, dots, underscores, tildes
 * or hyphens of ASCII. The other two have 1 to 128 characters of UTF-8 text
 * without a control character.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\ValueObject\ReservationKey;
 *
 * $first = new ReservationKey(id: 'question-7-attempt-1', invocation: 'question-7', attempt: 'attempt-1');
 * $second = new ReservationKey(id: 'question-7-attempt-2', invocation: 'question-7', attempt: 'attempt-2');
 *
 * assert($first->invocation === $second->invocation);   // so the second waits for the first
 * ```
 *
 * References: KC-AI-010-R09, R10; ADR-005.
 *
 * @experimental
 */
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
