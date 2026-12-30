<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\RuntimeException;

/**
 * The provider answered, and its response is not one whole answer that can be
 * used. The server, or something between it and this application, does not keep
 * to the Chat Completions format.
 *
 * The call may have cost money all the same. The message says which rule was
 * broken. It repeats neither the prompt nor the answer nor the words of the
 * provider.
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
 * use KaririCode\AI\Platform\Exception\PlatformCode;
 * use KaririCode\AI\Platform\Exception\UnusableCompletionException;
 *
 * try {
 *     throw UnusableCompletionException::severalAnswers();   // a provider does this
 * } catch (UnusableCompletionException $failure) {
 *     assert($failure->errorCode === PlatformCode::UnusableCompletion);
 * }
 * assert(isset($failure));
 * ```
 *
 * References: KC-AI-010-R07; ADR-008.
 *
 * @experimental
 */
final class UnusableCompletionException extends RuntimeException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: PlatformCode::UnusableCompletion, message: $message, previous: $previous);
    }

    public static function notTheFormat(): self
    {
        return new self('The provider did not answer in the Chat Completions format.');
    }

    public static function severalAnswers(): self
    {
        return new self('The provider sent more than one answer to one question.');
    }

    public static function unknownFinishReason(): self
    {
        return new self('The provider does not say how the answer ended, or says it in a way that is not known here.');
    }

    public static function withoutContent(): self
    {
        return new self('The provider says that the answer is complete, and the answer is empty.');
    }

    public static function overTheOutputLimit(): self
    {
        return new self('The provider reports more output tokens than it was allowed, so the ceiling of the call does not hold there.');
    }

    public static function bodyTooLong(): self
    {
        return new self('The response of the provider is too long, and it was not decoded.');
    }

    /** The previous exception has the words of the HTTP client and not the request. */
    public static function cutShort(\Throwable $previous): self
    {
        return new self(message: 'The response of the provider breaks off, or does not say where it ends.', previous: $previous);
    }

    public static function repeated(): self
    {
        return new self('The HTTP client sent the request more than once. Each one can cost money, so the answer is not used.');
    }
}
