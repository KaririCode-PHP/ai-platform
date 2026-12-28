<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Chat;

/**
 * Explicit chat features. P1 admits structured responses only.
 *
 * Preconditions: none.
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
 * use KaririCode\AI\Platform\Schema\ObjectSchema;
 *
 * $request = new ChatRequest('Ship order 42.', ChatCapability::ToolCalls, new ObjectSchema([]));
 *
 * assert($request->capability->value === 'tool_calls');   // P1 answers it as unsupported
 * assert(ChatCapability::from('structured_response') === ChatCapability::StructuredResponse);
 * ```
 *
 * References: KC-AI-010-R02; ADR-004.
 *
 * @api
 */
enum ChatCapability: string
{
    case StructuredResponse = 'structured_response';
    case Streaming = 'streaming';
    case ToolCalls = 'tool_calls';
}
