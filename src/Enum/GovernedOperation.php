<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Enum;

/**
 * Which call of the GovernedInferenceExecutor an event is about.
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
 * use KaririCode\AI\Platform\Enum\GovernedOperation;
 *
 * // only the first one waits for a model, so only its time belongs into a chart of the model
 * $waitsForTheModel = static fn (GovernedOperation $operation): bool => $operation === GovernedOperation::Execute;
 *
 * assert($waitsForTheModel(GovernedOperation::Execute) && !$waitsForTheModel(GovernedOperation::Settle));
 * ```
 *
 * References: KC-AI-010-R14; ADR-006.
 *
 * @experimental
 */
enum GovernedOperation
{
    /** execute(): a question was put on the account of a tenant. */
    case Execute;

    /** settle(): the cost of an answer that is withheld was asked for again. No model was called. */
    case Settle;
}
