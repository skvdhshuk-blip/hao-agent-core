# hao-agent-core

A small in-memory agent loop for PHP 8.1+. Bring a PHP model and a list of tools. The runtime requires only PHP. It reads no configuration files and registers no built-in tools.

```bash
composer require sk-wang/hao-agent-core:^0.1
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
composer require sk-wang/hao-ai:^0.1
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

`AgentResult` contains `text`, `turns`, `messages` and `terminationReason`. Normal completion returns `stop`. A model output limit may return `length`. Reaching `maxTurns` returns `turn_limit` with the completed tool results still in history. A manual abort returns `cancelled`. Keep one agent per conversation and use one active run at a time.

Events include `agent_start`, `turn_start`, `thinking_delta`, `text_delta`, `tool_start`, `tool_end`, `turn_end` and `agent_end`. Call `$request->textDelta()` or `thinkingDelta()` from a streaming model, check `$request->shouldAbort()` between chunks and return the complete assistant message. Synchronous models can just return the message.

## Tool and context hooks

1. `transformContext(array $messages): array` selects the message view for each model request. The full conversation stays available through `messages()`.
2. `beforeToolCall(ToolCall $call): ?ToolResult` can return a result to skip execution. For example, return `ToolResult::error('Approval required.')` to deny a call.
3. `afterToolCall(ToolCall $call, ToolResult $result): ?ToolResult` may replace the result before recording it. Return `null` to keep it.

Tools run sequentially in your PHP process. Treat every model argument as untrusted. Validate inputs and enforce authorization in your tool or policy hook. The schema describes the tool to the model. The core does not perform full JSON Schema validation, interrupt synchronous PHP functions, or persist history across processes. For coding tools, sandboxing, cost budgets and resumable approvals see [hao-code](https://github.com/skvdhshuk-blip/hao-code).

## Source checkout

1. Run `composer install`.
2. Run `php examples/orders.php` and `composer test` offline.
3. For an optional live inventory example install `sk-wang/hao-ai`, set `HAO_AI_MODEL` and `OPENAI_API_KEY`, then run `php examples/hao-ai.php`.

MIT license.
