<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Streaming;

use KaririCode\AI\Platform\Exception\InvalidResponsePolicyException;

/** Host-owned limits for the number and size of normalized tool proposals. @internal */
final readonly class ToolProposalLimits
{
    public function __construct(public int $count, public int $argumentBytes)
    {
        if ($count < 1 || $argumentBytes < 1) {
            throw InvalidResponsePolicyException::invalid();
        }
    }
}
