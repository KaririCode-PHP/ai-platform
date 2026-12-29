<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\ServiceClient;

use KaririCode\AI\Platform\Core\JsonSchema;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\OutputLimit;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;

/**
 * Writes the body of a request in the Chat Completions format. ADR-008 says
 * what is in it and what is left out.
 *
 * @internal
 */
final readonly class ChatCompletionsRequest
{
    /** Each level of an answer takes two in its schema, and the schema begins at the fourth. */
    private const int DEPTH = 2 * ResponsePolicy::MAX_DEPTH + 4;

    private function __construct() {}

    public static function write(#[\SensitiveParameter] ChatRequest $request, string $model, OutputLimit $limit): string
    {
        $system = '' === $request->system ? [] : [['role' => 'system', 'content' => $request->system]];
        $body = [
            'model' => $model,
            'messages' => [...$system, ['role' => 'user', 'content' => $request->prompt]],
            $limit->field => $limit->tokens,
            ...self::format($request),
        ];

        return json_encode(value: $body, flags: JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, depth: self::DEPTH);
    }

    /** @return array<string, mixed> */
    private static function format(#[\SensitiveParameter] ChatRequest $request): array
    {
        return match ($request->capability) {
            ChatCapability::StructuredResponse => ['response_format' => [
                'type' => 'json_schema',
                'json_schema' => ['name' => 'answer', 'strict' => true, 'schema' => JsonSchema::structure($request->schema)],
            ]],
        };
    }
}
