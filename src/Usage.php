<?php

declare(strict_types=1);

namespace HaoAgent\Core;

/** Counts reported by the model. Pricing stays with the model adapter. */
final class Usage
{
    public readonly int $contextInputTokens;

    public function __construct(
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly int $cacheWriteTokens = 0,
        public readonly int $cacheReadTokens = 0,
        public readonly ?float $estimatedCost = null,
        ?int $contextInputTokens = null,
    ) {
        $this->contextInputTokens = $contextInputTokens ?? $inputTokens;
        if (min($inputTokens, $outputTokens, $cacheWriteTokens, $cacheReadTokens, $this->contextInputTokens) < 0
            || ($estimatedCost !== null && (! is_finite($estimatedCost) || $estimatedCost < 0))) {
            throw new \InvalidArgumentException('Usage must be finite and non-negative.');
        }
    }

    public function plus(self $other): self
    {
        return new self(
            $this->inputTokens + $other->inputTokens,
            $this->outputTokens + $other->outputTokens,
            $this->cacheWriteTokens + $other->cacheWriteTokens,
            $this->cacheReadTokens + $other->cacheReadTokens,
            $this->estimatedCost === null || $other->estimatedCost === null
                ? null : $this->estimatedCost + $other->estimatedCost,
            $this->contextInputTokens + $other->contextInputTokens,
        );
    }
}
