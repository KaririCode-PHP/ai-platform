<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Governance;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Chat\ChatResult;

/**
 * Immutable result of a governed inference execution (AI-003).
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
 * assert($governed->result === null && $governed->actualMicros === null);   // no model was called
 * ```
 *
 * References: KC-AI-010-R09; ADR-006.
 *
 * @api
 */
final readonly class GovernedResult
{
    private function __construct(
        public SettlementStatus $status,
        public BudgetDecision $decision,
        public ?ChatResult $result,
        public ?int $actualMicros,
    ) {}

    public static function notDispatched(BudgetDecision $decision): self
    {
        return new self(SettlementStatus::NotDispatched, $decision, null, null);
    }

    public static function settlementUnconfirmed(BudgetDecision $decision): self
    {
        return new self(SettlementStatus::SettlementUnconfirmed, $decision, null, null);
    }

    public static function committed(ChatResult $result, int $actualMicros, BudgetDecision $decision = BudgetDecision::Apply): self
    {
        return new self(SettlementStatus::Committed, $decision, $result, $actualMicros);
    }

    public static function committedRejected(int $actualMicros, BudgetDecision $decision = BudgetDecision::Apply): self
    {
        return new self(SettlementStatus::CommittedRejected, $decision, null, $actualMicros);
    }

    public static function released(BudgetDecision $decision = BudgetDecision::Apply): self
    {
        return new self(SettlementStatus::Released, $decision, null, null);
    }

    public static function heldUnknown(BudgetDecision $decision = BudgetDecision::Apply): self
    {
        return new self(SettlementStatus::HeldUnknown, $decision, null, null);
    }
}
