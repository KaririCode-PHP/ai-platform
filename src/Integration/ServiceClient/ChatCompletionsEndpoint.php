<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\ServiceClient;

use KaririCode\AI\Platform\Exception\InvalidProviderSetupException;
use KaririCode\ServiceClient\Core\ServiceClient;
use KaririCode\ServiceClient\Core\ServiceClientFactory;
use KaririCode\ServiceClient\Core\ServiceConfiguration;
use KaririCode\ServiceClient\Core\Transport\HttpTransport;
use KaririCode\ServiceClient\Core\TransportRegistry;
use KaririCode\ServiceClient\Enum\Protocol;
use KaririCode\ServiceClient\Exception\ConfigurationException;
use KaririCode\ServiceClient\ValueObject\ServiceEndpoint;

/**
 * Where a model answers, and the key that it wants. client() makes the HTTP
 * client for a ChatCompletionsProvider from it.
 *
 * That client repeats nothing, follows no redirect, checks the certificate of
 * the server and stops at a response that is too long. Neither the client nor
 * this object shows the key: not in a dump and not in an exception.
 *
 * The address is the one that the documentation of a server calls the base URL.
 * It ends before "/chat/completions".
 *
 * Preconditions: the key goes over https, or stays on this computer. A server
 * in your own network that speaks plain HTTP gets no key, and everybody in that
 * network can read the questions.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none. The client opens a connection when it is used.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Exception\InvalidProviderSetupException;
 * use KaririCode\AI\Platform\Integration\ServiceClient\ChatCompletionsEndpoint;
 *
 * $local = new ChatCompletionsEndpoint('http://127.0.0.1:11434/v1');
 * $remote = new ChatCompletionsEndpoint('https://models.example/v1', key: 'demo-key');
 *
 * assert(!str_contains(print_r([$remote, $remote->client()], true), 'demo-key'));
 * try {
 *     new ChatCompletionsEndpoint('http://models.example/v1', key: 'demo-key');
 * } catch (InvalidProviderSetupException $refused) {
 *     assert(str_contains($refused->getMessage(), 'Use https.'));
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KC-AI-010-R13; ADR-008; RFC 6750, section 5.3.
 *
 * @experimental
 */
final readonly class ChatCompletionsEndpoint
{
    private const array PORTS = ['http' => 80, 'https' => 443];

    /** What an address is made of. A password, a query or a fragment would be lost without a word. */
    private const array PARTS = ['scheme', 'host', 'port', 'path'];

    private ServiceEndpoint $address;
    private ?BearerKey $key;

    /** @throws InvalidProviderSetupException when the address or the key cannot be used, or others could read the key on its way */
    public function __construct(#[\SensitiveParameter] string $url, #[\SensitiveParameter] ?string $key = null)
    {
        $this->address = self::address($url);
        if (null !== $key && !$this->address->tls && !self::isThisComputer($this->address->host)) {
            throw InvalidProviderSetupException::keyOverPlainHttp();
        }
        $this->key = null === $key ? null : new BearerKey($key);
    }

    public function client(): ServiceClient
    {
        $transports = new TransportRegistry();
        $transports->registerTransport(new HttpTransport(maxResponseBytes: ChatCompletionsProvider::MAX_BODY_BYTES));

        return ServiceClientFactory::create()
            ->withTransports($transports)
            ->configureService(ChatCompletionsProvider::NAME, new ServiceConfiguration($this->address, null === $this->key ? [] : [$this->key]))
            ->build();
    }

    private static function address(#[\SensitiveParameter] string $url): ServiceEndpoint
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        if (false === $parts || !isset(self::PORTS[$scheme], $parts['host']) || [] !== array_diff(array_keys($parts), self::PARTS)) {
            throw InvalidProviderSetupException::unusableUrl();
        }

        try {
            return new ServiceEndpoint(
                host: trim($parts['host'], '[]'),
                port: $parts['port'] ?? self::PORTS[$scheme],
                protocol: Protocol::Http,
                tls: 'https' === $scheme,
                basePath: $parts['path'] ?? '',
            );
        } catch (ConfigurationException) {
            throw InvalidProviderSetupException::unusableUrl();
        }
    }

    /** A name that only looks like this computer is another computer. */
    private static function isThisComputer(string $host): bool
    {
        $isIpv4 = false !== filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);

        return \in_array(strtolower($host), ['localhost', '::1'], true) || ($isIpv4 && str_starts_with($host, '127.'));
    }
}
