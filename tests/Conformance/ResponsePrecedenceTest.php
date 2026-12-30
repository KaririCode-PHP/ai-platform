<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Conformance;

use KaririCode\AI\Platform\Contract\ChatProvider;
use KaririCode\AI\Platform\Contract\SemanticRule;
use KaririCode\AI\Platform\Core\BoundedChatModel;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Enum\ProviderOutcome;
use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\ValueObject\CapabilitySet;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\ProviderResponse;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** A response that is wrong in three ways fails with the first of them. */
#[Group('fail-closed')]
final class ResponsePrecedenceTest extends TestCase
{
    #[Test]
    public function anotherRevisionCountsBeforeARefusalAndBeforeBrokenJson(): void
    {
        $provider = $this->createMock(ChatProvider::class);
        $provider->expects(self::once())->method('capabilities')->willReturn(new CapabilitySet(ChatCapability::StructuredResponse));
        $provider->expects(self::once())->method('complete')->willReturn(new ProviderResponse(provider: 'demo', revision: '2', outcome: ProviderOutcome::Refused, body: '{'));
        $rule = $this->createMock(SemanticRule::class);
        $rule->expects(self::never())->method('accepts');
        $policy = new ResponsePolicy(provider: 'demo', revision: '1', maxBytes: 1, maxDepth: 1);
        $model = new BoundedChatModel(provider: $provider, policy: $policy, semantics: $rule);

        $this->expectException(InvalidProviderResponseException::class);
        $this->expectExceptionMessage('[AIP_5702] The response comes from another provider or another revision than the policy names.');
        $model->chat(new ChatRequest(prompt: 'Is invoice 42 paid?', capability: ChatCapability::StructuredResponse, schema: new ObjectSchema([])));
    }
}
