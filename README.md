# hao-agent-core

A small in-memory agent loop for PHP 8.1+. Bring a PHP model and a list of tools. The runtime requires only PHP. It reads no configuration files and registers no built-in tools.

```bash
composer require sk-wang/hao-agent-core:^0.2
```

## A working agent without an API key

This local model asks for a single lookup. The same loop handles a remote model that chooses its own tools.

```php
<?php

use HaoAgent\Core\{Agent, Message, ModelInterface, ModelRequest, Tool, ToolCall};

require 'vendor/autoload.php';

$model = new class implements ModelInterface {
    public function generate(ModelRequest $request): Message
    {
        $last = $request->messages[array_key_last($request->messages)];
        if ($last->role === 'tool') {
            return Message::assistant($last->text);
        }

        return Message::assistant(toolCalls: [
            new ToolCall('lookup-1', 'order_status', ['id' => 42]),
        ]);
    }
};

$lookup = Tool::make(
    name: 'order_status',
    description: 'Look up an order by id',
    schema: ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
    handler: static fn (array $input) => ($input['id'] ?? null) === 42
        ? 'Order 42 has shipped.' : 'Unknown order.',
);

$agent = new Agent(model: $model, tools: [$lookup], maxTurns: 3);
$result = $agent->run('Where is order 42?');
echo $result->text, PHP_EOL;
```

```mermaid
flowchart LR
    Input[User message] --> Model[Generate reply]
    Model --> Calls{Tool calls?}
    Calls -->|Yes| Tools[Execute registered tools]
    Tools --> Record[Record one result per call id]
    Record --> Model
    Calls -->|No| Follow{Queued follow-up?}
    Follow -->|Yes| Model
    Follow -->|No| Answer[Return result]
```

## Connect a model provider

```bash
composer require sk-wang/hao-ai:^0.2
```

Keep `$lookup` from the first example and replace the local model.

```php
use HaoAgent\Core\Bridge\HaoAiModel;
use HaoAi\Client;

$client = new Client(
    provider: 'openai',
    model: (string) getenv('HAO_AI_MODEL'),
    apiKey: (string) getenv('OPENAI_API_KEY'),
    maxTokens: 512,
);
$agent = new Agent(
    model: new HaoAiModel($client),
    systemPrompt: 'Use the order tool. Never invent an order status.',
    tools: [$lookup],
    maxTurns: 3,
);

$stream = $agent->stream('Where is order 42?');
foreach ($stream as $event) {
    if ($event->type === 'text_delta') {
        echo $event->text;
    }
}
$result = $stream->getReturn();
```

The optional adapter translates tool schemas and pairs results with provider call ids. It preserves signed assistant content across turns. See [hao-ai](https://github.com/skvdhshuk-blip/hao-ai) for Anthropic, OpenAI Responses and Chat Completions options.

## Control a run

| Method | Behavior |
| --- | --- |
| `run($prompt, onEvent: ...)` | Add a user message and return an `AgentResult` |
| `stream($prompt)` | Yield live events and return the same result through `getReturn()` |
| `steer($text)` | Interrupt generation and deliver new user input at a safe point |
| `followUp($text)` | Queue input until the current reply would end the run |
| `abort()` | Ask the running model to stop and skip pending tools |
| `continue()` or `stream()` | Continue from pending input or a settled tool batch |
| `messages()` and `reset()` | Read the conversation or start fresh |
| `snapshot()` and `restore($json)` | Save or replace an idle conversation using versioned JSON |

`AgentResult` contains `text`, `turns`, `messages` and `terminationReason`. Normal completion returns `stop`. A model output limit may return `length`. Reaching `maxTurns` returns `turn_limit` with the completed tool results still in history. A manual abort returns `cancelled`. Keep one agent per conversation and use one active run at a time.

Events include `agent_start`, `turn_start`, `thinking_delta`, `text_delta`, `tool_start`, `tool_end`, `turn_end` and `agent_end`. Call `$request->textDelta()` or `thinkingDelta()` from a streaming model, check `$request->shouldAbort()` between chunks and return the complete assistant message. Synchronous models can just return the message.

## Usage per turn and per run

Usage reporting and conversation snapshots are available since v0.2.0. Use `hao-ai` v0.2.0 or later with the optional bridge to distinguish an absent usage report from a reported zero.

```php
$stream = $agent->stream('Where is order 42?');
foreach ($stream as $event) {
    if ($event->type === 'turn_end' && $event->message->usage !== null) {
        $usage = $event->message->usage;
        printf("Turn %d used %d input and %d output tokens\n",
            $event->turn, $usage->inputTokens, $usage->outputTokens);
    }
}
$run = $stream->getReturn();
$cost = $run->usage?->estimatedCost;
```

The assistant message keeps the model name and the usage for that reply. The run total includes every reported request during this invocation, including replies displaced by `steer()`. Earlier history is excluded. A missing usage report makes the run total `null`. If any price is unknown, `estimatedCost` is `null` and the reported token counts remain available. The optional bridge uses the USD estimate from `hao-ai`.

Custom models can return `Message::assistant('done', usage: new HaoAgent\Core\Usage(12, 4), model: 'local')`. Use `inputTokens` for billable input, `contextInputTokens` for the full prompt and `cacheReadTokens` / `cacheWriteTokens` for cached input.

## Continue in a new PHP request

1. Finish the run or consume the stream. Call `$json = $agent->snapshot()` while the agent is idle. Store the JSON under a conversation id owned by the current user.
2. In the next request, construct a new agent with the appropriate model, tools and authorization hooks. Call `$agent->restore($json)`.
3. After a completed answer, use `$agent->run($nextPrompt)`. After a turn limit with settled tools or pending input, use `$agent->continue()` or `$agent->stream()`. The saved tool results go back to the model without executing those tools again.

Try the two requests in separate PHP processes without any API key.

```bash
php examples/orders.php --snapshot | php examples/orders.php --continue
# Order 42 has shipped.
```

The JSON contains the transcript, provider content including thinking signatures, and pending steering and follow-up text. The client, credentials, system prompt, tools and closures stay in the application. Messages and tool results can contain sensitive data. Keep snapshots in trusted, access-controlled storage and serialize concurrent updates to each conversation. Invalid snapshots and incomplete tool batches are rejected before the live conversation changes.

Snapshots cover completed work. A process crash during an external write still requires application-level recovery or an idempotency key. Use `hao-code` for durable approvals and run checkpoints.

## Tool and context hooks

1. `transformContext(array $messages): array` selects the message view for each model request. The full conversation stays available through `messages()`.
2. `beforeToolCall(ToolCall $call): ?ToolResult` can return a result to skip execution. For example, return `ToolResult::error('Approval required.')` to deny a call.
3. `afterToolCall(ToolCall $call, ToolResult $result): ?ToolResult` may replace the result before recording it. Return `null` to keep it.

Tools run sequentially in your PHP process. Treat every model argument as untrusted. Validate inputs and enforce authorization in your tool or policy hook. The schema describes the tool to the model. The application handles full JSON Schema validation, cancellation inside synchronous tools and snapshot storage. For coding tools, sandboxing, cost budgets and resumable approvals see [hao-code](https://github.com/skvdhshuk-blip/hao-code).

## Source checkout

1. Run `composer install`.
2. Run `php examples/orders.php` and `composer test` offline.
3. For an optional live inventory example install `sk-wang/hao-ai`, set `HAO_AI_MODEL` and `OPENAI_API_KEY`, then run `php examples/hao-ai.php`.

MIT license.
