<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Contract;

use KaririCode\AI\Platform\ValueObject\CapabilitySet;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ProviderResponse;

/**
 * The way to one model. Your application can write its own.
 *
 * One complete() is one request. A provider repeats nothing, and neither does
 * the HTTP client below it: a call that seems to have failed can have cost
 * money, and only the application decides about another one.
 *
 * A provider does not check the answer. BoundedChatModel does that. The
 * identity and the outcome count as stated, and the body is the text of a
 * model, which nobody trusts.
 *
 * Preconditions: capabilities() is answered here, without a request.
 *
 * Thread-safety: left to the implementation.
 *
 * Side effects: complete() sends one request. capabilities() has none.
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

    /**
     * Whatever a provider throws reaches the application as "the provider has failed". Its own words are dropped,
     * because the prompt can be in them.
     */
    public function complete(#[\SensitiveParameter] ChatRequest $request): ProviderResponse;
}
