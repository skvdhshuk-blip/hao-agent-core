<?php

declare(strict_types=1);

namespace HaoAgent\Core;

use HaoAgent\Core\Loop\LoopControl;
use HaoAgent\Core\Loop\MessageQueue;
use HaoAgent\Core\Loop\TurnLoop;

/** An in-memory agent. Each instance owns exactly one conversation. */
final class Agent
{
    /** @var list<Message> */
    private array $messages = [];
    /** @var array<string, ToolInterface> */
    private array $tools = [];
    private MessageQueue $inbox;
    private bool $running = false;
    private bool $aborted = false;
    private readonly ?\Closure $transformContext;
    private readonly ?\Closure $beforeToolCall;
    private readonly ?\Closure $afterToolCall;

    /**
     * @param list<ToolInterface> $tools
     * @param null|callable(list<Message>):list<Message> $transformContext A per-request view of history.
     * @param null|callable(ToolCall):?ToolResult $beforeToolCall A result replaces execution.
     * @param null|callable(ToolCall, ToolResult):?ToolResult $afterToolCall A result replaces the recorded output.
     */
    public function __construct(
        private readonly ModelInterface $model,
        private readonly string $systemPrompt = '',
        array $tools = [],
        private readonly int $maxTurns = 20,
        ?callable $transformContext = null,
        ?callable $beforeToolCall = null,
        ?callable $afterToolCall = null,
    ) {
        if ($maxTurns < 1) {
            throw new \InvalidArgumentException('maxTurns must be >= 1.');
        }
        foreach ($tools as $tool) {
            if (! $tool instanceof ToolInterface || trim($tool->name()) === '' || isset($this->tools[$tool->name()])) {
                throw new \InvalidArgumentException('Tools must implement ToolInterface and have unique, non-empty names.');
            }
            $this->tools[$tool->name()] = $tool;
        }
        $this->inbox = new MessageQueue();
        $this->transformContext = $transformContext === null ? null : $transformContext(...);
        $this->beforeToolCall = $beforeToolCall === null ? null : $beforeToolCall(...);
        $this->afterToolCall = $afterToolCall === null ? null : $afterToolCall(...);
    }

    /** @param null|callable(AgentEvent):void $onEvent */
    public function run(string $prompt, ?callable $onEvent = null): AgentResult
    {
        return $this->drive($prompt, $onEvent);
    }

    /** Continue from a pending user message or a settled tool batch. */
    public function continue(?callable $onEvent = null): AgentResult
    {
        return $this->drive(null, $onEvent);
    }

    /** @return \Generator<int, AgentEvent, mixed, AgentResult> Pass null to continue. */
    public function stream(?string $prompt = null): \Generator
    {
        $fiber = new \Fiber(fn () => $this->drive($prompt, static fn (AgentEvent $event) => \Fiber::suspend($event)));
        try {
            $event = $fiber->start();
            while (! $fiber->isTerminated()) {
                yield $event;
                $event = $fiber->resume();
            }

            return $fiber->getReturn();
        } finally {
            if (! $fiber->isTerminated()) {
                // Destroy a suspended Fiber without executing another tool or model request.
                $this->abort();
                unset($fiber);
            }
        }
    }

    public function steer(string $text): void
    {
        $this->inbox->steer($text);
    }

    public function followUp(string $text): void
    {
        $this->inbox->queue($text);
    }

    public function abort(): void
    {
        $this->aborted = true;
    }

    /** @return list<Message> */
    public function messages(): array
    {
        return $this->messages;
    }

    public function reset(): void
    {
        $this->assertIdle();
        $this->messages = [];
        $this->inbox = new MessageQueue();
    }

    private function assertIdle(): void
    {
        if ($this->running) {
            throw new \LogicException('This agent is already running. Use steer(), followUp() or abort().');
        }
    }

