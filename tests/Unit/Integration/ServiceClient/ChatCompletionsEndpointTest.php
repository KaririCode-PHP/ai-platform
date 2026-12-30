<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Integration\ServiceClient;

use KaririCode\AI\Platform\Exception\InvalidProviderSetupException;
use KaririCode\AI\Platform\Integration\ServiceClient\ChatCompletionsEndpoint;
use KaririCode\AI\Platform\Tests\Support\Shown;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ChatCompletionsEndpointTest extends TestCase
{
    private const string KEY = 'demo-key_1.2~3+4/5==';

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('addresses')]
    public function anAddressThatIsNotAnHttpAddressIsRefused(string $url): void
    {
        self::refused($url, null, '[AIP_5714] The URL of the provider is not an http or https address, or it has a user, a query or a fragment.');
    }

    /** @return iterable<string, array{string}> */
    public static function addresses(): iterable
    {
        yield 'nothing' => [''];
        yield 'no scheme' => ['models.example/v1'];
        yield 'another scheme' => ['ftp://models.example/v1'];
        yield 'a file' => ['file:///etc/passwd'];
        yield 'no host' => ['https:///v1'];
        yield 'no address' => ['http://:80'];
        yield 'a host that is none' => ['https://models_example/v1'];
        yield 'port 0' => ['https://models.example:0/v1'];
        yield 'a space in the path' => ['https://models.example/v 1'];
        yield 'a user' => ['https://ana@models.example/v1'];
        yield 'a user and a password' => ['https://' . 'ana:secret' . '@models.example/v1'];
        yield 'a password without a user' => ['https://' . ':secret' . '@models.example/v1'];
        yield 'a query' => ['https://models.example/v1?key=secret'];
        yield 'an empty query' => ['https://models.example/v1?'];
        yield 'a fragment' => ['https://models.example/v1#chat'];
    }

    /** A blank or a line break at the end is what a key from a file often has. */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('keys')]
    public function aKeyThatNoHeaderCanCarryIsRefusedAndNotRepeated(string $key): void
    {
        self::refused('https://models.example/v1', $key, '[AIP_5714] The key of the provider is empty, or has a character that a Bearer token cannot have. Look for a line break at its end.');
    }

    /** @return iterable<string, array{string}> */
    public static function keys(): iterable
    {
        yield 'nothing' => [''];
        yield 'a line break at its end' => ["demo-key\n"];
        yield 'another header' => ["demo-key\r\nX-Admin: 1"];
        yield 'a blank' => ['demo key'];
        yield 'the name of the scheme' => ['Bearer demo-key'];
        yield 'a letter that is not ASCII' => ['demo-chavé'];
        yield 'an equals sign inside' => ['demo=key'];
        yield 'equals signs only' => ['=='];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('otherComputers')]
    public function aKeyDoesNotGoOverPlainHttpToAnotherComputer(string $url): void
    {
        self::refused($url, self::KEY, '[AIP_5714] The key of the provider would go over plain HTTP to another computer. Use https.');
    }

    /** @return iterable<string, array{string}> */
    public static function otherComputers(): iterable
    {
        yield 'a name' => ['http://models.example/v1'];
        yield 'a scheme in capitals' => ['HTTP://models.example/v1'];
        yield 'a computer in the same network' => ['http://192.168.0.7:11434/v1'];
        yield 'every address of this computer' => ['http://0.0.0.0:11434/v1'];
        yield 'a name that begins like this computer' => ['http://localhost.example/v1'];
        yield 'a name that begins like its address' => ['http://127.0.0.1.example/v1'];
        yield 'a name that ends like it' => ['http://my-localhost/v1'];
        yield 'an address in a form that not everybody reads alike' => ['http://127.1/v1'];
        yield 'another IPv6 address' => ['http://[2001:db8::1]:11434/v1'];
        yield 'an IPv4 address inside of IPv6' => ['http://[::ffff:127.0.0.1]:11434/v1'];
    }

    #[Test]
    #[DoesNotPerformAssertions]
    #[DataProvider('placesForAKey')]
    public function aKeyMayGoOverTlsOrStayOnThisComputer(string $url): void
    {
        new ChatCompletionsEndpoint($url, self::KEY);
    }

    /** @return iterable<string, array{string}> */
    public static function placesForAKey(): iterable
    {
        yield 'over TLS' => ['https://models.example/v1'];
        yield 'over TLS, to a port and without a path' => ['https://models.example:8443'];
        yield 'over TLS, to an IPv6 address' => ['https://[2001:db8::1]/v1'];
        yield 'to this computer by its name' => ['http://localhost:11434/v1'];
        yield 'to this computer by its name in capitals' => ['http://LOCALHOST:11434/v1'];
        yield 'to this computer by its address' => ['http://127.0.0.1:11434/v1'];
        yield 'to this computer by another of its addresses' => ['http://127.8.9.10:11434/v1'];
        yield 'to this computer by its IPv6 address' => ['http://[::1]:11434/v1'];
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aServerInTheSameNetworkNeedsNoKey(): void
    {
        new ChatCompletionsEndpoint('http://192.168.0.7:11434/v1');
    }

    #[Test]
    #[Group('fail-closed')]
    public function nothingThatShowsTheEndpointOrItsClientShowsTheKey(): void
    {
        $endpoint = new ChatCompletionsEndpoint('https://models.example/v1', self::KEY);

        foreach ([$endpoint, $endpoint->client()] as $object) {
            $shown = Shown::dump($object);
            self::assertStringContainsString('models.example', $shown);
            self::assertStringNotContainsString('demo-key', $shown);
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function aClientWithAKeyCannotBeWrittenAway(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('SensitiveParameterValue');
        serialize((new ChatCompletionsEndpoint('https://models.example/v1', self::KEY))->client());
    }

    private static function refused(string $url, ?string $key, string $message): void
    {
        try {
            Shown::withArguments(static fn(): mixed => new ChatCompletionsEndpoint($url, $key));
            self::fail('Expected a refusal.');
        } catch (InvalidProviderSetupException $refused) {
            self::assertSame($message, $refused->getMessage());
            $shown = Shown::failure($refused);
            foreach (['secret', 'demo'] as $secret) {
                self::assertStringNotContainsString($secret, $shown);
            }
        }
    }
}
