<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\ValueObject;

use KaririCode\AI\Platform\Enum\ProviderOutcome;
use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\ValueObject\ProviderResponse;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ResponsePolicyTest extends TestCase
{
    /** What is not JSON at all is refused later, by the gate that says so. */
    #[Test]
    #[DataProvider('bodiesWithinTheDepth')]
    #[DoesNotPerformAssertions]
    public function onlyRealNestingCountsAsDepth(string $body): void
    {
        self::policy()->admit(self::response($body));
    }

    /** @return iterable<string, array{string}> */
    public static function bodiesWithinTheDepth(): iterable
    {
        yield 'two levels' => ['{"a":[],"b":[]}'];
        yield 'brackets in a text' => ['{"a":"[[[{{{"}'];
        yield 'brackets in what is no JSON' => ['invalid [[['];
    }

    #[Test]
    #[Group('fail-closed')]
    public function brokenJsonThatIsTooDeepIsTooDeep(): void
    {
        $this->expectException(InvalidProviderResponseException::class);
        $this->expectExceptionMessage('[AIP_5702] The answer of the model is nested deeper than the policy allows.');
        self::policy()->admit(self::response('[[[broken'));
    }

    private static function policy(): ResponsePolicy
    {
        return new ResponsePolicy(provider: 'demo', revision: '1', maxBytes: 256, maxDepth: 2);
    }

    private static function response(string $body): ProviderResponse
    {
        return new ProviderResponse(provider: 'demo', revision: '1', outcome: ProviderOutcome::Refused, body: $body);
    }
}
