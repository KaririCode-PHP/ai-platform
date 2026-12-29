<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\Exception\RuntimeException;

/**
 * The answer of the model is not what the request asked for. It does not become a value.
 *
 * The message says which rule the answer broke. It repeats neither the answer nor what the JSON reader said about it.
 *
 * Preconditions: none.
 *
 * Thread-safety: belongs to the request that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Contract\ChatProvider;
 * use KaririCode\AI\Platform\Contract\SemanticRule;
 * use KaririCode\AI\Platform\Core\BoundedChatModel;
 * use KaririCode\AI\Platform\Enum\ChatCapability;
 * use KaririCode\AI\Platform\Enum\ProviderOutcome;
 * use KaririCode\AI\Platform\Exception\InvalidStructuredResponseException;
 * use KaririCode\AI\Platform\Exception\PlatformCode;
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
 *         return new ProviderResponse('local', '2026-01', $done, '{"quantity":"3"}');
 *     }
 * };
 * $semantics = new class implements SemanticRule {
 *     public function accepts(StructuredValue $value): bool
 *     {
 *         return true;
 *     }
 * };
 * $policy = new ResponsePolicy('local', '2026-01', maxBytes: 4_096, maxDepth: 8);
 * $model = new BoundedChatModel($provider, $policy, $semantics);
 * $request = new ChatRequest('Quantity ordered?', ChatCapability::StructuredResponse,
 *     new ObjectSchema(['quantity' => new IntegerSchema(1, 99)]));
 *
 * try {
 *     $model->chat($request);   // text where the schema asks for an integer
 * } catch (InvalidStructuredResponseException $refused) {
 *     assert($refused->getCode() === PlatformCode::InvalidStructuredResponse->value);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KC-AI-010-R05, R08; ADR-004.
 *
 * @experimental
 */
final class InvalidStructuredResponseException extends RuntimeException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: PlatformCode::InvalidStructuredResponse, message: $message);
    }

    /** Not JSON, more than one value, a name twice in one object, or deeper than the response policy admits. */
    public static function notStrictJson(): self
    {
        return new self('The answer of the model is not one strict JSON value.');
    }

    /** A field too many or missing, another type, or a value outside of its limits. Nothing is converted. */
    public static function outsideTheSchema(): self
    {
        return new self('The answer of the model does not fit the schema of the request.');
    }

    /** A list, a fraction, true, false, null, or a name that is a number. */
    public static function notDescribable(): self
    {
        return new self('The answer of the model holds a value that no schema describes.');
    }

    public static function tooDeep(): self
    {
        return new self('The answer of the model has more than ' . ResponsePolicy::MAX_DEPTH . ' levels.');
    }
}
