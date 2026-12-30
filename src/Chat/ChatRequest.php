<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Chat;

use KaririCode\AI\Platform\Schema\ObjectSchema;

/**
 * Immutable, explicit synthetic chat request (KC-AI-010-R02/R03).
 * Prompt data grants no authority. Only StructuredResponse is admitted in P1.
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
