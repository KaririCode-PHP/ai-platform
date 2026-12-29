<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\ValueObject;

use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Exception\InvalidChatRequestException;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ChatRequestTest extends TestCase
{
    /** No provider can send such a text, so it must not cost a reservation first. */
    #[Test]
    #[Group('fail-closed')]
    public function aPromptThatIsNotUtf8IsRefusedAndNotRepeated(): void
    {
        try {
            new ChatRequest("private \xFF", ChatCapability::StructuredResponse, new ObjectSchema([]));
            self::fail('Expected the refusal of the prompt.');
        } catch (InvalidChatRequestException $refused) {
            self::assertSame('[AIP_5706] The prompt is not UTF-8 text.', $refused->getMessage());
            self::assertSame(5706, $refused->getCode());
        }
    }

    #[Test]
    public function aPromptKeepsEveryCharacter(): void
    {
        $prompt = "Já foi paga? 😀\n\t\"42\"\0";

        self::assertSame($prompt, (new ChatRequest($prompt, ChatCapability::StructuredResponse, new ObjectSchema([])))->prompt);
    }
}
