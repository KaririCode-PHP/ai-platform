<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Contract;

use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\Reservation;

/**
 * Trusted host lookup independent of the dispatch callable.
 *
 * Return a final entry derived from authenticated provider evidence bound to
 * this exact reservation. Never reuse a receipt across attempts. Return null
 * for usage reports, calculated estimates or missing billing confirmation.
 *
 * Preconditions: the reservation was applied, and the evidence is bound to it
 * alone.
 *
 * Thread-safety: left to the implementation.
 *
 * Side effects: a lookup only; it changes no account.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Budget\BudgetDecision;
 * use KaririCode\AI\Platform\Budget\BudgetEntry;
 * use KaririCode\AI\Platform\Budget\BudgetScope;
 * use KaririCode\AI\Platform\Budget\Reservation;
 * use KaririCode\AI\Platform\Budget\ReservationKey;
 * use KaririCode\AI\Platform\Contract\BudgetStore;
 * use KaririCode\AI\Platform\Contract\ChargeAuthority;
 * use KaririCode\AI\Platform\Governance\DispatchOutcome;
 * use KaririCode\AI\Platform\Governance\GovernedInferenceExecutor;
 * use KaririCode\AI\Platform\Governance\SettlementStatus;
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
 * $authority = new class implements ChargeAuthority {
 *     public function confirmed(Reservation $reservation): ?BudgetEntry
 *     {
 *         return BudgetEntry::commit($reservation, 1_200);   // read from the billing record
 *     }
 * };
 *
 * $governed = (new GovernedInferenceExecutor($store, $authority))->execute('acme', $reservation,
 *     static fn (): DispatchOutcome => DispatchOutcome::rejectedWithKnownCharge(1_200));
 * assert($governed->status === SettlementStatus::CommittedRejected);
 * ```
 *
 * References: KC-AI-010-R09; ADR-006.
 *
 * @api
 */
interface ChargeAuthority
{
    public function confirmed(Reservation $reservation): ?BudgetEntry;
}
