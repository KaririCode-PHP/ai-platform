<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\ServiceClient;

use KaririCode\AI\Platform\Exception\InvalidProviderSetupException;
use KaririCode\ServiceClient\Contract\Interceptor;
use KaririCode\ServiceClient\ValueObject\ServiceRequest;
use KaririCode\ServiceClient\ValueObject\ServiceResponse;

/**
 * Puts the key of a provider into the header of a request, and shows it to
 * nobody else: not to var_dump(), not to print_r() and not to serialize().
 *
 * @internal
 */
final readonly class BearerKey implements Interceptor
{
    /** RFC 6750, section 2.1. */
    private const string TOKEN = '~\A[A-Za-z0-9\-._\~+/]+=*\z~';

    private \SensitiveParameterValue $key;

    /** @throws InvalidProviderSetupException when no Bearer header can carry the key */
    public function __construct(#[\SensitiveParameter] string $key)
    {
        if (1 !== preg_match(self::TOKEN, $key)) {
            throw InvalidProviderSetupException::unusableKey();
        }
        $this->key = new \SensitiveParameterValue('Bearer ' . $key);
    }

    #[\Override]
    public function intercept(#[\SensitiveParameter] ServiceRequest $request, callable $next): ServiceResponse
    {
        return $next($request->withHeaders(['Authorization' => self::text($this->key->getValue())]));
    }

    private static function text(#[\SensitiveParameter] mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }
}
