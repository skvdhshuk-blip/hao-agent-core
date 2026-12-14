<?php

declare(strict_types=1);

namespace HaoAgent\Core;

final class ToolResult
{
    public function __construct(
        public readonly string $text,
        public readonly bool $isError = false,
    ) {}

    public static function error(string $text): self
    {
        return new self($text, true);
    }
}
