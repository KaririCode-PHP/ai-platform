<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Core;

use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Enum\BudgetState;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;

/**
 * Decision on one locked account snapshot (KC-AI-010-R06/R09/R10).
 * The store must lock before reading, persist Apply in that transaction
 * and discard the snapshot before unlocking. No provider I/O inside it.
 *
 * @internal
 */
final readonly class BudgetLedger
{
    public function __construct(
        private BudgetScope $scope,
        private int $limit,
        private int $spent,
        private int $reserved,
        private bool $blocked,
    ) {}

    public function decide(BudgetEntry $next, ?BudgetEntry $current): BudgetDecision
    {
        $request = $next->reservation;
        if ($request->scope->tenant !== $this->scope->tenant || $request->scope->currency !== $this->scope->currency) {
            return BudgetDecision::Denied;
        }
        if (null === $current) {
            return $this->admit($next);
        }

        return $current->reservation->matches($request) ? self::transition($current, $next) : BudgetDecision::Conflict;
    }

    private static function transition(BudgetEntry $current, BudgetEntry $next): BudgetDecision
    {
        if (BudgetState::Reserved === $next->state) {
            return BudgetDecision::Replay;
        }
        if ($current->state === $next->state) {
            return $current->actual === $next->actual ? BudgetDecision::Replay : BudgetDecision::Conflict;
        }

        return match ($current->state) {
            // While the call may still run, it can still cost money (ADR-006).
            BudgetState::Reserved => BudgetState::Released === $next->state ? BudgetDecision::Denied : BudgetDecision::Apply,
            BudgetState::HeldUnknown => BudgetDecision::Apply,
            BudgetState::Committed, BudgetState::Released => BudgetDecision::Conflict,
        };
    }

    private function admit(BudgetEntry $next): BudgetDecision
    {
        if (BudgetState::Reserved !== $next->state || $this->blocked || $this->scope->priceRevision !== $next->reservation->scope->priceRevision) {
            return BudgetDecision::Denied;
        }

        if ($this->spent < 0 || $this->reserved < 0 || $this->spent > $this->limit) {
            return BudgetDecision::Denied;
        }

        // A sum could leave the range of an integer. These differences cannot.
        return $next->reservation->ceiling <= $this->limit - $this->spent - $this->reserved
            ? BudgetDecision::Apply : BudgetDecision::Denied;
    }
}
