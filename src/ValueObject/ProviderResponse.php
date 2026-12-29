<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Enum\ProviderOutcome;

/**
 * Response envelope. Identity, protocol revision and outcome are separate
 * from the untrusted body. No validity is implied by constructing it.
 *
 * Preconditions: the adapter fills the identity and the outcome; the body is
 * untrusted.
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
 * $response = new ProviderResponse(
 *     provider: 'local',
 *     revision: '2026-01',
 *     outcome: ProviderOutcome::Completed,
 *     body: '{"quantity":3}',
 * );
 *
 * assert(json_validate($response->body) && $response->provider === 'local');   // not yet admitted
 * ```
 *
 * References: KC-AI-010-R07, R08; ADR-004.
 *
 * @api
 */
final readonly class ProviderResponse
{
    public function __construct(
        public string $provider,
        public string $revision,
        public ProviderOutcome $outcome,
        #[\SensitiveParameter]
        public string $body,
    ) {}
}
