<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Infrastructure\Persistence;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Throwable;

use function is_object;

/**
 * Driver connection of {@see AfterCommitMiddleware}: reports the outermost commit / rollback (and a failed commit) to the
 * queue.
 *
 * @internal
 */
final class AfterCommitConnection extends AbstractConnectionMiddleware
{
    /**
     * Wraps a driver connection.
     */
    public function __construct(Connection $wrapped, private readonly AfterCommitQueue $queue)
    {
        parent::__construct($wrapped);
    }

    /**
     * Commits, then marks the work held for this connection ready: it runs once DBAL is back at nesting level 0, never
     * inside this driver commit (audit ZJM). A failed commit (a PostgreSQL deferred constraint, a lost connection)
     * drops the held work before the failure is rethrown, so it can never run with a later transaction.
     */
    public function commit(): void
    {
        try {
            parent::commit();
        } catch (Throwable $exception) {
            $native = $this->getNativeConnection();
            if (is_object($native)) {
                $this->queue->rolledBack($native);
            }

            throw $exception;
        }
        $native = $this->getNativeConnection();
        if (is_object($native)) {
            $this->queue->committed($native);
        }
    }

    /**
     * Rolls back and drops the work held for this connection (also when the rollback itself fails).
     */
    public function rollBack(): void
    {
        try {
            parent::rollBack();
        } finally {
            $native = $this->getNativeConnection();
            if (is_object($native)) {
                $this->queue->rolledBack($native);
            }
        }
    }
}
