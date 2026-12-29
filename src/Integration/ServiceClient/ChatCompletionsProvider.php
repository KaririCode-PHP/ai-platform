<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\ServiceClient;

use KaririCode\AI\Platform\Contract\ChatProvider;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidProviderSetupException;
use KaririCode\AI\Platform\Exception\ProviderRefusedException;
use KaririCode\AI\Platform\Exception\ProviderTimeoutException;
use KaririCode\AI\Platform\Exception\ProviderUnavailableException;
use KaririCode\AI\Platform\Exception\UnusableCompletionException;
use KaririCode\AI\Platform\ValueObject\CapabilitySet;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\OutputLimit;
use KaririCode\AI\Platform\ValueObject\ProviderResponse;
use KaririCode\ServiceClient\Core\ServiceClient;
use KaririCode\ServiceClient\Exception\CircuitOpenException;
use KaririCode\ServiceClient\Exception\ConfigurationException;
use KaririCode\ServiceClient\Exception\ConnectionFailedException;
use KaririCode\ServiceClient\Exception\ResponseTooLargeException;
use KaririCode\ServiceClient\Exception\TimeoutException;
use KaririCode\ServiceClient\Exception\TransportErrorException;
use KaririCode\ServiceClient\ValueObject\CallResult;
use KaririCode\ServiceClient\ValueObject\ServiceRequest;

/**
 * Asks any model that answers in the Chat Completions format, on this computer
 * or far away. It needs kariricode/service-client.
 *
 * One complete() is one request with a limit on the output. Nothing is repeated
 * and no redirect is followed. An answer is used when it is whole and says how
 * it ended. ADR-008 has the table of everything that can come back.
 *
 * In a ResponsePolicy the provider is NAME, and the revision is the name of the
 * model as the server writes it in its response. Some servers write a longer
 * one than you asked for.
 *
 * ChatCompletionsEndpoint makes the client for it. A client of your own needs a
 * service with the name NAME, whose address ends before "/chat/completions".
 * Leave out everything that repeats a request, and keep the key out of its logs
 * yourself.
 *
 * Preconditions: the model has a name in UTF-8. The timeout is above 0 and at
 * most 3600 seconds. It limits each wait for data, and a server usually sends
 * nothing before its answer is ready, so take the longest time that an answer
 * needs.
 *
 * Thread-safety: as safe as its client. The one of ChatCompletionsEndpoint is.
 *
 * Side effects: complete() sends one request. capabilities() sends none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Enum\ChatCapability;
 * use KaririCode\AI\Platform\Enum\ProviderOutcome;
 * use KaririCode\AI\Platform\Integration\ServiceClient\ChatCompletionsProvider;
 * use KaririCode\AI\Platform\ValueObject\ChatRequest;
 * use KaririCode\AI\Platform\ValueObject\ObjectSchema;
 * use KaririCode\AI\Platform\ValueObject\OutputLimit;
 * use KaririCode\AI\Platform\ValueObject\StringSchema;
 * use KaririCode\ServiceClient\Contract\Transport;
 * use KaririCode\ServiceClient\Core\ServiceClientFactory;
 * use KaririCode\ServiceClient\Core\ServiceConfiguration;
 * use KaririCode\ServiceClient\Core\TransportRegistry;
 * use KaririCode\ServiceClient\Enum\Protocol;
 * use KaririCode\ServiceClient\ValueObject\ServiceEndpoint;
 * use KaririCode\ServiceClient\ValueObject\ServiceRequest;
 * use KaririCode\ServiceClient\ValueObject\ServiceResponse;
 *
 * // In your application: $client = (new ChatCompletionsEndpoint($url, $key))->client();
 * $transports = new TransportRegistry();
 * $transports->registerTransport(new class implements Transport {
 *     public function send(ServiceRequest $request): ServiceResponse
 *     {
 *         return new ServiceResponse(200, '{"model":"small:7b","choices":[{
 *             "message":{"content":"{\"status\":\"unpaid\"}"},"finish_reason":"stop"}],
 *             "usage":{"prompt_tokens":38,"completion_tokens":7}}');
 *     }
 *     public function supports(Protocol $protocol): bool
 *     {
 *         return $protocol === Protocol::Http;
 *     }
 * });
 * $client = ServiceClientFactory::create()->withTransports($transports)->configureService(
 *     ChatCompletionsProvider::NAME,
 *     new ServiceConfiguration(new ServiceEndpoint('models.example', 443, Protocol::Http, basePath: '/v1')),
 * )->build();
 *
 * $provider = new ChatCompletionsProvider($client, 'small:7b', OutputLimit::maxTokens(64), timeoutSeconds: 60.0);
 * $response = $provider->complete(new ChatRequest('Is invoice 42 paid?',
 *     ChatCapability::StructuredResponse, new ObjectSchema(['status' => new StringSchema(1, 16)])));
 *
 * assert($response->outcome === ProviderOutcome::Completed && $response->revision === 'small:7b');
 * assert($response->body === '{"status":"unpaid"}' && $response->outputTokens === 7);
 * ```
 *
 * References: KC-AI-010-R07, R12, R13; ADR-007, ADR-008.
 *
 * @experimental
 */
