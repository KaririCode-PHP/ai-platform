<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Budget;

/**
 * Cumulative invocation-level budget check (Tenant -> Invocation -> Attempt).
 * Overflow-safe: never sums exposure + attempt ceiling near PHP_INT_MAX.
 * Unknown/held charges remain part of committedAndHeldMicros until reconciled.
 *
 * @api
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
