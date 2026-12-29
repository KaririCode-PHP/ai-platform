<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Enum;

/**
 * What is known about the cost of one reservation.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Enum\BudgetState;
 *
 * // what a reservation takes of its account, with a ceiling of 5,000 and a charge of 1,200
 * $takes = static fn(BudgetState $state): int => match ($state) {
 *     BudgetState::Reserved, BudgetState::HeldUnknown => 5_000,
 *     BudgetState::Committed => 1_200,
 *     BudgetState::Released => 0,
 * };
 *
 * assert($takes(BudgetState::HeldUnknown) === 5_000);   // an unknown cost takes all of it
 * ```
 *
 * References: KC-AI-010-R09; ADR-006.
 *
 * @experimental
 */
enum BudgetState: string
{
    /** The ceiling is set aside, and the call may be running. */
    case Reserved = 'reserved';

    /** The call is over, and nobody knows what it cost. The ceiling stays set aside. */
    case HeldUnknown = 'held_unknown';

    /** The charge is booked. That is final. */
    case Committed = 'committed';

    /** The provider charged nothing, and the ceiling is free again. That is final. */
    case Released = 'released';
}