final readonly class ChatCompletionsProvider implements ChatProvider
{
    /** The service that the client must know, and the provider that a ResponsePolicy names. */
    public const string NAME = 'chat-completions';

    /** A response is refused above this size, before it is decoded. */
    public const int MAX_BODY_BYTES = 2_097_152;

    private const float LONGEST_TIMEOUT = 3_600.0;

    /** @throws InvalidProviderSetupException when the model has no name, or the timeout is out of its range */
    public function __construct(
        private ServiceClient $client,
        private string $model,
        private OutputLimit $limit,
        private float $timeoutSeconds,
    ) {
        if ('' === $model || !mb_check_encoding($model, 'UTF-8')) {
            throw InvalidProviderSetupException::modelWithoutName();
        }
        // NAN is not above 0 either.
        if (!($timeoutSeconds > 0.0 && $timeoutSeconds <= self::LONGEST_TIMEOUT)) {
            throw InvalidProviderSetupException::timeoutOutOfRange();
        }
    }

    #[\Override]
    public function capabilities(): CapabilitySet
    {
        return new CapabilitySet(ChatCapability::StructuredResponse);
    }

    /**
     * @throws InvalidProviderResponseException the client failed in a way that has no name here
     * @throws InvalidProviderSetupException the client does not know the service, and nothing was sent
     * @throws ProviderRefusedException the provider refused the key, the address, the model or the request
     * @throws ProviderTimeoutException no answer came within the timeout
     * @throws ProviderUnavailableException there is no connection, or the provider cannot answer now
     * @throws UnusableCompletionException the response is not one whole answer, or it took more than one request
     */
    #[\Override]
    public function complete(#[\SensitiveParameter] ChatRequest $request): ProviderResponse
    {
        $call = ServiceRequest::http(
            service: self::NAME,
            method: 'POST',
            path: '/chat/completions',
            payload: ChatCompletionsRequest::write(request: $request, model: $this->model, limit: $this->limit),
        )->withHeaders(['Content-Type' => 'application/json', 'Accept' => 'application/json'])->withTimeout($this->timeoutSeconds);

        $result = $this->send($call);
        if (1 !== $result->attemptCount) {
            throw UnusableCompletionException::repeated();
        }
        self::requireSuccess($result->response->statusCode);

        $response = ChatCompletionsResponse::read(self::measured($result->response->body));
        if (null !== $response->outputTokens && $response->outputTokens > $this->limit->tokens) {
            throw UnusableCompletionException::overTheOutputLimit();
        }

        return $response;
    }

    /**
     * The exceptions of the client hold the request in their trace, with the key and the prompt. So they end here, and
     * only the reason of a failure goes on.
     */
    private function send(#[\SensitiveParameter] ServiceRequest $call): CallResult
    {
        try {
            return $this->client->call($call);
        } catch (TimeoutException) {
            throw ProviderTimeoutException::noAnswer();
        } catch (ResponseTooLargeException) {
            throw UnusableCompletionException::bodyTooLong();
        } catch (TransportErrorException $failure) {
            throw UnusableCompletionException::cutShort(new \ErrorException(self::reason($failure)));
        } catch (ConnectionFailedException|CircuitOpenException $failure) {
            throw ProviderUnavailableException::unreachable(new \ErrorException(self::reason($failure)));
        } catch (ConfigurationException $failure) {
            throw InvalidProviderSetupException::unknownToTheClient(new \ErrorException(self::reason($failure)));
        } catch (\Throwable) {
            throw InvalidProviderResponseException::providerFailed();
        }
    }

    private static function reason(\Throwable $failure): string
    {
        return ($failure->getPrevious() ?? $failure)->getMessage();
    }

    private static function requireSuccess(int $status): void
    {
        match (true) {
            200 === $status => null,
            $status < 300 => throw UnusableCompletionException::notTheFormat(),
            $status < 400 => throw ProviderRefusedException::redirected($status),
            $status < 500 => self::refuse($status),
            default => throw ProviderUnavailableException::failed($status),
        };
    }

    private static function refuse(int $status): never
    {
        throw match ($status) {
            401, 402, 403 => ProviderRefusedException::keyOrAccount($status),
            404, 405, 410 => ProviderRefusedException::addressOrModel($status),
            408, 425, 429 => ProviderUnavailableException::busy($status),
            default => ProviderRefusedException::request($status),
        };
    }

    /** A client of the application may have a higher limit than this one, or give something that is no text. */
    private static function measured(#[\SensitiveParameter] mixed $body): string
    {
        if (!\is_string($body)) {
            throw UnusableCompletionException::notTheFormat();
        }
        if (\strlen($body) > self::MAX_BODY_BYTES) {
            throw UnusableCompletionException::bodyTooLong();
        }

        return $body;
    }
}
