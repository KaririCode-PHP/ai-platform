<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\ValueObject;

use KaririCode\AI\Platform\Exception\InvalidProviderSetupException;
use KaririCode\AI\Platform\ValueObject\OutputLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OutputLimitTest extends TestCase
{
    #[Test]
    public function aLimitHasANameAndANumber(): void
    {
        $old = OutputLimit::maxTokens(1);
        $new = OutputLimit::maxCompletionTokens(512);

        self::assertSame(['max_tokens', 1, 'max_completion_tokens', 512], [$old->field, $old->tokens, $new->field, $new->tokens]);
    }

    /** @param \Closure(): OutputLimit $limit */
    #[Test]
    #[DataProvider('noLimits')]
    public function aLimitAllowsAtLeastOneToken(\Closure $limit): void
    {
        $this->expectException(InvalidProviderSetupException::class);
        $this->expectExceptionMessage('[AIP_5714] The output limit is below one token.');
        $limit();
    }

    /** @return iterable<string, array{\Closure(): OutputLimit}> */
    public static function noLimits(): iterable
    {
        yield 'none' => [static fn(): OutputLimit => OutputLimit::maxTokens(0)];
        yield 'less than none' => [static fn(): OutputLimit => OutputLimit::maxTokens(-1)];
        yield 'none under the newer name' => [static fn(): OutputLimit => OutputLimit::maxCompletionTokens(0)];
    }
}
