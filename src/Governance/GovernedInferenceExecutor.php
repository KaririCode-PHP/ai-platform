<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Governance;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetState;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Contract\BudgetStore;

/**
 * Governed reserve -> dispatch -> settle composition kept outside BoundedChatModel (AI-003).
 *
 * - Never holds a database transaction open during the external dispatch callable.
 * - Never invokes the provider when reservation returns Denied, Conflict, or Replay.
 * - Fails closed to Hold (never zero) on unknown charges, invalid costs, or exceptions.
 * - Propagates storage failures during settlement so the durable reservation remains
 *   reserved for reconciliation and cannot be dispatched a second time.
 *
 * @api
 */
final readonly class GovernedInferenceExecutor
{
    public function __construct(private BudgetStore $store) {}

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
        $entry = $this->entryFor($reservation, $outcome);
        $this->store->apply($authenticatedTenant, $entry);

        if (null === $entry->actual) {
            return BudgetState::Released === $entry->state
                ? GovernedResult::released()
                : GovernedResult::heldUnknown();
        }

        return SettlementStatus::Committed === $outcome->target && null !== $outcome->result
            ? GovernedResult::committed($outcome->result, $entry->actual)
            : GovernedResult::committedRejected($entry->actual);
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
