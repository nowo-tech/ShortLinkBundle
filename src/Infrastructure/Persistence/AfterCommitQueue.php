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
 * Worker mode: everything is request state. The boundary drains the ready work and then drops what is still held (a
 * transaction that never committed through the middleware); `kernel.reset` drops both with a warning. Weak keys: a
 * closed connection takes its held work with it.
 *
 * @internal
 */
final class AfterCommitQueue implements ResetInterface
{
    /** @var WeakMap<object, list<Closure(): void>> */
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
     */
    public function hold(object $nativeConnection, Closure $work): void
    {
        $this->held[$nativeConnection] = [...($this->held[$nativeConnection] ?? []), $work];
    }

    /**
     * The outermost transaction of this connection committed (called from inside the driver commit): its held work
     * becomes ready. Nothing runs here.
     */
    public function committed(object $nativeConnection): void
    {
        foreach ($this->held[$nativeConnection] ?? [] as $work) {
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
     */
    public function drain(): void
    {
        if ($this->draining) {
            return;
        }
        $this->draining = true;
        try {
            while ($this->ready !== []) {
                $this->run(array_shift($this->ready));
            }
        } finally {
            $this->draining = false;
        }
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
     * Drops everything still held or ready (request / message boundary after {@see drain()}, `kernel.reset`): work of a
     * transaction that never committed through the bundle's DBAL middleware, or committed work that could not run at
     * level 0. Logged as a warning.
     */
    public function reset(): void
    {
        $count = $this->heldCount() + $this->readyCount();
        if ($count > 0) {
            ($this->logger ?? new NullLogger())->warning('nowo_short_link: dropped {count} after-commit item(s) that could not run (no commit through the bundle middleware, or the connection never returned to level 0).', ['count' => $count]);
        }
        $this->held  = new WeakMap();
        $this->ready = [];
    }
}
