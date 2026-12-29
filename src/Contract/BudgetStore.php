<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Contract;

use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Exception\CorruptRecordException;
use KaririCode\AI\Platform\Exception\OpenTransactionException;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\RequestDigest;
use KaririCode\AI\Platform\ValueObject\Reservation;

/**
 * Keeps the money of a tenant that calls models: it sets a ceiling aside before
 * a call, holds it afterwards, and books what the call really cost.
 *
 * No method takes an amount or a release from its caller. Only the evidence of a
 * ChargeAuthority settles a reservation, so a mistake in the calling code cannot
 * free money that was spent.
 *
 * Preconditions: the application has authenticated the tenant. The connection
 * of a store in a database has no open transaction. A store of your own keeps
 * the names of the parameters, because the executor passes them by name.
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
 * use KaririCode\AI\Platform\Contract\BudgetStore;
 * use KaririCode\AI\Platform\Contract\ChargeAuthority;
 * use KaririCode\AI\Platform\Enum\BudgetDecision;
 * use KaririCode\AI\Platform\Enum\BudgetState;
 * use KaririCode\AI\Platform\Enum\ChatCapability;
 * use KaririCode\AI\Platform\ValueObject\BudgetEntry;
 * use KaririCode\AI\Platform\ValueObject\BudgetScope;
 * use KaririCode\AI\Platform\ValueObject\ChatRequest;
 * use KaririCode\AI\Platform\ValueObject\ObjectSchema;
 * use KaririCode\AI\Platform\ValueObject\RequestDigest;
 * use KaririCode\AI\Platform\ValueObject\Reservation;
 * use KaririCode\AI\Platform\ValueObject\ReservationKey;
 *
 * // a store for a test: one account without a limit, kept in memory
 * $store = new class implements BudgetStore {
 *     public array $entries = [];
 *     public array $requests = [];
 *     public function reserve(string $authenticatedTenant, Reservation $reservation, RequestDigest $request): BudgetDecision
 *     {
 *         $id = $reservation->key->id;
 *         if (isset($this->entries[$id])) {
 *             return $this->requests[$id] === $request->value ? BudgetDecision::Replay : BudgetDecision::Conflict;
 *         }
 *         $this->entries[$id] = BudgetEntry::reserve($reservation);
 *         $this->requests[$id] = $request->value;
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
 * $reservation = new Reservation(new BudgetScope('acme', 'USD', '2026-12'),
 *     new ReservationKey('question-7-attempt-1', 'question-7', 'attempt-1'), 5_000);
 * $digest = static fn(string $prompt): RequestDigest => RequestDigest::of(new ChatRequest($prompt,
 *     ChatCapability::StructuredResponse, new ObjectSchema([])));
 * $question = $digest('Is invoice 42 paid?');
 * $another = $digest('Is invoice 43 paid?');
 *
 * $first = $store->reserve('acme', $reservation, $question);     // Apply: the call may leave
 * $again = $store->reserve('acme', $reservation, $question);     // Replay: it has left before
 * $other = $store->reserve('acme', $reservation, $another);      // Conflict: not for this one
 * assert([$first, $again, $other] === [BudgetDecision::Apply, BudgetDecision::Replay, BudgetDecision::Conflict]);
 *
 * $store->hold('acme', $reservation);                            // the call is over
 * $waiting = $store->settle('acme', $reservation, $bill);
 * $bill->micros = 1_200;                                         // the bill has arrived
 * $booked = $store->settle('acme', $reservation, $bill);
 * assert($waiting->state === BudgetState::HeldUnknown && $booked->actual === 1_200);
 * ```
 *
 * References: KC-AI-010-R06, R09, R10; ADR-005, ADR-006.
 *
 * @experimental
 */
interface BudgetStore
{
    /**
     * Sets the ceiling of a reservation aside for one request. Apply is the only
     * answer that lets the caller call the model. Replay means that the same
     * request came with this reservation before. Conflict means that the
     * reservation belongs to another request, or that another attempt of its
     * invocation is open.
     *
     * @phpstan-impure
     *
     * @throws BudgetStorageException the store cannot say whether the ceiling is reserved; do not call the model
     * @throws CorruptRecordException a stored row cannot be right, and a person has to look at it
     * @throws OpenTransactionException the connection of the store has an open transaction, and nothing is changed
     */
    public function reserve(string $authenticatedTenant, Reservation $reservation, RequestDigest $request): BudgetDecision;

    /**
     * The call is over, and its cost is not known yet. The whole ceiling stays
     * set aside.
     *
     * @phpstan-impure
     *
     * @throws BudgetStorageException the ceiling stays set aside in any case
     * @throws CorruptRecordException a stored row cannot be right, and a person has to look at it
     * @throws OpenTransactionException the connection of the store has an open transaction, and nothing is changed
     */
    public function hold(string $authenticatedTenant, Reservation $reservation): BudgetDecision;

    /**
     * Asks the authority what the call cost and books that, once.
     *
     * Returns the entry that the account now has. It is final when the cost is
     * confirmed, by this call or by an earlier one of any process. It is still
     * open when the authority confirms nothing. Denied means that the store
     * refused: another tenant, an unknown reservation, or a release while the
     * call may still run. Conflict means that the evidence contradicts what is
     * booked, and a person has to look at it.
     *
     * An exception of the authority passes through, and nothing is changed.
     *
     * @phpstan-impure
     *
     * @throws BudgetStorageException the store cannot say whether the charge is booked; ask again
     * @throws CorruptRecordException a stored row cannot be right, and a person has to look at it
     * @throws OpenTransactionException the connection of the store has an open transaction, and nothing is changed
     */
    public function settle(string $authenticatedTenant, Reservation $reservation, ChargeAuthority $authority): BudgetEntry|BudgetDecision;
}
