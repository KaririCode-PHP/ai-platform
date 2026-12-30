<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Conformance;

use KaririCode\AI\Platform\Exception\PlatformCode;
use KaririCode\AI\Platform\Tests\Support\SourceTree;
use KaririCode\Exception\ErrorCodeTable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Specification §8.4: one class and one code for each failure, a fixed sentence for each rule, and data in properties. */
final class ExceptionShapeTest extends TestCase
{
    #[Test]
    public function aFailureIsBuiltByItsNamedConstructorsOnly(): void
    {
        foreach (self::failures() as $name => $type) {
            self::assertTrue($type->isFinal(), $name);
            self::assertTrue($type->getConstructor()?->isPrivate(), $name);
            self::assertNotSame([], self::namedConstructors($type), $name);
        }
        self::assertCount(\count(PlatformCode::cases()), self::failures());
    }

    #[Test]
    public function aFailureHasOneCodeAndNoOtherFailureHasIt(): void
    {
        $codes = [];

        foreach (self::failures() as $name => $type) {
            $own = array_map(static fn(\ReflectionMethod $method): int => (int) self::build($method)->getCode(), self::namedConstructors($type));
            self::assertCount(1, array_unique($own), $name);
            $codes[] = $own[0];
        }
        sort($codes);

        self::assertSame(array_map(static fn(PlatformCode $code): int => $code->value, PlatformCode::cases()), $codes);
    }

    /** Two rules with one sentence would leave the reader of a log guessing. */
    #[Test]
    public function everyRuleHasItsOwnSentence(): void
    {
        $sentences = [];

        foreach (self::failures() as $name => $type) {
            foreach (self::namedConstructors($type) as $method) {
                $message = self::build($method)->getMessage();
                self::assertMatchesRegularExpression('/\A\[AIP_57\d\d\] [A-Za-z].+\.\z/', $message);
                self::assertArrayNotHasKey($message, $sentences, "{$name}::{$method->getName()}()");
                $sentences[$message] = true;
            }
        }
    }

    #[Test]
    public function aFailureNamesThePlaceThatThrewIt(): void
    {
        foreach (self::failures() as $name => $type) {
            foreach (self::namedConstructors($type) as $method) {
                [$failure, $line] = [$method->getClosure()(...self::arguments($method)), __LINE__];
                self::assertInstanceOf(\Throwable::class, $failure);
                self::assertSame([__FILE__, $line], [$failure->getFile(), $failure->getLine()], "{$name}::{$method->getName()}()");
            }
        }
    }

    #[Test]
    public function nothingElseBuildsAFailure(): void
    {
        foreach (array_diff_key(SourceTree::types(), self::failures()) as $name => $type) {
            foreach (SourceTree::methods($type) as $method) {
                self::assertDoesNotMatchRegularExpression('/(Exception|Throwable|Error)(\||$)/', (string) $method->getReturnType(), "{$name}::{$method->getName()}()");
            }
        }
    }

    #[Test]
    public function theReadmeSaysWhatEachCodeMeans(): void
    {
        $readme = SourceTree::read('README.md');

        foreach (self::failures() as $type) {
            $code = self::build(self::namedConstructors($type)[0])->getCode();
            $parent = $type->getParentClass();
            self::assertNotFalse($parent);
            $family = substr($parent->getShortName(), 0, -\strlen('Exception'));
            self::assertStringContainsString("\n| `AIP_{$code}` | `{$type->getShortName()}` | {$family} | ", $readme);
        }
    }

    #[Test]
    public function theCodesAreInTheBlockThatTheRegistryGivesThisPackage(): void
    {
        $table = new ErrorCodeTable(PlatformCode::class);
        $rows = array_values(array_filter(
            explode("\n", SourceTree::read('vendor/kariricode/exception/CODE-BLOCKS.md')),
            static fn(string $line): bool => str_contains($line, '| kariricode/ai-platform |'),
        ));

        self::assertCount(1, $rows);
        self::assertStringStartsWith("| {$table->block->first}–{$table->block->last} | {$table->prefix} | kariricode/ai-platform |", $rows[0]);
    }

    /** @return array<string, \ReflectionClass<\Throwable>> */
    private static function failures(): array
    {
        return array_filter(SourceTree::types(), static fn(\ReflectionClass $type): bool => $type->isSubclassOf(\Throwable::class));
    }

    /**
     * @param \ReflectionClass<\Throwable> $type
     *
     * @return non-empty-list<\ReflectionMethod>
     */
    private static function namedConstructors(\ReflectionClass $type): array
    {
        $methods = array_values(array_filter(
            SourceTree::methods($type),
            static fn(\ReflectionMethod $method): bool => $method->isStatic() && $method->isPublic(),
        ));
        self::assertNotSame([], $methods, $type->getName());

        return $methods;
    }

    private static function build(\ReflectionMethod $method): \Throwable
    {
        $failure = $method->invoke(null, ...self::arguments($method));
        self::assertInstanceOf(\Throwable::class, $failure);

        return $failure;
    }

    /**
     * A named constructor takes no text that could get into its sentence: only a cause or a number.
     *
     * @return list<\Throwable|int>
     */
    private static function arguments(\ReflectionMethod $method): array
    {
        return array_map(
            static fn(\ReflectionParameter $parameter): \Throwable|int => match (ltrim((string) $parameter->getType(), '?')) {
                'Throwable' => new \RuntimeException('a cause'),
                'int' => 503,
                default => self::fail("{$parameter->getType()} \${$parameter->getName()} of {$method->getName()}()"),
            },
            $method->getParameters(),
        );
    }
}
