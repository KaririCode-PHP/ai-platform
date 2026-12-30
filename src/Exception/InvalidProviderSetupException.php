<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * The provider or its HTTP client is set up in a way that cannot work or is not
 * safe. Nothing was sent.
 *
 * Preconditions: none.
 *
 * Thread-safety: belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Exception\InvalidProviderSetupException;
 * use KaririCode\AI\Platform\Exception\PlatformCode;
 * use KaririCode\AI\Platform\Integration\ServiceClient\ChatCompletionsEndpoint;
 *
 * try {
 *     new ChatCompletionsEndpoint('https://models.example/v1', "demo-key\n");
 * } catch (InvalidProviderSetupException $refused) {
 *     assert($refused->errorCode === PlatformCode::InvalidProviderSetup);
 *     assert(!str_contains($refused->getMessage(), 'demo-key'));
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KC-AI-010-R07, R13; ADR-008.
 *
 * @experimental
 */
final class InvalidProviderSetupException extends ConfigurationException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: PlatformCode::InvalidProviderSetup, message: $message, previous: $previous);
    }

    public static function unusableUrl(): self
    {
        return new self('The URL of the provider is not an http or https address, or it has a user, a query or a fragment.');
    }

    public static function unusableKey(): self
    {
        return new self('The key of the provider is empty, or has a character that a Bearer token cannot have. Look for a line break at its end.');
    }

    public static function keyOverPlainHttp(): self
    {
        return new self('The key of the provider would go over plain HTTP to another computer. Use https.');
    }

    public static function modelWithoutName(): self
    {
        return new self('The model has no name, or its name is not UTF-8 text.');
    }

    public static function outputLimitBelowOne(): self
    {
        return new self('The output limit is below one token.');
    }

    public static function timeoutOutOfRange(): self
    {
        return new self('The timeout is not above 0 and at most 3600 seconds.');
    }

    /** The previous exception has the words of the HTTP client and not the request. */
    public static function unknownToTheClient(\Throwable $previous): self
    {
        return new self(message: 'The HTTP client is not set up for the service "chat-completions". The previous exception says why.', previous: $previous);
    }
}
