<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Tests\Integration\Database;

use DateTimeImmutable;
use Nowo\InstanceSettingsBundle\Entity\SettingValue;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Nowo\ShortLinkBundle\Domain\Model\CreateShortLink;
use Nowo\ShortLinkBundle\Domain\Model\ShortLinkView;
use Nowo\ShortLinkBundle\Domain\Model\TenantKey;
use Nowo\ShortLinkBundle\Domain\Service\ShortLinkManagerInterface;
use Nowo\ShortLinkBundle\Settings\InstanceSettingsShortLinkConfigProvider;
use Nowo\ShortLinkBundle\Settings\ShortLinkConfigProviderInterface;
use Nowo\ShortLinkBundle\Tests\Fixtures\QueryCount;
use Nowo\ShortLinkBundle\Tests\Fixtures\QueryCounter;
use Nowo\ShortLinkBundle\Tests\Integration\Kernel\Host;
use Nowo\ShortLinkBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\ShortLinkBundle\Tests\Integration\Kernel\TestKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Throwable;

use function str_starts_with;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function trim;

/**
 * REQ-RUNTIME-004 with the real InstanceSettingsBundle, in one kernel that is never rebooted (as in FrankenPHP worker
 * mode): the settings page, a value saved in one request and used in the next one and by the purge, an emptied field, the
 * number of queries, a row of the wrong type and a store that fails.
 */
final class InstanceSettingsHostTest extends KernelTestCase
{
    private const LIST = '/t/acme/short-links';

    private const SETTINGS = '/admin/settings/sections/short_link';

    private TestKernel $kernel;

    private KernelBrowser $client;

    public function testTheSettingsPageShowsTheFieldsWithTheirLabelsAndTheConfiguredValues(): void
    {
        $this->boot();
        $crawler = $this->client->request('GET', self::SETTINGS);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        self::assertInstanceOf(InstanceSettingsShortLinkConfigProvider::class, $this->service(ShortLinkConfigProviderInterface::class));
        self::assertStringContainsString('Short links', $crawler->filter('body')->text());
        $fields = ['click_log_retention' => ['Keep raw clicks for', 'Empty = P60D, the configured value.'], 'page_size' => ['Links per page', 'Empty = 100, the configured value.'], 'stats_default_days' => ['Days shown in the statistics', 'Empty = 30, the configured value.']];
        foreach ($fields as $name => [$label, $help]) {
            $input = $this->field($crawler, $name);
            self::assertSame('', (string) $input->attr('value'), $name . ' is empty');
            self::assertSame($label, trim($crawler->filter('label[for="' . $input->attr('id') . '"]')->text()));
            self::assertStringEndsWith($help, trim($crawler->filter('#' . $input->attr('id') . '_help')->text()));
        }
        self::assertCount(0, $crawler->filter('[name$="[quota_default_limit]"], [name$="[csv_max_days]"]'), 'limits are configuration only');
    }

    public function testASavedValueReachesTheNextRequestAndThePurgeAndAnEmptiedFieldGoesBackToTheConfiguration(): void
    {
        $this->boot();
        $links = [];
        for ($i = 0; $i < 11; ++$i) {
            $links[] = $this->create('https://example.com/' . $i);
        }
        self::assertSame(11, $this->listedLinks(), 'the configured page size is 100');

        $this->save(['click_log_retention' => 'P1Y', 'page_size' => '10']);
        self::assertSame(10, $this->listedLinks(), 'the next request of the same kernel');
        $this->click($links[0], '2026-08-01 10:00:00');
        $this->command('nowo:short-link:rollup', 'Rolled');
        $this->command('nowo:short-link:purge', 'Purged 0 click(s)');
        $this->assertClicks(1, 'the configured P60D would have deleted it');

        $crawler = $this->client->request('GET', self::SETTINGS);
        self::assertSame('P1Y', $this->field($crawler, 'click_log_retention')->attr('value'));

        $this->save(['click_log_retention' => '', 'page_size' => '']);
        self::assertSame(11, $this->listedLinks());
        $this->command('nowo:short-link:purge', 'Purged 1 click(s)');
        $this->assertClicks(0, 'the configured P60D again');
    }

