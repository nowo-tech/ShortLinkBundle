<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;

use function array_key_exists;

/**
 * Request and message boundary of the {@see AfterCommitQueue} (`kernel.finish_request` of the main request,
 * `kernel.terminate`, `console.terminate`, Messenger `WorkerMessageHandledEvent` / `WorkerMessageFailedEvent`), so
 * worker mode without the services resetter never carries held work or an open transaction into the next request:
 *
 * 1. the bundle's connection still inside a transaction at the boundary (audit ZJM-2: a host that never committed, or
 *    a connection left at a stale nesting level) is logged as a warning and closed: the server rolls the transaction
 *    back and DBAL is back at nesting level 0;
 * 2. the ready work runs (the connection is at level 0 now);
 * 3. whatever is still held is dropped.
 *
 * @internal
 */
final readonly class AfterCommitQueueResetListener
{
    /**
     * @param string|null $entityManager `doctrine.entity_manager` (null = the default entity manager)
     */
    public function __construct(
        private AfterCommitQueue $queue,
        private ?ManagerRegistry $registry = null,
        private ?string $entityManager = null,
        private ?LoggerInterface $logger = null,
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
     * `kernel.terminate`, `console.terminate` and the Messenger worker events.
     */
    public function onBoundary(): void
    {
        $this->closeOpenTransaction();
        $this->queue->drain();
        $this->queue->reset();
    }

    /**
     * Closes the bundle's connection when it is still inside a transaction (worker mode: the next request would
     * otherwise inherit it).
     */
    private function closeOpenTransaction(): void
    {
        $connection = $this->connection();
        if (!$connection instanceof Connection || !$connection->isTransactionActive()) {
            return;
        }
        ($this->logger ?? new NullLogger())->warning('nowo_short_link: the connection of "{name}" is still at transaction nesting level {level} at the end of the request; closing it (the open transaction is rolled back).', ['name' => $this->entityManager ?? 'default', 'level' => $connection->getTransactionNestingLevel()]);
        $connection->close();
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
