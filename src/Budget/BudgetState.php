<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Budget;

/** Persisted accounting states, independent of the model outcome. @internal */
enum BudgetState: string
{
    case Reserved = 'reserved';
    case HeldUnknown = 'held_unknown';
    case Committed = 'committed';
    case Released = 'released';
}
