<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Governance;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Chat\ChatResult;

/**
 * Immutable result of a governed inference execution (AI-003).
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

    public static function committed(ChatResult $result, int $actualMicros): self
    {
        return new self(SettlementStatus::Committed, BudgetDecision::Apply, $result, $actualMicros);
    }

    public static function committedRejected(int $actualMicros): self
    {
        return new self(SettlementStatus::CommittedRejected, BudgetDecision::Apply, null, $actualMicros);
    }

    public static function released(): self
    {
        return new self(SettlementStatus::Released, BudgetDecision::Apply, null, null);
    }

    public static function heldUnknown(): self
    {
        return new self(SettlementStatus::HeldUnknown, BudgetDecision::Apply, null, null);
    }
}
