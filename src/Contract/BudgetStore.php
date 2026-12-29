<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Contract;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Exception\BudgetStorageException;

/**
 * Keeps the money of a tenant that calls models: it sets a ceiling aside before
 * a call, holds it afterwards, and books what the call really cost.
 *
 * No method takes an amount or a release from its caller. Only the evidence of a
 * ChargeAuthority settles a reservation, so a mistake in the calling code cannot
 * free money that was spent.
 *
 * Preconditions: the application has authenticated the tenant. The connection
 * of a store in a database has no open transaction.
 *
 * Thread-safety: a store decides about one account at one place and one moment,
 * so that two processes cannot both take the last amount.
 *
 * Side effects: each method is one short transaction of its own. None is open
 * when the method returns, so none is open while a model works.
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
 * use KaririCode\AI\Platform\Contract\ChargeAuthority;
 *
 * // a store for a test: one account without a limit, kept in memory
 * $store = new class implements BudgetStore {
 *     public array $entries = [];
 *     public function reserve(string $authenticatedTenant, Reservation $reservation): BudgetDecision
 *     {
 *         if (isset($this->entries[$reservation->key->id])) {
 *             return BudgetDecision::Replay;
 *         }
 *         $this->entries[$reservation->key->id] = BudgetEntry::reserve($reservation);
 *         return BudgetDecision::Apply;
 *     }
 *     public function hold(string $authenticatedTenant, Reservation $reservation): BudgetDecision
 *     {
 *         $this->entries[$reservation->key->id] = BudgetEntry::hold($reservation);
 *         return BudgetDecision::Apply;
 *     }
 *     public function settle(string $authenticatedTenant, Reservation $reservation, ChargeAuthority $authority): BudgetEntry|BudgetDecision
 *     {
 *         $evidence = $authority->confirmed($reservation);
 *         return $this->entries[$reservation->key->id] = $evidence ?? $this->entries[$reservation->key->id];
 *     }
 * };
 * $bill = new class implements ChargeAuthority {
 *     public ?int $micros = null;
 *     public function confirmed(Reservation $reservation): ?BudgetEntry
 *     {
 *         return $this->micros === null ? null : BudgetEntry::commit($reservation, $this->micros);
 *     }
 * };
 * $reservation = Reservation::create(new BudgetScope('acme', 'USD', '2026-12'),
 *     new ReservationKey('invoice-42-is-it-paid', 'invoice-42', 'attempt-1'), 5_000);
 * assert($reservation !== null);
 *
 * assert($store->reserve('acme', $reservation) === BudgetDecision::Apply);   // now the call may leave
 * assert($store->reserve('acme', $reservation) === BudgetDecision::Replay);  // a second worker may not call
 * $store->hold('acme', $reservation);                                        // the call is over
 * assert($store->settle('acme', $reservation, $bill)->state === BudgetState::HeldUnknown);
 * $bill->micros = 1_200;                                                     // the bill has arrived
 * assert($store->settle('acme', $reservation, $bill)->actual === 1_200);
 * ```
 *
 * References: KC-AI-010-R06, R09, R10; ADR-005, ADR-006.
 *
 * @experimental
 */
interface BudgetStore
{
    /**
     * Sets the ceiling of a reservation aside. Apply is the only answer that
     * lets the caller call the model.
     *
     * @phpstan-impure
     *
     * @throws BudgetStorageException the store cannot say whether the ceiling is reserved; do not call the model
     */
    public function reserve(string $authenticatedTenant, Reservation $reservation): BudgetDecision;

    /**
     * The call is over, and its cost is not known yet. The whole ceiling stays
     * set aside.
     *
     * @phpstan-impure
     *
     * @throws BudgetStorageException the ceiling stays set aside in any case
     */
    public function hold(string $authenticatedTenant, Reservation $reservation): BudgetDecision;

    /**
     * Asks the authority what the call cost and books that, once.
     *
     * Returns the entry that the account now has. It is final when the cost is
     * confirmed, by this call or by an earlier one of any process. It is still
     * open when the authority confirms nothing. Denied means that the store
     * refused: another tenant, an unknown reservation, an open transaction, or a
     * release while the call may still run. Conflict means that the evidence
     * contradicts what is booked, and a person has to look at it.
     *
     * An exception of the authority passes through, and nothing is changed.
     *
     * @phpstan-impure
     *
     * @throws BudgetStorageException the store cannot say whether the charge is booked; ask again
     */
    public function settle(string $authenticatedTenant, Reservation $reservation, ChargeAuthority $authority): BudgetEntry|BudgetDecision;
}
