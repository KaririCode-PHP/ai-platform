<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Core;

use KaririCode\AI\Platform\Contract\ChatModel;
use KaririCode\AI\Platform\Contract\ChatProvider;
use KaririCode\AI\Platform\Contract\SemanticRule;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Enum\ProviderOutcome;
use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidProviderSetupException;
use KaririCode\AI\Platform\Exception\InvalidResponseSchemaException;
use KaririCode\AI\Platform\Exception\InvalidSemanticResponseException;
use KaririCode\AI\Platform\Exception\InvalidStructuredResponseException;
use KaririCode\AI\Platform\Exception\ProviderRefusedException;
use KaririCode\AI\Platform\Exception\ProviderTimeoutException;
use KaririCode\AI\Platform\Exception\ProviderUnavailableException;
use KaririCode\AI\Platform\Exception\UnusableCompletionException;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ChatResult;
use KaririCode\AI\Platform\ValueObject\ProviderResponse;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\AI\Platform\ValueObject\StructuredValue;

/**
 * Asks a provider for an answer and lets it through only after four gates: the
 * identity and the size of the response, the outcome that the provider states,
 * strict JSON that fits the schema, and the semantic rule of your application.
 *
 * One chat() is at most one request. Nothing is repeated and nothing is
 * corrected. The text of the model is not trusted: an answer that fails a gate
 * is refused, and the exception does not repeat it.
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
 * @experimental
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

    /**
     * Refused and Incomplete are results, not exceptions: the model has answered, and the answer has no value.
     *
     * @throws InvalidResponseSchemaException the schema is deeper than the policy allows, and nothing was sent
     * @throws InvalidProviderResponseException the provider has failed, or its response broke the policy
     * @throws InvalidProviderSetupException the HTTP client of the provider is not set up for it, and nothing was sent
     * @throws ProviderRefusedException the provider refused the key, the address, the model or the request
     * @throws ProviderTimeoutException no answer came within the timeout of the provider
     * @throws ProviderUnavailableException there is no connection to the provider, or it cannot answer now
     * @throws UnusableCompletionException the provider did not send one whole answer
     * @throws InvalidStructuredResponseException the answer is not JSON that fits the schema
     * @throws InvalidSemanticResponseException the rule of the application refused the answer, or it failed
     */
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
        $this->policy->admit($response);

        return match ($response->outcome) {
            ProviderOutcome::Refused => ChatResult::refused($response->inputTokens, $response->outputTokens),
            ProviderOutcome::Incomplete => ChatResult::incomplete($response->inputTokens, $response->outputTokens),
            ProviderOutcome::Completed => $this->structured($request, $response),
        };
    }

    private function supports(ChatCapability $capability): bool
    {
        try {
            return $this->provider->capabilities()->supports($capability);
        } catch (\Throwable) {
            throw InvalidProviderResponseException::capabilitiesUnknown();
        }
    }

    private function dispatch(#[\SensitiveParameter] ChatRequest $request): ProviderResponse
    {
        try {
            return $this->provider->complete($request);
        } catch (InvalidProviderResponseException|InvalidProviderSetupException|ProviderRefusedException|ProviderTimeoutException|ProviderUnavailableException|UnusableCompletionException $failure) {
            throw $failure; // Their sentences are fixed.
        } catch (\Throwable) {
            throw InvalidProviderResponseException::providerFailed();
        }
    }

    private function structured(#[\SensitiveParameter] ChatRequest $request, #[\SensitiveParameter] ProviderResponse $response): ChatResult
    {
        $decoded = $this->decoder->decode(json: $response->body, schema: $request->schema, depth: $this->policy->maxDepth);
        $value = StructuredValue::fromDecoded($decoded);
        if (!$this->semanticAcceptance($value)) {
            throw InvalidSemanticResponseException::refused();
        }

        return ChatResult::completed(value: $value, inputTokens: $response->inputTokens, outputTokens: $response->outputTokens);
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
