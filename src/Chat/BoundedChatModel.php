<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Chat;

use KaririCode\AI\Platform\Contract\ChatModel;
use KaririCode\AI\Platform\Contract\ChatProvider;
use KaririCode\AI\Platform\Contract\SemanticRule;
use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidResponseSchemaException;
use KaririCode\AI\Platform\Exception\InvalidSemanticResponseException;
use KaririCode\AI\Platform\Provider\ProviderOutcome;
use KaririCode\AI\Platform\Provider\ProviderResponse;
use KaririCode\AI\Platform\Provider\ResponsePolicy;
use KaririCode\AI\Platform\Schema\StructuredResponseDecoder;

/**
 * P1 four-gate boundary. No retries, external effects, tools or authority.
 * Host configuration and provider metadata are trusted; model text is not.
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
        if (ChatCapability::StructuredResponse !== $request->capability || !$this->supports($request->capability)) {
            return ChatResult::unsupported();
        }
        if ($request->schema->depth() > $this->policy->maxDepth) {
            throw InvalidResponseSchemaException::unsupported();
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
            throw InvalidSemanticResponseException::rejected();
        }

        return ChatResult::completed($value);
    }

    private function semanticAcceptance(#[\SensitiveParameter] StructuredValue $value): bool
    {
        try {
            return $this->semantics->accepts($value);
        } catch (\Throwable) {
            throw InvalidSemanticResponseException::rejected();
        }
    }
}
