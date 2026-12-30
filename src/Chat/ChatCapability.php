<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Chat;

/**
 * Explicit chat features. P1 admits structured responses only.
 * @api
 */
enum ChatCapability: string
{
    case StructuredResponse = 'structured_response';
    case Streaming = 'streaming';
    case ToolCalls = 'tool_calls';
}
