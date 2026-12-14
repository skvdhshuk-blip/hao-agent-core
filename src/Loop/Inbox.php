<?php

declare(strict_types=1);

namespace HaoAgent\Core\Loop;

/** A steer interrupts generation. A queued follow-up waits for a final answer. */
interface Inbox
{
    public function poll(): void;

    public function isPreemptRequested(): bool;

    public function takePreempt(): bool;

    public function drainSteers(): ?string;

    public function drainQueue(): ?string;
}
