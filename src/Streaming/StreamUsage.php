<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Streaming;

use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;

/**
 * One correlated stream per instance. Only the adapter identifies final reports.
 * The host still accounts for every event against its stream budget.
 * @internal
 */
final class StreamUsage
{
    private ?TerminalUsage $report = null;
    private bool $closed = false;

    public function recordFinal(mixed $inputTokens, mixed $outputTokens): void
    {
        $this->assertOpen();
        if ($this->report !== null) {
            $this->closed = true;
            throw InvalidProviderResponseException::rejected();
        }

        // Malformed terminal data must not allow a replacement report.
        $this->closed = true;
        $this->report = TerminalUsage::fromFinalReport($inputTokens, $outputTokens);
        $this->closed = false;
    }

    /** Invalid provider sequences permanently revoke collected usage. */
    public function invalidate(): void
    {
        $this->closed = true;
    }

    public function finish(): TerminalUsage
    {
        $this->assertOpen();
        $this->closed = true;

        return $this->report ?? TerminalUsage::unknown();
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw InvalidProviderResponseException::rejected();
        }
    }
}
