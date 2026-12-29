<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Contract;

use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ChatResult;

/**
 * Answers one question with a checked value. GovernedInferenceExecutor reaches a
 * model through it.
 *
 * BoundedChatModel is the one of this library. Your application writes its own for
 * a test, or to put something in front of a model, for example a cache. Whoever
 * writes one vouches for the checks: a value that it returns counts as checked.
 *
 * Preconditions: none.
 *
 * Thread-safety: left to the implementation.
 *
 * Side effects: an implementation may call its provider.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Contract\ChatModel;
 * use KaririCode\AI\Platform\Enum\ChatCapability;
 * use KaririCode\AI\Platform\ValueObject\ChatRequest;
 * use KaririCode\AI\Platform\ValueObject\ChatResult;
 * use KaririCode\AI\Platform\ValueObject\IntegerSchema;
 * use KaririCode\AI\Platform\ValueObject\ObjectSchema;
 * use KaririCode\AI\Platform\ValueObject\StructuredValue;
 * use KaririCode\Serializer\ValueObject\JsonObject;
 *
 * // a model for the tests of your application
 * $model = new class implements ChatModel {
 *     public function chat(ChatRequest $request): ChatResult
 *     {
 *         $decoded = new JsonObject(['quantity' => 3]);
 *         return ChatResult::completed(StructuredValue::fromDecoded($decoded));
 *     }
 * };
 * $result = $model->chat(new ChatRequest('Quantity ordered?', ChatCapability::StructuredResponse,
 *     new ObjectSchema(['quantity' => new IntegerSchema(1, 99)])));
 *
 * assert($result->value?->fields['quantity'] === 3);
 * ```
 *
 * References: KC-AI-010-R01; ADR-004.
 *
 * @experimental
 */
interface ChatModel
{
    public function chat(#[\SensitiveParameter] ChatRequest $request): ChatResult;
}
