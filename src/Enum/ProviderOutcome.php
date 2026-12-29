<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Enum;

/**
 * How an answer ended, as the server says it beside the text of the model.
 *
 * Preconditions: a provider takes it from what the server says around the answer,
 * never from the text of the model.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Enum\ProviderOutcome;
 * use KaririCode\AI\Platform\ValueObject\ProviderResponse;
 *
 * $response = new ProviderResponse('local', '2026-01', ProviderOutcome::Refused, body: '');
 *
 * assert($response->outcome === ProviderOutcome::Refused);
 * assert($response->outcome->value === 'refused');
 * ```
 *
 * References: KC-AI-010-R08; ADR-004.
 *
 * @experimental
 */
enum ProviderOutcome: string
{
    /** The model came to the end of its answer. Whether the answer is of any use is checked afterwards. */
    case Completed = 'completed';

    /** The model or a filter of its provider refused to answer. */
    case Refused = 'refused';

    /** The answer reached the limit of the output. */
    case Incomplete = 'incomplete';
}
