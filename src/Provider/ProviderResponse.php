<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Provider;

/**
 * Response envelope. Identity, protocol revision and outcome are separate
 * from the untrusted body. No validity is implied by constructing it.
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
