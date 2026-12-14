<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Tests\Integration\Database;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ShortLinkBundle\Application\HostTransactionLostException;
use Nowo\ShortLinkBundle\Application\Store\ShortLinkStoreInterface;
use Nowo\ShortLinkBundle\Application\Store\StoredLink;
use Nowo\ShortLinkBundle\Domain\Event\ShortLinkCreatedEvent;
use Nowo\ShortLinkBundle\Domain\Event\ShortLinkDeletedEvent;
use Nowo\ShortLinkBundle\Domain\Event\ShortLinkStateChangedEvent;
use Nowo\ShortLinkBundle\Domain\Event\ShortLinkTargetRefusedEvent;
use Nowo\ShortLinkBundle\Domain\Event\ShortLinkUpdatedEvent;
use Nowo\ShortLinkBundle\Domain\Exception\AccessDeniedException;
use Nowo\ShortLinkBundle\Domain\Exception\CodeReservedException;
use Nowo\ShortLinkBundle\Domain\Exception\CodeTakenException;
use Nowo\ShortLinkBundle\Domain\Exception\InvalidShortLinkArgumentException;
use Nowo\ShortLinkBundle\Domain\Exception\QuotaExceededException;
use Nowo\ShortLinkBundle\Domain\Exception\ShortLinkNotFoundException;
use Nowo\ShortLinkBundle\Domain\Exception\TargetRefusedException;
use Nowo\ShortLinkBundle\Domain\Model\ActorRef;
use Nowo\ShortLinkBundle\Domain\Model\CreateShortLink;
use Nowo\ShortLinkBundle\Domain\Model\Expiry;
use Nowo\ShortLinkBundle\Domain\Model\LinkKind;
use Nowo\ShortLinkBundle\Domain\Model\LinkMetadata;
use Nowo\ShortLinkBundle\Domain\Model\LinkSource;
use Nowo\ShortLinkBundle\Domain\Model\LinkTitle;
use Nowo\ShortLinkBundle\Domain\Model\ShortCode;
use Nowo\ShortLinkBundle\Domain\Model\ShortLinkId;
use Nowo\ShortLinkBundle\Domain\Model\ShortLinkListQuery;
use Nowo\ShortLinkBundle\Domain\Model\ShortLinkState;
use Nowo\ShortLinkBundle\Domain\Model\ShortLinkView;
use Nowo\ShortLinkBundle\Domain\Model\TargetRefusal;
use Nowo\ShortLinkBundle\Domain\Model\TargetUrl;
use Nowo\ShortLinkBundle\Domain\Model\TenantKey;
use Nowo\ShortLinkBundle\Domain\Model\UpdateShortLink;
use Nowo\ShortLinkBundle\Domain\Service\ShortLinkEraserInterface;
use Nowo\ShortLinkBundle\Domain\Service\ShortLinkManagerInterface;
use Nowo\ShortLinkBundle\Infrastructure\Doctrine\BinaryCollation;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\AfterCommitQueue;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\AfterCommitQueueResetListener;
use Nowo\ShortLinkBundle\Tests\Fixtures\ConcurrencyProbe;
use Nowo\ShortLinkBundle\Tests\Fixtures\Ddd\TestQuota;
use Nowo\ShortLinkBundle\Tests\Fixtures\RecordingListener;
use Nowo\ShortLinkBundle\Tests\Integration\Kernel\Host;
use Nowo\ShortLinkBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\ShortLinkBundle\Tests\Integration\Kernel\TestKernel;
use Nowo\TransactionContract\TransientStorageFailure;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Process\Process;
use Symfony\Contracts\Service\ResetInterface;

use function array_column;
use function array_filter;
use function array_map;
use function array_replace_recursive;
use function array_unique;
use function array_values;
use function dirname;
use function explode;
use function gc_collect_cycles;
use function is_scalar;
use function memory_get_usage;
use function preg_match;
use function preg_replace;
use function range;
use function sort;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;
use function touch;
use function trim;
use function unlink;
use function usleep;

use const PHP_BINARY;

/**
 * S1 functional suite, run once per host kind on the configured database (SQLite locally and in the coverage job;
 * MySQL 8.4, MariaDB 10.11 and PostgreSQL 17 in the CI database job).
 */
abstract class ShortLinkFunctionalTestCase extends KernelTestCase
{
    protected TestKernel $kernel;

    protected TenantKey $tenant;

    protected TenantKey $otherTenant;

    abstract protected function host(): Host;

    /**
     * Grants view + manage in the given tenants (standard host: a ROLE_ADMIN token, every tenant).
     *
     * @param list<TenantKey> $tenants
     */
    abstract protected function grant(array $tenants, ?string $actor = 'actor-1'): void;

    /**
     * Removes every permission.
     */
    abstract protected function revoke(): void;

    /**
     * @param array<string, mixed> $config
     */
    protected function boot(array $config = []): void
    {
        $host         = $this->host();
        $this->kernel = $this->bootKernel($host->bundleConfig($config), TestKernel::defaultDatabaseUrl(), $host->configure(), $host->kind === Host::STANDARD);
        $host->resetSchema($this->kernel);
        $this->listener()->clear();
        $this->grant([$this->tenant, $this->otherTenant]);
    }

    protected function setUp(): void
    {
        $this->boot();
    }

    public function testCreateFindAndListALinkWithEventsAfterCommit(): void
    {
        $view = $this->manager()->create($this->tenant, new CreateShortLink('https://Example.COM:443/path?q=1#top', title: " Launch\u{202E} page ", metadata: LinkMetadata::fromArray(['campaign' => 'q4'])));

        self::assertSame('https://example.com/path?q=1#top', $view->target->toString());
        self::assertSame('Launch page', $view->title?->value);
        self::assertSame(ShortLinkState::Active, $view->state);
        self::assertFalse($view->code->isCustom());
        self::assertSame(7, strlen($view->code->value));
        self::assertSame('https://links.example/s/' . $view->code->value, $view->shortUrl);
        self::assertSame('actor-1', $view->createdBy?->value);
        self::assertSame(LinkKind::MANUAL, $view->kind->value);

        $created = $this->listener()->of(ShortLinkCreatedEvent::class);
        self::assertCount(1, $created);
        self::assertSame('example.com', $created[0]->targetHost);
        self::assertFalse($created[0]->system);

        $found = $this->manager()->find($this->tenant, $view->id);
        self::assertInstanceOf(ShortLinkView::class, $found);
        self::assertSame(['campaign' => 'q4'], $found->metadata?->values);
        self::assertSame($view->code->value, $found->code->value);
        self::assertNull($this->manager()->find($this->otherTenant, $view->id));

        $page = $this->manager()->list($this->tenant, new ShortLinkListQuery());
        self::assertCount(1, $page->items);
        self::assertNull($page->next);
        self::assertSame([], $this->manager()->list($this->otherTenant, new ShortLinkListQuery())->items);
    }

