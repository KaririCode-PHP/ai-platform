<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Governance;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Contract\BudgetStore;
use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Exception\BudgetStorageException;

/**
 * Governed reserve -> dispatch -> settle composition kept outside BoundedChatModel (AI-003).
 *
 * - Never holds a database transaction open during the external dispatch callable.
 * - Never invokes the provider when reservation returns Denied, Conflict, or Replay.
 * - Never emits a settled result unless settlement persistence returns Apply or Replay.
 * - Holds the reservation after the call, and lets the store settle it by the evidence of the authority.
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
 * use KaririCode\AI\Platform\Budget\Reservation;
 * use KaririCode\AI\Platform\Budget\ReservationKey;
 * use KaririCode\AI\Platform\Contract\BudgetStore;
 * use KaririCode\AI\Platform\Contract\ChargeAuthority;
 * use KaririCode\AI\Platform\Governance\GovernedInferenceExecutor;
 * use KaririCode\AI\Platform\Governance\SettlementStatus;
 *
 * // a real store locks the account and commits each call in its own transaction
 * $store = new class implements BudgetStore {
 *     public array $calls = [];
 *     public function reserve(string $authenticatedTenant, Reservation $reservation): BudgetDecision
 *     {
 *         $this->calls[] = 'reserve';
 *         return BudgetDecision::Apply;
 *     }
 *     public function hold(string $authenticatedTenant, Reservation $reservation): BudgetDecision
 *     {
 *         $this->calls[] = 'hold';
 *         return BudgetDecision::Apply;
 *     }
 *     public function settle(string $authenticatedTenant, Reservation $reservation, ChargeAuthority $authority): BudgetEntry|BudgetDecision
 *     {
 *         return $authority->confirmed($reservation) ?? BudgetEntry::hold($reservation);
 *     }
 * };
 * $reservation = Reservation::create(new BudgetScope('acme', 'USD', '2026-12'),
 *     new ReservationKey('invoice-42-is-it-paid', 'invoice-42', 'attempt-1'), 5_000);
 * assert($reservation !== null);
 *
 * $executor = new GovernedInferenceExecutor($store);
 * $governed = $executor->execute('acme', $reservation,
 *     static fn () => throw new RuntimeException('the provider timed out'));
 *
 * assert($governed->status === SettlementStatus::HeldUnknown);   // never released as free
 * assert($store->calls === ['reserve', 'hold']);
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
        $decision = $this->store->reserve($authenticatedTenant, $reservation);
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
        $held = $this->store->hold($authenticatedTenant, $reservation);
        $entry = $this->booked($authenticatedTenant, $reservation);
        if ($entry instanceof BudgetEntry && $entry->isFinal()) {
            return $this->resultFor($entry, $outcome);
        }
        if ($entry instanceof BudgetDecision) {
            return GovernedResult::settlementUnconfirmed($entry);
        }

        return BudgetDecision::Apply === $held || BudgetDecision::Replay === $held
            ? GovernedResult::heldUnknown($held)
            : GovernedResult::settlementUnconfirmed($held);
    }

    private function booked(string $authenticatedTenant, Reservation $reservation): BudgetEntry|BudgetDecision
    {
        if (null === $this->authority) {
            return BudgetEntry::hold($reservation);
        }

        try {
            return $this->store->settle($authenticatedTenant, $reservation, $this->authority);
        } catch (BudgetStorageException $failure) {
            throw $failure;
        } catch (\Throwable) {
            return BudgetEntry::hold($reservation);
        }
    }

    private function resultFor(BudgetEntry $entry, DispatchOutcome $outcome): GovernedResult
    {
        if (null === $entry->actual) {
            return GovernedResult::released();
        }

        return null !== $outcome->result
            ? GovernedResult::committed($outcome->result, $entry->actual)
            : GovernedResult::committedRejected($entry->actual);
    }
}
