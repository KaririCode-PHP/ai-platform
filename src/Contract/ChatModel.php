<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Contract;

use KaririCode\AI\Platform\Chat\ChatRequest;
use KaririCode\AI\Platform\Chat\ChatResult;

/**
 * Synchronous structured chat port (KC-AI-010-R01, P1 only).
 * @api
 */
interface ChatModel
{
    public function chat(#[\SensitiveParameter] ChatRequest $request): ChatResult;
}
