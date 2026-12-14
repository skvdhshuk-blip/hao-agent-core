<?php

declare(strict_types=1);

namespace HaoAgent\Core\Loop;

enum LoopControl
{
    /** Correct or replace this response without charging another logical turn. */
    case Retry;
    /** The entire tool batch and its results are recorded. */
    case Next;
    case Limit;
    case Cancelled;
}
