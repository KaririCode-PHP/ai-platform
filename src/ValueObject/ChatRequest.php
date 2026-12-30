<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Exception\InvalidChatRequestException;

/**
 * One question to a model, and the form that its answer must have.
 *
 * - $prompt is the question. It can hold what a person wrote or what a document
 *   says.
 * - $system is what your application tells the model before the question, for
 *   example how to answer. Leave out what a person wrote.
 *
 * Both are data for the model. Neither gives anybody a right: a tenant or a
 * permission never comes from them, nor from the answer. A model can also
 * follow the prompt against the system text, so no rule of yours may depend on
 * it.
 *
 * Preconditions: the prompt and the system text are UTF-8.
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
 *     system: 'Answer with the numbers of the order only.',
 * );
 *
 * assert($request->schema->depth() === 1);
 * ```
 *
 * References: KC-AI-010-R02, R03; ADR-004.
 *
 * @experimental
 */
final readonly class ChatRequest
{
    /** @throws InvalidChatRequestException when the prompt or the system text is not UTF-8 */
    public function __construct(
        #[\SensitiveParameter]
        public string $prompt,
        public ChatCapability $capability,
        public ObjectSchema $schema,
        #[\SensitiveParameter]
        public string $system = '',
    ) {
        if (!mb_check_encoding($prompt, 'UTF-8')) {
            throw InvalidChatRequestException::promptIsNotUtf8();
        }
        if (!mb_check_encoding($system, 'UTF-8')) {
            throw InvalidChatRequestException::systemIsNotUtf8();
        }
    }
}
