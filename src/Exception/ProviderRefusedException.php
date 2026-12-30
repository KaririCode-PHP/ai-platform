<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * The provider does not serve this call, and the same call later will not do
 * better. Somebody has to change the key, the address, the model or the request.
 *
 * $status is the number of the HTTP status. The words of the provider are not
 * repeated, because the prompt or a part of the key can be in them.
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
 * use KaririCode\AI\Platform\Exception\ProviderRefusedException;
 *
 * try {
 *     throw ProviderRefusedException::keyOrAccount(401);   // a provider does this
 * } catch (ProviderRefusedException $failure) {
 *     assert($failure->errorCode === PlatformCode::ProviderRefused);
 *     assert($failure->status === 401);
 * }
 * assert(isset($failure));
 * ```
 *
 * References: KC-AI-010-R07; ADR-008.
 *
 * @experimental
 */
final class ProviderRefusedException extends ConfigurationException
{
    private function __construct(string $message, public readonly int $status)
    {
        parent::__construct(errorCode: PlatformCode::ProviderRefused, message: $message);
    }

    public static function redirected(int $status): self
    {
        return new self('The provider sends the call to another address. The key and the prompt do not follow it.', $status);
    }

    public static function keyOrAccount(int $status): self
    {
        return new self('The provider refused the key, or its account may not use this model.', $status);
    }

    public static function addressOrModel(int $status): self
    {
        return new self('The provider does not know this address or this model.', $status);
    }

    public static function request(int $status): self
    {
        return new self('The provider refused the request. It can be too long, or the model does not know a part of it.', $status);
    }
}
