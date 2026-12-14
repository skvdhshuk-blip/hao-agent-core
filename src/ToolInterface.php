<?php

declare(strict_types=1);

namespace HaoAgent\Core;

interface ToolInterface
{
    public function name(): string;

    public function description(): string;

    /** JSON Schema describing the input object. The tool validates its business rules. */
    public function schema(): array;

    public function execute(array $input): ToolResult;
}
