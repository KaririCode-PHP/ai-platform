<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Quality;

use KaririCode\AI\Platform\Chat\CapabilitySet;
use KaririCode\AI\Platform\Chat\ChatCapability;
use KaririCode\AI\Platform\Chat\ChatRequest;
use KaririCode\AI\Platform\Contract\ChatProvider;
use KaririCode\AI\Platform\Provider\ProviderResponse;

final readonly class BenchmarkProvider implements ChatProvider
{
    public function __construct(private ProviderResponse $response) {}

    #[\Override]
    public function capabilities(): CapabilitySet
    {
        return new CapabilitySet(ChatCapability::StructuredResponse);
    }

    #[\Override]
    public function complete(#[\SensitiveParameter] ChatRequest $request): ProviderResponse
    {
        return $this->response;
    }
}
