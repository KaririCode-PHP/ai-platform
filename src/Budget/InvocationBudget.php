<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Budget;

/**
 * Cumulative invocation-level budget check (Tenant -> Invocation -> Attempt).
 * Overflow-safe: never sums exposure + attempt ceiling near PHP_INT_MAX.
 * Unknown/held charges remain part of committedAndHeldMicros until reconciled.
 *
 * Preconditions: amounts are in micro-units; a negative one admits nothing.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Budget\InvocationBudget;
 *
 * // limit of 1 USD for one invocation; earlier attempts used or hold 0.70 USD
 * $budget = new InvocationBudget(limitMicros: 1_000_000, committedAndHeldMicros: 700_000);
 *
 * assert($budget->admits(300_000));
 * assert(!$budget->admits(300_001));
 * assert(!$budget->admits(PHP_INT_MAX));   // no overflow on the way
 * ```
 *
 * References: KC-AI-010-R06, R10; ADR-005.
 *
 * @internal
 */
final readonly class InvocationBudget
{
    public function __construct(
        public int $limitMicros,
        public int $committedAndHeldMicros,
    ) {}

    public function admits(int $attemptCeilingMicros): bool
    {
        if ($this->limitMicros < 0 || $this->committedAndHeldMicros < 0 || $attemptCeilingMicros < 0) {
            return false;
        }
        if ($this->committedAndHeldMicros > $this->limitMicros) {
            return false;
        }

        return $attemptCeilingMicros <= $this->limitMicros - $this->committedAndHeldMicros;
    }
}
