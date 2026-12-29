<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Integration;

use KaririCode\AI\Platform\Core\StructuredResponseDecoder;
use KaririCode\AI\Platform\Exception\InvalidStructuredResponseException;
use KaririCode\AI\Platform\ValueObject\IntegerSchema;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\StructuredValue;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** What the strict reader of the Serializer does with a name that is written with an escape. */
final class SerializerBoundaryTest extends TestCase
{
    #[Test]
    public function anEscapedNameIsTheNameThatItSpells(): void
    {
        $schema = new ObjectSchema(['score' => new IntegerSchema(0, 100)]);
        $decoded = (new StructuredResponseDecoder())->decode(json: '{"s\u0063ore":-0}', schema: $schema, depth: 1);

        self::assertSame(['score' => 0], StructuredValue::fromDecoded($decoded)->fields);
    }

    #[Test]
    public function oneNameInTwoSpellingsIsADuplicate(): void
    {
        $schema = new ObjectSchema(['score' => new IntegerSchema(0, 100)]);

        $this->expectException(InvalidStructuredResponseException::class);
        $this->expectExceptionMessage('[AIP_5700] The answer of the model is not one strict JSON value.');
        (new StructuredResponseDecoder())->decode(json: '{"score":1,"s\u0063ore":2}', schema: $schema, depth: 1);
    }
}
