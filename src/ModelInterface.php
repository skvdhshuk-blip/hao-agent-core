<?php

declare(strict_types=1);

namespace HaoAgent\Core;

interface ModelInterface
{
    /** Return the complete assistant message even when publishing incremental output. */
    public function generate(ModelRequest $request): Message;
}