    public function testTheFormRefusesARetentionThatWouldNotApply(): void
    {
        $this->boot();
        $this->save(['click_log_retention' => 'P1D'], 422);
        self::assertStringContainsString('of at least 3 days', (string) $this->client->getResponse()->getContent());
    }

    public function testTheDatabaseCostsOneQueryPerRequest(): void
    {
        $configured = $this->queriesOfTheList(false);
        self::assertGreaterThan(0, $configured);
        self::assertSame($configured + 1, $this->queriesOfTheList(true));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function unusableRows(): iterable
    {
        yield 'a number' => ['365'];
        yield 'an object' => ['{"days": 365}'];
        yield 'JSON null' => ['null'];
        yield 'SQL NULL' => [null];
    }

    /**
     * REQ-RUNTIME-004 rule 9: Instance Settings answers "nothing" for such a row; the configured P60D must not apply.
     */
    #[DataProvider('unusableRows')]
    public function testARowOfTheWrongTypeDeletesNothing(?string $json): void
    {
        $this->boot();
        $this->clickOlderThanTheConfiguredRetention();
        $settings = $this->service(InstanceSettingsInterface::class);
        self::assertInstanceOf(InstanceSettingsInterface::class, $settings);
        $settings->save('short_link', ['click_log_retention' => 'P1Y']);
        self::assertSame(1, $this->host()->connection($this->kernel)->update(SettingValue::TABLE, ['value' => $json], ['section' => 'short_link']));

        $this->command('nowo:short-link:purge', 'Nothing purged: click_log.retention could not be read', 1);
        $this->assertClicks(1);
        self::assertSame(1, $this->listedLinks());
    }

    public function testWithoutTheStoreThePagesWorkAndNothingIsPurged(): void
    {
        $this->boot();
        $this->clickOlderThanTheConfiguredRetention();
        $connection = $this->host()->connection($this->kernel);
        $connection->executeStatement('DROP TABLE ' . SettingValue::TABLE);

        self::assertSame(1, $this->listedLinks());
        $this->command('nowo:short-link:purge', 'Nothing purged: click_log.retention could not be read', 1);
        $this->assertClicks(1);

        $settings = $this->service(ShortLinkConfigProviderInterface::class);
        self::assertInstanceOf(ShortLinkConfigProviderInterface::class, $settings);
        $connection->beginTransaction();
        try {
            $settings->current();
            self::fail('The failed query may have ended the transaction (PostgreSQL): the caller must know.');
        } catch (Throwable $exception) {
            self::assertStringContainsString(SettingValue::TABLE, $exception->getMessage());
        } finally {
            $connection->rollBack();
        }
    }

    private function host(): Host
    {
        return Host::standard();
    }

    private function boot(bool $instanceSettings = true): void
    {
        $configure    = $this->host()->configure();
        $this->kernel = $this->bootKernel(
            $this->host()->bundleConfig([
                'click_log'        => ['retention' => 'P60D'],
                'ui'               => ['enabled' => true, 'tenant_route_parameter' => 'workspace', 'page_size' => 100],
                'quota'            => ['default_limit' => null],
                'runtime_settings' => ['source' => $instanceSettings ? 'instance_settings' : 'config'],
            ]),
            TestKernel::defaultDatabaseUrl(),
            static function (ContainerConfigurator $container, string $url) use ($configure): void {
                $configure($container, $url);
                $container->services()->set(QueryCount::class)->public()->set(QueryCounter::class)->args([service(QueryCount::class)])->tag('doctrine.middleware');
            },
            security: true,
            ui: true,
            instanceSettings: $instanceSettings,
        );
        $connection = $this->host()->connection($this->kernel);
        foreach ($connection->createSchemaManager()->listTableNames() as $table) {
            if (str_starts_with($table, 'instance_setting')) {
                $connection->executeStatement('DROP TABLE ' . $table);
            }
        }
        $this->host()->resetSchema($this->kernel);

        $client = $this->kernel->getContainer()->get('test.client');
        self::assertInstanceOf(KernelBrowser::class, $client);
        $client->disableReboot();
        $this->client = $client;
        $users        = $this->service('security.user.provider.concrete.users');
        self::assertInstanceOf(UserProviderInterface::class, $users);
        $client->loginUser($users->loadUserByIdentifier('admin'), 'main');
    }

    private function service(string $id): object
    {
        $services = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $services);

        $service = $services->get($id);
        self::assertIsObject($service);

        return $service;
    }

