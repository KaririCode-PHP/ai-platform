<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Governance;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetState;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Contract\BudgetStore;
use KaririCode\AI\Platform\Contract\ChargeAuthority;

/**
 * Governed reserve -> dispatch -> settle composition kept outside BoundedChatModel (AI-003).
 *
 * - Never holds a database transaction open during the external dispatch callable.
 * - Never invokes the provider when reservation returns Denied, Conflict, or Replay.
 * - Never emits a settled result unless settlement persistence returns Apply or Replay.
 * - Fails closed to Hold (never zero) on unknown charges, invalid costs, or exceptions.
 * - Propagates storage failures during settlement so the durable reservation remains
 *   reserved for reconciliation and cannot be dispatched a second time.
 *
 * Preconditions: the tenant was authenticated by the host.
 *
 * Thread-safety: as safe as its store and its authority.
 *
 * Side effects: reserves, calls $dispatch once if the reservation applies, then
 * settles.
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
 *
 * $executor = new GovernedInferenceExecutor($store);
 * $governed = $executor->execute('acme', $reservation,
 *     static fn () => throw new RuntimeException('the provider timed out'));
 *
 * assert($governed->status === SettlementStatus::HeldUnknown);   // never released as free
 * assert($store->states === [BudgetState::Reserved, BudgetState::HeldUnknown]);
 * ```
 *
 * References: KC-AI-010-R06, R09; ADR-006.
 *
 * @api
 */
final readonly class GovernedInferenceExecutor
{
    public function __construct(private BudgetStore $store, private ?ChargeAuthority $authority = null) {}

    /**
     * @param callable(): DispatchOutcome $dispatch
     *
     * @phpstan-impure
     */
    public function execute(
        string $authenticatedTenant,
        #[\SensitiveParameter]
        Reservation $reservation,
        callable $dispatch,
    ): GovernedResult {
        $decision = $this->store->apply($authenticatedTenant, BudgetEntry::reserve($reservation));
        if (BudgetDecision::Apply !== $decision) {
            return GovernedResult::notDispatched($decision);
        }

        $outcome = $this->invoke($dispatch);

        return $this->settle($authenticatedTenant, $reservation, $outcome);
    }

    /** @param callable(): DispatchOutcome $dispatch */
    private function invoke(callable $dispatch): DispatchOutcome
    {
        try {
            return $dispatch();
        } catch (\Throwable) {
            return DispatchOutcome::uncertainCharge();
        }
    }

    private function settle(
        string $authenticatedTenant,
        #[\SensitiveParameter]
        Reservation $reservation,
        DispatchOutcome $outcome,
    ): GovernedResult {
        $entry = $this->verifiedEntry($this->entryFor($reservation, $outcome));
        $decision = $this->store->apply($authenticatedTenant, $entry);
        if (BudgetDecision::Apply !== $decision && BudgetDecision::Replay !== $decision) {
            return GovernedResult::settlementUnconfirmed($decision);
        }

        return $this->resultFor($entry, $outcome, $decision);
    }

    private function resultFor(BudgetEntry $entry, DispatchOutcome $outcome, BudgetDecision $decision): GovernedResult
    {
        if (null === $entry->actual) {
            return BudgetState::Released === $entry->state
                ? GovernedResult::released($decision)
                : GovernedResult::heldUnknown($decision);
        }

        return SettlementStatus::Committed === $outcome->target && null !== $outcome->result
            ? GovernedResult::committed($outcome->result, $entry->actual, $decision)
            : GovernedResult::committedRejected($entry->actual, $decision);
    }

    private function verifiedEntry(BudgetEntry $claim): BudgetEntry
    {
        if (!$claim->isFinal()) {
            return $claim;
        }

        try {
            $proof = $this->authority?->confirmed($claim->reservation);
        } catch (\Throwable) {
            $proof = null;
        }

        if (null === $proof || !$claim->reservation->matches($proof->reservation)
            || $claim->state !== $proof->state || $claim->actual !== $proof->actual) {
            return BudgetEntry::hold($claim->reservation);
        }

        return $proof;
    }

    private function entryFor(Reservation $reservation, DispatchOutcome $outcome): BudgetEntry
    {
        return match ($outcome->target) {
            SettlementStatus::Released => BudgetEntry::release($reservation),
            SettlementStatus::Committed, SettlementStatus::CommittedRejected => BudgetEntry::commit($reservation, $outcome->actualMicros)
                ?? BudgetEntry::hold($reservation),
            default => BudgetEntry::hold($reservation),
        };
    }
}
