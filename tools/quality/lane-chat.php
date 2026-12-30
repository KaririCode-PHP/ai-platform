<?php

declare(strict_types=1);

/*
 * The work whose instructions `composer perf-cachegrind` counts (Specification §13.4 and §13.5). One pass asks for 100
 * answers that are right, 100 that the provider refused and 100 with text in place of a number, and reads each result.
 * The answers come from memory, so this says nothing about the time that a model needs.
 */

use KaririCode\AI\Platform\Core\BoundedChatModel;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Enum\ChatStatus;
use KaririCode\AI\Platform\Enum\ProviderOutcome;
use KaririCode\AI\Platform\Exception\InvalidStructuredResponseException;
use KaririCode\AI\Platform\Quality\BenchmarkProvider;
use KaririCode\AI\Platform\Quality\BenchmarkRule;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\IntegerSchema;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\ProviderResponse;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\AI\Platform\ValueObject\StringSchema;
use KaririCode\AI\Platform\ValueObject\StructuredValue;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/BenchmarkProvider.php';
require __DIR__ . '/BenchmarkRule.php';

gc_disable();
const LANE_REPETITIONS = 100;

$passes = (int) ($argv[1] ?? 1);
$policy = new ResponsePolicy(provider: 'demo', revision: '1', maxBytes: 256, maxDepth: 8);
$rule = new BenchmarkRule();
$request = new ChatRequest(
    prompt: 'A novel about a lighthouse',
    capability: ChatCapability::StructuredResponse,
    schema: new ObjectSchema([
        'classification' => new ObjectSchema([
            'category' => new StringSchema(minLength: 1, maxLength: 32),
            'confidence' => new IntegerSchema(minimum: 0, maximum: 100),
        ]),
    ]),
);
$valid = '{"classification":{"category":"fiction","confidence":42}}';
$invalid = '{"classification":{"category":"fiction","confidence":"42"}}';
$completed = new BoundedChatModel(
    provider: new BenchmarkProvider(new ProviderResponse(provider: 'demo', revision: '1', outcome: ProviderOutcome::Completed, body: $valid)),
    policy: $policy,
    semantics: $rule,
);
$refused = new BoundedChatModel(
    provider: new BenchmarkProvider(new ProviderResponse(provider: 'demo', revision: '1', outcome: ProviderOutcome::Refused, body: $valid)),
    policy: $policy,
    semantics: $rule,
);
$malformed = new BoundedChatModel(
    provider: new BenchmarkProvider(new ProviderResponse(provider: 'demo', revision: '1', outcome: ProviderOutcome::Completed, body: $invalid)),
    policy: $policy,
    semantics: $rule,
);
$successCount = $refusalCount = $rejectionCount = 0;
for ($pass = 0; $pass < $passes; ++$pass) {
    for ($i = 0; $i < LANE_REPETITIONS; ++$i) {
        $result = $completed->chat($request);
        $value = $result->value?->fields['classification'] ?? null;
        $successCount += ChatStatus::Succeeded === $result->status
            && $value instanceof StructuredValue
            && 'fiction' === $value->fields['category']
            && 42 === $value->fields['confidence'] ? 1 : 0;
        $result = $refused->chat($request);
        $refusalCount += ChatStatus::Refused === $result->status && null === $result->value ? 1 : 0;
        try {
            $malformed->chat($request);
        } catch (InvalidStructuredResponseException $failure) {
            $rejectionCount += 5700 === $failure->getCode() ? 1 : 0;
        }
    }
}

$expected = $passes * LANE_REPETITIONS;
if ($successCount !== $expected || $refusalCount !== $expected || $rejectionCount !== $expected) {
    fwrite(STDERR, "A result is not the expected one.\n");
    exit(1);
}
