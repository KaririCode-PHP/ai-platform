<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Double;

use KaririCode\AI\Platform\Contract\ChatModel;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ChatResult;

/** Gives one answer or fails, and keeps the requests that it got. */
final class ScriptedChatModel implements ChatModel
{
    /** @var list<ChatRequest> */
    public array $requests = [];

    public function __construct(private readonly ChatResult|\Throwable $answer) {}

    #[\Override]
    public function chat(ChatRequest $request): ChatResult
    {
        $this->requests[] = $request;

        return $this->answer instanceof ChatResult ? $this->answer : throw $this->answer;
    }
}
