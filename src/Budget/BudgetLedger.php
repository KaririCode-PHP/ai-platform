<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Budget;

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
        private string $tenant,
        private string $currency,
        private string $priceRevision,
        private int $limit,
        private int $spent,
        private int $reserved,
        private bool $blocked,
    ) {}

    public function decide(BudgetEntry $next, ?BudgetEntry $current): BudgetDecision
    {
        $request = $next->reservation;
        if ($request->tenant !== $this->tenant || $request->currency !== $this->currency) {
            return BudgetDecision::Denied;
        }
        if (null === $current) {
            return $this->admit($next);
        }
        if (!$current->reservation->matches($request)) {
            return BudgetDecision::Conflict;
        }
        if (BudgetState::Reserved === $next->state) {
            return BudgetDecision::Replay;
        }
        if ($current->state === $next->state) {
            return $current->actual === $next->actual ? BudgetDecision::Replay : BudgetDecision::Conflict;
        }

        return match ($current->state) {
            BudgetState::Committed, BudgetState::Released => BudgetDecision::Conflict,
            BudgetState::Reserved, BudgetState::HeldUnknown => BudgetDecision::Apply,
        };
    }

    private function admit(BudgetEntry $next): BudgetDecision
    {
        if (BudgetState::Reserved !== $next->state || $this->blocked || $this->priceRevision !== $next->reservation->priceRevision) {
            return BudgetDecision::Denied;
        }

        // Never form a potentially overflowing sum or a negative intermediate.
        if ($this->spent < 0 || $this->reserved < 0 || $this->spent > $this->limit || $this->reserved > $this->limit - $this->spent) {
            return BudgetDecision::Denied;
        }

        return $next->reservation->ceiling <= $this->limit - $this->spent - $this->reserved
            ? BudgetDecision::Apply : BudgetDecision::Denied;
    }
}
