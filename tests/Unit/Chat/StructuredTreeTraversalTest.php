<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Chat;

use KaririCode\AI\Platform\Chat\StructuredValue;
use KaririCode\AI\Platform\Exception\InvalidStructuredResponseException;
use KaririCode\AI\Platform\Provider\ResponsePolicy;
use KaririCode\AI\Platform\Schema\IntegerSchema;
use KaririCode\AI\Platform\Schema\ObjectSchema;
use KaririCode\AI\Platform\Schema\StringSchema;
use KaririCode\Serializer\ValueObject\JsonObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StructuredTreeTraversalTest extends TestCase
{
    #[Test]
    public function copiesEveryLevelAndSiblingWithoutAliases(): void
    {
        $label = 'original';
        $value = new JsonObject(['label' => &$label, 'leaf' => 15]);
        for ($level = 1; $level < ResponsePolicy::MAX_DEPTH; ++$level) {
            $value = new JsonObject(['before' => $level, 'child' => $value, 'after' => 'tail']);
        }

        $copy = StructuredValue::fromDecoded($value);
        $label = 'changed';
        for ($level = ResponsePolicy::MAX_DEPTH - 1; $level > 0; --$level) {
            self::assertSame(['before', 'child', 'after'], array_keys($copy->fields));
            self::assertSame($level, $copy->fields['before']);
            self::assertSame('tail', $copy->fields['after']);
            $child = $copy->fields['child'];
            self::assertInstanceOf(StructuredValue::class, $child);
            $copy = $child;
        }

        self::assertSame(['label' => 'original', 'leaf' => 15], $copy->fields);
    }

    #[Test]
    #[DataProvider('invalidLeaves')]
    public function refusesInvalidMemberAtMaximumDepth(JsonObject $value): void
    {
        for ($level = 1; $level < ResponsePolicy::MAX_DEPTH; ++$level) {
            $value = new JsonObject(['before' => 1, 'child' => $value, 'after' => 'valid']);
        }

        $this->expectException(InvalidStructuredResponseException::class);
        StructuredValue::fromDecoded($value);
    }

    /** @return iterable<string, array{JsonObject}> */
    public static function invalidLeaves(): iterable
    {
        yield 'numeric name' => [new JsonObject([0 => 'value'])];
        yield 'list' => [new JsonObject(['leaf' => []])];
        yield 'boolean' => [new JsonObject(['leaf' => true])];
        yield 'float' => [new JsonObject(['leaf' => 15.0])];
        yield 'null' => [new JsonObject(['leaf' => null])];
        yield 'arbitrary object' => [new JsonObject(['leaf' => new \stdClass()])];
    }

    #[Test]
    public function validatesEveryLevelAndResumesEachSibling(): void
    {
        $schema = new ObjectSchema(['leaf' => new IntegerSchema(minimum: 0, maximum: 15)]);
        $valid = new JsonObject(['leaf' => 15]);
        $invalid = new JsonObject(['leaf' => 15.0]);
        $after = new JsonObject(['leaf' => 15]);
        for ($level = 1; $level < ResponsePolicy::MAX_DEPTH; ++$level) {
            $schema = new ObjectSchema(['before' => new IntegerSchema(minimum: 0, maximum: 1), 'child' => $schema, 'after' => new StringSchema(minLength: 1, maxLength: 1)]);
            $valid = new JsonObject(['after' => 'é', 'child' => $valid, 'before' => 1]);
            $invalid = new JsonObject(['before' => 1, 'child' => $invalid, 'after' => 'é']);
            $after = new JsonObject(['before' => 1, 'child' => $after, 'after' => 1 === $level ? 'invalid' : 'é']);
        }

        self::assertSame(ResponsePolicy::MAX_DEPTH, $schema->depth());
        self::assertTrue($schema->accepts($valid));
        self::assertFalse($schema->accepts($invalid));
        self::assertFalse($schema->accepts($after));
    }

    #[Test]
    public function shallowDifferentialOracleKeepsStrictTypesAndMemberOrder(): void
    {
        $schema = new ObjectSchema(['n' => new IntegerSchema(minimum: 0, maximum: 2), 'child' => new ObjectSchema(['s' => new StringSchema(minLength: 1, maxLength: 1)])]);
        foreach ([0, 2, -1, 3, '1', 1.0, false, null] as $n) {
            foreach (['', 'A', 'é', 'AB', 1, false, null, []] as $s) {
                $value = new JsonObject(['child' => new JsonObject(['s' => $s]), 'n' => $n]);
                self::assertSame(\in_array($n, [0, 2], true) && \in_array($s, ['A', 'é'], true), $schema->accepts($value));
                self::assertCopyMatchesOracle($value, $n, $s);
            }
        }
    }

    private static function assertCopyMatchesOracle(JsonObject $value, mixed $n, mixed $s): void
    {
        $expected = (\is_int($n) || \is_string($n)) && (\is_int($s) || \is_string($s));
        try {
            $copy = StructuredValue::fromDecoded($value);
        } catch (InvalidStructuredResponseException) {
            self::assertFalse($expected);

            return;
        }

        self::assertTrue($expected);
        self::assertSame(['child', 'n'], array_keys($copy->fields));
        self::assertSame($n, $copy->fields['n']);
        $child = $copy->fields['child'];
        self::assertInstanceOf(StructuredValue::class, $child);
        self::assertSame(['s' => $s], $child->fields);
    }
}
