<?php

declare(strict_types=1);

namespace HaoAgent\Core;

final class ModelRequest
{
    private bool $sentText = false;
    private bool $sentThinking = false;

    /**
     * @param list<Message> $messages
     * @param list<array{name:string, description:string, schema:array}> $tools
     */
    public function __construct(
        public readonly string $systemPrompt,
        public readonly array $messages,
        public readonly array $tools,
        public readonly int $turn,
        private readonly \Closure $emit,
        private readonly \Closure $abort,
    ) {}

    public function shouldAbort(): bool
    {
        return ($this->abort)();
    }

    public function textDelta(string $text): void
    {
        if ($text !== '' && ! $this->shouldAbort()) {
            $this->sentText = true;
            ($this->emit)(new AgentEvent('text_delta', $this->turn, $text));
        }
    }

    public function thinkingDelta(string $text): void
    {
        if ($text !== '' && ! $this->shouldAbort()) {
            $this->sentThinking = true;
            ($this->emit)(new AgentEvent('thinking_delta', $this->turn, $text));
        }
    }

    /** @internal Synchronous model implementations can simply return an assistant message. */
    public function emitMissingDeltas(Message $reply): void
    {
        if (! $this->sentThinking) {
            $this->thinkingDelta($reply->thinking);
        }
        if (! $this->sentText) {
            $this->textDelta($reply->text);
        }
    }
}
