<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Integration;

use KaririCode\AI\Platform\Contract\SemanticRule;
use KaririCode\AI\Platform\Core\BoundedChatModel;
use KaririCode\AI\Platform\Core\GovernedInferenceExecutor;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Enum\SettlementStatus;
use KaririCode\AI\Platform\Exception\ProviderRefusedException;
use KaririCode\AI\Platform\Exception\ProviderTimeoutException;
use KaririCode\AI\Platform\Exception\ProviderUnavailableException;
use KaririCode\AI\Platform\Exception\UnusableCompletionException;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\Integration\ServiceClient\ChatCompletionsEndpoint;
use KaririCode\AI\Platform\Integration\ServiceClient\ChatCompletionsProvider;
use KaririCode\AI\Platform\Tests\Double\LateBill;
use KaririCode\AI\Platform\Tests\Support\LoopbackProvider;
use KaririCode\AI\Platform\Tests\Support\ProviderCase;
use KaririCode\AI\Platform\Tests\Support\Shown;
use KaririCode\AI\Platform\Tests\Support\SourceTree;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\OutputLimit;
use KaririCode\AI\Platform\ValueObject\ProviderResponse;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\AI\Platform\ValueObject\StringSchema;
use KaririCode\AI\Platform\ValueObject\StructuredValue;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\ValueObject\ConnectionParams;
use KaririCode\ServiceClient\Core\Interceptor\RetryInterceptor;
use KaririCode\ServiceClient\Core\ServiceClient;
use KaririCode\ServiceClient\Core\ServiceClientFactory;
use KaririCode\ServiceClient\Core\ServiceConfiguration;
use KaririCode\ServiceClient\Core\Transport\HttpTransport;
use KaririCode\ServiceClient\Core\TransportRegistry;
use KaririCode\ServiceClient\Enum\Protocol;
use KaririCode\ServiceClient\ValueObject\ServiceEndpoint;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * One provider and one suite of fixtures for a server on this computer, over plain HTTP and without a key, and for one
 * that is reached as a remote service is: over TLS and with a key. Both listen on this computer.
 */
final class ChatCompletionsTest extends TestCase
{
    private const string KEY = 'demo-key';
    private const string PROMPT = 'Is invoice 42 paid?';
    private const string ANSWER = '{"model":"small:7b","choices":[{"message":{"content":"{\"status\":\"unpaid\"}"},"finish_reason":"stop"}],"usage":{"prompt_tokens":38,"completion_tokens":7}}';

    private ?LoopbackProvider $server = null;

