<?php

declare(strict_types=1);

namespace HaoAgent\Core;

final class ToolCall
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly array $input = [],
        public readonly ?string $inputError = null,
    ) {
        if (trim($id) === '' || trim($name) === '') {
            throw new \InvalidArgumentException('Tool calls require an id and a name.');
        }
    }
}
