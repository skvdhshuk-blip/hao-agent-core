<?php

declare(strict_types=1);

use HaoAgent\Core\Agent;
use HaoAgent\Core\Bridge\HaoAiModel;
use HaoAgent\Core\Tool;
use HaoAgent\Core\ToolResult;
use HaoAi\Client;

require is_file(dirname(__DIR__).'/vendor/autoload.php')
    ? dirname(__DIR__).'/vendor/autoload.php'
    : dirname(__DIR__, 3).'/autoload.php';

if (! class_exists(Client::class)) {
    fwrite(STDERR, "Install the optional model client with composer require sk-wang/hao-ai.\n");
    exit(1);
}
$model = getenv('HAO_AI_MODEL');
$key = getenv('OPENAI_API_KEY');
if (! $key || ! $model) {
    fwrite(STDERR, "Set HAO_AI_MODEL and OPENAI_API_KEY to run this live example.\n");
    exit(1);
}

$agent = new Agent(
    model: new HaoAiModel(new Client('openai', $model, $key, maxTokens: 512)),
    systemPrompt: 'Answer stock questions using the inventory tool. Never guess.',
    tools: [
        Tool::make(
            name: 'inventory',
            description: 'Find how many items are in stock for one product code',
            schema: ['type' => 'object', 'properties' => ['sku' => ['type' => 'string']], 'required' => ['sku']],
            handler: static fn (array $input) => ($input['sku'] ?? null) === 'BLUE-42'
                ? '7 in stock' : ToolResult::error('Unknown product.'),
        ),
    ],
    maxTurns: 3,
);

echo $agent->run('How many BLUE-42 items do we have?')->text, PHP_EOL;
