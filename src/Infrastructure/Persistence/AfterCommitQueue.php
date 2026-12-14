<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Infrastructure\Persistence;

use Closure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use WeakMap;

use function array_shift;
use function count;

/**
 * After-commit work of writes that joined a host transaction (contract §3.4, rule 7, audit ZJM).
 *
 * - **Held** per native connection until the outermost commit ({@see AfterCommitConnection}); dropped when that
 *   transaction rolls back or its driver commit fails.
 * - The outermost commit only moves it to **ready**: at that moment DBAL still reports nesting level 1 although the
 *   server transaction is gone, so nothing may run then (a listener opening a transaction would get a savepoint outside
 *   any transaction: duplicates on MySQL, a lost row and a connection stuck at level 1 on PostgreSQL).
 * - Ready work runs in {@see drain()}, called only where the connection is at level 0: when the store's next unit of
 *   work starts or ends outside a transaction ({@see DbalShortLinkStore}) and at every request / command / message
 *   boundary ({@see AfterCommitQueueResetListener}). Joined events therefore arrive at the latest at the boundary.
 *
 * - Work written inside a savepoint the host rolls back is dropped; a released savepoint hands its work to the enclosing
 *   level ({@see AfterCommitConnection} reports the savepoint statements, audit ZJM R2).
 *
 * Worker mode: everything is request state. At every boundary and on `kernel.reset` the reset listener checks the
 * connection first: at level 0 the ready work runs and what is still held (a transaction that never committed through
 * the middleware) is dropped with a warning; inside a transaction nothing runs and nothing is dropped (audit ZJM R1).
 * Weak keys: a closed connection takes its held work with it.
 *
 * @internal
 */
final class AfterCommitQueue implements ResetInterface
{
    /** @var WeakMap<object, list<array{int, Closure(): void}>> nesting level at which the work was written, work */
    private WeakMap $held;

    /** @var list<Closure(): void> work whose host transaction committed, waiting for level 0 */
    private array $ready = [];

    /** True while {@see drain()} runs: a nested call returns at once (FIFO order, audit ZJM N1). */
    // @igor-ignore - set and cleared within one drain() call (finally); never carries request data.
    private bool $draining = false;

    /**
     * @param LoggerInterface|null $logger failures of after-commit work are logged here, never thrown
     */
    public function __construct(private readonly ?LoggerInterface $logger = null)
    {
        $this->held = new WeakMap();
    }

    /**
     * Holds work until the outermost commit of this native connection.
     *
     * @param Closure(): void $work
     * @param int $level the connection's nesting level when the work was written (a rollback to that savepoint drops it)
     */
    public function hold(object $nativeConnection, Closure $work, int $level = 1): void
    {
        $this->held[$nativeConnection] = [...($this->held[$nativeConnection] ?? []), [$level, $work]];
    }

    /**
     * The outermost transaction of this connection committed (called from inside the driver commit): its held work
     * becomes ready. Nothing runs here.
     */
    public function committed(object $nativeConnection): void
    {
        foreach ($this->held[$nativeConnection] ?? [] as [, $work]) {
            $this->ready[] = $work;
        }
        unset($this->held[$nativeConnection]);
    }

    /**
     * The outermost transaction of this connection rolled back: forgets its held work.
     */
    public function rolledBack(object $nativeConnection): void
    {
        unset($this->held[$nativeConnection]);
    }

    /**
     * The host rolled back to the savepoint of nesting level $level: forgets the work held at that level or deeper, so
     * a write the host undid is never announced (audit ZJM R2).
     */
    public function savepointRolledBack(object $nativeConnection, int $level): void
    {
        $kept = [];
        foreach ($this->held[$nativeConnection] ?? [] as $item) {
            if ($item[0] < $level) {
                $kept[] = $item;
            }
        }
        $this->store($nativeConnection, $kept);
    }

    /**
     * The savepoint of nesting level $level was released: its work now belongs to the enclosing level.
     */
    public function savepointReleased(object $nativeConnection, int $level): void
    {
        $moved = [];
        foreach ($this->held[$nativeConnection] ?? [] as [$at, $work]) {
            $moved[] = [$at >= $level ? $level - 1 : $at, $work];
        }
        $this->store($nativeConnection, $moved);
    }

    /**
     * Adds work whose unit already committed at nesting level 0 behind the ready work: the next {@see drain()} runs it
     * in order (FIFO, also when a listener calls back into the bundle while the queue drains).
     *
     * @param Closure(): void $work
     */
    public function defer(Closure $work): void
    {
        $this->ready[] = $work;
    }

    /**
     * Runs the ready work, oldest first (work that becomes ready meanwhile runs too). Call it only with the connection
     * at nesting level 0. Not re-entrant: a call made by a work item while the queue drains returns at once, and the
     * outer loop runs what was added meanwhile in FIFO order (audit ZJM N1).
     *
     * @return bool false when called while the queue drains (nothing ran here; the outer loop runs it)
     */
    public function drain(): bool
    {
        if ($this->draining) {
            return false;
        }
        $this->draining = true;
        try {
            while ($this->ready !== []) {
                $this->run(array_shift($this->ready));
            }
        } finally {
            $this->draining = false;
        }

        return true;
    }

    /**
     * Runs work now; a failure is logged (the data is already committed, so the caller must not see it as failed).
     *
     * @param Closure(): void $work
     */
    public function run(Closure $work): void
    {
        try {
            $work();
        } catch (Throwable $exception) {
            ($this->logger ?? new NullLogger())->error('nowo_short_link: after-commit work failed: {class}', ['class' => $exception::class, 'exception' => $exception]);
        }
    }

    /**
     * How many work items are held (all connections).
     */
    public function heldCount(): int
    {
        $count = 0;
        foreach ($this->held as $work) {
            $count += count($work);
        }

        return $count;
    }

    /**
     * How many committed work items wait for level 0.
     */
    public function readyCount(): int
    {
        return count($this->ready);
    }

    /**
     * Drops what is still held or ready. Only {@see AfterCommitQueueResetListener} calls it, at a boundary or on
     * `kernel.reset` (the listener carries that tag, not this service), after {@see drain()} and only with the
     * connection at nesting level 0: what is left is work of a transaction that never committed through the bundle's
     * DBAL middleware. Logged as a warning. While the queue drains it does nothing (the outer loop still runs the ready
     * work, audit ZJM R1).
     */
    public function reset(): void
    {
        if ($this->draining) {
            return;
        }
        $count = $this->heldCount() + $this->readyCount();
        if ($count > 0) {
            ($this->logger ?? new NullLogger())->warning('nowo_short_link: dropped {count} after-commit item(s) of a transaction that did not commit through the bundle middleware.', ['count' => $count]);
        }
        $this->held  = new WeakMap();
        $this->ready = [];
    }

    /**
     * @param list<array{int, Closure(): void}> $items
     */
    private function store(object $nativeConnection, array $items): void
    {
        if ($items === []) {
            unset($this->held[$nativeConnection]);

            return;
        }
        $this->held[$nativeConnection] = $items;
    }
}