    /**
     * REQ-RUNTIME-003 rule 4, plan-limit race across connections: while one connection holds the tenant's database lock
     * (MySQL / MariaDB GET_LOCK, PostgreSQL advisory lock), a counted create on another connection waits and gives up
     * after `quota.lock_timeout` with a transient failure (409 CONFLICT_001 on a route), nothing written; afterwards both
     * connections together never pass the limit and both stay usable.
     */
    public function testTheTenantDatabaseLockKeepsThePlanLimitExactAcrossConnections(): void
    {
        $this->skipOnSqlite();
        $this->setLimit(2);
        $other   = $this->secondKernel(['quota' => ['lock_timeout' => 1]], 2);
        $manager = $other->getContainer()->get(ShortLinkManagerInterface::class);
        self::assertInstanceOf(ShortLinkManagerInterface::class, $manager);
        $blocked = null;

        $this->store()->transactional(function () use ($manager, &$blocked): void {
            try {
                $manager->create($this->tenant, new CreateShortLink('https://example.com/blocked', system: true));
            } catch (TransientStorageFailure $failure) {
                $blocked = $failure;
            }
        }, null, $this->tenant);

        self::assertInstanceOf(TransientStorageFailure::class, $blocked, 'the other connection waited for the tenant lock, then gave up');
        self::assertSame(0, $this->store()->countLive($this->tenant, LinkKind::manual()), 'nothing written');

        $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/a', system: true));
        $manager->create($this->tenant, new CreateShortLink('https://example.com/b', system: true));
        foreach ([$this->manager(), $manager] as $writer) {
            try {
                $writer->create($this->tenant, new CreateShortLink('https://example.com/over', system: true));
                self::fail('Over the plan limit.');
            } catch (QuotaExceededException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame(2, $this->store()->countLive($this->tenant, LinkKind::manual()));
    }

    /**
     * REQ-RUNTIME-003 rule 4, read-modify-write: an edit reads the row again under its lock, so while another
     * connection holds the row the edit waits (session lock wait timeout) and fails with a transient failure instead of
     * overwriting it; once released, the edit applies.
     */
    public function testAnEditWaitsForTheRowLockOfAnotherConnection(): void
    {
        $this->skipOnSqlite();
        $link    = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/old', system: true));
        $other   = $this->secondKernel([], null);
        $manager = $other->getContainer()->get(ShortLinkManagerInterface::class);
        self::assertInstanceOf(ShortLinkManagerInterface::class, $manager);
        ConcurrencyProbe::shortLockWaits($this->host()->connection($other));
        $blocked = null;

        $this->store()->transactional(function () use ($manager, $link, &$blocked): void {
            self::assertNotNull($this->store()->findForUpdate($this->tenant, $link->id));
            try {
                $manager->update($this->tenant, $link->id, new UpdateShortLink('https://example.com/new', system: true));
            } catch (TransientStorageFailure $failure) {
                $blocked = $failure;
            }
        });

        self::assertInstanceOf(TransientStorageFailure::class, $blocked);
        self::assertSame('https://example.com/old', $this->manager()->find($this->tenant, $link->id)?->target->toString());
        $manager->update($this->tenant, $link->id, new UpdateShortLink('https://example.com/new', system: true));
        $after = $this->store()->find($this->tenant, $link->id);
        self::assertNotNull($after);
        self::assertSame('https://example.com/new', $after->target->toString(), 'the other connection is still usable');
    }

    /**
     * REQ-RUNTIME-003 rule 4, plan limit under real parallel processes: ten kernels create at once against a limit of
     * three; exactly three succeed. The standard host also has symfony/lock; the DDD host has only the database lock.
     */
    public function testTheQuotaIsExactUnderParallelCreates(): void
    {
        $this->skipOnSqlite();
        $url   = TestKernel::defaultDatabaseUrl();
        $start = TestKernel::baseDir() . '/parallel-start';
        @unlink($start);
        $children = [];
        for ($i = 0; $i < 10; ++$i) {
            $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/bin/concurrent-create.php', $url, 'parallel_' . $i, $start, $this->host()->kind, $this->tenant->value], timeout: 120);
            $process->start();
            $children[] = $process;
        }
        touch($start);
        $results = [];
        foreach ($children as $process) {
            $process->wait();
            $results[] = $process->getOutput() . $process->getErrorOutput();
        }
        sort($results);

        self::assertSame(['created', 'created', 'created', 'quota', 'quota', 'quota', 'quota', 'quota', 'quota', 'quota'], $results);
        self::assertSame(3, $this->store()->countLive($this->tenant, LinkKind::manual()));
    }

    public function testCustomCodesAreLowercasedUniquePerInstanceAndNeutral(): void
    {
        $view = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com', customCode: 'Launch-2026'));
        self::assertSame('launch-2026', $view->code->value);
        self::assertTrue($view->code->isCustom());

        foreach ([$this->tenant, $this->otherTenant] as $tenant) {
            try {
                $this->manager()->create($tenant, new CreateShortLink('https://example.com', customCode: 'LAUNCH-2026'));
                self::fail('A taken code must be refused.');
            } catch (CodeTakenException $exception) {
                self::assertSame(CodeTakenException::MESSAGE, $exception->getMessage());
            }
        }

        $this->expectException(CodeReservedException::class);
        $this->expectExceptionMessage(CodeTakenException::MESSAGE);
        $this->manager()->create($this->tenant, new CreateShortLink('https://example.com', customCode: 'Admin'));
    }

    public function testRandomCodesAreCaseSensitiveAndExact(): void
    {
        $store = $this->store();
        $now   = new DateTimeImmutable(Host::NOW);
        foreach (['aBcdEf1' => '0190a6d0-0000-7000-8000-000000000001', 'ABCDEF1' => '0190a6d0-0000-7000-8000-000000000002'] as $code => $id) {
            $store->insert(new StoredLink(ShortLinkId::fromString($id), $this->tenant, ShortCode::random($code), TargetUrl::fromString('https://example.com/' . $code), null, LinkKind::manual(), null, null, true, null, null, $now, $now, null, null, null));
        }

        self::assertTrue($store->codeExists('aBcdEf1'));
        self::assertTrue($store->codeExists('ABCDEF1'));
        self::assertFalse($store->codeExists('abcdef1'));
        self::assertSame('https://example.com/ABCDEF1', $store->find($this->tenant, ShortLinkId::fromString('0190a6d0-0000-7000-8000-000000000002'))?->target->toString());

        $this->expectException(CodeTakenException::class);
        $store->insert(new StoredLink(ShortLinkId::fromString('0190a6d0-0000-7000-8000-000000000003'), $this->otherTenant, ShortCode::random('aBcdEf1'), TargetUrl::fromString('https://example.com'), null, LinkKind::manual(), null, null, true, null, null, $now, $now, null, null, null));
    }

    public function testRefusedTargetsNameTheReasonAndRaiseAnEvent(): void
    {
        $cases = [
            'javascript:alert(1)'            => TargetRefusal::Scheme,
            'https://user:pass@example.com/' => TargetRefusal::Userinfo,
            'http://127.0.0.1/admin'         => TargetRefusal::PrivateHost,
            'http://[::1]/'                  => TargetRefusal::PrivateHost,
            'http://169.254.169.254/latest'  => TargetRefusal::Metadata,
            'https://cdn.bad.example/x'      => TargetRefusal::Denylisted,
            'https://links.example/s/abc'    => TargetRefusal::SelfLoop,
        ];
        foreach ($cases as $url => $refusal) {
            try {
                $this->manager()->create($this->tenant, new CreateShortLink($url));
                self::fail($url . ' must be refused');
            } catch (TargetRefusedException $exception) {
                self::assertSame($refusal, $exception->refusal, $url);
            }
        }

        $events = $this->listener()->of(ShortLinkTargetRefusedEvent::class);
        self::assertCount(5, $events, 'guard refusals raise an event; VO refusals (scheme, userinfo) do not');
        self::assertSame('127.0.0.1', $events[0]->targetHost);
        self::assertNull($events[0]->id);
        self::assertSame([], $this->listener()->of(ShortLinkCreatedEvent::class));
    }

    public function testUpdateChangesTheEditableFieldsOnly(): void
    {
        $view = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/a', title: 'A'));
        $this->listener()->clear();

        $same = $this->manager()->update($this->tenant, $view->id, new UpdateShortLink('https://example.com/a', 'A'));
        self::assertSame($view->updatedAt->format('c'), $same->updatedAt->format('c'));
        self::assertSame([], $this->listener()->events);

        $this->clock()->modify('+1 minute');
        $this->grant([$this->tenant, $this->otherTenant], 'actor-2');
        $updated = $this->manager()->update($this->tenant, $view->id, new UpdateShortLink('https://other.example/b', null, new DateTimeImmutable('2027-01-01 00:00:00', new DateTimeZone('Europe/Madrid'))));
        self::assertSame('https://other.example/b', $updated->target->toString());
        self::assertNull($updated->title);
        self::assertSame('2026-12-31 23:00:00', $updated->expiry?->at->format('Y-m-d H:i:s'));
        self::assertSame('actor-2', $updated->updatedBy?->value);
        self::assertSame('actor-1', $updated->createdBy?->value);
        self::assertSame($view->code->value, $updated->code->value);

        $events = $this->listener()->of(ShortLinkUpdatedEvent::class);
        self::assertCount(1, $events);
        self::assertSame(['target', 'title', 'expires_at'], $events[0]->changedFields);
        self::assertSame('example.com', $events[0]->oldTargetHost);
        self::assertSame('other.example', $events[0]->newTargetHost);

        $reloaded = $this->manager()->find($this->tenant, $view->id);
        self::assertSame('https://other.example/b', $reloaded?->target->toString());
        self::assertSame('2026-12-31 23:00:00', $reloaded->expiry?->at->format('Y-m-d H:i:s'));

        $this->expectException(ShortLinkNotFoundException::class);
        $this->manager()->update($this->otherTenant, $view->id, new UpdateShortLink('https://example.com'));
    }

    public function testExpiryMustBeInTheFutureAndExpiredLinksAreListedApart(): void
    {
        try {
            $this->manager()->create($this->tenant, new CreateShortLink('https://example.com', expiresAt: new DateTimeImmutable(Host::NOW)));
            self::fail('An expiry that is not in the future is refused.');
        } catch (InvalidShortLinkArgumentException) {
        }
        $soon = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/soon', title: 'Soon', expiresAt: new DateTimeImmutable('2026-11-12 11:00:00')));
        $off  = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/off', title: 'Off', active: false));
        $live = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/live', title: 'Live 100%_'));
        self::assertSame(ShortLinkState::Disabled, $off->state);
        self::assertSame('manual', $off->disabledReason);

        $this->clock()->modify('+2 hours');
        self::assertSame(ShortLinkState::Expired, $this->manager()->find($this->tenant, $soon->id)?->state);
        self::assertSame([$live->id->value], $this->ids(new ShortLinkListQuery(state: ShortLinkState::Active)));
        self::assertSame([$off->id->value], $this->ids(new ShortLinkListQuery(state: ShortLinkState::Disabled)));
        self::assertSame([$soon->id->value], $this->ids(new ShortLinkListQuery(state: ShortLinkState::Expired)));
        self::assertSame([], $this->ids(new ShortLinkListQuery(state: ShortLinkState::Deleted)));
        self::assertSame([$live->id->value], $this->ids(new ShortLinkListQuery(search: '100%_')));
        self::assertSame([$live->id->value, $off->id->value, $soon->id->value], $this->ids(new ShortLinkListQuery(search: 'example.com')));
        self::assertSame([$soon->id->value], $this->ids(new ShortLinkListQuery(search: $soon->code->value)));
    }

    public function testKeysetPagesAreNewestFirst(): void
    {
        $ids = [];
        for ($i = 0; $i < 5; ++$i) {
            $ids[] = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/' . $i, kind: LinkKind::email()))->id->value;
        }
        $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/manual'));

        self::assertSame([], $this->manager()->list($this->tenant, new ShortLinkListQuery(kind: LinkKind::email()))->items, 'people never list hidden kinds');
        $first = $this->manager()->list($this->tenant, new ShortLinkListQuery(kind: LinkKind::email(), limit: 2, system: true));
        self::assertSame([$ids[4], $ids[3]], array_map(static fn (ShortLinkView $v): string => $v->id->value, $first->items));
        self::assertSame($ids[3], $first->next?->value);
        $second = $this->manager()->list($this->tenant, new ShortLinkListQuery(kind: LinkKind::email(), limit: 2, after: $first->next, system: true));
        self::assertSame([$ids[2], $ids[1]], array_map(static fn (ShortLinkView $v): string => $v->id->value, $second->items));
        $last = $this->manager()->list($this->tenant, new ShortLinkListQuery(kind: LinkKind::email(), limit: 2, after: $second->next, system: true));
        self::assertSame([$ids[0]], array_map(static fn (ShortLinkView $v): string => $v->id->value, $last->items));
        self::assertNull($last->next);

        self::assertCount(1, $this->manager()->list($this->tenant, new ShortLinkListQuery())->items, 'e-mail links are hidden from the default list');
    }

    public function testDisableEnableAndDeleteAreTenantScopedAndTombstonesKeepTheCode(): void
    {
        $view = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com', customCode: 'flyer'));
        $this->listener()->clear();

        $this->manager()->disable($this->tenant, $view->id);
        $this->manager()->disable($this->tenant, $view->id);
        self::assertSame(ShortLinkState::Disabled, $this->manager()->find($this->tenant, $view->id)?->state);
        $this->manager()->enable($this->tenant, $view->id);
        $this->manager()->enable($this->tenant, $view->id);
        self::assertSame(ShortLinkState::Active, $this->manager()->find($this->tenant, $view->id)?->state);
        $changes = $this->listener()->of(ShortLinkStateChangedEvent::class);
        self::assertCount(2, $changes);
        self::assertSame([ShortLinkState::Active, ShortLinkState::Disabled], [$changes[0]->from, $changes[0]->to]);
        self::assertSame([ShortLinkState::Disabled, ShortLinkState::Active], [$changes[1]->from, $changes[1]->to]);
        self::assertSame(ShortLinkStateChangedEvent::REASON_MANUAL, $changes[1]->reason);

        foreach (['disable', 'enable', 'delete'] as $action) {
            try {
                $this->manager()->{$action}($this->otherTenant, $view->id);
                self::fail($action . ' of another tenant\'s link must answer not found');
            } catch (ShortLinkNotFoundException) {
            }
        }

        $this->manager()->delete($this->tenant, $view->id);
        self::assertNull($this->manager()->find($this->tenant, $view->id));
        self::assertSame('flyer', $this->listener()->of(ShortLinkDeletedEvent::class)[0]->code->value);
        self::assertTrue($this->store()->codeExists('flyer'));

        $this->expectException(CodeTakenException::class);
        $this->manager()->create($this->otherTenant, new CreateShortLink('https://evil.example', customCode: 'flyer'));
    }

    public function testEnableRunsTheSaveGuardAgain(): void
    {
        $view  = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com', active: false));
        $store = $this->store();
        $row   = $store->find($this->tenant, $view->id);
        self::assertInstanceOf(StoredLink::class, $row);
        $store->update($row->withEdit(TargetUrl::fromString('https://x.bad.example'), null, null, new DateTimeImmutable(Host::NOW), null));

        try {
            $this->manager()->enable($this->tenant, $view->id);
            self::fail('A denylisted target cannot be enabled.');
        } catch (TargetRefusedException $exception) {
            self::assertSame(TargetRefusal::Denylisted, $exception->refusal);
        }
        self::assertSame($view->id->value, $this->listener()->of(ShortLinkTargetRefusedEvent::class)[0]->id?->value);
        self::assertSame(ShortLinkState::Disabled, $this->manager()->find($this->tenant, $view->id)?->state);
    }

    public function testQuotaCountsLiveLinksOfCountedKindsOnly(): void
    {
        $this->setLimit(2);
        $first = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/1'));
        $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/2'));
        $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/e', kind: LinkKind::email()));

        try {
            $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/3'));
            self::fail('The third manual link exceeds the limit.');
        } catch (QuotaExceededException $exception) {
            self::assertSame(2, $exception->limit);
        }
        try {
            $this->manager()->createMany($this->tenant, [new CreateShortLink('https://example.com/4')]);
            self::fail('createMany() respects the limit.');
        } catch (QuotaExceededException) {
        }

        $this->manager()->delete($this->tenant, $first->id);
        $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/3'));
        self::assertCount(2, $this->manager()->list($this->tenant, new ShortLinkListQuery(kind: LinkKind::manual()))->items);
    }

    public function testCreateManyDeduplicatesBySourceAndPosition(): void
    {
        $this->revoke();
        $commands = [
            new CreateShortLink('https://example.com/a', kind: LinkKind::email(), source: new LinkSource('send-1', 'Header logo', 0), system: true),
            new CreateShortLink('https://example.com/b', kind: LinkKind::email(), source: new LinkSource('send-1', 'Button', 1), system: true),
            new CreateShortLink('https://example.com/b', kind: LinkKind::email(), source: new LinkSource('send-1', 'Button again', 1), system: true),
            new CreateShortLink('https://example.com/c', kind: LinkKind::email(), system: true),
        ];
        $views = $this->manager()->createMany($this->tenant, $commands);

        self::assertCount(4, $views);
        self::assertSame($views[1]->id->value, $views[2]->id->value);
        self::assertSame('Button', $views[2]->source?->label);
        self::assertSame(1, $views[1]->source?->position);
        self::assertCount(3, $this->listener()->of(ShortLinkCreatedEvent::class));
        self::assertTrue($this->listener()->of(ShortLinkCreatedEvent::class)[0]->system);

        $this->listener()->clear();
        $retry = $this->manager()->createMany($this->tenant, [$commands[0], $commands[1]]);
        self::assertSame([$views[0]->id->value, $views[1]->id->value], [$retry[0]->id->value, $retry[1]->id->value]);
        self::assertSame([], $this->listener()->events);
        self::assertSame([], $this->manager()->createMany($this->tenant, []));

        $other = $this->manager()->createMany($this->otherTenant, [$commands[0]]);
        self::assertNotSame($views[0]->id->value, $other[0]->id->value, 'the same source in another tenant is another link');
    }

    /**
     * Audit UK-SL-2: one live generated link per (tenant, kind, source ref, position), enforced by the live-source
     * unique key on every platform. A second insert of a live source answers the existing link, inside a host
     * transaction too, and the transaction stays usable (PostgreSQL: the insert ran in a savepoint). Tombstones and
     * erased links free their source.
     */
    public function testTheLiveSourceUniqueKeyKeepsOneLinkPerSource(): void
    {
        $source     = new LinkSource('send-u', 'Logo', 0);
        $first      = $this->manager()->createMany($this->tenant, [new CreateShortLink('https://example.com/a', kind: LinkKind::email(), source: $source, system: true)])[0];
        $now        = new DateTimeImmutable(Host::NOW);
        $clash      = new StoredLink(ShortLinkId::fromString('0190a6d0-0000-7000-8000-0000000000c1'), $this->tenant, ShortCode::random('clash12'), TargetUrl::fromString('https://example.com/clash'), null, LinkKind::email(), $source, null, true, null, null, $now, $now, null, null, null);
        $connection = $this->host()->connection($this->kernel);
        $this->listener()->clear();

        $connection->beginTransaction();
        $stored = $this->store()->insert($clash);
        self::assertSame($first->id->value, $stored->id->value, 'the live link of the source is answered');
        $other = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/after', kind: LinkKind::email(), system: true));
        $again = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/b', kind: LinkKind::email(), source: $source, system: true));
        $connection->commit();
        $this->boundary()->onBoundary();

        self::assertSame($first->id->value, $again->id->value, 'create() with a linked source returns that link');
        self::assertNotNull($this->store()->find($this->tenant, $other->id), 'the host transaction survived the unique violation');
        self::assertCount(1, $this->listener()->of(ShortLinkCreatedEvent::class), 'only the unsourced link is new');
        self::assertSame(1, $this->liveLinksOf('send-u'));

        $this->manager()->delete($this->tenant, $first->id);
        $second = $this->manager()->createMany($this->tenant, [new CreateShortLink('https://example.com/c', kind: LinkKind::email(), source: $source, system: true)])[0];
        self::assertNotSame($first->id->value, $second->id->value, 'a tombstone frees its source');

        $eraser = $this->container()->get(ShortLinkEraserInterface::class);
        self::assertInstanceOf(ShortLinkEraserInterface::class, $eraser);
        $eraser->eraseSource($this->tenant, LinkKind::email(), 'send-u');
        $third = $this->manager()->createMany($this->tenant, [new CreateShortLink('https://example.com/d', kind: LinkKind::email(), source: $source, system: true)])[0];
        self::assertNotSame($second->id->value, $third->id->value, 'an erased link frees its source');
        self::assertSame(1, $this->liveLinksOf('send-u'));
    }

    /**
     * Audit UK-SL-2, the race on two real connections: another process inserts the source inside its host transaction
     * and holds it open. This connection, inside its own host transaction, calls createMany() with the same source: its
     * insert waits for the other transaction, then the unique key refuses it and the batch answers the other link (no
     * CONFLICT_*, no duplicate). Before 0.6.0 the MySQL / MariaDB session lock was released before the host commit and
     * both inserted it.
     */
    public function testTwoHostTransactionsCreatingTheSameSourceGetOneLink(): void
    {
        $this->skipOnSqlite();
        $connection = $this->host()->connection($this->kernel);
        $this->sessionLockWaits($connection, 20);
        $child = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/bin/source-race.php', TestKernel::defaultDatabaseUrl(), 'source_holder', $this->host()->kind, $this->tenant->value, '-', '1500', 'send-r'], timeout: 120);
        $child->start();
        $child->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'inserted'));
        $winner = trim(explode("\n", $child->getOutput())[0]);
        $this->listener()->clear();

        $connection->beginTransaction();
        $views = $this->manager()->createMany($this->tenant, [
            new CreateShortLink('https://example.com/mine', kind: LinkKind::email(), source: new LinkSource('send-r', null, 0), system: true),
            new CreateShortLink('https://example.com/new', kind: LinkKind::email(), source: new LinkSource('send-r2', null, 0), system: true),
        ]);
        $connection->commit();
        $this->boundary()->onBoundary();
        $child->wait();

        self::assertTrue($child->isSuccessful(), $child->getErrorOutput());
        self::assertSame($winner, $views[0]->id->value, 'the other transaction\'s link is answered');
        self::assertSame(1, $this->liveLinksOf('send-r'));
        self::assertSame(1, $this->liveLinksOf('send-r2'));
        $created = $this->listener()->of(ShortLinkCreatedEvent::class);
        self::assertCount(1, $created, 'only the new source is announced here');
        self::assertSame($views[1]->id->value, $created[0]->id->value);
    }