    private function drive(?string $prompt, ?callable $onEvent): AgentResult
    {
        $this->assertIdle();
        $emit = $onEvent === null ? static function (AgentEvent $event): void {} : $onEvent(...);
        $loop = new TurnLoop(
            $this->inbox,
            function (string $text): void { $this->messages[] = Message::user($text); },
            fn (): bool => $this->aborted,
        );
        if ($prompt !== null) {
            $this->messages[] = Message::user($prompt);
        } elseif (($this->messages === [] || end($this->messages)->role === 'assistant')
            && ! $loop->deliverFollowUps()) {
            throw new \LogicException('There is no pending input to continue.');
        }

        $this->aborted = false;
        $this->running = true;
        $turns = 0;
        try {
            $emit(new AgentEvent('agent_start'));
            $outcome = $loop->run(
                maxTurns: $this->maxTurns,
                request: function (int $turn, bool $firstAttempt, callable $shouldAbort) use (&$turns, $emit): Message|LoopControl {
                    $turns = $turn;
                    if ($firstAttempt) {
                        $emit(new AgentEvent('turn_start', $turn));
                    }
                    if ($this->aborted) {
                        return LoopControl::Cancelled;
                    }

                    return $this->generate($turn, $emit, $shouldAbort);
                },
                answer: function (Message $reply, int $turn) use ($loop, $emit): AgentResult|LoopControl {
                    $this->messages[] = $reply;
                    $emit(new AgentEvent('turn_end', $turn, $reply->text));
                    if ($this->aborted) {
                        return LoopControl::Cancelled;
                    }
                    if ($loop->deliverFollowUps()) {
                        return LoopControl::Next;
                    }

                    return new AgentResult($reply->text, $reply->finishReason, $turn, $this->messages);
                },
                tools: function (Message $reply, array $calls, int $turn) use ($loop, $emit): LoopControl {
                    $this->executeTools($reply, $calls, $turn, $emit);
                    $loop->deliverSteers();
                    $emit(new AgentEvent('turn_end', $turn, $reply->text));

                    return LoopControl::Next;
                },
            );
            $result = $outcome instanceof AgentResult ? $outcome : new AgentResult(
                '', $outcome === LoopControl::Cancelled ? 'cancelled' : 'turn_limit', $turns, $this->messages,
            );
            $emit(new AgentEvent('agent_end', $turns, $result->text, result: $result));

            return $result;
        } finally {
            $this->running = false;
            if ($this->aborted) {
                $this->inbox = new MessageQueue();
            }
        }
    }

    private function generate(int $turn, \Closure $emit, callable $shouldAbort): Message
    {
        $messages = $this->transformContext === null ? $this->messages : ($this->transformContext)($this->messages);
        $definitions = [];
        foreach ($this->tools as $tool) {
            $definitions[] = ['name' => $tool->name(), 'description' => $tool->description(), 'schema' => $tool->schema()];
        }
        $request = new ModelRequest($this->systemPrompt, $messages, $definitions, $turn, $emit, $shouldAbort(...));
        $reply = $this->model->generate($request);
        if ($reply->role !== 'assistant') {
            throw new \UnexpectedValueException('The model must return an assistant message.');
        }
        $request->emitMissingDeltas($reply);

        return $reply;
    }

    /** @param list<ToolCall> $calls */
    private function executeTools(Message $reply, array $calls, int $turn, \Closure $emit): void
    {
        $results = [];
        try {
            foreach ($calls as $call) {
                if ($this->aborted || $this->inbox->isPreemptRequested()) {
                    break;
                }
                $emit(new AgentEvent('tool_start', $turn, toolCall: $call));
                $result = $this->invokeTool($call);
                $results[] = Message::tool($call, $result);
                $emit(new AgentEvent('tool_end', $turn, toolCall: $call, toolResult: $result));
            }
        } finally {
            // Even an abandoned stream must leave a complete, replayable batch.
            foreach (array_slice($calls, count($results)) as $pending) {
                $results[] = Message::tool($pending, ToolResult::error('Tool execution interrupted.'));
            }
            $this->messages[] = $reply;
            array_push($this->messages, ...$results);
        }
    }

    private function invokeTool(ToolCall $call): ToolResult
    {
        if ($call->inputError !== null) {
            return ToolResult::error($call->inputError);
        }
        $tool = $this->tools[$call->name] ?? null;
        if ($tool === null) {
            return ToolResult::error("Unknown tool: {$call->name}");
        }
        if ($this->aborted || $this->inbox->isPreemptRequested()) {
            return ToolResult::error('Tool execution interrupted.');
        }
        $result = $this->beforeToolCall === null ? null : ($this->beforeToolCall)($call);
        if ($result === null) {
            if ($this->aborted || $this->inbox->isPreemptRequested()) {
                return ToolResult::error('Tool execution interrupted.');
            }
            try {
                $result = $tool->execute($call->input);
            } catch (\Throwable) {
                // Never inject a PHP exception or stack trace into the conversation.
                $result = ToolResult::error('Tool execution failed.');
            }
        }
        if ($this->afterToolCall !== null) {
            $result = ($this->afterToolCall)($call, $result) ?? $result;
        }

        return $result;
    }
}
