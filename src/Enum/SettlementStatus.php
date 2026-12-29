<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Enum;

/**
 * How a governed call ended for the account of its tenant.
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
 * use KaririCode\AI\Platform\Enum\SettlementStatus;
 *
 * // these two still need somebody who confirms the cost
 * $open = static fn (SettlementStatus $status): bool => match ($status) {
 *     SettlementStatus::HeldUnknown, SettlementStatus::SettlementUnconfirmed => true,
 *     default => false,
 * };
 *
 * assert($open(SettlementStatus::HeldUnknown) && !$open(SettlementStatus::Released));
 * ```
 *
 * References: KC-AI-010-R09; ADR-006.
 *
 * @experimental
 */
enum SettlementStatus
{
    /** The store did not admit the reservation, so no model was called. */
    case NotDispatched;

    /** The charge is booked, and the answer is here. */
    case Committed;

    /** The charge is booked, and there is no usable answer. */
    case CommittedRejected;

    /** The provider charged nothing, and the ceiling is free again. */
    case Released;

    /** Nobody has confirmed the cost. The ceiling is held, and an answer is withheld. */
    case HeldUnknown;

    /** The store failed or refused after the call, or a receipt could not be read. Nothing is freed, and an answer is withheld. */
    case SettlementUnconfirmed;
}
