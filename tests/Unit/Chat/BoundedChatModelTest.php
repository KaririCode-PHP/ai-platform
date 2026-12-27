<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Chat;

use KaririCode\AI\Platform\Chat\BoundedChatModel;
use KaririCode\AI\Platform\Chat\CapabilitySet;
use KaririCode\AI\Platform\Chat\ChatCapability;
use KaririCode\AI\Platform\Chat\ChatRequest;
use KaririCode\AI\Platform\Chat\ChatStatus;
use KaririCode\AI\Platform\Chat\StructuredValue;
use KaririCode\AI\Platform\Contract\ChatProvider;
use KaririCode\AI\Platform\Contract\SemanticRule;
use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidResponsePolicyException;
use KaririCode\AI\Platform\Exception\InvalidResponseSchemaException;
use KaririCode\AI\Platform\Exception\InvalidSemanticResponseException;
use KaririCode\AI\Platform\Exception\InvalidStructuredResponseException;
use KaririCode\AI\Platform\Provider\ProviderOutcome;
use KaririCode\AI\Platform\Provider\ProviderResponse;
use KaririCode\AI\Platform\Provider\ResponsePolicy;
use KaririCode\AI\Platform\Schema\IntegerSchema;
use KaririCode\AI\Platform\Schema\ObjectSchema;
use KaririCode\AI\Platform\Schema\StringSchema;
use KaririCode\AI\Platform\Tests\Unit\Schema\StructuredResponseDecoderTest;
use KaririCode\Serializer\ValueObject\JsonObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BoundedChatModelTest extends TestCase
{
    #[DataProvider('vectors')]
    public function testAllIndependentCasesReachOnlyTheirExpectedGate(string $body, string $gate): void
    {
        $provider = $this->createMock(ChatProvider::class);
        $provider->expects(self::once())->method('capabilities')->willReturn(new CapabilitySet(ChatCapability::StructuredResponse));
        $provider->expects(self::once())->method('complete')->willReturn(self::response($body));
        $rule = $this->createMock(SemanticRule::class);
        $rule->expects('schema' === $gate ? self::never() : self::once())->method('accepts')->willReturnCallback(self::bookSemanticRule(...));
        $model = new BoundedChatModel(provider: $provider, policy: self::policy(), semantics: $rule);
        if ('schema' === $gate) {
            $this->expectException(InvalidStructuredResponseException::class);
        } elseif ('semantic' === $gate) {
            $this->expectException(InvalidSemanticResponseException::class);
        }
        $result = $model->chat(self::request());
        self::assertSame(ChatStatus::Succeeded, $result->status);
        self::assertNotNull($result->value);
        self::assertInstanceOf(StructuredValue::class, $result->value->fields['classification']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function vectors(): iterable
    {
        yield from StructuredResponseDecoderTest::vectors();
    }

    #[DataProvider('unsupported')]
    public function testUnsupportedCapabilityNeverDispatches(ChatCapability $requested, CapabilitySet $advertised): void
    {
        $provider = $this->createMock(ChatProvider::class);
        $provider->method('capabilities')->willReturn($advertised);
        $provider->expects(self::never())->method('complete');
        $rule = $this->createMock(SemanticRule::class);
        $rule->expects(self::never())->method('accepts');
        $result = (new BoundedChatModel(provider: $provider, policy: self::policy(), semantics: $rule))->chat(self::request($requested));
        self::assertSame(ChatStatus::UnsupportedCapability, $result->status);
        self::assertNull($result->value);
    }

    /** @return iterable<string, array{ChatCapability, CapabilitySet}> */
    public static function unsupported(): iterable
    {
        yield 'absent structured' => [ChatCapability::StructuredResponse, new CapabilitySet()];
        yield 'streaming even when advertised' => [ChatCapability::Streaming, new CapabilitySet(ChatCapability::StructuredResponse, ChatCapability::Streaming)];
        yield 'tool calls even when advertised' => [ChatCapability::ToolCalls, new CapabilitySet(ChatCapability::StructuredResponse, ChatCapability::ToolCalls)];
    }

    #[DataProvider('transportFailures')]
    public function testTransportBoundsPrecedeTerminalStatus(ProviderResponse $response, ResponsePolicy $policy): void
    {
        $model = $this->modelFor($response, $policy);
        $this->expectException(InvalidProviderResponseException::class);
        $model->chat(self::request());
    }

    /** @return iterable<string, array{ProviderResponse, ResponsePolicy}> */
    public static function transportFailures(): iterable
    {
        yield 'identity' => [new ProviderResponse(provider: 'other', revision: 'fixed-1', outcome: ProviderOutcome::Refused, body: ''), self::policy()];
        yield 'revision' => [new ProviderResponse(provider: 'synthetic', revision: 'other', outcome: ProviderOutcome::Incomplete, body: ''), self::policy()];
        yield 'bytes' => [self::response(str_repeat('x', 257), ProviderOutcome::Refused), self::policy()];
        yield 'nested arrays' => [self::response('[[[]]]', ProviderOutcome::Completed), new ResponsePolicy(provider: 'synthetic', revision: 'fixed-1', maxBytes: 256, maxDepth: 2)];
        yield 'mixed nesting' => [self::response('{"a":[{}]}', ProviderOutcome::Refused), new ResponsePolicy(provider: 'synthetic', revision: 'fixed-1', maxBytes: 256, maxDepth: 2)];
        yield 'depth' => [self::response('{"a":{"b":{"c":1}}}', ProviderOutcome::Incomplete), new ResponsePolicy(provider: 'synthetic', revision: 'fixed-1', maxBytes: 256, maxDepth: 2)];
    }

    #[DataProvider('terminalBodies')]
    public function testRefusalAndIncompleteDoNotParseOrExposeBody(ProviderOutcome $outcome, ChatStatus $expected, string $body): void
    {
        $result = $this->modelFor(self::response($body, $outcome), self::policy())->chat(self::request());
        self::assertSame($expected, $result->status);
        self::assertNull($result->value);
    }

    /** @return iterable<array{ProviderOutcome, ChatStatus, string}> */
    public static function terminalBodies(): iterable
    {
        foreach ([ProviderOutcome::Refused, ProviderOutcome::Incomplete] as $outcome) {
            $status = ProviderOutcome::Refused === $outcome ? ChatStatus::Refused : ChatStatus::Incomplete;
            yield [$outcome, $status, 'not json; untrusted raw text'];
            yield [$outcome, $status, '{"classification":{"category":"fiction","confidence":15}}'];
        }
    }

    public function testByteAndDepthBoundsAreInclusiveAndQuotedBracesAreNotDepth(): void
    {
        $body = '{"classification":{"category":"{{{","confidence":15}}';
        $provider = $this->createMock(ChatProvider::class);
        $provider->method('capabilities')->willReturn(new CapabilitySet(ChatCapability::StructuredResponse));
        $provider->method('complete')->willReturn(self::response($body));
        $rule = $this->createMock(SemanticRule::class);
        $rule->expects(self::once())->method('accepts')->willReturn(true);
        $policy = new ResponsePolicy(provider: 'synthetic', revision: 'fixed-1', maxBytes: strlen($body), maxDepth: 2);
        $result = (new BoundedChatModel(provider: $provider, policy: $policy, semantics: $rule))->chat(self::request());
        self::assertSame(ChatStatus::Succeeded, $result->status);
    }

    public function testImpossibleSchemaDepthFailsBeforeDispatch(): void
    {
        $provider = $this->createMock(ChatProvider::class);
        $provider->method('capabilities')->willReturn(new CapabilitySet(ChatCapability::StructuredResponse));
        $provider->expects(self::never())->method('complete');
        $rule = $this->createMock(SemanticRule::class);
        $rule->expects(self::never())->method('accepts');
        $policy = new ResponsePolicy(provider: 'synthetic', revision: 'fixed-1', maxBytes: 256, maxDepth: 1);
        $this->expectException(InvalidResponseSchemaException::class);
        (new BoundedChatModel(provider: $provider, policy: $policy, semantics: $rule))->chat(self::request());
    }

    public function testProviderFailureIsFixedAndDoesNotChainUntrustedDiagnostic(): void
    {
        $provider = $this->createMock(ChatProvider::class);
        $provider->method('capabilities')->willReturn(new CapabilitySet(ChatCapability::StructuredResponse));
        $provider->method('complete')->willThrowException(new \RuntimeException('raw private prompt'));
        $rule = $this->createMock(SemanticRule::class);
        $rule->expects(self::never())->method('accepts');
        try {
            (new BoundedChatModel(provider: $provider, policy: self::policy(), semantics: $rule))->chat(self::request());
            self::fail('Provider failure was not refused.');
        } catch (InvalidProviderResponseException $failure) {
            self::assertStringNotContainsString('raw private prompt', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    public function testCopyBreaksReferencesAtEveryNestedLevel(): void
    {
        $confidence = 15;
        $nested = new JsonObject(['confidence' => &$confidence]);
        $value = StructuredValue::fromDecoded(new JsonObject(['classification' => &$nested]));
        $confidence = 99;
        $nested = new JsonObject();
        self::assertInstanceOf(StructuredValue::class, $value->fields['classification']);
        self::assertSame(15, $value->fields['classification']->fields['confidence']);
    }

    public function testCapabilityDiscoveryFailureCannotDispatch(): void
    {
        $provider = $this->createMock(ChatProvider::class);
        $provider->method('capabilities')->willThrowException(new \RuntimeException('raw private prompt'));
        $provider->expects(self::never())->method('complete');
        $rule = $this->createMock(SemanticRule::class);
        $rule->expects(self::never())->method('accepts');
        $this->expectException(InvalidProviderResponseException::class);
        $this->expectExceptionMessage('[AIP_5702] The provider response could not be admitted.');
        (new BoundedChatModel(provider: $provider, policy: self::policy(), semantics: $rule))->chat(self::request());
    }

    public function testSemanticFaultDoesNotExposeUntrustedException(): void
    {
        $provider = $this->createMock(ChatProvider::class);
        $provider->method('capabilities')->willReturn(new CapabilitySet(ChatCapability::StructuredResponse));
        $provider->method('complete')->willReturn(self::response('{"classification":{"category":"fiction","confidence":15}}'));
        $rule = $this->createMock(SemanticRule::class);
        $rule->expects(self::once())->method('accepts')->willThrowException(new \RuntimeException('raw answer'));
        try {
            (new BoundedChatModel(provider: $provider, policy: self::policy(), semantics: $rule))->chat(self::request());
            self::fail('Semantic failure was not refused.');
        } catch (InvalidSemanticResponseException $failure) {
            self::assertSame('[AIP_5703] The model response violates a semantic invariant.', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    public function testRequestCapturesImmutableValues(): void
    {
        $prompt = 'original';
        $capability = ChatCapability::StructuredResponse;
        $schema = new ObjectSchema(['confidence' => new IntegerSchema(minimum: 0, maximum: 100)]);
        $request = new ChatRequest(prompt: $prompt, capability: $capability, schema: $schema);
        $prompt = 'changed';
        $capability = ChatCapability::Streaming;
        $schema = new ObjectSchema([]);
        self::assertSame('original', $request->prompt);
        self::assertSame(ChatCapability::StructuredResponse, $request->capability);
        self::assertTrue($request->schema->accepts(new JsonObject(['confidence' => 15])));
    }

    #[DataProvider('invalidValues')]
    public function testDirectValueConstructionRefusesUntrustedTypes(JsonObject $input): void
    {
        $this->expectException(InvalidStructuredResponseException::class);
        StructuredValue::fromDecoded($input);
    }

    /** @return iterable<array{JsonObject}> */
    public static function invalidValues(): iterable
    {
        yield [new JsonObject([0 => 'not a supported field name'])];
        yield [new JsonObject(['item' => new \stdClass()])];
        yield [new JsonObject(['item' => []])];
        yield [new JsonObject(['item' => 15.0])];
        yield [new JsonObject(['item' => false])];
        $deep = new JsonObject();
        for ($i = 0; $i < ResponsePolicy::MAX_DEPTH; ++$i) {
            $deep = new JsonObject(['child' => $deep]);
        }
        yield [$deep];
    }

    public function testPositivePolicyExtremesAndExactCopyDepth(): void
    {
        $minimum = new ResponsePolicy(provider: 'synthetic', revision: 'fixed-1', maxBytes: 1, maxDepth: 1);
        self::assertSame(1, $minimum->maxBytes);
        self::assertSame(1, $minimum->maxDepth);
        $maximum = new ResponsePolicy(provider: 'synthetic', revision: 'fixed-1', maxBytes: ResponsePolicy::MAX_BYTES, maxDepth: ResponsePolicy::MAX_DEPTH);
        self::assertSame(ResponsePolicy::MAX_BYTES, $maximum->maxBytes);
        self::assertSame(ResponsePolicy::MAX_DEPTH, $maximum->maxDepth);
        $value = new JsonObject();
        for ($i = 1; $i < ResponsePolicy::MAX_DEPTH; ++$i) {
            $value = new JsonObject(['child' => $value]);
        }
        $copy = StructuredValue::fromDecoded($value);
        self::assertInstanceOf(StructuredValue::class, $copy->fields['child']);
    }

    public function testMaximumDepthTraversesEveryStructuredResponseGate(): void
    {
        $schema = new ObjectSchema(['leaf' => new IntegerSchema(minimum: 0, maximum: 100)]);
        $body = '{"leaf":15}';
        for ($i = 1; $i < ResponsePolicy::MAX_DEPTH; ++$i) {
            $schema = new ObjectSchema(['child' => $schema]);
            $body = '{"child":' . $body . '}';
        }
        $provider = $this->createMock(ChatProvider::class);
        $provider->method('capabilities')->willReturn(new CapabilitySet(ChatCapability::StructuredResponse));
        $provider->expects(self::once())->method('complete')->willReturn(self::response($body));
        $rule = $this->createMock(SemanticRule::class);
        $rule->expects(self::once())->method('accepts')->willReturn(true);
        $policy = new ResponsePolicy(provider: 'synthetic', revision: 'fixed-1', maxBytes: strlen($body), maxDepth: ResponsePolicy::MAX_DEPTH);
        $request = new ChatRequest(prompt: 'Synthetic boundary.', capability: ChatCapability::StructuredResponse, schema: $schema);
        $result = (new BoundedChatModel(provider: $provider, policy: $policy, semantics: $rule))->chat($request);

        self::assertSame(ChatStatus::Succeeded, $result->status);
        self::assertNotNull($result->value);
        $value = $result->value;
        for ($i = 1; $i < ResponsePolicy::MAX_DEPTH; ++$i) {
            $child = $value->fields['child'];
            self::assertInstanceOf(StructuredValue::class, $child);
            $value = $child;
        }
        self::assertSame(15, $value->fields['leaf']);
    }

    public function testOnePastMaximumDepthFailsBeforeSemanticEvaluation(): void
    {
        $body = str_repeat('{"child":', ResponsePolicy::MAX_DEPTH) . '{}' . str_repeat('}', ResponsePolicy::MAX_DEPTH);
        $policy = new ResponsePolicy(provider: 'synthetic', revision: 'fixed-1', maxBytes: strlen($body), maxDepth: ResponsePolicy::MAX_DEPTH);
        $this->expectException(InvalidProviderResponseException::class);
        $this->modelFor(self::response($body), $policy)->chat(self::request());
    }

    public function testRequiredDepthUsesDeepestSibling(): void
    {
        $schema = new ObjectSchema([
            'deep' => new ObjectSchema(['child' => new ObjectSchema([])]),
            'shallow' => new ObjectSchema([]),
        ]);
        self::assertSame(3, $schema->depth());
        self::assertSame(1, (new ObjectSchema([]))->depth());
    }

    #[DataProvider('invalidBounds')]
    public function testInvalidHostPolicyIsRejected(string $provider, string $revision, int $bytes, int $depth): void
    {
        $this->expectException(InvalidResponsePolicyException::class);
        $this->expectExceptionCode(5704);
        $this->expectExceptionMessage('[AIP_5704] The response policy is invalid.');
        new ResponsePolicy(provider: $provider, revision: $revision, maxBytes: $bytes, maxDepth: $depth);
    }

    /** @return iterable<array{string, string, int, int}> */
    public static function invalidBounds(): iterable
    {
        yield ['', 'fixed-1', 256, 8];
        yield ['synthetic', '', 256, 8];
        yield ['synthetic', 'fixed-1', 0, 8];
        yield ['synthetic', 'fixed-1', 256, 0];
        yield ['synthetic', 'fixed-1', 1_048_577, 8];
        yield ['synthetic', 'fixed-1', 256, 513];
    }

    private static function bookSemanticRule(StructuredValue $value): bool
    {
        $classification = $value->fields['classification'] ?? null;
        if (!$classification instanceof StructuredValue) {
            return false;
        }
        $category = $classification->fields['category'] ?? null;

        return \in_array($category, ['fiction', 'nonfiction'], true);
    }

    private function modelFor(ProviderResponse $response, ResponsePolicy $policy): BoundedChatModel
    {
        $provider = $this->createMock(ChatProvider::class);
        $provider->method('capabilities')->willReturn(new CapabilitySet(ChatCapability::StructuredResponse));
        $provider->expects(self::once())->method('complete')->willReturn($response);
        $rule = $this->createMock(SemanticRule::class);
        $rule->expects(self::never())->method('accepts');

        return new BoundedChatModel(provider: $provider, policy: $policy, semantics: $rule);
    }

    private static function request(ChatCapability $capability = ChatCapability::StructuredResponse): ChatRequest
    {
        return new ChatRequest(prompt: 'Classify a synthetic book.', capability: $capability, schema: new ObjectSchema([
            'classification' => new ObjectSchema([
                'category' => new StringSchema(minLength: 1, maxLength: 32),
                'confidence' => new IntegerSchema(minimum: 0, maximum: 100),
            ]),
        ]));
    }

    public function testDepthClassificationPreservesGrammarBoundary(): void
    {
        $policy = new ResponsePolicy(provider: 'synthetic', revision: 'fixed-1', maxBytes: 256, maxDepth: 2);
        self::assertTrue($policy->admits(self::response('{"a":[],"b":[]}')));
        self::assertFalse($policy->admits(self::response('[[[broken', ProviderOutcome::Refused)));
        self::assertTrue($policy->admits(self::response('invalid [[[', ProviderOutcome::Refused)));
    }

    private static function response(string $body, ProviderOutcome $outcome = ProviderOutcome::Completed): ProviderResponse
    {
        return new ProviderResponse(provider: 'synthetic', revision: 'fixed-1', outcome: $outcome, body: $body);
    }

    private static function policy(): ResponsePolicy
    {
        return new ResponsePolicy(provider: 'synthetic', revision: 'fixed-1', maxBytes: 256, maxDepth: 8);
    }
}
