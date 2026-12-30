<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Schema;

use KaririCode\AI\Platform\Exception\InvalidResponseSchemaException;
use KaririCode\AI\Platform\Exception\PlatformCode;
use KaririCode\AI\Platform\Schema\IntegerSchema;
use KaririCode\AI\Platform\Schema\ObjectSchema;
use KaririCode\AI\Platform\Schema\StringSchema;
use KaririCode\Exception\ErrorCodeTable;
use KaririCode\Serializer\ValueObject\JsonObject;
use PHPUnit\Framework\TestCase;

final class SchemaDefinitionTest extends TestCase
{
    public function testRegisteredExceptionCodeBlock(): void
    {
        new ErrorCodeTable(PlatformCode::class);
        self::assertSame('AIP', PlatformCode::prefix());
        self::assertSame(5700, PlatformCode::block()->first);
        self::assertSame(5799, PlatformCode::block()->last);
    }

    public function testReversedIntegerBoundsCannotBeConstructed(): void
    {
        $this->expectException(InvalidResponseSchemaException::class);
        $this->expectExceptionCode(5701);
        new IntegerSchema(minimum: 2, maximum: 1);
    }

    public function testReversedStringBoundsCannotBeConstructed(): void
    {
        $this->expectException(InvalidResponseSchemaException::class);
        new StringSchema(minLength: 2, maxLength: 1);
    }

    public function testNegativeStringMinimumCannotBeConstructed(): void
    {
        $this->expectException(InvalidResponseSchemaException::class);
        new StringSchema(minLength: -1, maxLength: 1);
    }

    public function testInvalidUtf8DoesNotSatisfyStringSchema(): void
    {
        self::assertFalse((new StringSchema(0, 1))->accepts("\xFF"));
    }

    public function testStringBoundariesAreInclusiveAndUnicodeAware(): void
    {
        $schema = new StringSchema(1, 2);
        self::assertFalse($schema->accepts(''));
        self::assertTrue($schema->accepts('é'));
        self::assertTrue($schema->accepts('é😀'));
        self::assertFalse($schema->accepts('é😀x'));
        self::assertFalse($schema->accepts(1));
    }

    public function testSchemaDoesNotRetainArrayReferences(): void
    {
        $field = new IntegerSchema(0, 1);
        $fields = ['count' => &$field];
        $schema = new ObjectSchema($fields);
        $field = new IntegerSchema(100, 200);
        $fields['count'] = $field;

        self::assertTrue($schema->accepts(new JsonObject(['count' => 1])));
        self::assertFalse($schema->accepts(new JsonObject(['count' => 100])));
        self::assertFalse($schema->accepts(new JsonObject(['unexpected' => 1])));
    }

    public function testEmptyObjectIsNotAnEmptyList(): void
    {
        $schema = new ObjectSchema([]);
        self::assertTrue($schema->accepts(new JsonObject()));
        self::assertFalse($schema->accepts([]));
    }

    public function testEmptyNameCannotBeConstructed(): void
    {
        $this->expectException(InvalidResponseSchemaException::class);
        new ObjectSchema(['' => new StringSchema(0, 1)]);
    }

    public function testNumericFieldNameCannotBeConstructed(): void
    {
        $this->expectException(InvalidResponseSchemaException::class);
        new ObjectSchema([0 => new IntegerSchema(0, 1)]);
    }

    public function testInvalidUtf8FieldNameCannotBeConstructed(): void
    {
        $this->expectException(InvalidResponseSchemaException::class);
        new ObjectSchema(["\xFF" => new StringSchema(0, 1)]);
    }

    public function testArbitrarySchemaCannotBeConstructed(): void
    {
        $this->expectException(InvalidResponseSchemaException::class);
        new ObjectSchema(['field' => true]);
    }

    public function testSingletonIntegerRangeIsValid(): void
    {
        $schema = new IntegerSchema(15, 15);
        self::assertTrue($schema->accepts(15));
        self::assertFalse($schema->accepts(14));
        self::assertFalse($schema->accepts(16));
    }

    public function testSingletonStringRangeIsValid(): void
    {
        $schema = new StringSchema(0, 0);
        self::assertTrue($schema->accepts(''));
        self::assertFalse($schema->accepts('x'));
    }
}