    /**
     * Audit UY-1, a real deadlock on two connections: this connection edits a link inside a host transaction (holding
     * its row lock), another process inserts a source and then waits for that row; this connection's createMany() with
     * the same source closes the cycle and is the victim.
     *
     * - MySQL / MariaDB: InnoDB rolled back the whole host transaction. The answer is HostTransactionLostException, the
     *   connection stays in a rollback-only transaction at the host's level: a later write runs but can never commit,
     *   the host's commit() fails, and neither the edit made before nor the write made after is ever committed.
     * - PostgreSQL: the deadlock aborts only the bundle's savepoint; the host transaction survives and commits its edit.
     */
    public function testADeadlockVictimInsideAHostTransactionNeverCommitsHalfOfIt(): void
    {
        $this->skipOnSqlite();
        $locked     = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/old', kind: LinkKind::email(), system: true));
        $connection = $this->host()->connection($this->kernel);
        $mysql      = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $this->sessionLockWaits($connection, 20);
        if (!$mysql) {
            $connection->executeStatement("SET deadlock_timeout = '100ms'");
        }
        $refs = array_map(static fn (int $i): string => 'dl-' . $i, range(0, 19));

        $connection->beginTransaction();
        $this->manager()->update($this->tenant, $locked->id, new UpdateShortLink('https://example.com/edited', system: true));
        $child = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/bin/deadlock-partner.php', TestKernel::defaultDatabaseUrl(), 'deadlock_partner', $this->host()->kind, $this->tenant->value, $locked->id->value, ...$refs], timeout: 120);
        $child->start();
        $child->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'inserted'));
        // Give the other process time to block on the row lock (a test, never a worker request).
        usleep(500_000); // @phpstan-ignore frankenphp.hardening.noBlockingSleep
        $failure = null;
        try {
            $this->manager()->createMany($this->tenant, [new CreateShortLink('https://example.com/victim', kind: LinkKind::email(), source: new LinkSource('dl-0', null, 0), system: true)]);
        } catch (TransientStorageFailure $caught) {
            $failure = $caught;
        }

        if ($mysql) {
            self::assertInstanceOf(HostTransactionLostException::class, $failure);
            self::assertTrue($connection->isTransactionActive(), 'the host\'s level is open again, rollback-only');
            try {
                $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/refused', kind: LinkKind::email(), system: true));
                self::fail('a bundle write never joins a rollback-only transaction');
            } catch (HostTransactionLostException) {
                $this->addToAssertionCount(1);
            }
            $now   = new DateTimeImmutable(Host::NOW);
            $after = new StoredLink(ShortLinkId::fromString('0190a6d0-0000-7000-8000-0000000000d1'), $this->tenant, ShortCode::random('after12'), TargetUrl::fromString('https://example.com/after'), null, LinkKind::email(), null, null, true, null, null, $now, $now, null, null, null);
            $this->store()->insert($after);
            try {
                $connection->commit();
                self::fail('a rollback-only transaction never commits');
            } catch (DbalException) {
                $connection->rollBack();
            }
            $child->wait();
            self::assertTrue($child->isSuccessful(), $child->getOutput() . $child->getErrorOutput());
            self::assertSame('https://example.com/old', $this->store()->find($this->tenant, $locked->id)?->target->toString(), 'the edit made before was never committed');
            self::assertNull($this->store()->find($this->tenant, $after->id), 'the write made after was never committed');
        } else {
            self::assertInstanceOf(TransientStorageFailure::class, $failure);
            self::assertNotInstanceOf(HostTransactionLostException::class, $failure);
            $connection->commit();
            $child->wait();
            self::assertTrue($child->isSuccessful(), $child->getOutput() . $child->getErrorOutput());
            self::assertSame('https://example.com/edited', $this->store()->find($this->tenant, $locked->id)?->target->toString(), 'the host transaction survived');
        }
        self::assertSame(1, $this->liveLinksOf('dl-0'));
    }

    /**
     * Audit UY-5: a tenant at its plan limit still gets the existing link of a source from create() and createMany().
     */
    public function testATenantAtItsLimitGetsTheExistingLinkOfASource(): void
    {
        $this->setLimit(1);
        $source = new LinkSource('at-limit', null, 0);
        $first  = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/a', source: $source, system: true));
        $this->listener()->clear();

        self::assertSame($first->id->value, $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/b', source: $source, system: true))->id->value);
        self::assertSame($first->id->value, $this->manager()->createMany($this->tenant, [new CreateShortLink('https://example.com/c', source: $source, system: true)])[0]->id->value);
        self::assertSame([], $this->listener()->events);
        $this->expectException(QuotaExceededException::class);
        $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/d', source: new LinkSource('other', null, 0), system: true));
    }

    /**
     * Audit UK-SL-2 under real parallel processes: six processes, each inside a host transaction held open for a moment,
     * create the same three sources at once. Exactly three rows exist and every process that commits answers the same
     * three links. With three or more racers InnoDB may pick a deadlock victim (the refused insert leaves inherited gap
     * locks): that process gets a lock conflict (409 CONFLICT_001 on a route, nothing of it committed), never a
     * duplicate and never another link.
     */
    public function testParallelHostTransactionsCreateEachSourceOnce(): void
    {
        $this->skipOnSqlite();
        $start = TestKernel::baseDir() . '/source-race-start';
        @unlink($start);
        $children = [];
        for ($i = 0; $i < 6; ++$i) {
            $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/bin/source-race.php', TestKernel::defaultDatabaseUrl(), 'source_race_' . $i, $this->host()->kind, $this->tenant->value, $start, '300', 'send-p1', 'send-p2', 'send-p3'], timeout: 120);
            $process->start();
            $children[] = $process;
        }
        touch($start);
        $outputs = [];
        foreach ($children as $process) {
            $process->wait();
            self::assertTrue($process->isSuccessful(), $process->getOutput() . $process->getErrorOutput());
            $outputs[] = $process->getOutput();
        }
        @unlink($start);

        $answered = array_values(array_filter($outputs, static fn (string $output): bool => $output !== "conflict\n"));
        self::assertNotSame([], $answered, 'at least one process commits');
        self::assertCount(1, array_unique($answered), 'every committed process answers the same links');
        foreach (['send-p1', 'send-p2', 'send-p3'] as $ref) {
            self::assertSame(1, $this->liveLinksOf($ref), $ref);
        }
    }

    public function testCreateManyRefusesCustomCodesAndLargeBatches(): void
    {
        try {
            $this->manager()->createMany($this->tenant, [new CreateShortLink('https://example.com', customCode: 'mine')]);
            self::fail('createMany() creates random codes only.');
        } catch (InvalidShortLinkArgumentException) {
        }

        $this->expectException(InvalidShortLinkArgumentException::class);
        $this->manager()->createMany($this->tenant, array_map(static fn (int $i): CreateShortLink => new CreateShortLink('https://example.com/' . $i), range(0, 200)));
    }

    public function testAccessIsCheckedUnlessTheCommandIsSystem(): void
    {
        $this->revoke();
        foreach ([
            fn (): mixed => $this->manager()->create($this->tenant, new CreateShortLink('https://example.com')),
            fn (): mixed => $this->manager()->find($this->tenant, ShortLinkId::fromString('0190a6d0-0000-7000-8000-000000000009')),
            fn (): mixed => $this->manager()->list($this->tenant, new ShortLinkListQuery()),
            fn (): mixed => $this->manager()->createMany($this->tenant, [new CreateShortLink('https://example.com')]),
        ] as $call) {
            try {
                $call();
                self::fail('Access must be denied.');
            } catch (AccessDeniedException) {
            }
        }

        $view = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com', system: true));
        self::assertNull($view->createdBy);
        self::assertTrue($this->listener()->of(ShortLinkCreatedEvent::class)[0]->system);
    }

    public function testEventsWaitForTheHostCommitAndAreDroppedOnRollback(): void
    {
        $connection = $this->host()->connection($this->kernel);

        $connection->beginTransaction();
        try {
            $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/counted'));
            self::fail('A counted create inside a host transaction is refused (the quota lock would end before the commit).');
        } catch (InvalidShortLinkArgumentException) {
        }
        $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/rolled-back', kind: LinkKind::email()));
        self::assertSame([], $this->listener()->events, 'nothing is dispatched inside the host transaction');
        $connection->rollBack();
        self::assertSame([], $this->listener()->events);
        self::assertSame([], $this->manager()->list($this->tenant, new ShortLinkListQuery(kind: LinkKind::email(), system: true))->items);

        $connection->beginTransaction();
        $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/committed', kind: LinkKind::email()));
        self::assertSame([], $this->listener()->events);
        $connection->commit();
        self::assertSame([], $this->listener()->events, 'never inside the driver commit (audit ZJM)');
        $this->boundary()->onBoundary();
        self::assertCount(1, $this->listener()->of(ShortLinkCreatedEvent::class), 'at level 0: the request boundary at the latest');
    }

    public function testUnknownKindsAndForbiddenCustomCodesAreRefused(): void
    {
        foreach ([
            new CreateShortLink('https://example.com', kind: LinkKind::fromString('qr')),
            new CreateShortLink('https://example.com', customCode: 'mail-me', kind: LinkKind::email()),
        ] as $command) {
            try {
                $this->manager()->create($this->tenant, $command);
                self::fail('Refused');
            } catch (InvalidShortLinkArgumentException) {
            }
        }
        self::assertCount(0, $this->listener()->events);
    }

    public function testStoredRowsKeepEveryColumn(): void
    {
        $now  = new DateTimeImmutable(Host::NOW);
        $link = new StoredLink(
            ShortLinkId::fromString('0190a6d0-0000-7000-8000-0000000000aa'),
            $this->tenant,
            ShortCode::custom('all-columns'),
            TargetUrl::fromString('https://example.com/x'),
            LinkTitle::fromString('Title'),
            LinkKind::email(),
            new LinkSource('send-9', 'Label'),
            LinkMetadata::fromArray(['a' => 1, 'b' => null, 'c' => 'x']),
            false,
            Expiry::fromDateTime($now->modify('+1 day')),
            'recheck_refused',
            $now,
            $now,
            null,
            ActorRef::fromString('UserA'),
            ActorRef::fromString('UserB'),
        );
        $this->store()->insert($link);

        $read = $this->store()->findBySource($this->tenant, LinkKind::email(), 'send-9', null);
        self::assertEquals($link, $read);
        self::assertNull($this->store()->findBySource($this->tenant, LinkKind::email(), 'send-9', 3));
        self::assertNull($this->store()->findBySource($this->otherTenant, LinkKind::email(), 'send-9', null));
        self::assertSame(1, $this->store()->countLive($this->tenant, LinkKind::email()));
        self::assertSame(42, $this->store()->transactional(static fn (): int => 42));
    }

    public function testOneKeptAliveKernelServesManyCallsWithoutBleedOrGrowth(): void
    {
        $this->revoke();
        $baseline = 0;
        for ($i = 0; $i < 300; ++$i) {
            [$mine, $theirs] = $i % 2 === 0 ? [$this->tenant, $this->otherTenant] : [$this->otherTenant, $this->tenant];
            $view            = $this->manager()->create($mine, new CreateShortLink('https://example.com/' . $i, kind: LinkKind::email(), system: true));
            self::assertSame($mine->value, $view->tenant->value);
            self::assertNull($this->store()->find($theirs, $view->id), 'request ' . $i . ' never sees the other tenant');
            if ($i === 50) {
                $this->listener()->clear();
                gc_collect_cycles();
                $baseline = memory_get_usage();
            }
        }
        $this->listener()->clear();
        gc_collect_cycles();

        self::assertLessThan(1024 * 1024, memory_get_usage() - $baseline, 'memory stays flat');
        self::assertSame(150, $this->store()->countLive($this->tenant, LinkKind::email()));
    }

    public function testTheSchemaMatchesTheMapping(): void
    {
        $connection = $this->host()->connection($this->kernel);
        $actual     = $connection->createSchemaManager()->introspectSchema();
        $prefix     = $this->host()->tablePrefix();

        foreach (['nowo_short_link', 'nowo_short_link_click', 'nowo_short_link_click_daily', 'nowo_short_link_rollup_day'] as $table) {
            self::assertTrue($actual->hasTable($prefix . $table), $table);
        }
        $pending = [];
        foreach ($this->host()->updateSchemaSql($this->kernel) as $sql) {
            if (preg_match('/(?<![A-Za-z0-9_])' . $prefix . 'nowo_short_link/', $sql) === 1) {
                $pending[] = $sql;
            }
        }
        self::assertSame([], $pending, 'doctrine:schema:update has nothing left to do for the bundle tables');
        self::assertTrue($actual->getTable($prefix . 'nowo_short_link')->hasIndex($prefix . 'uniq_short_link_code'));

        if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::assertSame(BinaryCollation::for($connection->getDatabasePlatform()), $actual->getTable($prefix . 'nowo_short_link')->getColumn('code')->getPlatformOption('collation'));
            self::assertSame(BinaryCollation::for($connection->getDatabasePlatform()), $actual->getTable($prefix . 'nowo_short_link')->getColumn('created_by')->getPlatformOption('collation'));
        }
    }

    /**
     * Audit ZJM-1/3: a host listener that writes in its own `transactional()` after a joined write. Before the fix it
     * ran inside the driver commit at nesting level 1 (duplicates on MySQL, a lost row and a connection stuck at level
     * 1 on PostgreSQL); now it runs at level 0, once per event, and the connection stays usable.
     */
    public function testAHostListenerWritingInItsOwnTransactionRunsAtLevelZero(): void
    {
        $connection = $this->host()->connection($this->kernel);
        $connection->executeStatement('DROP TABLE IF EXISTS zjm_probe');
        $connection->executeStatement('CREATE TABLE zjm_probe (host VARCHAR(80) NOT NULL, nesting INT NOT NULL)');
        $events = $this->container()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $events);
        $events->addListener(ShortLinkCreatedEvent::class, static function (ShortLinkCreatedEvent $event) use ($connection): void {
            $level = $connection->getTransactionNestingLevel();
            $connection->transactional(static function (Connection $c) use ($event, $level): void {
                $c->insert('zjm_probe', ['host' => $event->targetHost, 'nesting' => $level]);
            });
        });

        $connection->beginTransaction();
        $this->manager()->create($this->tenant, new CreateShortLink('https://first.example/', kind: LinkKind::email(), system: true));
        $connection->commit();
        self::assertSame(0, $connection->getTransactionNestingLevel());
        self::assertSame(0, (int) $this->text($connection->fetchOne('SELECT COUNT(*) FROM zjm_probe')), 'not inside the driver commit');

        // The next unit of work on the same connection: runs the ready work first, at level 0, then its own.
        $this->manager()->create($this->tenant, new CreateShortLink('https://second.example/', kind: LinkKind::email(), system: true));
        self::assertSame(0, $connection->getTransactionNestingLevel());
        self::assertFalse($connection->isTransactionActive());
        // Committed for real: visible on a new connection.
        $connection->close();
        self::assertSame([['first.example', 0], ['second.example', 0]], $this->probeRows($connection), 'each listener write committed exactly once, at level 0');

        // A following host unit on the same connection still works.
        $connection->beginTransaction();
        $this->manager()->create($this->tenant, new CreateShortLink('https://third.example/', kind: LinkKind::email(), system: true));
        $connection->commit();
        $this->boundary()->onBoundary();
        self::assertSame(0, $connection->getTransactionNestingLevel());
        self::assertCount(3, $this->probeRows($connection));
        $connection->executeStatement('DROP TABLE zjm_probe');
    }

    /**
     * Audit ZJM-4: a driver commit that fails (a PostgreSQL deferred unique constraint) drops the held event; it never
     * shows up with a later transaction of the same connection.
     */
    public function testAFailedCommitLeavesNoPhantomEvent(): void
    {
        $connection = $this->host()->connection($this->kernel);
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('Deferred constraints: PostgreSQL only.');
        }
        $connection->executeStatement('DROP TABLE IF EXISTS zjm_defer');
        $connection->executeStatement('CREATE TABLE zjm_defer (id INT NOT NULL, CONSTRAINT zjm_defer_u UNIQUE (id) DEFERRABLE INITIALLY DEFERRED)');
        $this->listener()->clear();

        $connection->beginTransaction();
        $connection->executeStatement('INSERT INTO zjm_defer (id) VALUES (1), (1)');
        $failed = $this->manager()->create($this->tenant, new CreateShortLink('https://failed.example/', kind: LinkKind::email(), system: true));
        try {
            $connection->commit();
            self::fail('the deferred constraint fails the commit');
        } catch (UniqueConstraintViolationException) {
        }
        self::assertSame(0, $connection->getTransactionNestingLevel());

        $connection->beginTransaction();
        $this->manager()->create($this->tenant, new CreateShortLink('https://kept.example/', kind: LinkKind::email(), system: true));
        $connection->commit();
        $this->boundary()->onBoundary();
        $hosts = [];
        foreach ($this->listener()->of(ShortLinkCreatedEvent::class) as $event) {
            $hosts[] = $event->targetHost;
        }
        self::assertSame(['kept.example'], $hosts, 'no phantom event of the failed transaction');
        self::assertNull($this->manager()->find($this->tenant, $failed->id));
        $connection->executeStatement('DROP TABLE zjm_defer');
    }

    /**
     * Audit ZJM-2 / N2, default: a connection still inside a transaction at the end of the request is only reported;
     * the host's transaction (a test wrapping the kernel, a commit in `kernel.terminate`) keeps working and its events
     * run at the boundary after its commit.
     */
    public function testTheBoundaryLeavesAnOpenTransactionAloneByDefault(): void
    {
        $connection = $this->host()->connection($this->kernel);
        $this->listener()->clear();
        $connection->beginTransaction();
        $open = $this->manager()->create($this->tenant, new CreateShortLink('https://open.example/', kind: LinkKind::email(), system: true));
        $this->boundary()->onBoundary();
        self::assertSame(1, $connection->getTransactionNestingLevel(), 'not closed');
        self::assertSame([], $this->listener()->of(ShortLinkCreatedEvent::class));
        self::assertFalse($this->boundary()->drain(), 'nothing runs inside the transaction');
        $connection->commit();
        $this->boundary()->onBoundary();
        self::assertCount(1, $this->listener()->of(ShortLinkCreatedEvent::class), 'the host commit after the first boundary is announced');
        self::assertNotNull($this->manager()->find($this->tenant, $open->id));
    }

    /**
     * Audit ZJM-2 / N2, `doctrine.close_open_transaction_at_boundary: true` (worker mode): the connection is closed, so
     * the next request starts at level 0 and nothing of the open transaction is kept.
     */
    public function testTheBoundaryClosesAnOpenTransactionWhenConfigured(): void
    {
        $connection = $this->host()->connection($this->kernel);
        $registry   = $this->container()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $queue = $this->container()->get(AfterCommitQueue::class);
        self::assertInstanceOf(AfterCommitQueue::class, $queue);
        $boundary = new AfterCommitQueueResetListener($queue, $registry, $this->host()->entityManagerName(), null, true);
        $this->listener()->clear();
        $connection->beginTransaction();
        $open = $this->manager()->create($this->tenant, new CreateShortLink('https://open.example/', kind: LinkKind::email(), system: true));
        $boundary->onBoundary();
        self::assertSame(0, $connection->getTransactionNestingLevel());
        self::assertSame([], $this->listener()->of(ShortLinkCreatedEvent::class), 'never committed: dropped');
        self::assertNull($this->manager()->find($this->tenant, $open->id));
        $this->manager()->create($this->tenant, new CreateShortLink('https://next.example/', kind: LinkKind::email(), system: true));
        self::assertCount(1, $this->listener()->of(ShortLinkCreatedEvent::class));
    }

    /**
     * Audit ZJM R1: `kernel.reset` (Messenger after every message, the test client between requests) inside a host
     * transaction neither runs nor drops anything: the event of the unit committed before it and the event of the open
     * transaction both arrive once the host commits.
     */
    public function testKernelResetInsideATransactionKeepsCommittedAndHeldEvents(): void
    {
        $connection = $this->host()->connection($this->kernel);
        $this->listener()->clear();
        $connection->beginTransaction();
        $this->manager()->create($this->tenant, new CreateShortLink('https://first.example/', kind: LinkKind::email(), system: true));
        $connection->commit();
        $connection->beginTransaction();
        $this->manager()->create($this->tenant, new CreateShortLink('https://second.example/', kind: LinkKind::email(), system: true));
        $this->boundary()->onBoundary();
        $resetter = $this->container()->get('services_resetter');
        self::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();
        self::assertSame(1, $connection->getTransactionNestingLevel());
        self::assertSame([], $this->listener()->of(ShortLinkCreatedEvent::class), 'nothing runs inside the open transaction');
        $connection->commit();
        $this->boundary()->onBoundary();
        self::assertCount(2, $this->listener()->of(ShortLinkCreatedEvent::class), 'nothing committed is dropped');
    }

    /**
     * Audit ZJM R1: `kernel.reset` at level 0 delivers the ready events.
     */
    public function testKernelResetAtLevelZeroDeliversReadyEvents(): void
    {
        $connection = $this->host()->connection($this->kernel);
        $this->listener()->clear();
        $connection->beginTransaction();
        $this->manager()->create($this->tenant, new CreateShortLink('https://first.example/', kind: LinkKind::email(), system: true));
        $connection->commit();
        $this->boundary(); // built by the first boundary event of the process, before any kernel.reset
        $resetter = $this->container()->get('services_resetter');
        self::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();
        self::assertCount(1, $this->listener()->of(ShortLinkCreatedEvent::class));
    }

    /**
     * Audit ZJM R2: a write inside a savepoint the host rolls back is never announced; a released savepoint keeps it.
     */
    public function testASavepointRollbackDropsItsEvent(): void
    {
        $connection = $this->host()->connection($this->kernel);
        $this->listener()->clear();
        $connection->beginTransaction();
        $connection->beginTransaction();
        $undone = $this->manager()->create($this->tenant, new CreateShortLink('https://undone.example/', kind: LinkKind::email(), system: true));
        $connection->rollBack();
        $connection->beginTransaction();
        $kept = $this->manager()->create($this->tenant, new CreateShortLink('https://kept.example/', kind: LinkKind::email(), system: true));
        $connection->commit();
        $connection->commit();
        $this->boundary()->onBoundary();
        $created = $this->listener()->of(ShortLinkCreatedEvent::class);
        self::assertCount(1, $created);
        self::assertTrue($created[0]->id->equals($kept->id));
        self::assertNull($this->manager()->find($this->tenant, $undone->id));
    }

    protected function boundary(): AfterCommitQueueResetListener
    {
        $service = $this->container()->get(AfterCommitQueueResetListener::class);
        self::assertInstanceOf(AfterCommitQueueResetListener::class, $service);

        return $service;
    }

    /**
     * @return list<array{string, int}>
     */
    private function probeRows(Connection $connection): array
    {
        $rows = [];
        foreach ($connection->fetchAllAssociative('SELECT host, nesting FROM zjm_probe ORDER BY host') as $row) {
            $rows[] = [$this->text($row['host']), (int) $this->text($row['nesting'])];
        }

        return $rows;
    }

    protected function manager(): ShortLinkManagerInterface
    {
        $manager = $this->container()->get(ShortLinkManagerInterface::class);
        self::assertInstanceOf(ShortLinkManagerInterface::class, $manager);

        return $manager;
    }

    public function testAnonymisingAnActorMatchesItExactlyEvenUnderAPadSpaceCollation(): void
    {
        $exact  = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/a', system: true));
        $padded = $this->manager()->create($this->tenant, new CreateShortLink('https://example.com/b', system: true));
        $table  = $this->host()->tablePrefix() . 'nowo_short_link';
        $db     = $this->host()->connection($this->kernel);
        $db->update($table, ['created_by' => 'u1', 'updated_by' => 'u1'], ['id' => $exact->id->value]);
        // A row written by 0.1.0, before ActorRef refused trailing spaces.
        $db->update($table, ['created_by' => 'u1 ', 'updated_by' => 'u1 '], ['id' => $padded->id->value]);

        // Emulate a PAD SPACE collation (utf8mb4_bin on MySQL / MariaDB, RTRIM on SQLite): 'u1 ' = 'u1' in SQL.
        $platform = $db->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            foreach (['created_by', 'updated_by'] as $column) {
                $db->executeStatement(sprintf('ALTER TABLE %s MODIFY %s VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL', $table, $column));
            }
        } elseif ($platform instanceof SQLitePlatform) {
            $ddl = $this->text($db->fetchOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]));
            $db->executeStatement(sprintf('ALTER TABLE %s RENAME TO %s_pad_old', $table, $table));
            $db->executeStatement((string) preg_replace('/\b(created_by|updated_by) VARCHAR\(128\)/', '$1 VARCHAR(128) COLLATE RTRIM', $ddl));
            $db->executeStatement(sprintf('INSERT INTO %s SELECT * FROM %s_pad_old', $table, $table));
            $db->executeStatement(sprintf('DROP TABLE %s_pad_old', $table));
        }
        $emulated = !$platform instanceof PostgreSQLPlatform;
        self::assertSame($emulated ? 2 : 1, (int) $this->text($db->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE created_by = ?', $table), ['u1'])), 'the SQL comparison pads where emulated');

        $eraser = $this->container()->get(ShortLinkEraserInterface::class);
        self::assertInstanceOf(ShortLinkEraserInterface::class, $eraser);
        self::assertSame(2, $eraser->anonymiseActor(ActorRef::fromString('u1')), 'created_by and updated_by of the exact row only');

        $rows = $db->fetchAllAssociative(sprintf('SELECT id, created_by, updated_by FROM %s ORDER BY id', $table));
        $byId = array_column($rows, null, 'id');
        self::assertNull($byId[$exact->id->value]['created_by']);
        self::assertNull($byId[$exact->id->value]['updated_by']);
        self::assertSame('u1 ', $byId[$padded->id->value]['created_by'], 'another person\'s attribution is kept');
        self::assertSame('u1 ', $byId[$padded->id->value]['updated_by']);
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Live rows of the tenant with this source ref (read straight from the table).
     */
    private function liveLinksOf(string $ref): int
    {
        $count = $this->host()->connection($this->kernel)->fetchOne(sprintf('SELECT COUNT(*) FROM %snowo_short_link WHERE tenant_key = ? AND source_ref = ? AND deleted_at IS NULL', $this->host()->tablePrefix()), [$this->tenant->value, $ref]);

        return (int) $this->text($count);
    }

    /**
     * A bounded lock wait for this session (MySQL / MariaDB `innodb_lock_wait_timeout`, PostgreSQL `lock_timeout`).
     */
    private function sessionLockWaits(Connection $connection, int $seconds): void
    {
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . $seconds);
        } elseif ($platform instanceof PostgreSQLPlatform) {
            $connection->executeStatement("SET lock_timeout = '" . $seconds . "s'");
        }
    }

    protected function store(): ShortLinkStoreInterface
    {
        $store = $this->container()->get(ShortLinkStoreInterface::class);
        self::assertInstanceOf(ShortLinkStoreInterface::class, $store);

        return $store;
    }

    protected function listener(): RecordingListener
    {
        $listener = $this->container()->get(RecordingListener::class);
        self::assertInstanceOf(RecordingListener::class, $listener);

        return $listener;
    }

    protected function clock(): MockClock
    {
        $clock = $this->container()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);

        return $clock;
    }

    abstract protected function setLimit(int $limit): void;

    /**
     * A second kernel of the same host on the same database (its own connection), with this plan limit.
     *
     * @param array<string, mixed> $config
     */
    protected function secondKernel(array $config, ?int $limit): TestKernel
    {
        $host = $this->host();
        if ($host->kind === Host::STANDARD && $limit !== null) {
            /** @var array<string, mixed> $config */
            $config = array_replace_recursive($config, ['quota' => ['default_limit' => $limit]]);
        }
        $kernel = $this->bootKernel($host->bundleConfig($config), TestKernel::defaultDatabaseUrl(), $host->configure(), $host->kind === Host::STANDARD);
        if ($host->kind !== Host::STANDARD && $limit !== null) {
            $quota = $kernel->getContainer()->get(TestQuota::class);
            self::assertInstanceOf(TestQuota::class, $quota);
            $quota->limits[$this->tenant->value] = $limit;
        }

        return $kernel;
    }

    protected function skipOnSqlite(): void
    {
        if (str_starts_with(TestKernel::defaultDatabaseUrl(), 'sqlite')) {
            self::markTestSkipped('Two connections and real locks need a server database (MySQL / MariaDB / PostgreSQL job).');
        }
    }

    protected function container(): ContainerInterface
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        return $container;
    }

    /**
     * @return list<string>
     */
    private function ids(ShortLinkListQuery $query): array
    {
        return array_map(static fn (ShortLinkView $view): string => $view->id->value, $this->manager()->list($this->tenant, $query)->items);
    }
}
