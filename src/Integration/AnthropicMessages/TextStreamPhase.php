<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\AnthropicMessages;

/** Ordered states of the supported named-event text-only protocol. @internal */
enum TextStreamPhase
{
    case AwaitingMessage;
    case BetweenBlocks;
    case InBlock;
    case MessageDelta;
    case Done;
}
