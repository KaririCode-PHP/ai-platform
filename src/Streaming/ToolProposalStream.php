<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Streaming;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Provider\ProviderOutcome;
use KaririCode\Serializer\ValueObject\JsonObject;

/**
 * Bounds interleaved normalized argument proposals for one response.
 * The trusted adapter correlates each event to its stream and proposal slot.
 * Returned objects are untrusted, never authority to invoke a tool.
 *
 * @internal
 */
final class ToolProposalStream
{
    private readonly StreamBudget $budget;

    /** @var array<int, ToolArgumentBuffer> */
    private array $proposals = [];

    public function __construct(
        int $maxBytes,
        int $maxEvents,
        private readonly ToolProposalLimits $proposalLimits,
        private readonly int $deadlineNanoseconds,
    ) {
        $this->budget = new StreamBudget(maxBytes: $maxBytes, maxEvents: $maxEvents, deadlineNanoseconds: $deadlineNanoseconds);
    }

    /** Counts an event that does not contribute an argument fragment. */
    public function observe(int $bytes, int $nowNanoseconds): void
    {
        try {
            $this->budget->observe($bytes, $nowNanoseconds);
        } catch (InvalidProviderResponseException $failure) {
            $this->cancel();
            throw $failure;
        }
    }

    /** Bytes include the entire normalized event, not just its argument fragment. */
    public function append(
        int $slot,
        #[\SensitiveParameter]
        string $fragment,
        int $bytes,
        int $nowNanoseconds,
    ): void {
        try {
            $this->observe($bytes, $nowNanoseconds);
            if ($slot < 0 || $slot >= $this->proposalLimits->count || $bytes < strlen($fragment)) {
                throw InvalidProviderResponseException::rejected();
            }

            $buffer = $this->proposals[$slot] ??= new ToolArgumentBuffer($this->proposalLimits->argumentBytes, $this->deadlineNanoseconds);
            $buffer->append($fragment, $nowNanoseconds);
        } catch (InvalidProviderResponseException $failure) {
            $this->cancel();
            throw $failure;
        }
    }

    /**
     * The terminal observation consumes event capacity too.
     * Either every completed proposal parses, or no proposal is returned.
     *
     * @return array<int, JsonObject>
     */
    public function finish(ProviderOutcome $outcome, int $bytes, int $nowNanoseconds): array
    {
        try {
            $this->observe($bytes, $nowNanoseconds);
            return $this->completedProposals($outcome, $nowNanoseconds);
        } finally {
            $this->cancel();
        }
    }

    public function cancel(): void
    {
        $this->budget->cancel();
        $this->proposals = [];
    }

    /** @return array<int, JsonObject> */
    private function completedProposals(ProviderOutcome $outcome, int $nowNanoseconds): array
    {
        $completed = [];
        foreach ($this->proposals as $slot => $buffer) {
            $object = $buffer->finish($outcome, $nowNanoseconds);
            if ($object !== null) {
                $completed[$slot] = $object;
            }
        }

        return $completed;
    }
}
