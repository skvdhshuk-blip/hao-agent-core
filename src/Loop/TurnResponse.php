<?php

declare(strict_types=1);

namespace HaoAgent\Core\Loop;

/** The loop preserves a host's response type and the original stream indices. */
interface TurnResponse
{
    public function getAccumulatedText(): string;

    /** @return array<int, object> */
    public function getIndexedToolCalls(): array;
}
