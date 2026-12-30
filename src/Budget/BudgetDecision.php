<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Budget;

/** Only Apply permits a write. A replay never permits a second dispatch. @internal */
enum BudgetDecision
{
    case Apply;
    case Replay;
    case Conflict;
    case Denied;
}
