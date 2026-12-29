<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\ValueObject;

use KaririCode\AI\Platform\Exception\InvalidResponseSchemaException;
use KaririCode\AI\Platform\Exception\PlatformCode;
use KaririCode\AI\Platform\ValueObject\IntegerSchema;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\AI\Platform\ValueObject\StringSchema;
use KaririCode\Exception\ErrorCodeTable;
use KaririCode\Serializer\ValueObject\JsonObject;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SchemaDefinitionTest extends TestCase
{
    #[Test]
    public function registeredExceptionCodeBlock(): void
    {
        new ErrorCodeTable(PlatformCode::class);
        self::assertSame('AIP', PlatformCode::prefix());
        self::assertSame(5700, PlatformCode::block()->first);
        self::assertSame(5799, PlatformCode::block()->last);
    }

    #[Test]
    public function reversedIntegerBoundsCannotBeConstructed(): void
    {
        $this->expectException(InvalidResponseSchemaException::class);
        $this->expectExceptionCode(5701);
        new IntegerSchema(minimum: 2, maximum: 1);
    }

    #[Test]
    public function reversedStringBoundsCannotBeConstructed(): void
    {
        $this->expectException(InvalidResponseSchemaException::class);
        new StringSchema(minLength: 2, maxLength: 1);
    }

    #[Test]
    public function negativeStringMinimumCannotBeConstructed(): void
    {
        $this->expectException(InvalidResponseSchemaException::class);
        new StringSchema(minLength: -1, maxLength: 1);
    }

    #[Test]
    public function invalidUtf8DoesNotSatisfyStringSchema(): void
    {
        self::assertFalse((new StringSchema(0, 1))->accepts("\xFF"));
    }

    #[Test]
    public function stringBoundariesAreInclusiveAndUnicodeAware(): void
    {
        $schema = new StringSchema(1, 2);
        self::assertFalse($schema->accepts(''));
        self::assertTrue($schema->accepts('é'));
        self::assertTrue($schema->accepts('é😀'));
        self::assertFalse($schema->accepts('é😀x'));
        self::assertFalse($schema->accepts(1));
    }

    #[Test]
    public function schemaDoesNotRetainArrayReferences(): void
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

    /** The number of fields is right at the root, in its child and further down. Only one name is not. */
    #[Test]
    #[Group('fail-closed')]
    public function aFieldWithAnotherNameIsRefusedAtEveryLevel(): void
    {
        $schema = new ObjectSchema(['status' => new StringSchema(0, 9)]);
        $right = new JsonObject(['status' => 'paid']);
        $wrong = new JsonObject(['state' => 'paid']);
        for ($level = 1; $level <= 3; ++$level) {
            self::assertTrue($schema->accepts($right), "level {$level}");
            self::assertFalse($schema->accepts($wrong), "level {$level}");
            $schema = new ObjectSchema(['invoice' => $schema]);
            $right = new JsonObject(['invoice' => $right]);
            $wrong = new JsonObject(['invoice' => $wrong]);
        }
    }

    #[Test]
    public function emptyObjectIsNotAnEmptyList(): void
    {
        $schema = new ObjectSchema([]);
        self::assertTrue($schema->accepts(new JsonObject()));
        self::assertFalse($schema->accepts([]));
    }

    #[Test]
    public function emptyNameCannotBeConstructed(): void
    {
        $this->expectException(InvalidResponseSchemaException::class);
        new ObjectSchema(['' => new StringSchema(0, 1)]);
    }

    #[Test]
    public function numericFieldNameCannotBeConstructed(): void
    {
        $this->expectException(InvalidResponseSchemaException::class);
        new ObjectSchema([0 => new IntegerSchema(0, 1)]);
    }

    #[Test]
    public function invalidUtf8FieldNameCannotBeConstructed(): void
    {
        $this->expectException(InvalidResponseSchemaException::class);
        new ObjectSchema(["\xFF" => new StringSchema(0, 1)]);
    }

    #[Test]
    public function arbitrarySchemaCannotBeConstructed(): void
    {
        $this->expectException(InvalidResponseSchemaException::class);
        new ObjectSchema(['field' => true]);
    }

    /** No policy admits an answer that is deeper, so nobody could ever fulfil such a schema. */
    #[Test]
    public function aSchemaIsNotDeeperThanAnAnswerMayBe(): void
    {
        $schema = new ObjectSchema([]);
        for ($level = 1; $level < ResponsePolicy::MAX_DEPTH; ++$level) {
            $schema = new ObjectSchema(['child' => $schema]);
        }
        self::assertSame(ResponsePolicy::MAX_DEPTH, $schema->depth());

        $this->expectException(InvalidResponseSchemaException::class);
        new ObjectSchema(['child' => $schema]);
    }

    #[Test]
    public function singletonIntegerRangeIsValid(): void
    {
        $schema = new IntegerSchema(15, 15);
        self::assertTrue($schema->accepts(15));
        self::assertFalse($schema->accepts(14));
        self::assertFalse($schema->accepts(16));
    }

    #[Test]
    public function singletonStringRangeIsValid(): void
    {
        $schema = new StringSchema(0, 0);
        self::assertTrue($schema->accepts(''));
        self::assertFalse($schema->accepts('x'));
    }
}
