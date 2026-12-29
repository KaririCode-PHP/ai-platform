<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Core;

use KaririCode\AI\Platform\Core\StructuredResponseDecoder;
use KaririCode\AI\Platform\Exception\InvalidStructuredResponseException;
use KaririCode\AI\Platform\ValueObject\IntegerSchema;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\StringSchema;
use KaririCode\Serializer\ValueObject\JsonObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StructuredResponseDecoderTest extends TestCase
{
    private const string NOT_JSON = '[AIP_5700] The answer of the model is not one strict JSON value.';
    private const string NOT_THE_SCHEMA = '[AIP_5700] The answer of the model does not fit the schema of the request.';

    #[Test]
    #[DataProvider('brokenRules')]
    public function aFailureNamesTheRuleThatTheAnswerBreaks(string $body, string $message): void
    {
        $this->expectException(InvalidStructuredResponseException::class);
        $this->expectExceptionMessage($message);

        (new StructuredResponseDecoder())->decode(json: $body, schema: new ObjectSchema(['invoice' => new IntegerSchema(1, 999)]), depth: 2);
    }

    /** @return iterable<string, array{string, string}> */
    public static function brokenRules(): iterable
    {
        yield 'text around the answer' => ['The answer is {"invoice":42}', self::NOT_JSON];
        yield 'a name twice' => ['{"invoice":42,"invoice":43}', self::NOT_JSON];
        yield 'cut off' => ['{"invoice":4', self::NOT_JSON];
        yield 'deeper than allowed' => ['{"invoice":[[42]]}', self::NOT_JSON];
        yield 'another type' => ['{"invoice":"42"}', self::NOT_THE_SCHEMA];
        yield 'another name' => ['{"bill":42}', self::NOT_THE_SCHEMA];
        yield 'no object' => ['42', self::NOT_THE_SCHEMA];
    }

    /** tools/verify-fixtures.py came to these verdicts with the JSON reader and the validator of another language. */
    #[Test]
    #[DataProvider('vectors')]
    public function everySharedAnswerGetsTheVerdictOfTheOtherReader(string $body, string $gate): void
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
                self::fail('The answer came through.');
            } catch (InvalidStructuredResponseException $failure) {
                self::assertSame(5700, $failure->getCode());
                self::assertContains($failure->getMessage(), [self::NOT_JSON, self::NOT_THE_SCHEMA]);
                self::assertNull($failure->getPrevious());
            }

            return;
        }

        // Whether "other" is a category is a question for the rule of the application, not for the schema.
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

    #[Test]
    public function anAnswerIsNotReadDeeperThanAllowed(): void
    {
        $schema = new ObjectSchema(['nested' => new ObjectSchema([])]);

        $this->expectException(InvalidStructuredResponseException::class);
        $this->expectExceptionMessage(self::NOT_JSON);
        (new StructuredResponseDecoder())->decode(json: '{"nested":{}}', schema: $schema, depth: 1);
    }
}
