<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * W-0672 (lane page-abort): thrown by PageAbort::check() to stop a reading page whose browser has
 * left ('client_gone') or whose time is up ('page_budget'). BoundPageWork turns it into the plain
 * "this page took too long" answer and records it, so the default error log does not report it again.
 */
class PageAbandoned extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $elapsedMs,
        public readonly int $budgetMs,
    ) {
        parent::__construct(__('The page stopped (:reason) after :elapsed_ms ms.', ['reason' => $reason, 'elapsed_ms' => $elapsedMs]));
    }

    /** Returning true tells the error handler that this exception is already recorded. */
    public function report(): bool
    {
        return true;
    }
}
