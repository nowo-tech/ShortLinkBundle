<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Contracts\Service\ResetInterface;

use function array_key_exists;

/**
 * Request and message boundary of the {@see AfterCommitQueue} (`kernel.finish_request` of the main request,
 * `kernel.terminate`, `console.terminate`, Messenger `WorkerMessageHandledEvent` / `WorkerMessageFailedEvent`), and the
 * host's way to deliver after-commit work early ({@see drain()}, service `nowo_short_link.after_commit`).
 *
 * At a boundary, with the bundle's connection at nesting level 0, the ready work runs and whatever is still held (a
 * transaction that never committed through the middleware) is dropped, so worker mode without the services resetter
 * never carries held work into the next request.
 *
 * The connection still inside a transaction at the boundary (audit ZJM-2 / N2) is logged as a warning and, by default,
 * left alone with its queue: a test that wraps the kernel in a transaction, a host that commits in a `kernel.terminate`
 * listener, a nested console application or a Messenger worker inside a transaction keep working, and their work
 * runs at a later boundary once they committed. With `doctrine.close_open_transaction_at_boundary: true` (worker-mode
 * hosts that never span a request with a transaction) the connection is closed instead: the server rolls the
 * transaction back, DBAL is back at nesting level 0, the held work is dropped.
 */
final readonly class AfterCommitQueueResetListener implements ResetInterface
{
    /**
     * @param string|null $entityManager `doctrine.entity_manager` (null = the default entity manager)
     * @param bool $closeOpenTransaction `doctrine.close_open_transaction_at_boundary`
     */
    public function __construct(
        private AfterCommitQueue $queue,
        private ?ManagerRegistry $registry = null,
        private ?string $entityManager = null,
        private ?LoggerInterface $logger = null,
        private bool $closeOpenTransaction = false,
    ) {
    }

    /**
     * `kernel.finish_request`: main request only (a sub-request may finish inside the main request's transaction).
     */
    public function onFinishRequest(FinishRequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->onBoundary();
        }
    }

    /**
     * `kernel.reset` (Messenger resets the services after every message, the test client between requests): the same
     * level check as a boundary, so committed work is never dropped and nothing runs inside an open transaction
     * (audit ZJM R1).
     */
    public function reset(): void
    {
        $this->onBoundary();
    }

    /**
     * `kernel.terminate`, `console.terminate` and the Messenger worker events.
     */
    public function onBoundary(): void
    {
        if (!$this->atLevelZero()) {
            return;
        }
        $this->queue->drain();
        $this->queue->reset();
    }

    /**
     * Runs the after-commit work whose transaction committed, now, when the bundle's connection is at nesting level 0
     * (long-running daemons and loops without a request / console / Messenger boundary call this after their commit).
     *
     * @return bool false when the connection is still inside a transaction, or when called by after-commit work while
     *              the queue drains (nothing ran here; call again after the commit / the outer drain runs it)
     */
    public function drain(): bool
    {
        $connection = $this->connection();
        if ($connection instanceof Connection && $connection->isTransactionActive()) {
            return false;
        }

        return $this->queue->drain();
    }

    /**
     * Whether the bundle's connection is at nesting level 0 at the boundary; a connection still inside a transaction
     * is logged, and closed when `doctrine.close_open_transaction_at_boundary` is on.
     */
    private function atLevelZero(): bool
    {
        $connection = $this->connection();
        if (!$connection instanceof Connection || !$connection->isTransactionActive()) {
            return true;
        }
        $context = ['name' => $this->entityManager ?? 'default', 'level' => $connection->getTransactionNestingLevel()];
        if (!$this->closeOpenTransaction) {
            ($this->logger ?? new NullLogger())->warning('nowo_short_link: the connection of "{name}" is still at transaction nesting level {level} at the end of the request; its after-commit work waits for a later boundary (set doctrine.close_open_transaction_at_boundary to close it).', $context);

            return false;
        }
        ($this->logger ?? new NullLogger())->warning('nowo_short_link: the connection of "{name}" is still at transaction nesting level {level} at the end of the request; closing it (the open transaction is rolled back).', $context);
        $connection->close();

        return true;
    }

    private function connection(): ?Connection
    {
        if (!$this->registry instanceof ManagerRegistry) {
            return null;
        }
        if ($this->entityManager !== null && !array_key_exists($this->entityManager, $this->registry->getManagerNames())) {
            return null;
        }
        $manager = $this->registry->getManager($this->entityManager);

        return $manager instanceof EntityManagerInterface ? $manager->getConnection() : null;
    }
}
