<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Core;

use KaririCode\AI\Platform\Core\StructuredResponseDecoder;
use KaririCode\AI\Platform\Exception\InvalidStructuredResponseException;
use KaririCode\AI\Platform\ValueObject\IntegerSchema;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\StringSchema;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\Serializer\ValueObject\JsonObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StructuredResponseDecoderTest extends TestCase
{
    #[DataProvider('vectors')]
    public function testStrictSchemaMatchesIndependentVectors(string $body, string $gate): void
    {
        $schema = new ObjectSchema([
            'classification' => new ObjectSchema([
                'category' => new StringSchema(minLength: 1, maxLength: 32),
                'confidence' => new IntegerSchema(minimum: 0, maximum: 100),
            ]),
        ]);

        if ('schema' === $gate) {
            try {
                (new StructuredResponseDecoder())->decode(json: $body, schema: $schema, depth: 8);
                self::fail('Invalid response reached the next gate.');
            } catch (Runtime $failure) {
                self::assertInstanceOf(InvalidStructuredResponseException::class, $failure);
                self::assertSame(5700, $failure->getCode());
                self::assertSame('[AIP_5700] The model response violates the structured response schema.', $failure->getMessage());
                self::assertNull($failure->getPrevious());
            }

            return;
        }

        // Semantic rejection belongs to gate four, not the schema decoder.
        $decoded = (new StructuredResponseDecoder())->decode(json: $body, schema: $schema, depth: 8);
        self::assertInstanceOf(JsonObject::class, $decoded->members['classification']);
        $classification = $decoded->members['classification'];
        self::assertIsString($classification->members['category']);
        self::assertIsInt($classification->members['confidence']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function vectors(): iterable
    {
        yield from self::readVectors('book-classification.cases.json');
        yield from self::readVectors('book-classification.differential.json');
    }

    /** @return iterable<string, array{string, string}> */
    private static function readVectors(string $file): iterable
    {
        $raw = file_get_contents(__DIR__ . '/../../fixtures/' . $file);
        self::assertIsString($raw);
        $vectors = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($vectors);

        foreach ($vectors as $vector) {
            self::assertIsArray($vector);
            self::assertIsString($vector['id']);
            self::assertIsString($vector['body']);
            self::assertIsString($vector['gate']);
            yield $vector['id'] => [$vector['body'], $vector['gate']];
        }
    }

    public function testDecoderCannotReadBeyondDepthBound(): void
    {
        $schema = new ObjectSchema(['nested' => new ObjectSchema([])]);
        $this->expectException(InvalidStructuredResponseException::class);
        (new StructuredResponseDecoder())->decode(json: '{"nested":{}}', schema: $schema, depth: 1);
    }
}
