<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\ValidationException;

/**
 * A prompt or a system text that no provider could receive. It is refused when
 * the request is made, before anything is reserved or sent. The message does not
 * repeat it.
 *
 * Preconditions: none.
 *
 * Thread-safety: belongs to the request that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Enum\ChatCapability;
 * use KaririCode\AI\Platform\Exception\InvalidChatRequestException;
 * use KaririCode\AI\Platform\Exception\PlatformCode;
 * use KaririCode\AI\Platform\ValueObject\ChatRequest;
 * use KaririCode\AI\Platform\ValueObject\ObjectSchema;
 *
 * try {
 *     new ChatRequest("\xFF", ChatCapability::StructuredResponse, new ObjectSchema([]));   // not UTF-8
 * } catch (InvalidChatRequestException $refused) {
 *     assert($refused->errorCode === PlatformCode::InvalidChatRequest);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KC-AI-010-R03.
 *
 * @experimental
 */
final class InvalidChatRequestException extends ValidationException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: PlatformCode::InvalidChatRequest, message: $message);
    }

    public static function promptIsNotUtf8(): self
    {
        return new self('The prompt is not UTF-8 text.');
    }

    public static function systemIsNotUtf8(): self
    {
        return new self('The system text is not UTF-8 text.');
    }
}
