<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Governance;

/**
 * Final accounting disposition of a governed inference execution (AI-003).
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
 * use KaririCode\AI\Platform\Governance\GovernedResult;
 * use KaririCode\AI\Platform\Governance\SettlementStatus;
 *
 * $governed = GovernedResult::heldUnknown();
 * $reconcile = match ($governed->status) {
 *     SettlementStatus::HeldUnknown, SettlementStatus::SettlementUnconfirmed => true,
 *     default => false,
 * };
 *
 * assert($reconcile);   // queue the reservation for billing evidence
 * ```
 *
 * References: KC-AI-010-R09; ADR-006.
 *
 * @api
 */
enum SettlementStatus
{
    case NotDispatched;
    case Committed;
    case CommittedRejected;
    case Released;
    case HeldUnknown;
    case SettlementUnconfirmed;
}
