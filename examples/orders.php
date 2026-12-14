<?php

declare(strict_types=1);

use HaoAgent\Core\Agent;
use HaoAgent\Core\Message;
use HaoAgent\Core\ModelInterface;
use HaoAgent\Core\ModelRequest;
use HaoAgent\Core\Tool;
use HaoAgent\Core\ToolCall;
use HaoAgent\Core\ToolResult;

require is_file(dirname(__DIR__).'/vendor/autoload.php')
    ? dirname(__DIR__).'/vendor/autoload.php'
    : dirname(__DIR__, 3).'/autoload.php';

// This deterministic model runs offline. It asks for one lookup, then reads its result.
$model = new class implements ModelInterface {
    public function generate(ModelRequest $request): Message
    {
        $last = $request->messages[array_key_last($request->messages)];
        if ($last->role === 'tool') {
            return Message::assistant($last->text);
        }
        if (! preg_match('/[0-9]+/', $last->text, $match)) {
            return Message::assistant('Which order number?');
        }

        return Message::assistant(toolCalls: [
            new ToolCall('lookup-1', 'order_status', ['id' => (int) $match[0]]),
        ]);
    }
};

$lookup = Tool::make(
    name: 'order_status',
    description: 'Look up one order by id',
    schema: ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
    handler: static fn (array $input) => ($input['id'] ?? null) === 42
        ? 'Order 42 has shipped.'
        : ToolResult::error('Order unavailable.'),
);

$prompt = $argv[1] ?? 'Where is order 42?';
$agent = new Agent(model: $model, tools: [$lookup], maxTurns: $prompt === '--snapshot' ? 1 : 3);
if ($prompt === '--snapshot') {
    $agent->run('Where is order 42?');
    echo $agent->snapshot(), PHP_EOL;
    exit;
}
if ($prompt === '--continue') {
    $agent->restore(stream_get_contents(STDIN));
    $prompt = null;
}
foreach ($agent->stream($prompt) as $event) {
    if ($event->type === 'text_delta') {
        echo $event->text;
    }
}
echo PHP_EOL;
