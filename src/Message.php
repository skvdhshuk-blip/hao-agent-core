<?php

declare(strict_types=1);

namespace HaoAgent\Core;

use HaoAgent\Core\Loop\TurnResponse;

/** One history entry. Only the originating model adapter interprets providerContent. */
final class Message implements TurnResponse
{
    /** @param list<ToolCall> $toolCalls */
    private function __construct(
        public readonly string $role,
        public readonly string $text,
        public readonly array $toolCalls = [],
        public readonly ?string $toolCallId = null,
        public readonly bool $isError = false,
        public readonly string $thinking = '',
        public readonly array $providerContent = [],
        public readonly ?string $finishReason = null,
        public readonly ?Usage $usage = null,
        public readonly ?string $model = null,
    ) {}

    public static function user(string $text): self
    {
        return new self('user', $text);
    }

    /** @param list<ToolCall> $toolCalls */
    public static function assistant(
        string $text = '',
        array $toolCalls = [],
        string $thinking = '',
        array $providerContent = [],
        ?string $finishReason = null,
        ?Usage $usage = null,
        ?string $model = null,
    ): self {
        $seen = [];
        foreach ($toolCalls as $call) {
            if (! $call instanceof ToolCall || isset($seen[$call->id])) {
                throw new \InvalidArgumentException('Each tool call must have a unique id within its response.');
            }
            $seen[$call->id] = true;
        }

        return new self(
            'assistant', $text, array_values($toolCalls),
            thinking: $thinking, providerContent: $providerContent,
            finishReason: $finishReason ?? ($toolCalls === [] ? 'stop' : 'tool_calls'),
            usage: $usage, model: $model,
        );
    }

    public static function tool(ToolCall $call, ToolResult $result): self
    {
        return new self('tool', $result->text, toolCallId: $call->id, isError: $result->isError);
    }

    public function getAccumulatedText(): string
    {
        return $this->text;
    }

    public function getIndexedToolCalls(): array
    {
        return $this->toolCalls;
    }
}
