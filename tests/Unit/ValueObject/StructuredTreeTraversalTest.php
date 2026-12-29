<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\ValueObject;

use KaririCode\AI\Platform\Exception\InvalidStructuredResponseException;
use KaririCode\AI\Platform\ValueObject\IntegerSchema;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\AI\Platform\ValueObject\StringSchema;
use KaririCode\AI\Platform\ValueObject\StructuredValue;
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
    public function siblingTraversalsHaveIndependentDepthBudgets(): void
    {
        $schema = new ObjectSchema(['leaf' => new IntegerSchema(minimum: 0, maximum: 15)]);
        $value = new JsonObject(['leaf' => 15]);
        for ($level = 2; $level < ResponsePolicy::MAX_DEPTH; ++$level) {
            $schema = new ObjectSchema(['child' => $schema]);
            $value = new JsonObject(['child' => $value]);
        }
        $rootSchema = new ObjectSchema(['left' => $schema, 'empty' => new ObjectSchema([]), 'right' => $schema]);
        $rootValue = new JsonObject(['left' => $value, 'empty' => new JsonObject(), 'right' => $value]);

        self::assertSame(ResponsePolicy::MAX_DEPTH, $rootSchema->depth());
        self::assertTrue($rootSchema->accepts($rootValue));
        $copy = StructuredValue::fromDecoded($rootValue);
        self::assertInstanceOf(StructuredValue::class, $copy->fields['left']);
        self::assertInstanceOf(StructuredValue::class, $copy->fields['right']);
        self::assertInstanceOf(StructuredValue::class, $copy->fields['empty']);
        self::assertNotSame($copy->fields['left'], $copy->fields['right']);
        self::assertSame([], $copy->fields['empty']->fields);
        self::assertFalse($rootSchema->accepts(new JsonObject(['left' => $value, 'empty' => new JsonObject(['extra' => 1]), 'right' => $value])));
    }

    #[Test]
    public function refusesNumericNameInDirectChildBeforeCopying(): void
    {
        $value = new JsonObject(['child' => new JsonObject([0 => 'not a field name'])]);

        $this->expectException(InvalidStructuredResponseException::class);
        StructuredValue::fromDecoded($value);
    }

    #[Test]
    public function rejectsMissingKeysAndWrongContainerShapesInIterativeChildren(): void
    {
        $leaf = new ObjectSchema(['value' => new IntegerSchema(minimum: 0, maximum: 15)]);
        $schema = new ObjectSchema(['child' => new ObjectSchema(['nested' => $leaf])]);
        $valid = new JsonObject(['value' => 15]);

        self::assertTrue($schema->accepts(new JsonObject(['child' => new JsonObject(['nested' => $valid])])));
        self::assertFalse($schema->accepts(new JsonObject(['child' => new JsonObject(['missing' => $valid])])));
        self::assertFalse($schema->accepts(new JsonObject(['child' => new JsonObject(['nested' => true])])));
        self::assertFalse($schema->accepts(new JsonObject(['child' => new JsonObject(['nested' => new JsonObject()])])));
        self::assertFalse($schema->accepts(new JsonObject(['child' => new JsonObject(['nested' => new JsonObject(['value' => 15, 'extra' => 1])])])));
    }

    #[Test]
    public function emptyNestedObjectRequiresAnActualEmptyObject(): void
    {
        $schema = new ObjectSchema(['child' => new ObjectSchema(['nested' => new ObjectSchema([])])]);
        $empty = new JsonObject();
        self::assertTrue($schema->accepts(new JsonObject(['child' => new JsonObject(['nested' => $empty])])));
        foreach ([[], null, 1, new JsonObject(['extra' => 1])] as $bad) {
            self::assertFalse($schema->accepts(new JsonObject(['child' => new JsonObject(['nested' => $bad])])));
        }
        self::assertFalse($schema->accepts(new JsonObject(['child' => new JsonObject(['other' => $empty])])));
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
