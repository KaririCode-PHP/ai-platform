<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Enum\ProviderOutcome;

/**
 * What a provider brings back from one call. It is not checked yet: that is the
 * work of BoundedChatModel.
 *
 * - $provider and $revision say who has answered. A ResponsePolicy names the
 *   ones that your application admits.
 * - $outcome is how the answer ended, as the server says it.
 * - $body is the text of the model. Nobody trusts it.
 * - $inputTokens and $outputTokens are the counts that the server reports. They
 *   are information and settle no charge. Null means that it reports none. It
 *   never means zero.
 *
 * Preconditions: the provider fills the identity, the outcome and the counts
 * from what the server says around the answer, never from the text of the model.
 * A count is not negative.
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
 *     inputTokens: 38,
 * );
 *
 * assert($response->inputTokens === 38);
 * assert($response->outputTokens === null);   // not reported
 * ```
 *
 * References: KC-AI-010-R07, R08, R12; ADR-004.
 *
 * @experimental
 */
final readonly class ProviderResponse
{
    public function __construct(
        public string $provider,
        public string $revision,
        public ProviderOutcome $outcome,
        #[\SensitiveParameter]
        public string $body,
        public ?int $inputTokens = null,
        public ?int $outputTokens = null,
    ) {}
}
