<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidResponsePolicyException;

/**
 * Which provider and which revision of a model may answer, and how long and how
 * deep the answer may be. Your application decides that, and no response can
 * change it.
 *
 * It looks at an answer that has arrived. How much the network may deliver, and
 * how long you wait for it, are settings of the provider. Reading an answer can
 * take 110 times its bytes in memory, so keep maxBytes near what you need.
 *
 * Preconditions: provider and revision are not empty; 1 <= maxBytes <= 1 MiB, 1
 * <= maxDepth <= 512.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Enum\ProviderOutcome;
 * use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
 * use KaririCode\AI\Platform\ValueObject\ProviderResponse;
 * use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
 *
 * $policy = new ResponsePolicy('local', '2026-01', maxBytes: 64, maxDepth: 2);
 * $answer = static fn (string $body) => new ProviderResponse('local', '2026-01',
 *     ProviderOutcome::Completed, $body);
 *
 * $policy->admit($answer('{"order":{"quantity":3}}'));
 * try {
 *     $policy->admit($answer('{"a":{"b":{"c":1}}}'));
 * } catch (InvalidProviderResponseException $refused) {
 *     assert(str_contains($refused->getMessage(), 'nested deeper'));
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KC-AI-010-R08; ADR-004.
 *
 * @experimental
 */
final readonly class ResponsePolicy
{
    public const int MAX_BYTES = 1_048_576;
    public const int MAX_DEPTH = 512;

    /** @var int<1, 1048576> */
    public int $maxBytes;

    /** @var int<1, 512> */
    public int $maxDepth;

    /** @throws InvalidResponsePolicyException a name is empty, or a limit is out of its range */
    public function __construct(
        public string $provider,
        public string $revision,
        int $maxBytes,
        int $maxDepth,
    ) {
        if ('' === $provider || '' === $revision) {
            throw InvalidResponsePolicyException::unnamedProvider();
        }
        if ($maxBytes < 1 || $maxBytes > self::MAX_BYTES) {
            throw InvalidResponsePolicyException::bytesOutOfRange();
        }
        if ($maxDepth < 1 || $maxDepth > self::MAX_DEPTH) {
            throw InvalidResponsePolicyException::depthOutOfRange();
        }

        $this->maxBytes = $maxBytes;
        $this->maxDepth = $maxDepth;
    }

    /**
     * The first gate of an answer.
     *
     * @throws InvalidProviderResponseException the response breaks a rule of this policy
     */
    public function admit(#[\SensitiveParameter] ProviderResponse $response): void
    {
        if ($response->provider !== $this->provider || $response->revision !== $this->revision) {
            throw InvalidProviderResponseException::ofAnotherIdentity();
        }
        if (\strlen($response->body) > $this->maxBytes) {
            throw InvalidProviderResponseException::tooLong();
        }
        if ($this->isTooDeep($response->body)) {
            throw InvalidProviderResponseException::tooDeep();
        }
    }

    private function isTooDeep(#[\SensitiveParameter] string $body): bool
    {
        // Each level needs an opening bracket. Brackets inside of a text count here too, so few of them prove that the
        // answer is not too deep, and only many of them need the exact check.
        if (substr_count($body, '{') + substr_count($body, '[') <= $this->maxDepth) {
            return false;
        }

        // Any other mistake in the JSON belongs to the third gate. A refusal of the model need not be JSON at all.
        return !json_validate(json: $body, depth: $this->maxDepth + 1) && JSON_ERROR_DEPTH === json_last_error();
    }
}
