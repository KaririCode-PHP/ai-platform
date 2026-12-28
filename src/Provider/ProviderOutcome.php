<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Provider;

/**
 * Terminal metadata provided by the trusted local adapter, not model text.
 *
 * Preconditions: set by the trusted adapter, never read from model text.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Provider\ProviderOutcome;
 * use KaririCode\AI\Platform\Provider\ProviderResponse;
 *
 * $response = new ProviderResponse('local', '2026-01', ProviderOutcome::Refused, body: '');
 *
 * assert($response->outcome === ProviderOutcome::Refused);
 * assert($response->outcome->value === 'refused');
 * ```
 *
 * References: KC-AI-010-R08; ADR-004.
 *
 * @api
 */
enum ProviderOutcome: string
{
    case Completed = 'completed';
    case Refused = 'refused';
    case Incomplete = 'incomplete';
}
