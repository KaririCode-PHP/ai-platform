<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Contract;

use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\Reservation;

/**
 * Says what one call really cost. The application writes this class, because only
 * the application knows who can prove a cost.
 *
 * The answer is a final entry for exactly this reservation: a charge of zero or
 * more, or a release when it is proven that the provider charged nothing. The
 * answer is null as long as nobody knows. A token count, an estimate, a timeout
 * and a total for the whole day prove nothing about one call.
 *
 * When it throws, the ceiling stays held, and the exception is in the result of
 * the call. Null says "not yet", and never "something is wrong".
 *
 * Preconditions: the evidence belongs to this reservation and to no other one.
 *
 * Thread-safety: left to the implementation.
 *
 * Side effects: none. It looks something up and changes nothing.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Contract\ChargeAuthority;
 * use KaririCode\AI\Platform\ValueObject\BudgetEntry;
 * use KaririCode\AI\Platform\ValueObject\BudgetScope;
 * use KaririCode\AI\Platform\ValueObject\Reservation;
 * use KaririCode\AI\Platform\ValueObject\ReservationKey;
 *
 * // the model runs on a machine of your own, so no call costs anything
 * $authority = new class implements ChargeAuthority {
 *     public function confirmed(Reservation $reservation): ?BudgetEntry
 *     {
 *         return BudgetEntry::commit($reservation, 0);
 *     }
 * };
 * $reservation = new Reservation(new BudgetScope('acme', 'USD', '2026-12'),
 *     new ReservationKey('question-7-attempt-1', 'question-7', 'attempt-1'), 5_000);
 *
 * assert($authority->confirmed($reservation)?->actual === 0);   // a charge of zero, not a missing one
 * ```
 *
 * References: KC-AI-010-R09; ADR-006.
 *
 * @experimental
 */
interface ChargeAuthority
{
    public function confirmed(Reservation $reservation): ?BudgetEntry;
}
