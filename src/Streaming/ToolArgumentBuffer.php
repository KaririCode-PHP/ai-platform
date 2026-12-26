<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Streaming;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidResponsePolicyException;
use KaririCode\AI\Platform\Provider\ProviderOutcome;
use KaririCode\Serializer\Core\StrictJsonReader;
use KaririCode\Serializer\Exception\MalformedPayloadException;
use KaririCode\Serializer\ValueObject\JsonObject;

/**
 * P3 development slice: one bounded, untrusted tool proposal.
 *
 * Monotonic timestamps and terminal observations are supplied by the trusted
 * adapter, never by model text. This is not a transport or an execution permit.
 * A closed buffer cannot be reopened or expose its discarded fragments.
 *
 * @internal
 */
final class ToolArgumentBuffer
{
    private string $buffer = '';
    private bool $closed = false;
    private int $lastObservationNanoseconds = 0;

    public function __construct(
        private readonly int $maxBytes,
        private readonly int $deadlineNanoseconds,
    ) {
        if ($maxBytes < 1 || $deadlineNanoseconds < 1) {
            throw InvalidResponsePolicyException::invalid();
        }
    }

    public function append(#[\SensitiveParameter] string $fragment, int $nowNanoseconds): void
    {
        $this->assertOpen($nowNanoseconds);
        if (strlen($fragment) > $this->maxBytes - strlen($this->buffer)) {
            $this->discard();
            throw InvalidProviderResponseException::rejected();
        }

        $this->buffer .= $fragment;
    }

    /**
     * Returns syntax-checked, still untrusted arguments on local observation
     * of a complete response. Schema and authorization gates remain external.
     */
    public function finish(ProviderOutcome $outcome, int $nowNanoseconds): ?JsonObject
    {
        $this->assertOpen($nowNanoseconds);
        if (ProviderOutcome::Completed !== $outcome) {
            $this->discard();

            return null;
        }

        $text = $this->buffer;
        $this->discard();
        try {
            $decoded = StrictJsonReader::read(json: $text);
        } catch (MalformedPayloadException) {
            throw InvalidProviderResponseException::rejected();
        }

        if (!$decoded instanceof JsonObject) {
            throw InvalidProviderResponseException::rejected();
        }

        return $decoded;
    }

    /** Discards fragments after cancellation or disconnect, regardless of time. */
    public function discard(): void
    {
        $this->buffer = '';
        $this->closed = true;
    }

    private function assertOpen(int $nowNanoseconds): void
    {
        if ($this->closed || $nowNanoseconds < $this->lastObservationNanoseconds || $nowNanoseconds >= $this->deadlineNanoseconds) {
            $this->discard();
            throw InvalidProviderResponseException::rejected();
        }

        $this->lastObservationNanoseconds = $nowNanoseconds;
    }
}
