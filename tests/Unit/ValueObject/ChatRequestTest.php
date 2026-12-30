<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\ValueObject;

use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Exception\InvalidChatRequestException;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ChatRequestTest extends TestCase
{
    /** No provider can send such a text, so it must not cost a reservation first. */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('textsThatAreNotUtf8')]
    public function aTextThatIsNotUtf8IsRefusedAndNotRepeated(string $prompt, string $system, string $sentence): void
    {
        try {
            new ChatRequest(prompt: $prompt, capability: ChatCapability::StructuredResponse, schema: new ObjectSchema([]), system: $system);
            self::fail('Expected the refusal of the text.');
        } catch (InvalidChatRequestException $refused) {
            self::assertSame($sentence, $refused->getMessage());
            self::assertSame(5706, $refused->getCode());
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function textsThatAreNotUtf8(): iterable
    {
        yield 'the prompt' => ["private \xFF", 'Answer in one word.', '[AIP_5706] The prompt is not UTF-8 text.'];
        yield 'the system text' => ['Is invoice 42 paid?', "private \xFF", '[AIP_5706] The system text is not UTF-8 text.'];
    }

    #[Test]
    public function aRequestKeepsEveryCharacterOfItsTexts(): void
    {
        $text = "Já foi paga? 😀\n\t\"42\"\0";
        $request = new ChatRequest(prompt: $text, capability: ChatCapability::StructuredResponse, schema: new ObjectSchema([]), system: $text . '!');

        self::assertSame([$text, $text . '!'], [$request->prompt, $request->system]);
    }

    #[Test]
    public function aRequestNeedsNoSystemText(): void
    {
        self::assertSame('', (new ChatRequest('Is invoice 42 paid?', ChatCapability::StructuredResponse, new ObjectSchema([])))->system);
    }
}
