<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Tests\Unit\Infrastructure;

use ArrayObject;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\AfterCommitConnection;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\AfterCommitMiddleware;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\AfterCommitQueue;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\AfterCommitQueueResetListener;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\DbalShortLinkStore;
use Nowo\ShortLinkBundle\Tests\Fixtures\MemoryLogger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

use function array_column;

/**
 * Audit ZJM: after-commit work never runs inside the driver commit, only once the connection is back at nesting
 * level 0; a failed driver commit drops it; the boundary closes a connection left inside a transaction.
 */
final class AfterCommitLevelZeroTest extends TestCase
{
    private AfterCommitQueue $queue;

    private MemoryLogger $logger;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->logger     = new MemoryLogger();
        $this->queue      = new AfterCommitQueue($this->logger);
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], (new Configuration())->setMiddlewares([new AfterCommitMiddleware($this->queue)]));
        $this->connection->executeStatement('CREATE TABLE zjm_probe (owner_id VARCHAR(40) NOT NULL)');
    }

    public function testTheCommitOnlyMakesTheWorkReadyAndDrainRunsIt(): void
    {
        $native = new stdClass();
        $ran    = $this->recorder();
        $this->queue->hold($native, static function () use ($ran): void {
            $ran[] = 'a';
        });
        $this->queue->committed($native);
        self::assertSame([], $ran->getArrayCopy(), 'nothing runs inside the driver commit');
        self::assertSame([0, 1], [$this->queue->heldCount(), $this->queue->readyCount()]);
        $this->queue->drain();
        self::assertSame(['a'], $ran->getArrayCopy());
        self::assertSame(0, $this->queue->readyCount());
    }

    public function testDrainAlsoRunsWorkThatBecomesReadyMeanwhile(): void
    {
        $native = new stdClass();
        $ran    = $this->recorder();
        $queue  = $this->queue;
        $queue->hold($native, static function () use ($ran, $queue, $native): void {
            $ran[] = 'first';
            $queue->hold($native, static function () use ($ran): void {
                $ran[] = 'second';
            });
            $queue->committed($native);
        });
        $queue->committed($native);
        $queue->drain();
        self::assertSame(['first', 'second'], $ran->getArrayCopy());
    }

    public function testResetDropsReadyAndHeldWorkWithAWarning(): void
    {
        $this->queue->reset();
        self::assertNotContains('warning', array_column($this->logger->records, 'level'), 'nothing to drop: no warning');
        $one = new stdClass();
        $two = new stdClass();
        $ran = $this->recorder();
        $this->queue->hold($one, static function () use ($ran): void {
            $ran[] = 'ready';
        });
        $this->queue->committed($one);
        $this->queue->hold($two, static function () use ($ran): void {
            $ran[] = 'held';
        });
        $this->queue->reset();
        $this->queue->drain();
        self::assertSame([], $ran->getArrayCopy());
        self::assertSame(2, $this->logger->records[0]['context']['count']);
    }

    public function testADriverCommitFailureDropsTheHeldWorkAndRethrows(): void
    {
        $native  = new stdClass();
        $failure = new RuntimeException('deferred constraint');
        $driver  = $this->createMock(DriverConnection::class);
        $driver->method('getNativeConnection')->willReturn($native);
        $driver->expects(self::once())->method('commit')->willThrowException($failure);
        $connection = new AfterCommitConnection($driver, $this->queue);
        $ran        = $this->recorder();
        $this->queue->hold($native, static function () use ($ran): void {
            $ran[] = 'phantom';
        });
        try {
            $connection->commit();
            self::fail('the commit failure is rethrown');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertSame([0, 0], [$this->queue->heldCount(), $this->queue->readyCount()]);
        $this->queue->committed($native);
        $this->queue->drain();
        self::assertSame([], $ran->getArrayCopy(), 'a later commit never announces the failed transaction');
    }

    public function testADriverCommitFailureWithoutANativeConnectionIsRethrown(): void
    {
        $driver = $this->createStub(DriverConnection::class);
        $driver->method('getNativeConnection')->willReturn('not an object');
        $driver->method('commit')->willThrowException(new RuntimeException('lost'));
        $this->expectExceptionMessage('lost');
        (new AfterCommitConnection($driver, $this->queue))->commit();
    }

    public function testTheStoreRunsJoinedWorkAtLevelZeroOnly(): void
    {
        $store = $this->store();
        $seen  = $this->recorder();
        $this->connection->beginTransaction();
        $store->transactional(static fn (): string => 'alice', function (string $owner) use ($seen): void {
            // A host listener that writes in its own transaction (the ZJM failure mode).
            $this->connection->transactional(static function (Connection $c) use ($owner): void {
                $c->insert('zjm_probe', ['owner_id' => $owner]);
            });
            $seen[] = [$owner, $this->connection->getTransactionNestingLevel()];
        });
        $this->connection->commit();
        self::assertSame([], $seen->getArrayCopy(), 'ready, not run inside the driver commit');
        self::assertSame(1, $this->queue->readyCount());

        $store->transactional(static fn (): string => 'bob', static function () use ($seen): void {
            $seen[] = ['bob', 0];
        });
        self::assertSame([['alice', 0], ['bob', 0]], $seen->getArrayCopy(), 'the next unit drains first, at level 0');
        self::assertSame(0, $this->connection->getTransactionNestingLevel());
        self::assertEquals(1, $this->connection->fetchOne('SELECT COUNT(*) FROM zjm_probe'));
    }

    public function testAListenerCallingBackIntoTheStoreKeepsTheEventOrder(): void
    {
        $store = $this->store();
        $seen  = $this->recorder();
        $this->connection->beginTransaction();
        $store->transactional(static fn (): string => 'alice:enabled', static function (string $event) use ($seen, $store): void {
            $seen[] = $event;
            $store->transactional(static fn (): string => 'carol:created', static function (string $nested) use ($seen): void {
                $seen[] = $nested;
            });
        });
        $store->transactional(static fn (): string => 'bob:deleted', static function (string $event) use ($seen): void {
            $seen[] = $event;
        });
        $this->connection->commit();
        $store->transactional(static fn (): int => 0);
        self::assertSame(['alice:enabled', 'bob:deleted', 'carol:created'], $seen->getArrayCopy(), 'audit ZJM N1');
    }

    public function testTheStoreDrainsOnExitWhenTheUnitHasNoAfterCommitWork(): void
    {
        $store = $this->store();
        $ran   = $this->recorder();
        $this->connection->beginTransaction();
        $store->transactional(static fn (): int => 1, static function () use ($ran): void {
            $ran[] = 'held';
        });
        // Inside the host transaction: nothing drains, the joined unit keeps the work held.
        $store->transactional(static fn (): int => 2);
        self::assertSame([], $ran->getArrayCopy());
        $this->connection->commit();
        $store->transactional(static fn (): int => 3);
        self::assertSame(['held'], $ran->getArrayCopy());
    }

    public function testTheBoundaryClosesAConnectionLeftInsideATransaction(): void
    {
        $listener = new AfterCommitQueueResetListener($this->queue, $this->registry(), null, $this->logger, true);
        $this->connection->beginTransaction();
        $this->connection->beginTransaction();
        $native = $this->connection->getNativeConnection();
        self::assertIsObject($native);
        $ran = $this->recorder();
        $this->queue->hold($native, static function () use ($ran): void {
            $ran[] = 'never committed';
        });
        $listener->onBoundary();
        self::assertSame(0, $this->connection->getTransactionNestingLevel());
        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame([], $ran->getArrayCopy());
        self::assertStringContainsString('still at transaction nesting level', $this->logger->records[0]['message']);
        self::assertSame(2, $this->logger->records[0]['context']['level']);
        self::assertSame(0, $this->queue->heldCount());
        self::assertEquals(1, $this->connection->fetchOne('SELECT 1'), 'the next unit gets a fresh connection');
    }

    public function testByDefaultTheBoundaryOnlyWarnsAboutAnOpenTransaction(): void
    {
        $listener = new AfterCommitQueueResetListener($this->queue, $this->registry(), null, $this->logger);
        $this->connection->beginTransaction();
        $this->connection->beginTransaction();
        $native = $this->connection->getNativeConnection();
        self::assertIsObject($native);
        $ran = $this->recorder();
        $this->queue->hold($native, static function () use ($ran): void {
            $ran[] = 'held';
        });
        $listener->onBoundary();
        self::assertSame(2, $this->connection->getTransactionNestingLevel(), 'not closed (audit ZJM N2)');
        self::assertStringContainsString('waits for a later boundary', $this->logger->records[0]['message']);
        self::assertSame(1, $this->queue->heldCount(), 'kept for the host commit');
        self::assertFalse($listener->drain());
        $this->connection->commit();
        $this->connection->commit();
        self::assertSame([], $ran->getArrayCopy());
        self::assertTrue($listener->drain());
        self::assertSame(['held'], $ran->getArrayCopy());
    }

    public function testWhileTheQueueDrainsANestedDrainAndResetDoNothing(): void
    {
        $native = new stdClass();
        $ran    = $this->recorder();
        $queue  = $this->queue;
        $queue->hold($native, static function () use ($ran, $queue): void {
            $ran[] = ['nested drain', $queue->drain()];
            $queue->reset();
        });
        $queue->hold($native, static function () use ($ran): void {
            $ran[] = 'second';
        });
        $queue->committed($native);
        self::assertTrue($queue->drain());
        self::assertSame([['nested drain', false], 'second'], $ran->getArrayCopy(), 'nothing dropped while draining (audit ZJM R1)');
        self::assertSame([], $this->logger->records);
    }

    public function testKernelResetUsesTheLevelCheck(): void
    {
        $listener = new AfterCommitQueueResetListener($this->queue, $this->registry(), null, $this->logger);
        $native   = $this->connection->getNativeConnection();
        self::assertIsObject($native);
        $ran = $this->recorder();
        $this->queue->hold($native, static function () use ($ran): void {
            $ran[] = 'committed';
        });
        $this->queue->committed($native);
        $this->connection->beginTransaction();
        $listener->reset();
        self::assertSame([], $ran->getArrayCopy(), 'nothing runs inside a transaction');
        self::assertSame(1, $this->queue->readyCount(), 'committed work is kept');
        $this->connection->commit();
        $listener->reset();
        self::assertSame(['committed'], $ran->getArrayCopy());
        self::assertSame(0, $this->queue->readyCount());
    }

    public function testASavepointRollbackDropsOnlyItsWork(): void
    {
        $native = new stdClass();
        $ran    = $this->recorder();
        foreach ([[1, 'outer'], [2, 'released'], [3, 'rolled back']] as [$level, $name]) {
            $this->queue->hold($native, static function () use ($ran, $name): void {
                $ran[] = $name;
            }, $level);
        }
        $this->queue->savepointRolledBack($native, 3);
        $this->queue->savepointReleased($native, 2);
        $this->queue->savepointRolledBack($native, 2);
        self::assertSame(2, $this->queue->heldCount(), 'released work moved to level 1');
        $this->queue->savepointRolledBack($native, 1);
        self::assertSame(0, $this->queue->heldCount());
        $this->queue->hold($native, static function () use ($ran): void {
            $ran[] = 'kept';
        });
        $this->queue->committed($native);
        $this->queue->drain();
        self::assertSame(['kept'], $ran->getArrayCopy());
    }

    public function testANestedDrainKeepsTheOrder(): void
    {
        $native = new stdClass();
        $ran    = $this->recorder();
        $queue  = $this->queue;
        $queue->hold($native, static function () use ($ran, $queue): void {
            $ran[] = 'alice:start';
            // A listener calling back into the bundle: its own work goes behind the ready work.
            $queue->defer(static function () use ($ran): void {
                $ran[] = 'carol';
            });
            $queue->drain();
            $ran[] = 'alice:end';
        });
        $queue->hold($native, static function () use ($ran): void {
            $ran[] = 'bob';
        });
        $queue->committed($native);
        $queue->drain();
        self::assertSame(['alice:start', 'alice:end', 'bob', 'carol'], $ran->getArrayCopy(), 'FIFO, never re-entrant (audit ZJM N1)');
        $queue->defer(static function () use ($ran): void {
            $ran[] = 'after';
        });
        $queue->drain();
        self::assertSame(['alice:start', 'alice:end', 'bob', 'carol', 'after'], $ran->getArrayCopy(), 'the guard is released');
    }

    public function testTheBoundaryDrainsAtLevelZeroWithoutClosing(): void
    {
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($this->connection);
        $listener = new AfterCommitQueueResetListener($this->queue, $this->registry($manager), 'default', $this->logger);
        $native   = new stdClass();
        $ran      = $this->recorder();
        $this->queue->hold($native, static function () use ($ran): void {
            $ran[] = 'ready';
        });
        $this->queue->committed($native);
        $this->connection->fetchOne('SELECT 1');
        $listener->onFinishRequest(new FinishRequestEvent($this->kernel(), new Request(), HttpKernelInterface::SUB_REQUEST));
        self::assertSame([], $ran->getArrayCopy(), 'a sub-request is no boundary');
        $listener->onFinishRequest(new FinishRequestEvent($this->kernel(), new Request(), HttpKernelInterface::MAIN_REQUEST));
        self::assertSame(['ready'], $ran->getArrayCopy());
        self::assertTrue($this->connection->isConnected(), 'level 0: the connection is kept');
        self::assertCount(0, $this->logger->records);
    }

    public function testTheBoundaryWithoutARegistryOrAnUnknownNameOnlyDrains(): void
    {
        $native  = new stdClass();
        $ran     = $this->recorder();
        $foreign = $this->createStub(ManagerRegistry::class);
        $foreign->method('getManagerNames')->willReturn(['default' => 'manager.default']);
        $foreign->method('getManager')->willReturn($this->createStub(ObjectManager::class));
        foreach ([new AfterCommitQueueResetListener($this->queue), new AfterCommitQueueResetListener($this->queue, $this->registry(), 'other', $this->logger), new AfterCommitQueueResetListener($this->queue, $foreign), new AfterCommitQueueResetListener($this->queue, $foreign, 'default')] as $listener) {
            $this->queue->hold($native, static function () use ($ran): void {
                $ran[] = 'ready';
            });
            $this->queue->committed($native);
            $listener->onBoundary();
        }
        self::assertSame(['ready', 'ready', 'ready', 'ready'], $ran->getArrayCopy());
        self::assertCount(0, $this->logger->records);
    }

    private function store(): DbalShortLinkStore
    {
        return new DbalShortLinkStore($this->registry(), $this->queue);
    }

    /**
     * The test connection behind entity manager `default` ($manager, or a stub of it).
     */
    private function registry(?EntityManagerInterface $manager = null): ManagerRegistry
    {
        if (!$manager instanceof EntityManagerInterface) {
            $manager = $this->createStub(EntityManagerInterface::class);
            $manager->method('getConnection')->willReturn($this->connection);
        }
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerNames')->willReturn(['default' => 'manager.default']);
        $registry->method('getManager')->willReturn($manager);

        return $registry;
    }

    /**
     * @return ArrayObject<int, mixed>
     */
    private function recorder(): ArrayObject
    {
        /** @var ArrayObject<int, mixed> $recorder */
        $recorder = new ArrayObject();

        return $recorder;
    }

    private function kernel(): HttpKernelInterface
    {
        return $this->createStub(HttpKernelInterface::class);
    }
}
