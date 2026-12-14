<?php

declare(strict_types=1);

namespace HaoAgent\Core\Tests;

use HaoAgent\Core\Agent;
use HaoAgent\Core\AgentEvent;
use HaoAgent\Core\Message;
use HaoAgent\Core\ModelInterface;
use HaoAgent\Core\ModelRequest;
use HaoAgent\Core\Tool;
use HaoAgent\Core\ToolCall;
use HaoAgent\Core\ToolResult;
use PHPUnit\Framework\TestCase;

final class AgentTest extends TestCase
{
    private function model(\Closure $generate): ModelInterface
    {
        return new class($generate) implements ModelInterface {
            public function __construct(private readonly \Closure $generate) {}

            public function generate(ModelRequest $request): Message
            {
                return ($this->generate)($request);
            }
        };
    }

    public function test_stream_and_run_share_history_and_do_not_repeat_deltas(): void
    {
        $requests = [];
        $model = $this->model(static function (ModelRequest $request) use (&$requests): Message {
            $requests[] = $request->messages;
            if (count($requests) === 1) {
                return Message::assistant(toolCalls: [new ToolCall('a', 'lookup', ['id' => 3])]);
            }
            $request->thinkingDelta('checking');
            $request->textDelta('shipp');
            $request->textDelta('ed');

            return Message::assistant('shipped', thinking: 'checking');
        });
        $agent = new Agent($model, tools: [
            Tool::make('lookup', 'Order state', [], static fn (array $args) => 'order '.$args['id']),
        ]);
        $stream = $agent->stream('order 3');
        $events = iterator_to_array($stream);
        self::assertSame([
            'agent_start', 'turn_start', 'tool_start', 'tool_end', 'turn_end',
            'turn_start', 'thinking_delta', 'text_delta', 'text_delta', 'turn_end', 'agent_end',
        ], array_column($events, 'type'));
        self::assertSame('a', $requests[1][2]->toolCallId);
        self::assertSame('order 3', $requests[1][2]->text);
        self::assertSame($events[10]->result, $stream->getReturn());
        self::assertSame('shipped', $stream->getReturn()->text);
        self::assertSame(2, $stream->getReturn()->turns);
        self::assertSame('shipped', $agent->run('confirm')->text);
        self::assertSame(['user', 'assistant', 'tool', 'assistant', 'user'], array_column($requests[2], 'role'));
    }

    public function test_steer_replaces_partial_reply_and_follow_up_waits_until_tools_settle(): void
    {
        $requests = [];
        $agent = new Agent($this->model(static function (ModelRequest $request) use (&$requests): Message {
            $requests[] = array_column($request->messages, 'text');
            if (count($requests) === 1) {
                $request->textDelta('partial');
                self::assertTrue($request->shouldAbort());

                return Message::assistant('discarded');
            }

            return match (count($requests)) {
                2 => Message::assistant(toolCalls: [new ToolCall('a', 'lookup')]),
                3 => Message::assistant('first answer'),
                default => Message::assistant('done'),
            };
        }), tools: [Tool::make('lookup', 'Lookup', [], static fn () => 'found')]);
        $result = $agent->run('start', static function (AgentEvent $event) use ($agent): void {
            if ($event->text === 'partial') {
                $agent->steer('change');
                $agent->followUp('later');
            }
            if ($event->type === 'tool_end') {
                $agent->steer('after batch');
            }
        });
        self::assertSame(['start', 'change'], $requests[1]);
        self::assertSame(['start', 'change', '', 'found', 'after batch'], $requests[2]);
        self::assertSame(['first answer', 'later'], array_slice($requests[3], -2));
        self::assertSame(3, $result->turns);
        self::assertSame('done', $result->text);
    }

