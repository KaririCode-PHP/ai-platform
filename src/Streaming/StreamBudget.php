<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Streaming;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidResponsePolicyException;

/**
 * A host-owned cumulative budget for one normalized stream. This is an
 * observation boundary, not a transport deadline or independent cancellation.
 *
 * @internal
 */
final class StreamBudget
{
    private int $remainingBytes;
    private int $remainingEvents;
    private int $lastObservationNanoseconds = 0;
    private bool $closed = false;

    public function __construct(int $maxBytes, int $maxEvents, private readonly int $deadlineNanoseconds)
    {
        if ($maxBytes < 1 || $maxEvents < 1 || $deadlineNanoseconds < 1) {
            throw InvalidResponsePolicyException::invalid();
        }
        $this->remainingBytes = $maxBytes;
        $this->remainingEvents = $maxEvents;
    }

    /** The adapter must count every event, including an empty event. */
    public function observe(int $bytes, int $nowNanoseconds): void
    {
        $this->assertOpen($nowNanoseconds);
        if ($bytes < 0 || $bytes > $this->remainingBytes || $this->remainingEvents === 0) {
            $this->reject();
        }
        $this->remainingBytes -= $bytes;
        --$this->remainingEvents;
    }

    public function finish(int $nowNanoseconds): void
    {
        $this->assertOpen($nowNanoseconds);
        $this->cancel();
    }

    public function cancel(): void
    {
        $this->closed = true;
    }

    private function assertOpen(int $nowNanoseconds): void
    {
        if ($this->closed || $nowNanoseconds < $this->lastObservationNanoseconds || $nowNanoseconds >= $this->deadlineNanoseconds) {
            $this->reject();
        }
        $this->lastObservationNanoseconds = $nowNanoseconds;
    }

    private function reject(): never
    {
        $this->cancel();
        throw InvalidProviderResponseException::rejected();
    }
}
