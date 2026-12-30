<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Core;

use KaririCode\AI\Platform\Contract\ChatProvider;
use KaririCode\AI\Platform\Contract\SemanticRule;
use KaririCode\AI\Platform\Core\BoundedChatModel;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Enum\ChatStatus;
use KaririCode\AI\Platform\Enum\ProviderOutcome;
use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidProviderSetupException;
use KaririCode\AI\Platform\Exception\InvalidResponsePolicyException;
use KaririCode\AI\Platform\Exception\InvalidResponseSchemaException;
use KaririCode\AI\Platform\Exception\InvalidSemanticResponseException;
use KaririCode\AI\Platform\Exception\InvalidStructuredResponseException;
use KaririCode\AI\Platform\Exception\ProviderRefusedException;
use KaririCode\AI\Platform\Exception\ProviderTimeoutException;
use KaririCode\AI\Platform\Exception\ProviderUnavailableException;
use KaririCode\AI\Platform\Exception\UnusableCompletionException;
use KaririCode\AI\Platform\ValueObject\CapabilitySet;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\IntegerSchema;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\ProviderResponse;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\AI\Platform\ValueObject\StringSchema;
use KaririCode\AI\Platform\ValueObject\StructuredValue;
use KaririCode\Serializer\ValueObject\JsonObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BoundedChatModelTest extends TestCase
{
    private const string ANSWER = '{"classification":{"category":"fiction","confidence":15}}';

    #[Test]
    #[DataProvider('vectors')]
    public function allIndependentCasesReachOnlyTheirExpectedGate(string $body, string $gate): void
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
            $this->expectExceptionMessage('[AIP_5703] The semantic rule of the application refused the answer of the model.');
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

    #[Test]
    public function unsupportedCapabilityNeverDispatches(): void
    {
        $provider = $this->createMock(ChatProvider::class);
        $provider->method('capabilities')->willReturn(new CapabilitySet());
        $provider->expects(self::never())->method('complete');
        $rule = $this->createMock(SemanticRule::class);
        $rule->expects(self::never())->method('accepts');
        $result = (new BoundedChatModel(provider: $provider, policy: self::policy(), semantics: $rule))->chat(self::request());
        self::assertSame(ChatStatus::UnsupportedCapability, $result->status);
        self::assertNull($result->value);
    }

    #[Test]
    #[DataProvider('transportFailures')]
    public function transportBoundsPrecedeTerminalStatus(ProviderResponse $response, ResponsePolicy $policy, string $rule): void
    {
        $model = $this->modelFor($response, $policy);
        $this->expectException(InvalidProviderResponseException::class);
        $this->expectExceptionMessage('[AIP_5702] ' . $rule);
        $model->chat(self::request());
    }

    /** @return iterable<string, array{ProviderResponse, ResponsePolicy, string}> */
    public static function transportFailures(): iterable
    {
        $identity = 'The response comes from another provider or another revision than the policy names.';
        $length = 'The answer of the model is longer than the policy allows.';
        $depth = 'The answer of the model is nested deeper than the policy allows.';
        $shallow = new ResponsePolicy(provider: 'demo', revision: 'fixed-1', maxBytes: 256, maxDepth: 2);
        yield 'identity' => [new ProviderResponse(provider: 'other', revision: 'fixed-1', outcome: ProviderOutcome::Refused, body: ''), self::policy(), $identity];
        yield 'revision' => [new ProviderResponse(provider: 'demo', revision: 'other', outcome: ProviderOutcome::Incomplete, body: ''), self::policy(), $identity];
        yield 'bytes' => [self::response(str_repeat('x', 257), ProviderOutcome::Refused), self::policy(), $length];
        yield 'nested arrays' => [self::response('[[[]]]', ProviderOutcome::Completed), $shallow, $depth];
        yield 'mixed nesting' => [self::response('{"a":[{}]}', ProviderOutcome::Refused), $shallow, $depth];
        yield 'depth' => [self::response('{"a":{"b":{"c":1}}}', ProviderOutcome::Incomplete), $shallow, $depth];
    }

    #[Test]
    #[DataProvider('terminalBodies')]
    public function refusalAndIncompleteDoNotParseOrExposeBody(ProviderOutcome $outcome, ChatStatus $expected, string $body): void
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

    /** Also an answer that is of no use has cost something. */
    #[Test]
    #[DataProvider('outcomes')]
    public function theTokenCountsOfTheProviderComeWithEveryResult(ProviderOutcome $outcome, ChatStatus $expected): void
    {
        $response = new ProviderResponse(provider: 'demo', revision: 'fixed-1', outcome: $outcome, body: self::ANSWER, inputTokens: 38, outputTokens: 0);
        $result = self::agreeableModel($response)->chat(self::request());

        self::assertSame([$expected, 38, 0], [$result->status, $result->inputTokens, $result->outputTokens]);
    }

    /** Null is not zero: nobody may read it as a call that used nothing. */
    #[Test]
    #[DataProvider('outcomes')]
    public function aResponseWithoutUsageGivesNoTokenCountAndNoGuess(ProviderOutcome $outcome, ChatStatus $expected): void
    {
        $result = self::agreeableModel(self::response(self::ANSWER, $outcome))->chat(self::request());

        self::assertSame([$expected, null, null], [$result->status, $result->inputTokens, $result->outputTokens]);
    }

    /** @return iterable<string, array{ProviderOutcome, ChatStatus}> */
    public static function outcomes(): iterable
    {
        yield 'completed' => [ProviderOutcome::Completed, ChatStatus::Succeeded];
        yield 'refused' => [ProviderOutcome::Refused, ChatStatus::Refused];
        yield 'incomplete' => [ProviderOutcome::Incomplete, ChatStatus::Incomplete];
    }

    #[Test]
    public function byteAndDepthBoundsAreInclusiveAndQuotedBracesAreNotDepth(): void
    {
        $body = '{"classification":{"category":"{{{","confidence":15}}';
        $provider = $this->createMock(ChatProvider::class);
        $provider->method('capabilities')->willReturn(new CapabilitySet(ChatCapability::StructuredResponse));
        $provider->method('complete')->willReturn(self::response($body));
        $rule = $this->createMock(SemanticRule::class);
        $rule->expects(self::once())->method('accepts')->willReturn(true);
        $policy = new ResponsePolicy(provider: 'demo', revision: 'fixed-1', maxBytes: strlen($body), maxDepth: 2);
        $result = (new BoundedChatModel(provider: $provider, policy: $policy, semantics: $rule))->chat(self::request());
        self::assertSame(ChatStatus::Succeeded, $result->status);
    }

    #[Test]
    public function impossibleSchemaDepthFailsBeforeDispatch(): void
    {
        $provider = $this->createMock(ChatProvider::class);
        $provider->method('capabilities')->willReturn(new CapabilitySet(ChatCapability::StructuredResponse));
        $provider->expects(self::never())->method('complete');
        $rule = $this->createMock(SemanticRule::class);
        $rule->expects(self::never())->method('accepts');
        $policy = new ResponsePolicy(provider: 'demo', revision: 'fixed-1', maxBytes: 256, maxDepth: 1);
        $this->expectException(InvalidResponseSchemaException::class);
        $this->expectExceptionMessage('[AIP_5701] The response schema is deeper than the response policy admits.');
        (new BoundedChatModel(provider: $provider, policy: $policy, semantics: $rule))->chat(self::request());
    }

    #[Test]
    public function providerFailureIsFixedAndDoesNotChainUntrustedDiagnostic(): void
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
            self::assertSame('[AIP_5702] The provider has failed. Its own words can hold the prompt, so they are not repeated.', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    /** Also a provider of the application can throw them. Their sentences are fixed, so nothing of the prompt gets out. */
    #[Test]
    #[DataProvider('namedFailures')]
    public function aFailureWithANameOfTheLibraryKeepsIt(\Throwable $failure): void
    {
        $provider = self::createStub(ChatProvider::class);
        $provider->method('capabilities')->willReturn(new CapabilitySet(ChatCapability::StructuredResponse));
        $provider->method('complete')->willThrowException($failure);
        $model = new BoundedChatModel(provider: $provider, policy: self::policy(), semantics: self::createStub(SemanticRule::class));

        try {
            $model->chat(self::request());
        } catch (\Throwable $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertTrue(isset($caught));
    }

    /** @return iterable<string, array{\Throwable}> */
    public static function namedFailures(): iterable
    {
        yield 'busy' => [ProviderUnavailableException::busy(429)];
        yield 'refused' => [ProviderRefusedException::keyOrAccount(401)];
        yield 'timeout' => [ProviderTimeoutException::noAnswer()];
        yield 'set-up' => [InvalidProviderSetupException::unusableKey()];
        yield 'unusable' => [UnusableCompletionException::severalAnswers()];
        yield 'no name for it' => [InvalidProviderResponseException::providerFailed()];
    }

    #[Test]
    public function copyBreaksReferencesAtEveryNestedLevel(): void
    {
        $confidence = 15;
        $nested = new JsonObject(['confidence' => &$confidence]);
        $value = StructuredValue::fromDecoded(new JsonObject(['classification' => &$nested]));
        $confidence = 99;
        $nested = new JsonObject();
        self::assertInstanceOf(StructuredValue::class, $value->fields['classification']);
        self::assertSame(15, $value->fields['classification']->fields['confidence']);
    }

    #[Test]
    public function capabilityDiscoveryFailureCannotDispatch(): void
    {
        $provider = $this->createMock(ChatProvider::class);
        $provider->method('capabilities')->willThrowException(new \RuntimeException('raw private prompt'));
        $provider->expects(self::never())->method('complete');
        $rule = $this->createMock(SemanticRule::class);
        $rule->expects(self::never())->method('accepts');
        $this->expectException(InvalidProviderResponseException::class);
        $this->expectExceptionMessage('[AIP_5702] The provider could not say what it can do, and nothing was sent.');
        (new BoundedChatModel(provider: $provider, policy: self::policy(), semantics: $rule))->chat(self::request());
    }

    #[Test]
    public function semanticFaultDoesNotExposeUntrustedException(): void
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
            self::assertSame('[AIP_5703] The semantic rule of the application failed on the answer of the model.', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    #[Test]
    public function requestCapturesImmutableValues(): void
    {
        $prompt = 'original';
        $schema = new ObjectSchema(['confidence' => new IntegerSchema(minimum: 0, maximum: 100)]);
        $request = new ChatRequest(prompt: $prompt, capability: ChatCapability::StructuredResponse, schema: $schema);
        $prompt = 'changed';
        $schema = new ObjectSchema([]);
        self::assertSame('original', $request->prompt);
        self::assertTrue($request->schema->accepts(new JsonObject(['confidence' => 15])));
    }

    #[Test]
    #[DataProvider('invalidValues')]
    public function directValueConstructionRefusesUntrustedTypes(JsonObject $input, string $rule = 'The answer of the model holds a value that no schema describes.'): void
    {
        $this->expectException(InvalidStructuredResponseException::class);
        $this->expectExceptionMessage('[AIP_5700] ' . $rule);
        StructuredValue::fromDecoded($input);
    }

    /** @return iterable<string, array{0: JsonObject, 1?: string}> */
    public static function invalidValues(): iterable
    {
        yield 'a number as a name' => [new JsonObject([0 => 'not a supported field name'])];
        yield 'an object of PHP' => [new JsonObject(['item' => new \stdClass()])];
        yield 'a list' => [new JsonObject(['item' => []])];
        yield 'a fraction' => [new JsonObject(['item' => 15.0])];
        yield 'true or false' => [new JsonObject(['item' => false])];
        $deep = new JsonObject();
        for ($i = 0; $i < ResponsePolicy::MAX_DEPTH; ++$i) {
            $deep = new JsonObject(['child' => $deep]);
        }
        yield 'one level too many' => [$deep, 'The answer of the model has more than 512 levels.'];
    }

    #[Test]
    public function positivePolicyExtremesAndExactCopyDepth(): void
    {
        $minimum = new ResponsePolicy(provider: 'demo', revision: 'fixed-1', maxBytes: 1, maxDepth: 1);
        self::assertSame(1, $minimum->maxBytes);
        self::assertSame(1, $minimum->maxDepth);
        $maximum = new ResponsePolicy(provider: 'demo', revision: 'fixed-1', maxBytes: ResponsePolicy::MAX_BYTES, maxDepth: ResponsePolicy::MAX_DEPTH);
        self::assertSame(ResponsePolicy::MAX_BYTES, $maximum->maxBytes);
        self::assertSame(ResponsePolicy::MAX_DEPTH, $maximum->maxDepth);
        $value = new JsonObject();
        for ($i = 1; $i < ResponsePolicy::MAX_DEPTH; ++$i) {
            $value = new JsonObject(['child' => $value]);
        }
        $copy = StructuredValue::fromDecoded($value);
        self::assertInstanceOf(StructuredValue::class, $copy->fields['child']);
    }

    #[Test]
    public function maximumDepthTraversesEveryStructuredResponseGate(): void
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
        $policy = new ResponsePolicy(provider: 'demo', revision: 'fixed-1', maxBytes: strlen($body), maxDepth: ResponsePolicy::MAX_DEPTH);
        $request = new ChatRequest(prompt: 'How deep is the box?', capability: ChatCapability::StructuredResponse, schema: $schema);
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

    #[Test]
    public function onePastMaximumDepthFailsBeforeSemanticEvaluation(): void
    {
        $body = str_repeat('{"child":', ResponsePolicy::MAX_DEPTH) . '{}' . str_repeat('}', ResponsePolicy::MAX_DEPTH);
        $policy = new ResponsePolicy(provider: 'demo', revision: 'fixed-1', maxBytes: strlen($body), maxDepth: ResponsePolicy::MAX_DEPTH);
        $this->expectException(InvalidProviderResponseException::class);
        $this->modelFor(self::response($body), $policy)->chat(self::request());
    }

    #[Test]
    public function requiredDepthUsesDeepestSibling(): void
    {
        $schema = new ObjectSchema([
            'deep' => new ObjectSchema(['child' => new ObjectSchema([])]),
            'shallow' => new ObjectSchema([]),
        ]);
        self::assertSame(3, $schema->depth());
        self::assertSame(1, (new ObjectSchema([]))->depth());
    }

    #[Test]
    #[DataProvider('invalidBounds')]
    public function invalidHostPolicyIsRejected(string $provider, string $revision, int $bytes, int $depth, string $rule): void
    {
        $this->expectException(InvalidResponsePolicyException::class);
        $this->expectExceptionCode(5704);
        $this->expectExceptionMessage('[AIP_5704] ' . $rule);
        new ResponsePolicy(provider: $provider, revision: $revision, maxBytes: $bytes, maxDepth: $depth);
    }

    /** @return iterable<string, array{string, string, int, int, string}> */
    public static function invalidBounds(): iterable
    {
        $names = 'The response policy names no provider or no revision.';
        $bytes = 'maxBytes is not from 1 to 1048576.';
        $depth = 'maxDepth is not from 1 to 512.';
        yield 'no provider' => ['', 'fixed-1', 256, 8, $names];
        yield 'no revision' => ['demo', '', 256, 8, $names];
        yield 'no byte' => ['demo', 'fixed-1', 0, 8, $bytes];
        yield 'no level' => ['demo', 'fixed-1', 256, 0, $depth];
        yield 'one byte too many' => ['demo', 'fixed-1', 1_048_577, 8, $bytes];
        yield 'one level too many' => ['demo', 'fixed-1', 256, 513, $depth];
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

    /** Its semantic rule accepts everything. */
    private static function agreeableModel(ProviderResponse $response): BoundedChatModel
    {
        $provider = self::createStub(ChatProvider::class);
        $provider->method('capabilities')->willReturn(new CapabilitySet(ChatCapability::StructuredResponse));
        $provider->method('complete')->willReturn($response);
        $rule = self::createStub(SemanticRule::class);
        $rule->method('accepts')->willReturn(true);

        return new BoundedChatModel(provider: $provider, policy: self::policy(), semantics: $rule);
    }

    private static function request(): ChatRequest
    {
        return new ChatRequest(prompt: 'Which kind of book is this?', capability: ChatCapability::StructuredResponse, schema: new ObjectSchema([
            'classification' => new ObjectSchema([
                'category' => new StringSchema(minLength: 1, maxLength: 32),
                'confidence' => new IntegerSchema(minimum: 0, maximum: 100),
            ]),
        ]));
    }

    private static function response(string $body, ProviderOutcome $outcome = ProviderOutcome::Completed): ProviderResponse
    {
        return new ProviderResponse(provider: 'demo', revision: 'fixed-1', outcome: $outcome, body: $body);
    }

    private static function policy(): ResponsePolicy
    {
        return new ResponsePolicy(provider: 'demo', revision: 'fixed-1', maxBytes: 256, maxDepth: 8);
    }
}
