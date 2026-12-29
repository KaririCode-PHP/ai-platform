<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Contract;

use KaririCode\AI\Platform\ValueObject\CapabilitySet;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ProviderResponse;

/**
 * Local provider boundary. Capability discovery must be local, stable and
 * without outbound effects. P1 is synthetic only; transport adapters are P4.
 *
 * Preconditions: capabilities() is answered locally, without outbound effects.
 *
 * Thread-safety: left to the implementation.
 *
 * Side effects: complete() may call a model; capabilities() has none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Contract\ChatProvider;
 * use KaririCode\AI\Platform\Enum\ChatCapability;
 * use KaririCode\AI\Platform\Enum\ProviderOutcome;
 * use KaririCode\AI\Platform\ValueObject\CapabilitySet;
 * use KaririCode\AI\Platform\ValueObject\ChatRequest;
 * use KaririCode\AI\Platform\ValueObject\IntegerSchema;
 * use KaririCode\AI\Platform\ValueObject\ObjectSchema;
 * use KaririCode\AI\Platform\ValueObject\ProviderResponse;
 *
 * $provider = new class implements ChatProvider {
 *     public function capabilities(): CapabilitySet
 *     {
 *         return new CapabilitySet(ChatCapability::StructuredResponse);
 *     }
 *     public function complete(ChatRequest $request): ProviderResponse
 *     {
 *         $done = ProviderOutcome::Completed;
 *         return new ProviderResponse('local', '2026-01', $done, '{"quantity":3}');
 *     }
 * };
 * $request = new ChatRequest('Quantity ordered?', ChatCapability::StructuredResponse,
 *     new ObjectSchema(['quantity' => new IntegerSchema(1, 99)]));
 *
 * assert($provider->capabilities()->supports($request->capability));
 * assert($provider->complete($request)->body === '{"quantity":3}');   // untrusted text
 * ```
 *
 * References: KC-AI-010-R02, R07; ADR-004.
 *
 * @api
 */
interface ChatProvider
{
    public function capabilities(): CapabilitySet;

    public function complete(#[\SensitiveParameter] ChatRequest $request): ProviderResponse;
}
