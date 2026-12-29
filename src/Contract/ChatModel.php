<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Contract;

use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ChatResult;

/**
 * Synchronous structured chat port (KC-AI-010-R01, P1 only).
 *
 * Preconditions: the request asks for a capability that the model may refuse as
 * unsupported.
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
 * @api
 */
interface ChatModel
{
    public function chat(#[\SensitiveParameter] ChatRequest $request): ChatResult;
}
