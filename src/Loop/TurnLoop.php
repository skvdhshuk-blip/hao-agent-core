<?php

declare(strict_types=1);

namespace HaoAgent\Core\Loop;

/**
 * Shared model → tool batch → model loop. The host owns history and side effects.
 * A terminal host result passes through unchanged, including a suspended operation.
 */
final class TurnLoop
{
    private readonly \Closure $appendUser;
    private readonly \Closure $isCancelled;

    /**
     * @param callable(string):void $appendUser
     * @param callable():bool $isCancelled
     */
    public function __construct(
        private readonly Inbox $inbox,
        callable $appendUser,
        callable $isCancelled,
    ) {
        $this->appendUser = $appendUser(...);
        $this->isCancelled = $isCancelled(...);
    }

    /**
     * The request callback receives the logical turn number, whether this is its
     * first attempt, and a cancellation probe suitable for a streaming transport.
     * It may return a terminal result instead of a response, e.g. a budget stop.
     *
     * @template TResponse of TurnResponse
     * @template TResult of object
     * @param callable(int, bool, callable():bool):(TResponse|TResult) $request
     * @param callable(TResponse, int):(TResult|LoopControl) $answer
     * @param callable(TResponse, array, int):(TResult|LoopControl) $tools
     * @param null|callable():void $beforeTurn
     * @param null|callable():void $release
     * @return TResult|LoopControl
     */
    public function run(
        int $maxTurns,
        callable $request,
        callable $answer,
        callable $tools,
        ?callable $beforeTurn = null,
        ?callable $release = null,
    ): object {
        if ($maxTurns < 0) {
            throw new \InvalidArgumentException('The remaining turn budget cannot be negative.');
        }

        $firstAttempt = true;
        $turn = 1;
        while ($turn <= $maxTurns && ! ($this->isCancelled)()) {
            if ($beforeTurn !== null) {
                $beforeTurn();
            }
            $this->deliverSteers();
            if (($this->isCancelled)()) {
                return LoopControl::Cancelled;
            }

            try {
                $reply = $request($turn, $firstAttempt, $this->shouldAbortRequest(...));
                if (($this->isCancelled)()) {
                    return LoopControl::Cancelled;
                }
                if (! $reply instanceof TurnResponse) {
                    return $reply;
                }

                $calls = $reply->getIndexedToolCalls();
                if ($calls === [] && $this->inbox->isPreemptRequested()) {
                    // Discard partial text. A tool call, however, must first be
                    // paired with its result because it may already have run.
                    $this->deliverSteers();
                    $firstAttempt = false;
                    continue;
                }

                $decision = $calls === []
                    ? $answer($reply, $turn)
                    : $tools($reply, $calls, $turn);
                if ($decision === LoopControl::Retry) {
                    $firstAttempt = false;
                    continue;
                }
                if ($decision !== LoopControl::Next) {
                    return $decision;
                }
                $firstAttempt = true;
                ++$turn;
            } finally {
                if ($release !== null) {
                    $release();
                }
            }
        }

        return ($this->isCancelled)() ? LoopControl::Cancelled : LoopControl::Limit;
    }

    private function shouldAbortRequest(): bool
    {
        $this->inbox->poll();

        return ($this->isCancelled)() || $this->inbox->isPreemptRequested();
    }

    /** Safe before generation and immediately after recording a complete tool batch. */
    public function deliverSteers(): bool
    {
        $this->inbox->poll();
        $text = $this->inbox->drainSteers();
        $this->inbox->takePreempt();
        if ($text === null) {
            return false;
        }
        ($this->appendUser)($text);

        return true;
    }

    /** Only called after a reply has passed host validation and would end the run. */
    public function deliverFollowUps(): bool
    {
        $steered = $this->deliverSteers();
        $queued = $this->inbox->drainQueue();
        if ($queued !== null) {
            ($this->appendUser)($queued);
        }

        return $steered || $queued !== null;
    }
}
