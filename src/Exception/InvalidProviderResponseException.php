<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\RuntimeException;

/**
 * What came back from the provider is no answer that this application can use, or nothing came back.
 *
 * The call may have cost money all the same. The message says which rule was broken. It repeats neither the prompt nor
 * the answer nor the words of the provider.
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
 * use KaririCode\AI\Platform\Enum\ProviderOutcome;
 * use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
 * use KaririCode\AI\Platform\Exception\PlatformCode;
 * use KaririCode\AI\Platform\ValueObject\ProviderResponse;
 * use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
 *
 * $policy = new ResponsePolicy('local', '2026-01', maxBytes: 4_096, maxDepth: 8);
 * $response = new ProviderResponse('local', '2025-07', ProviderOutcome::Completed, '{"quantity":3}');
 *
 * try {
 *     $policy->admit($response);   // another revision of the model has answered
 * } catch (InvalidProviderResponseException $refused) {
 *     assert($refused->errorCode === PlatformCode::InvalidProviderResponse);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KC-AI-010-R08; ADR-004.
 *
 * @experimental
 */
final class InvalidProviderResponseException extends RuntimeException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: PlatformCode::InvalidProviderResponse, message: $message);
    }

    public static function capabilitiesUnknown(): self
    {
        return new self('The provider could not say what it can do, and nothing was sent.');
    }

    public static function providerFailed(): self
    {
        return new self('The provider has failed. Its own words can hold the prompt, so they are not repeated.');
    }

    public static function ofAnotherIdentity(): self
    {
        return new self('The response comes from another provider or another revision than the policy names.');
    }

    public static function tooLong(): self
    {
        return new self('The answer of the model is longer than the policy allows.');
    }

    public static function tooDeep(): self
    {
        return new self('The answer of the model is nested deeper than the policy allows.');
    }
}
