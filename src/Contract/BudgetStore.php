<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Contract;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;

/**
 * Transactional budget ledger port for governed inference execution (AI-003).
 * Implementations MUST commit each call in its own short transaction so callers
 * never hold database locks open across external model dispatches.
 *
 * @api
 */
interface BudgetStore
{
    /** @phpstan-impure */
    public function apply(string $authenticatedTenant, #[\SensitiveParameter] BudgetEntry $next): BudgetDecision;
}
