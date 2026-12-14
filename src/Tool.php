<?php

declare(strict_types=1);

namespace HaoAgent\Core;

final class Tool implements ToolInterface
{
    private function __construct(
        private readonly string $name,
        private readonly string $description,
        private readonly array $schema,
        private readonly \Closure $handler,
    ) {}

    /** @param callable(array):(string|ToolResult) $handler */
    public static function make(string $name, string $description, array $schema, callable $handler): self
    {
        return new self($name, $description, $schema, $handler(...));
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return $this->description;
    }

    public function schema(): array
    {
        return $this->schema;
    }

    public function execute(array $input): ToolResult
    {
        $result = ($this->handler)($input);

        return is_string($result) ? new ToolResult($result) : $result;
    }
}
