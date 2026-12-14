<?php

declare(strict_types=1);

namespace HaoAgent\Core;

final class AgentEvent
{
    public function __construct(
        public readonly string $type,
        public readonly int $turn = 0,
        public readonly string $text = '',
        public readonly ?ToolCall $toolCall = null,
        public readonly ?ToolResult $toolResult = null,
        public readonly ?AgentResult $result = null,
        public readonly ?Message $message = null,
    ) {}
}
