<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Core;

use KaririCode\AI\Platform\Contract\ChatModel;
use KaririCode\AI\Platform\Contract\ChatProvider;
use KaririCode\AI\Platform\Contract\SemanticRule;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Enum\ProviderOutcome;
use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidResponseSchemaException;
use KaririCode\AI\Platform\Exception\InvalidSemanticResponseException;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ChatResult;
use KaririCode\AI\Platform\ValueObject\ProviderResponse;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\AI\Platform\ValueObject\StructuredValue;

/**
 * P1 four-gate boundary. No retries, external effects, tools or authority.
 * Host configuration and provider metadata are trusted; model text is not.
 *
 * Preconditions: the schema is no deeper than the maxDepth of the policy.
 *
 * Thread-safety: as safe as its provider and its semantic rule.
 *
 * Side effects: one call to the provider, none for an unsupported capability.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Contract\ChatProvider;
 * use KaririCode\AI\Platform\Contract\SemanticRule;
 * use KaririCode\AI\Platform\Core\BoundedChatModel;
 * use KaririCode\AI\Platform\Enum\ChatCapability;
 * use KaririCode\AI\Platform\Enum\ChatStatus;
 * use KaririCode\AI\Platform\Enum\ProviderOutcome;
 * use KaririCode\AI\Platform\ValueObject\CapabilitySet;
 * use KaririCode\AI\Platform\ValueObject\ChatRequest;
 * use KaririCode\AI\Platform\ValueObject\IntegerSchema;
 * use KaririCode\AI\Platform\ValueObject\ObjectSchema;
 * use KaririCode\AI\Platform\ValueObject\ProviderResponse;
 * use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
 * use KaririCode\AI\Platform\ValueObject\StructuredValue;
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
 * $semantics = new class implements SemanticRule {
 *     public function accepts(StructuredValue $value): bool
 *     {
 *         return $value->fields['quantity'] <= 10;
 *     }
 * };
 * $policy = new ResponsePolicy('local', '2026-01', maxBytes: 4_096, maxDepth: 8);
 * $model = new BoundedChatModel($provider, $policy, $semantics);
 * $request = new ChatRequest('Quantity ordered?', ChatCapability::StructuredResponse,
 *     new ObjectSchema(['quantity' => new IntegerSchema(1, 99)]));
 * $result = $model->chat($request);
 *
 * assert($result->status === ChatStatus::Succeeded && $result->value?->fields['quantity'] === 3);
 * ```
 *
 * References: KC-AI-010-R01, R05, R08; ADR-004.
 *
 * @api
 */
final readonly class BoundedChatModel implements ChatModel
{
    private StructuredResponseDecoder $decoder;

    public function __construct(
        private ChatProvider $provider,
        private ResponsePolicy $policy,
        private SemanticRule $semantics,
    ) {
        $this->decoder = new StructuredResponseDecoder();
    }

    #[\Override]
    public function chat(#[\SensitiveParameter] ChatRequest $request): ChatResult
    {
        if (!$this->supports($request->capability)) {
            return ChatResult::unsupported();
        }
        if ($request->schema->depth() > $this->policy->maxDepth) {
            throw InvalidResponseSchemaException::deeperThanThePolicy();
        }
        $response = $this->dispatch($request);
        if (!$this->policy->admits($response)) {
            throw InvalidProviderResponseException::rejected();
        }

        return match ($response->outcome) {
            ProviderOutcome::Refused => ChatResult::refused(),
            ProviderOutcome::Incomplete => ChatResult::incomplete(),
            ProviderOutcome::Completed => $this->structured($request, $response),
        };
    }

    private function supports(ChatCapability $capability): bool
    {
        try {
            return $this->provider->capabilities()->supports($capability);
        } catch (\Throwable) {
            throw InvalidProviderResponseException::rejected();
        }
    }

    private function dispatch(#[\SensitiveParameter] ChatRequest $request): ProviderResponse
    {
        try {
            return $this->provider->complete($request);
        } catch (\Throwable) {
            throw InvalidProviderResponseException::rejected();
        }
    }

    private function structured(#[\SensitiveParameter] ChatRequest $request, #[\SensitiveParameter] ProviderResponse $response): ChatResult
    {
        $decoded = $this->decoder->decode(json: $response->body, schema: $request->schema, depth: $this->policy->maxDepth);
        $value = StructuredValue::fromDecoded($decoded);
        if (!$this->semanticAcceptance($value)) {
            throw InvalidSemanticResponseException::refused();
        }

        return ChatResult::completed($value);
    }

    private function semanticAcceptance(#[\SensitiveParameter] StructuredValue $value): bool
    {
        try {
            return $this->semantics->accepts($value);
        } catch (\Throwable) {
            throw InvalidSemanticResponseException::ruleFailed();
        }
    }
}
