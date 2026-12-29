<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Core;

use KaririCode\AI\Platform\Core\JsonSchema;
use KaririCode\AI\Platform\ValueObject\IntegerSchema;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\StringSchema;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class JsonSchemaTest extends TestCase
{
    /** Some models write the fields in the order of the schema, so the order is a decision of the application. */
    #[Test]
    public function aSchemaKeepsItsFieldsTheirTypesAndTheirOrder(): void
    {
        $schema = new ObjectSchema([
            'reason' => new StringSchema(1, 200),
            'invoice' => new ObjectSchema(['number' => new IntegerSchema(1, 999)]),
            'amount' => new IntegerSchema(0, 1_000_000),
        ]);

        self::assertSame(
            '{"type":"object","properties":{"reason":{"type":"string"},'
            . '"invoice":{"type":"object","properties":{"number":{"type":"integer"}},"required":["number"],"additionalProperties":false},'
            . '"amount":{"type":"integer"}},"required":["reason","invoice","amount"],"additionalProperties":false}',
            json_encode(JsonSchema::structure($schema), JSON_THROW_ON_ERROR),
        );
    }

    /** An empty array of PHP would be a list. */
    #[Test]
    public function aSchemaWithoutFieldsIsStillAnObject(): void
    {
        self::assertSame(
            '{"type":"object","properties":{},"required":[],"additionalProperties":false}',
            json_encode(JsonSchema::structure(new ObjectSchema([])), JSON_THROW_ON_ERROR),
        );
    }

    /** PHP hides a property whose name begins with a zero byte, so the fields must not become an object of PHP. */
    #[Test]
    public function everyNameOfAFieldArrives(): void
    {
        $schema = JsonSchema::structure(new ObjectSchema(["\0name" => new StringSchema(1, 2)]));

        self::assertSame('{"type":"object","properties":{"\u0000name":{"type":"string"}},"required":["\u0000name"],"additionalProperties":false}', json_encode($schema, JSON_THROW_ON_ERROR));
    }
}
