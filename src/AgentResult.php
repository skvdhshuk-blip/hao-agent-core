<?php

declare(strict_types=1);

namespace HaoAgent\Core;

final class AgentResult
{
    /** @param list<Message> $messages Full history at the end of this run. */
    public function __construct(
        public readonly string $text,
        public readonly string $terminationReason,
        public readonly int $turns,
        public readonly array $messages,
        public readonly ?Usage $usage = null,
    ) {}
}