    private function field(Crawler $crawler, string $name): Crawler
    {
        $field = $crawler->filter('input[name$="[' . $name . ']"]');
        self::assertCount(1, $field, $name);

        return $field;
    }

    /**
     * Submits the settings form as an administrator does.
     *
     * @param array<string, string> $values
     */
    private function save(array $values, int $status = 302): void
    {
        $crawler = $this->client->request('GET', self::SETTINGS);
        $form    = $this->field($crawler, 'page_size')->closest('form');
        self::assertInstanceOf(Crawler::class, $form);
        $fields = $form->form();
        foreach ($values as $name => $value) {
            $fields[(string) $this->field($crawler, $name)->attr('name')] = $value;
        }
        $this->client->submit($fields);
        self::assertSame($status, $this->client->getResponse()->getStatusCode());
    }

    private function queriesOfTheList(bool $instanceSettings): int
    {
        $this->boot($instanceSettings);
        $this->create('https://example.com');
        $this->listedLinks();
        $queries = $this->service(QueryCount::class);
        self::assertInstanceOf(QueryCount::class, $queries);
        $queries->statements = 0;
        $this->listedLinks();

        return $queries->statements;
    }

    private function listedLinks(): int
    {
        $crawler = $this->client->request('GET', self::LIST);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        return $crawler->filter('tbody tr')->count();
    }

    /**
     * @param non-empty-string $output
     */
    private function command(string $name, string $output, int $exitCode = 0): void
    {
        $command = new CommandTester((new Application($this->kernel))->find($name));
        self::assertSame($exitCode, $command->execute([]));
        self::assertStringStartsWith($output, $command->getDisplay());
    }

    private function create(string $target): ShortLinkView
    {
        $tokens = $this->service('security.token_storage');
        self::assertInstanceOf(TokenStorageInterface::class, $tokens);
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('admin', null, ['ROLE_ADMIN']), 'main', ['ROLE_ADMIN']));
        $manager = $this->service(ShortLinkManagerInterface::class);
        self::assertInstanceOf(ShortLinkManagerInterface::class, $manager);

        return $manager->create(TenantKey::default(), new CreateShortLink($target));
    }

    private function clickOlderThanTheConfiguredRetention(): void
    {
        $this->click($this->create('https://example.com'), '2026-08-01 10:00:00');
        $this->command('nowo:short-link:rollup', 'Rolled');
    }

    private function click(ShortLinkView $link, string $at): void
    {
        $clock = $this->kernel->getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        self::assertGreaterThan(new DateTimeImmutable($at), $clock->now());
        $this->host()->connection($this->kernel)->insert('nowo_short_link_click', [
            'link_id' => $link->id->value, 'tenant_key' => TenantKey::default()->value, 'clicked_at' => $at, 'machine' => 0,
        ]);
    }

    private function assertClicks(int $expected, string $message = ''): void
    {
        self::assertEquals($expected, $this->host()->connection($this->kernel)->fetchOne('SELECT COUNT(*) FROM nowo_short_link_click'), $message);
    }
}