    #[\Override]
    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProviderExternal(ProviderCase::class, 'all')]
    public function aLocalServerGetsOneRequestAndEveryEndHasItsName(ProviderCase $case): void
    {
        $this->server = LoopbackProvider::start([$case->response], $case->delayMs);
        self::assertSame($case->expected, self::outcome($this->server->url, null, $case->timeoutSeconds));

        $requests = $this->server->requests();
        self::assertCount(1, $requests);
        self::assertArrayNotHasKey('authorization', $requests[0]['headers']);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProviderExternal(ProviderCase::class, 'all')]
    public function aRemoteServiceGetsOneRequestAndEveryEndHasItsName(ProviderCase $case): void
    {
        $this->server = LoopbackProvider::startTls([$case->response], $case->delayMs)->trust();
        self::assertSame($case->expected, self::outcome($this->server->url, self::KEY, $case->timeoutSeconds));

        $requests = $this->server->requests();
        self::assertCount(1, $requests);
        self::assertSame('Bearer ' . self::KEY, $requests[0]['headers']['authorization']);
    }

    #[Test]
    public function theServerGetsTheQuestionInTheCommonFormat(): void
    {
        $this->server = LoopbackProvider::start([LoopbackProvider::response(200, self::ANSWER)]);
        self::provider((new ChatCompletionsEndpoint($this->server->url))->client())->complete(self::question());

        [$request] = $this->server->requests();
        self::assertSame('POST /v1/chat/completions HTTP/1.1', $request['line']);
        self::assertSame(['application/json', 'application/json'], [$request['headers']['content-type'], $request['headers']['accept']]);
        self::assertSame(
            '{"model":"small:7b","messages":[{"role":"system","content":"Answer in one word."},{"role":"user","content":"Is invoice 42 paid?"}],"max_tokens":64,'
            . '"response_format":{"type":"json_schema","json_schema":{"name":"answer","strict":true,"schema":{"type":"object","properties":{"status":{"type":"string"}},"required":["status"],"additionalProperties":false}}}}',
            $request['body'],
        );
    }

    #[Test]
    #[Group('fail-closed')]
    public function aServerThatNobodyVouchesForGetsNeitherTheKeyNorTheQuestion(): void
    {
        $this->server = LoopbackProvider::startTls([LoopbackProvider::response(200, self::ANSWER)]);

        try {
            self::provider((new ChatCompletionsEndpoint($this->server->url, self::KEY))->client())->complete(self::question());
            self::fail('Expected the refusal of the certificate.');
        } catch (ProviderUnavailableException $failure) {
            self::assertSame('[AIP_5711] There is no connection to the provider. The previous exception says why.', $failure->getMessage());
            self::assertNull($failure->status);
            self::assertInstanceOf(\ErrorException::class, $failure->getPrevious());
        }
        self::assertSame([], $this->server->requests());
    }

    #[Test]
    #[Group('fail-closed')]
    public function aServerThatIsNotThereIsNamedWithTheReasonOfTheNetwork(): void
    {
        $this->server = LoopbackProvider::start([]);
        $this->server->stop();

        try {
            self::provider((new ChatCompletionsEndpoint($this->server->url))->client())->complete(self::question());
            self::fail('Expected a failure of the connection.');
        } catch (ProviderUnavailableException $failure) {
            self::assertSame('Connection refused', $failure->getPrevious()?->getMessage());
        }
    }

    /** The interceptor of the client that repeats a 503 also repeats a POST. The bill can then have two lines. */
    #[Test]
    #[Group('fail-closed')]
    public function anAnswerThatTookTwoRequestsIsNotUsed(): void
    {
        $this->server = LoopbackProvider::start([LoopbackProvider::response(503, ''), LoopbackProvider::response(200, self::ANSWER)]);

        try {
            self::provider(self::repeatingClient($this->server->url))->complete(self::question());
            self::fail('Expected the refusal of the answer.');
        } catch (UnusableCompletionException $refused) {
            self::assertSame('[AIP_5715] The HTTP client sent the request more than once. Each one can cost money, so the answer is not used.', $refused->getMessage());
        }
        self::assertCount(2, $this->server->requests());
    }

    #[Test]
    public function aGovernedQuestionGoesOverTheWireOnceAndItsAnswerWaitsForItsCost(): void
    {
        $this->server = LoopbackProvider::start([LoopbackProvider::response(200, self::ANSWER)]);
        $bill = new LateBill();
        $executor = self::executor($this->server->url, $bill);

        $governed = $executor->execute('acme', self::reservation(), self::question());
        self::assertSame([SettlementStatus::HeldUnknown, null], [$governed->status, $governed->result]);
        self::assertNotNull($governed->withheld);

        $bill->micros = 1_200;
        $governed = $executor->settle('acme', $governed->withheld);
        self::assertSame(['unpaid', 38, 7], [$governed->result?->value?->fields['status'], $governed->result?->inputTokens, $governed->result?->outputTokens]);
        self::assertSame(1_200, $governed->actualMicros);
        self::assertCount(1, $this->server->requests());
    }

    /** A server can send a bill for a call that it refused, so only evidence frees the ceiling. */
    #[Test]
    #[Group('fail-closed')]
    public function aRefusedKeyHoldsTheCeilingAndTheResultSaysWhy(): void
    {
        $this->server = LoopbackProvider::start([LoopbackProvider::response(401, '{"error":{"message":"Incorrect API key"}}')]);
        $governed = self::executor($this->server->url, new LateBill())->execute('acme', self::reservation(), self::question());

        self::assertSame([SettlementStatus::HeldUnknown, null], [$governed->status, $governed->withheld]);
        self::assertInstanceOf(ProviderRefusedException::class, $governed->failure);
        self::assertSame(401, $governed->failure->status);
    }

    /** @return array<string, int|string|null> what the application gets, as a fixture writes it */
    private static function outcome(string $url, ?string $key, float $timeoutSeconds): array
    {
        try {
            $response = Shown::withArguments(static fn(): ProviderResponse => self::provider((new ChatCompletionsEndpoint($url, $key))->client(), $timeoutSeconds)->complete(self::question()));
        } catch (UnusableCompletionException|ProviderTimeoutException $failure) {
            return self::named($failure);
        } catch (ProviderRefusedException|ProviderUnavailableException $failure) {
            return self::named($failure) + ['status' => $failure->status];
        }
        self::assertInstanceOf(ProviderResponse::class, $response);
        self::assertSame(ChatCompletionsProvider::NAME, $response->provider);

        return [
            'outcome' => $response->outcome->value,
            'revision' => $response->revision,
            'body' => $response->body,
            'inputTokens' => $response->inputTokens,
            'outputTokens' => $response->outputTokens,
        ];
    }

    /** @return array{failure: string, message: string} */
    private static function named(\Throwable $failure): array
    {
        $shown = Shown::failure($failure);
        self::assertStringContainsString('ChatCompletionsProvider::complete', $shown);
        foreach ([self::KEY, self::PROMPT, 'Answer in one word', 'Incorrect API key'] as $secret) {
            self::assertStringNotContainsString($secret, $shown);
        }

        return ['failure' => (new \ReflectionClass($failure))->getShortName(), 'message' => $failure->getMessage()];
    }

    private static function provider(ServiceClient $client, float $timeoutSeconds = 5.0): ChatCompletionsProvider
    {
        return new ChatCompletionsProvider(client: $client, model: 'small:7b', limit: OutputLimit::maxTokens(64), timeoutSeconds: $timeoutSeconds);
    }

    private static function repeatingClient(string $url): ServiceClient
    {
        $transports = new TransportRegistry();
        $transports->registerTransport(new HttpTransport());
        $endpoint = new ServiceEndpoint(host: '127.0.0.1', port: (int) parse_url($url, PHP_URL_PORT), protocol: Protocol::Http, tls: false, basePath: '/v1');
        $repeat = new RetryInterceptor(maxAttempts: 2, sleep: static function (int $milliseconds): void {});

        return ServiceClientFactory::create()->withTransports($transports)
            ->configureService(ChatCompletionsProvider::NAME, new ServiceConfiguration($endpoint, [$repeat]))
            ->build();
    }

    private static function executor(string $url, LateBill $bill): GovernedInferenceExecutor
    {
        $db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
        $db->executeStatement(SourceTree::read('resources/database/budget.sql'));
        $db->executeStatement("INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES ('acme', 'USD', '2026-12', 5000)");
        $semantics = new class implements SemanticRule {
            #[\Override]
            public function accepts(StructuredValue $value): bool
            {
                return \in_array($value->fields['status'], ['paid', 'unpaid'], true);
            }
        };
        $policy = new ResponsePolicy(provider: ChatCompletionsProvider::NAME, revision: 'small:7b', maxBytes: 4_096, maxDepth: 8);

        return new GovernedInferenceExecutor(
            model: new BoundedChatModel(provider: self::provider((new ChatCompletionsEndpoint($url))->client()), policy: $policy, semantics: $semantics),
            store: new DatabaseBudgetStore($db, static fn(): \DateTimeImmutable => new \DateTimeImmutable('2026-12-29 10:00:00 UTC')),
            authority: $bill,
        );
    }

    private static function reservation(): Reservation
    {
        $reservation = Reservation::create(
            scope: new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: '2026-12'),
            key: new ReservationKey(id: 'question-7-attempt-1', invocation: 'question-7', attempt: 'attempt-1'),
            ceiling: 5_000,
        );
        self::assertNotNull($reservation);

        return $reservation;
    }

    private static function question(): ChatRequest
    {
        return new ChatRequest(
            prompt: self::PROMPT,
            capability: ChatCapability::StructuredResponse,
            schema: new ObjectSchema(['status' => new StringSchema(1, 16)]),
            system: 'Answer in one word.',
        );
    }
}
