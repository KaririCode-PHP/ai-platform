<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Chat;

use KaririCode\AI\Platform\Schema\ObjectSchema;

/**
 * Immutable, explicit synthetic chat request (KC-AI-010-R02/R03).
 * Prompt data grants no authority. Only StructuredResponse is admitted in P1.
 *
 * Preconditions: the prompt is synthetic data; the schema says what the answer
 * must hold.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Chat\ChatCapability;
 * use KaririCode\AI\Platform\Chat\ChatRequest;
 * use KaririCode\AI\Platform\Schema\IntegerSchema;
 * use KaririCode\AI\Platform\Schema\ObjectSchema;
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
    public function __construct(
        #[\SensitiveParameter]
        public string $prompt,
        public ChatCapability $capability,
        public ObjectSchema $schema,
    ) {}
}
