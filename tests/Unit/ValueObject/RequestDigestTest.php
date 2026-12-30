<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\ValueObject;

use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\IntegerSchema;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\RequestDigest;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\AI\Platform\ValueObject\StringSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RequestDigestTest extends TestCase
{
    #[Test]
    public function anotherProgramComputesTheSameDigest(): void
    {
        // Python wrote the sorted, compact JSON. Python and OpenSSL computed its SHA-256.
        $text = '{"capability":"structured_response","prompt":"Is \"invoice 42\" paid?\nAna says: já foi.","purpose":"kariricode.ai.request.v1","schema":{"balance":["integer","-9223372036854775808","9223372036854775807"],"customer":{"name":["string","1","80"]},"invoice":["integer","1","999"]},"system":"Answer about invoices only.\nDates are in UTC – não invente nada."}';
        $digest = '0ae5b2b912b05ff9ec5bc358ea8cc038ebb476651f9443e2ce7ac95ce833d28c';
        self::assertSame($digest, hash('sha256', $text));

        self::assertSame($digest, self::digest(
            prompt: "Is \"invoice 42\" paid?\nAna says: já foi.",
            fields: [
                'invoice' => new IntegerSchema(1, 999),
                'customer' => new ObjectSchema(['name' => new StringSchema(1, 80)]),
                'balance' => new IntegerSchema(PHP_INT_MIN, PHP_INT_MAX),
            ],
            system: "Answer about invoices only.\nDates are in UTC – não invente nada.",
        ));
    }

    #[Test]
    public function theOrderOfTheFieldsDoesNotCount(): void
    {
        $invoice = new IntegerSchema(1, 999);
        $status = new StringSchema(1, 16);

        self::assertSame(
            self::digest(fields: ['invoice' => $invoice, 'status' => $status]),
            self::digest(fields: ['status' => $status, 'invoice' => $invoice]),
        );
    }

    /** @param array<string, ObjectSchema|StringSchema|IntegerSchema> $fields */
    #[Test]
    #[DataProvider('otherRequests')]
    public function everyOtherRequestHasAnotherDigest(string $prompt, array $fields): void
    {
        self::assertNotSame(self::digest(), self::digest($prompt, $fields));
    }

    /** @return iterable<string, array{string, array<string, ObjectSchema|StringSchema|IntegerSchema>}> */
    public static function otherRequests(): iterable
    {
        $prompt = 'Is invoice 42 paid?';
        yield 'another prompt' => ['Is invoice 43 paid?', ['status' => new StringSchema(1, 16)]];
        yield 'a space more' => [$prompt . ' ', ['status' => new StringSchema(1, 16)]];
        yield 'another field name' => [$prompt, ['state' => new StringSchema(1, 16)]];
        yield 'a field more' => [$prompt, ['status' => new StringSchema(1, 16), 'invoice' => new IntegerSchema(1, 999)]];
        yield 'no field' => [$prompt, []];
        yield 'another minimum length' => [$prompt, ['status' => new StringSchema(0, 16)]];
        yield 'another maximum length' => [$prompt, ['status' => new StringSchema(1, 17)]];
        yield 'an integer with the same numbers' => [$prompt, ['status' => new IntegerSchema(1, 16)]];
        yield 'the same field one level deeper' => [$prompt, ['status' => new ObjectSchema(['status' => new StringSchema(1, 16)])]];
    }

    #[Test]
    public function theSystemTextCounts(): void
    {
        self::assertNotSame(self::digest(), self::digest(system: 'Answer in one word.'));
        self::assertNotSame(self::digest(system: 'Answer in one word.'), self::digest(system: 'Answer in two words.'));
        // What the application says and what a person says are not the same thing.
        self::assertNotSame(self::digest(prompt: 'A', system: 'B'), self::digest(prompt: 'B', system: 'A'));
        self::assertNotSame(self::digest(prompt: 'A', system: 'B'), self::digest(prompt: 'AB'));
    }

    #[Test]
    public function theLimitsOfAnIntegerFieldAreNotRounded(): void
    {
        $digests = [];
        foreach ([[PHP_INT_MIN, PHP_INT_MAX], [PHP_INT_MIN + 1, PHP_INT_MAX], [PHP_INT_MIN, PHP_INT_MAX - 1]] as [$minimum, $maximum]) {
            $digests[] = self::digest(fields: ['balance' => new IntegerSchema($minimum, $maximum)]);
        }

        self::assertCount(3, array_unique($digests));
    }

    #[Test]
    public function theDeepestSchemaHasADigest(): void
    {
        $schema = new IntegerSchema(0, 1);
        for ($level = 1; $level < ResponsePolicy::MAX_DEPTH; ++$level) {
            $schema = new ObjectSchema(['child' => $schema]);
        }

        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', self::digest(fields: ['child' => $schema]));
    }

    /** A new part of the request that is missing here could change without anybody noticing. */
    #[Test]
    public function theDigestCoversEveryPartOfTheRequest(): void
    {
        $parts = array_map(static fn(\ReflectionProperty $part): string => $part->name, (new \ReflectionClass(ChatRequest::class))->getProperties());

        self::assertSame(['prompt', 'capability', 'schema', 'system'], $parts, 'Put the new part into RequestDigest, into ADR-005 and into this list.');
    }

    /** @param array<string, ObjectSchema|StringSchema|IntegerSchema>|null $fields */
    private static function digest(string $prompt = 'Is invoice 42 paid?', ?array $fields = null, string $system = ''): string
    {
        $schema = new ObjectSchema($fields ?? ['status' => new StringSchema(1, 16)]);

        return RequestDigest::of(new ChatRequest(prompt: $prompt, capability: ChatCapability::StructuredResponse, schema: $schema, system: $system))->value;
    }
}
