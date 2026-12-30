<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Contract;

use KaririCode\AI\Platform\Chat\CapabilitySet;
use KaririCode\AI\Platform\Chat\ChatRequest;
use KaririCode\AI\Platform\Provider\ProviderResponse;

/**
 * Local provider boundary. Capability discovery must be local, stable and
 * without outbound effects. P1 is synthetic only; transport adapters are P4.
 * @api
 */
interface ChatProvider
{
    public function capabilities(): CapabilitySet;

    public function complete(#[\SensitiveParameter] ChatRequest $request): ProviderResponse;
}
