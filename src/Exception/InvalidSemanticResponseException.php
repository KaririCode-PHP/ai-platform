<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\RuntimeException;

/**
 * The answer has the right form, and the semantic rule of the application did not accept it.
 *
 * The message does not repeat the answer. When the rule itself failed, its exception is not kept, because it can quote
 * the answer.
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
 * use KaririCode\AI\Platform\Exception\InvalidSemanticResponseException;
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
 *         return new ProviderResponse('local', '2026-01', $done, '{"quantity":50}');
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
 *
 * try {
 *     $model->chat($request);
 * } catch (InvalidSemanticResponseException $refused) {
 *     assert($refused->getCode() === PlatformCode::InvalidSemanticResponse->value);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KC-AI-010-R05, R08; ADR-004.
 *
 * @experimental
 */
final class InvalidSemanticResponseException extends RuntimeException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: PlatformCode::InvalidSemanticResponse, message: $message);
    }

    public static function refused(): self
    {
        return new self('The semantic rule of the application refused the answer of the model.');
    }

    /** The rule threw an exception. */
    public static function ruleFailed(): self
    {
        return new self('The semantic rule of the application failed on the answer of the model.');
    }
}
