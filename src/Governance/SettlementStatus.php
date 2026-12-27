<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Governance;

/**
 * Final accounting disposition of a governed inference execution (AI-003).
 *
 * @api
 */
enum SettlementStatus
{
    case NotDispatched;
    case Committed;
    case CommittedRejected;
    case Released;
    case HeldUnknown;
    case SettlementUnconfirmed;
}
