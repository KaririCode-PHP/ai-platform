<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Enum;

/**
 * What a budget store answers when a ceiling is to be reserved or held.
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
 * use KaririCode\AI\Platform\Enum\BudgetDecision;
 *
 * $mayCall = static fn (BudgetDecision $answer): bool => $answer === BudgetDecision::Apply;
 *
 * assert($mayCall(BudgetDecision::Apply));
 * assert(!$mayCall(BudgetDecision::Replay));   // another worker has this reservation already
 * ```
 *
 * References: KC-AI-010-R06, R09, R10; ADR-005, ADR-006.
 *
 * @experimental
 */
enum BudgetDecision
{
    /** Done now. After a reservation, this is the only answer that allows a call. */
    case Apply;

    /** The same step was done before. Nothing changes, and no call may follow. */
    case Replay;

    /** It contradicts what the store holds, or another attempt of the invocation is still open. */
    case Conflict;

    /** The account has no room or is blocked, the tenant is another one, or a release came before the call was over. */
    case Denied;
}
