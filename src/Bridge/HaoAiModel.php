<?php

declare(strict_types=1);

namespace HaoAgent\Core\Bridge;

use HaoAgent\Core\Message;
use HaoAgent\Core\ModelInterface;
use HaoAgent\Core\ModelRequest;
use HaoAgent\Core\ToolCall;
use HaoAgent\Core\Usage;
use HaoAi\Client;
use HaoAi\ModelRequest as AiRequest;
use HaoAi\ToolCall as AiToolCall;

/** Optional adapter. Only this class refers to sk-wang/hao-ai. */
final class HaoAiModel implements ModelInterface
{
    public function __construct(private readonly Client $client) {}

    public function generate(ModelRequest $request): Message
    {
        $tools = [];
        foreach ($request->tools as $tool) {
            $schema = $tool['schema'] + ['type' => 'object'];
            if (($schema['properties'] ?? null) === []) {
                $schema['properties'] = new \stdClass();
            }
            $tools[] = [
                'name' => $tool['name'],
                'description' => $tool['description'],
                'input_schema' => $schema,
            ];
        }
        $stream = $this->client->stream(
            new AiRequest($this->messages($request->messages), $request->systemPrompt, $tools),
            $request->shouldAbort(...),
        );
        foreach ($stream as $event) {
            if ($event->type === 'text_delta') {
                $request->textDelta($event->text);
            } elseif ($event->type === 'thinking_delta') {
                $request->thinkingDelta($event->text);
            }
        }
        $reply = $stream->getReturn();

        return Message::assistant(
            text: $reply->text,
            toolCalls: array_map(static fn (AiToolCall $call) => new ToolCall(
                $call->id, $call->name, $call->input, $call->inputError,
            ), $reply->toolCalls),
            thinking: $reply->thinking,
            providerContent: $reply->message['content'],
            finishReason: $reply->finishReason,
            usage: ($reply->usageReported ?? true) ? new Usage(
                inputTokens: $reply->usage->inputTokens,
                outputTokens: $reply->usage->outputTokens,
                cacheWriteTokens: $reply->usage->cacheWriteTokens,
                cacheReadTokens: $reply->usage->cacheReadTokens,
                estimatedCost: $reply->estimatedCost,
                contextInputTokens: $reply->usage->contextInputTokens,
            ) : null,
            model: $reply->model,
        );
    }

    /** @param list<Message> $history */
    private function messages(array $history): array
    {
        $messages = [];
        $inToolBatch = false;
        foreach ($history as $message) {
            if ($message->role === 'tool') {
                if (! $inToolBatch) {
                    $messages[] = ['role' => 'user', 'content' => []];
                    $inToolBatch = true;
                }
                $messages[array_key_last($messages)]['content'][] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $message->toolCallId,
                    'content' => $message->text,
                    'is_error' => $message->isError,
                ];
                continue;
            }

            $inToolBatch = false;
            $content = $message->text;
            if ($message->role === 'assistant') {
                // Keep signed thinking blocks and provider ordering for the next call.
                $content = $message->providerContent ?: $this->assistantContent($message);
            }
            $messages[] = ['role' => $message->role, 'content' => $content];
        }

        return $messages;
    }

    private function assistantContent(Message $message): array
    {
        $blocks = $message->text === '' ? [] : [['type' => 'text', 'text' => $message->text]];
        foreach ($message->toolCalls as $call) {
            $blocks[] = [
                'type' => 'tool_use', 'id' => $call->id,
                'name' => $call->name, 'input' => $call->input,
            ];
        }

        return $blocks;
    }
}
