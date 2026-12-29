<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Exception\InvalidChatRequestException;

/**
 * One question to a model, and the form that its answer must have.
 *
 * The prompt is data for the model. It gives nobody a right: a tenant or a
 * permission never comes from it, nor from the answer.
 *
 * Preconditions: the prompt is UTF-8 text.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Enum\ChatCapability;
 * use KaririCode\AI\Platform\ValueObject\ChatRequest;
 * use KaririCode\AI\Platform\ValueObject\IntegerSchema;
 * use KaririCode\AI\Platform\ValueObject\ObjectSchema;
 *
 * $request = new ChatRequest(
 *     prompt: 'How many units does order 42 ask for?',
 *     capability: ChatCapability::StructuredResponse,
 *     schema: new ObjectSchema(['quantity' => new IntegerSchema(1, 99)]),
 * );
 *
 * assert($request->schema->depth() === 1);
 * ```
 *
 * References: KC-AI-010-R02, R03; ADR-004.
 *
 * @api
 */
final readonly class ChatRequest
{
    /** @throws InvalidChatRequestException when the prompt is not UTF-8 text */
    public function __construct(
        #[\SensitiveParameter]
        public string $prompt,
        public ChatCapability $capability,
        public ObjectSchema $schema,
    ) {
        if (!mb_check_encoding($prompt, 'UTF-8')) {
            throw InvalidChatRequestException::promptIsNotUtf8();
        }
    }
}
