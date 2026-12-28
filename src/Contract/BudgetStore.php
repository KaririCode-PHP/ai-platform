<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Contract;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;

/**
 * Transactional budget ledger port for governed inference execution (AI-003).
 * Implementations MUST commit each call in its own short transaction so callers
 * never hold database locks open across external model dispatches.
 *
 * Preconditions: the tenant was authenticated by the host.
 *
 * Thread-safety: an implementation serialises concurrent decisions on one
 * account.
 *
 * Side effects: an implementation commits the entry that it answers Apply to.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Budget\BudgetDecision;
 * use KaririCode\AI\Platform\Budget\BudgetEntry;
 * use KaririCode\AI\Platform\Budget\BudgetScope;
 * use KaririCode\AI\Platform\Budget\BudgetState;
 * use KaririCode\AI\Platform\Budget\Reservation;
 * use KaririCode\AI\Platform\Budget\ReservationKey;
 * use KaririCode\AI\Platform\Contract\BudgetStore;
 *
 * // a real store locks the account and commits each call in its own transaction
 * $store = new class implements BudgetStore {
 *     public array $states = [];
 *     public function apply(string $authenticatedTenant, BudgetEntry $next): BudgetDecision
 *     {
 *         $this->states[] = $next->state;
 *         return BudgetDecision::Apply;
 *     }
 * };
 * $reservation = Reservation::create(new BudgetScope('acme', 'USD', '2026-12'),
 *     new ReservationKey('r-1', 'invoice-summary-42', 'attempt-1'), 5_000);
 * assert($reservation !== null);
 *
 * $decision = $store->apply('acme', BudgetEntry::reserve($reservation));
 * assert($decision === BudgetDecision::Apply && $store->states === [BudgetState::Reserved]);
 * ```
 *
 * References: KC-AI-010-R06, R09; ADR-006.
 *
 * @api
 */
interface BudgetStore
{
    /** @phpstan-impure */
    public function apply(string $authenticatedTenant, #[\SensitiveParameter] BudgetEntry $next): BudgetDecision;
}