    public function test_denied_unknown_and_malformed_calls_are_paired_without_side_effects(): void
    {
        $executions = 0;
        $agent = new Agent(
            model: $this->model(static function (ModelRequest $request): Message {
                if ($request->turn === 1) {
                    return Message::assistant(toolCalls: [
                        new ToolCall('denied', 'write'),
                        new ToolCall('unknown', 'missing'),
                        new ToolCall('broken', 'write', inputError: 'invalid JSON'),
                        new ToolCall('ok', 'write'),
                    ]);
                }
                self::assertSame(['denied', 'unknown', 'broken', 'ok'], array_column($request->messages, 'toolCallId'));
                self::assertSame([true, true, true, false], array_column($request->messages, 'isError'));
                self::assertSame(['blocked', 'Unknown tool: missing', 'invalid JSON', 'redacted'], array_column($request->messages, 'text'));

                return Message::assistant('done');
            }),
            tools: [Tool::make('write', 'Write', [], static function () use (&$executions) {
                ++$executions;

                return 'private';
            })],
            transformContext: static fn (array $history) => count($history) > 1 ? array_slice($history, 2) : $history,
            beforeToolCall: static fn (ToolCall $call) => $call->id === 'denied' ? ToolResult::error('blocked') : null,
            afterToolCall: static fn (ToolCall $call, ToolResult $result) => $result->isError ? null : new ToolResult('redacted'),
        );
        $result = $agent->run('go');
        self::assertSame(1, $executions);
        self::assertCount(7, $result->messages);
    }

    public function test_turn_limit_allows_continuation_without_replaying_the_tool(): void
    {
        $runs = 0;
        $agent = new Agent(
            model: $this->model(static fn (ModelRequest $request) => count($request->messages) === 1
                ? Message::assistant(toolCalls: [new ToolCall('a', 'once')])
                : Message::assistant('finished')),
            tools: [Tool::make('once', '', [], static function () use (&$runs) {
                ++$runs;

                return 'ok';
            })],
            maxTurns: 1,
        );
        self::assertSame('turn_limit', $agent->run('go')->terminationReason);
        self::assertSame('finished', $agent->continue()->text);
        self::assertSame(1, $runs);
        self::assertSame(['user', 'assistant', 'tool', 'assistant'], array_column($agent->messages(), 'role'));
    }

    public function test_abandoning_a_stream_mid_batch_keeps_settled_results_and_prevents_further_execution(): void
    {
        $runs = 0;
        $agent = new Agent(
            model: $this->model(static fn (ModelRequest $request) => count($request->messages) === 1
                ? Message::assistant(toolCalls: [new ToolCall('a', 'write'), new ToolCall('b', 'write')])
                : Message::assistant('resumed')),
            tools: [Tool::make('write', '', [], static function () use (&$runs) {
                ++$runs;

                return 'done';
            })],
        );
        $stream = $agent->stream('go');
        foreach ($stream as $event) {
            if ($event->type === 'tool_end') {
                break;
            }
        }
        unset($stream);
        self::assertSame(1, $runs);
        self::assertSame('done', $agent->messages()[2]->text);
        self::assertTrue($agent->messages()[3]->isError);
        self::assertSame('b', $agent->messages()[3]->toolCallId);
        self::assertSame('resumed', $agent->continue()->text);
    }

    public function test_abort_on_tool_start_cannot_run_a_handler_or_leak_pending_input(): void
    {
        $calls = 0;
        $agent = new Agent(
            model: $this->model(static fn () => Message::assistant(toolCalls: [new ToolCall('a', 'write')])),
            tools: [Tool::make('write', '', [], static function () use (&$calls) {
                ++$calls;

                return 'unexpected';
            })],
        );
        $result = $agent->run('go', static function (AgentEvent $event) use ($agent): void {
            if ($event->type === 'tool_start') {
                $agent->followUp('discard');
                $agent->abort();
            }
        });
        self::assertSame('cancelled', $result->terminationReason);
        self::assertTrue($result->messages[2]->isError);
        self::assertSame(0, $calls);
        $agent->reset();
        self::assertSame([], $agent->messages());
    }
}
