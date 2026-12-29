<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Governance;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetState;
use KaririCode\AI\Platform\Chat\ChatResult;

/**
 * What came out of a governed call: the answer, or the reason why it is not
 * here.
 *
 * - $result is the answer. It is set only when its cost is confirmed.
 * - $withheld is an answer that waits for its cost. Give it to
 *   GovernedInferenceExecutor::settle() later.
 * - $actualMicros is the confirmed charge in micro-units. Null means that no
 *   charge is confirmed. It never means zero.
 * - $decision is what the store said when it did not admit the reservation, or
 *   when it refused to settle it.
 * - $failure is the first exception after the reservation: of the model, of the
 *   charge authority or of the store.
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
 * use KaririCode\AI\Platform\Budget\BudgetDecision;
 * use KaririCode\AI\Platform\Governance\GovernedResult;
 * use KaririCode\AI\Platform\Governance\SettlementStatus;
 *
 * $governed = GovernedResult::notDispatched(BudgetDecision::Denied);
 *
 * assert($governed->status === SettlementStatus::NotDispatched);
 * assert($governed->decision === BudgetDecision::Denied);   // the account has no room
 * assert($governed->result === null && $governed->withheld === null);
 * ```
 *
 * References: KC-AI-010-R09; ADR-006.
 *
 * @experimental
 */
final readonly class GovernedResult
{
    private function __construct(
        public SettlementStatus $status,
        public ?BudgetDecision $decision = null,
        public ?ChatResult $result = null,
        public ?WithheldAnswer $withheld = null,
        public ?int $actualMicros = null,
        public ?\Throwable $failure = null,
    ) {}

    public static function notDispatched(BudgetDecision $decision): self
    {
        return new self(status: SettlementStatus::NotDispatched, decision: $decision);
    }

    /** What the account holds after the call decides whether the answer comes out. */
    public static function accounted(BudgetEntry $entry, ?WithheldAnswer $withheld, ?\Throwable $failure = null): self
    {
        $answer = $withheld?->confirmedBy($entry);

        return match ($entry->state) {
            BudgetState::Committed => new self(
                status: null === $answer ? SettlementStatus::CommittedRejected : SettlementStatus::Committed,
                result: $answer,
                actualMicros: $entry->actual,
                failure: $failure,
            ),
            BudgetState::Released => new self(status: SettlementStatus::Released, result: $answer, failure: $failure),
            BudgetState::Reserved, BudgetState::HeldUnknown => new self(status: SettlementStatus::HeldUnknown, withheld: $withheld, failure: $failure),
        };
    }

    /** The store refused with this decision, or without one it failed. */
    public static function settlementUnconfirmed(?BudgetDecision $decision, ?WithheldAnswer $withheld, ?\Throwable $failure = null): self
    {
        return new self(status: SettlementStatus::SettlementUnconfirmed, decision: $decision, withheld: $withheld, failure: $failure);
    }
}
