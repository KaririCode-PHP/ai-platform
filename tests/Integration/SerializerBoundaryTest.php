<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Integration;

use KaririCode\AI\Platform\Chat\StructuredValue;
use KaririCode\AI\Platform\Exception\InvalidStructuredResponseException;
use KaririCode\AI\Platform\Schema\IntegerSchema;
use KaririCode\AI\Platform\Schema\ObjectSchema;
use KaririCode\AI\Platform\Schema\StructuredResponseDecoder;
use PHPUnit\Framework\TestCase;

final class SerializerBoundaryTest extends TestCase
{
    public function testEscapedNameIsDecodedBeforeCopyingTheNativeInteger(): void
    {
        $schema = new ObjectSchema(['score' => new IntegerSchema(0, 100)]);
        $decoded = (new StructuredResponseDecoder())->decode(json: '{"s\u0063ore":-0}', schema: $schema, depth: 1);

        self::assertSame(['score' => 0], StructuredValue::fromDecoded($decoded)->fields);
    }

    public function testDuplicateDecodedNamesCannotOverwriteEachOther(): void
    {
        $schema = new ObjectSchema(['score' => new IntegerSchema(0, 100)]);

        $this->expectException(InvalidStructuredResponseException::class);
        (new StructuredResponseDecoder())->decode(json: '{"score":1,"s\u0063ore":2}', schema: $schema, depth: 1);
    }
}
