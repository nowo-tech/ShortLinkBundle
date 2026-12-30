<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Tests\Integration\Database;

use DateTimeImmutable;
use Nowo\InstanceSettingsBundle\Entity\SettingValue;
use Nowo\InstanceSettingsBundle\NowoInstanceSettingsBundle;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Nowo\ShortLinkBundle\Domain\Model\CreateShortLink;
use Nowo\ShortLinkBundle\Domain\Model\ShortLinkView;
use Nowo\ShortLinkBundle\Domain\Model\TenantKey;
use Nowo\ShortLinkBundle\Domain\Service\ShortLinkManagerInterface;
use Nowo\ShortLinkBundle\Settings\InstanceSettingsShortLinkConfigProvider;
use Nowo\ShortLinkBundle\Settings\ShortLinkConfigProviderInterface;
use Nowo\ShortLinkBundle\Settings\ShortLinkSettings;
use Nowo\ShortLinkBundle\Tests\Fixtures\HostEnvVars;
use Nowo\ShortLinkBundle\Tests\Fixtures\HostSettingsSection;
use Nowo\ShortLinkBundle\Tests\Fixtures\QueryCount;
use Nowo\ShortLinkBundle\Tests\Fixtures\QueryCounter;
use Nowo\ShortLinkBundle\Tests\Integration\Kernel\Host;
use Nowo\ShortLinkBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\ShortLinkBundle\Tests\Integration\Kernel\TestKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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

use function array_replace_recursive;
use function in_array;
use function str_starts_with;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function trim;

use const PHP_EOL;

/**
 * REQ-RUNTIME-004 with the real InstanceSettingsBundle, in one kernel that is never rebooted (as in FrankenPHP worker
 * mode): the settings page, a value saved in one request and used in the next one and by the purge, an emptied field, the
 * number of queries, a row of the wrong type and a store that fails.
 */
final class InstanceSettingsHostTest extends KernelTestCase
{
    private const LIST = '/t/acme/short-links';

    private const SETTINGS = '/admin/settings/sections/short_link';

    private const WRONG = 'not-a-value';

    /** The environment variable SL_VALUE of the next kernel; null = undefined. */
    private ?string $variable = null;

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
            self::assertStringEndsWith($help, $this->help($crawler, $name));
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

    /**
     * The list asks for a value the database may hold; creating a link asks for the plan limit only, which it never holds.
     */
    public function testTheDatabaseCostsOneQueryPerListAndNoneToCreate(): void
    {
        [$configuredList, $configuredCreate] = $this->queriesOfTheListAndOfACreate(false);
        self::assertGreaterThan(0, $configuredList);
        self::assertGreaterThan(0, $configuredCreate);
        self::assertSame([$configuredList + 1, $configuredCreate], $this->queriesOfTheListAndOfACreate(true));
    }

    /**
     * Every key that accepts an environment variable, with the variable undefined, empty and wrong, and the settings whose
     * configured value the page cannot show then.
     *
     * @return iterable<string, array{array<string, mixed>, string|null, list<string>, bool, bool}>
     */
    public static function unusableVariables(): iterable
    {
        $keys = [
            'click_log.retention'        => [['click_log' => ['retention' => '%env(SL_VALUE)%']], [ShortLinkSettings::CLICK_LOG_RETENTION], true, false],
            'click_log.rollup.lag_days'  => [['click_log' => ['rollup' => ['lag_days' => '%env(int:SL_VALUE)%']]], [], false, false],
            'click_log.rollup.retention' => [['click_log' => ['rollup' => ['retention' => '%env(SL_VALUE)%']]], [], false, false],
            'quota.default_limit'        => [['quota' => ['default_limit' => '%env(int:SL_VALUE)%']], [], true, true],
            'ui.page_size'               => [['ui' => ['page_size' => '%env(int:SL_VALUE)%']], [ShortLinkSettings::PAGE_SIZE], true, true],
            'ui.stats_default_days'      => [['ui' => ['stats_default_days' => '%env(int:SL_VALUE)%']], [ShortLinkSettings::STATS_DEFAULT_DAYS], true, true],
            'ui.csv_max_days'            => [['ui' => ['csv_max_days' => '%env(int:SL_VALUE)%']], [], true, true],
        ];
        foreach ($keys as $key => [$config, $notShown, $retentionCanBeChecked, $commandsWork]) {
            foreach (['undefined' => null, 'empty' => '', 'wrong' => self::WRONG] as $state => $value) {
                yield $key . ' ' . $state => [$config, $value, $notShown, $retentionCanBeChecked, $commandsWork];
            }
        }
        [$config] = $keys['click_log.rollup.lag_days'];
        yield 'click_log.rollup.lag_days out of range' => [$config, '-1', [], false, false];
    }

    /**
     * Instance Settings asks every section for its fields, also while the cache is warmed up and when a value of another
     * section is read: a variable that exists only where it is used must not break the rest of the application.
     *
     * @param array<string, mixed> $config
     * @param list<string> $notShown
     */
    #[DataProvider('unusableVariables')]
    public function testAnUnusableVariableBreaksOnlyWhatNeedsIt(array $config, ?string $value, array $notShown, bool $retentionCanBeChecked, bool $commandsWork): void
    {
        $this->variable = $value;
        // Its own kernel: Doctrine refuses to warm up its metadata cache when something has already loaded the metadata.
        $warmup = new CommandTester((new Application($this->newKernel(true, $config)))->find('cache:warmup'));
        self::assertSame(0, $warmup->execute([]));

        $this->boot(config: $config);
        $this->client->request('GET', '/echo', server: ['HTTP_X_TEST_TENANT' => 'acme']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $settings = $this->service(InstanceSettingsInterface::class);
        self::assertInstanceOf(InstanceSettingsInterface::class, $settings);
        $settings->save(HostSettingsSection::NAME, [HostSettingsSection::MOTTO => 'Hello']);
        self::assertSame('Hello', $settings->getString(HostSettingsSection::NAME . '.' . HostSettingsSection::MOTTO));

        $crawler = $this->client->request('GET', self::SETTINGS);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertNothingOfTheVariableIsShown();
        foreach ([ShortLinkSettings::CLICK_LOG_RETENTION => 'P60D', ShortLinkSettings::PAGE_SIZE => '100', ShortLinkSettings::STATS_DEFAULT_DAYS => '30'] as $name => $configured) {
            $help = in_array($name, $notShown, true) ? 'Empty = the configured value.' : 'Empty = ' . $configured . ', the configured value.';
            self::assertStringEndsWith($help, $this->help($crawler, $name));
        }

        $this->save([ShortLinkSettings::PAGE_SIZE => '10']);
        $this->save([ShortLinkSettings::CLICK_LOG_RETENTION => 'P1Y'], $retentionCanBeChecked ? 302 : 422);
        if (!$retentionCanBeChecked) {
            $page = (string) $this->client->getResponse()->getContent();
            self::assertStringContainsString('could not be checked, because the limits it must respect are not available here. Nothing was saved.', $page);
            self::assertStringNotContainsString('Enter an ISO 8601 duration', $page, 'the typed value is not to blame');
            $this->assertNothingOfTheVariableIsShown();
        }
        self::assertSame($retentionCanBeChecked ? 'P1Y' : null, $settings->getString('short_link.click_log_retention'));

        if ($commandsWork) {
            $this->command('nowo:short-link:rollup', 'Rolled');
            $this->command('nowo:short-link:purge', 'Purged 0 click(s)');
        }
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, string|null}>
     */
    public static function variablesOfTheOtherPages(): iterable
    {
        foreach (self::unusableVariables() as $case => [$config, $value, , , $commandsWork]) {
            if ($commandsWork) {
                yield 'purge, ' . $case => ['nowo:short-link:purge', 'Purged 0 click(s)', $config, $value];
                yield 'rollup, ' . $case => ['nowo:short-link:rollup', 'Rolled', $config, $value];
            }
        }
    }

    /**
     * The scheduler runs where the variables of the pages need not exist; here without the option.
     *
     * @param non-empty-string $output
     * @param array<string, mixed> $config
     */
    #[DataProvider('variablesOfTheOtherPages')]
    public function testACommandNeedsOnlyTheVariablesItUses(string $command, string $output, array $config, ?string $value): void
    {
        $this->variable = $value;
        $this->boot(false, $config);
        $this->command($command, $output);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function lagsOutOfRange(): iterable
    {
        foreach (['config' => false, 'instance_settings' => true] as $source => $instanceSettings) {
            yield 'below the minimum, no retention, ' . $source => ['-1', 'P0D', $instanceSettings];
            yield 'far below the minimum, ' . $source => ['-99999', 'P1D', $instanceSettings];
            yield 'above the maximum, ' . $source => ['31', 'P60D', $instanceSettings];
        }
    }

    /**
     * The minimum of the configuration tree does not reach the value of a variable: a negative lag took away the shortest
     * retention allowed, and the purge deleted every rolled click.
     */
    #[DataProvider('lagsOutOfRange')]
    public function testALagOutOfItsRangeDeletesNothing(string $lagDays, string $retention, bool $instanceSettings): void
    {
        $this->variable = $lagDays;
        $this->boot($instanceSettings, ['click_log' => ['retention' => $retention, 'rollup' => ['lag_days' => '%env(int:SL_VALUE)%']]]);
        $this->click($this->create('https://example.com'), '2026-08-01 10:00:00');

        $this->command('nowo:short-link:rollup', 'No day recomputed: click_log.rollup.lag_days must be between 0 and 30.');
        $this->command('nowo:short-link:purge', 'Nothing purged: click_log.rollup.lag_days must be between 0 and 30.', 1);
        $this->assertClicks(1);
    }

    /**
     * Every duration is checked before the first row is deleted, and its value is not printed.
     */
    #[TestWith([''])]
    #[TestWith([self::WRONG])]
    #[TestWith(['P1100Y'])]
    public function testAnUnusableQuarantineDeletesNothing(string $quarantine): void
    {
        $this->variable = $quarantine;
        $this->boot(config: ['code' => ['quarantine' => '%env(SL_VALUE)%']]);
        $this->clickOlderThanTheConfiguredRetention();

        $this->command('nowo:short-link:purge', 'Nothing purged: code.quarantine must be an ISO 8601 duration such as "P365D", at most 1000 years.' . PHP_EOL, 1);
        $this->assertClicks(1);
    }

    public function testAQuarantineOfZeroDaysFreesADeletedCodeAtTheNextPurge(): void
    {
        $this->variable = 'P0D';
        $this->boot(config: ['code' => ['quarantine' => '%env(SL_VALUE)%']]);
        $link    = $this->create('https://example.com');
        $manager = $this->service(ShortLinkManagerInterface::class);
        self::assertInstanceOf(ShortLinkManagerInterface::class, $manager);
        $manager->delete(TenantKey::default(), $link->id);
        $clock = $this->kernel->getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        $clock->sleep(1);

        $this->command('nowo:short-link:purge', 'Purged 0 click(s), 0 rollup row(s), 1 tombstone(s).');
    }

    public function testTheNumberOfReferrersStaysInItsBounds(): void
    {
        $this->variable = '-1';
        $this->boot(config: ['click_log' => ['rollup' => ['referrer_top_n' => '%env(int:SL_VALUE)%']]]);
        $link = $this->create('https://example.com');
        foreach (['one.example', 'two.example', 'three.example'] as $referrer) {
            $this->click($link, '2026-08-01 10:00:00', $referrer);
        }
        $this->command('nowo:short-link:rollup', 'Rolled ');

        self::assertEquals(2, $this->host()->connection($this->kernel)->fetchOne("SELECT COUNT(*) FROM nowo_short_link_click_daily WHERE dimension = 'referrer'"), 'one referrer and the rest together');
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
        $this->create('https://example.com/without-the-store');
        self::assertSame(2, $this->listedLinks(), 'creating a link does not ask the store');

        $settings = $this->service(ShortLinkConfigProviderInterface::class);
        self::assertInstanceOf(ShortLinkConfigProviderInterface::class, $settings);
        $connection->beginTransaction();
        try {
            $settings->current()->pageSize();
            self::fail('The failed query may have ended the transaction (PostgreSQL): the caller must know.');
        } catch (Throwable $exception) {
            self::assertStringContainsString(SettingValue::TABLE, $exception->getMessage());
        } finally {
            $connection->rollBack();
        }
    }

    protected function tearDown(): void
    {
        // PHPUnit keeps every test object until the end of the run.
        unset($this->client, $this->kernel);
        parent::tearDown();
    }

    private function assertNothingOfTheVariableIsShown(): void
    {
        $page = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('SL_VALUE', $page);
        self::assertStringNotContainsString(self::WRONG, $page);
    }

    private function host(): Host
    {
        return Host::standard();
    }

    /**
     * @param array<string, mixed> $config over the configuration of these tests
     */
    private function boot(bool $instanceSettings = true, array $config = []): void
    {
        $this->kernel = $this->newKernel($instanceSettings, $config);
        $connection   = $this->host()->connection($this->kernel);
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

    /**
     * @param array<string, mixed> $config
     */
    private function newKernel(bool $instanceSettings, array $config): TestKernel
    {
        $configure = $this->host()->configure();
        $variables = $this->variable === null ? [] : ['SL_VALUE' => $this->variable];
        /** @var array<string, mixed> $config */
        $config = array_replace_recursive([
            'click_log'        => ['retention' => 'P60D'],
            'ui'               => ['enabled' => true, 'tenant_route_parameter' => 'workspace', 'page_size' => 100],
            'quota'            => ['default_limit' => null],
            'runtime_settings' => ['source' => $instanceSettings ? 'instance_settings' : 'config'],
        ], $config);

        return $this->bootKernel(
            $this->host()->bundleConfig($config),
            TestKernel::defaultDatabaseUrl(),
            static function (ContainerConfigurator $container, string $url) use ($configure, $variables): void {
                $configure($container, $url);
                $container->services()->set(HostEnvVars::class)->args([$variables])->tag('container.env_var_loader');
                $container->services()->set(QueryCount::class)->public()->set(QueryCounter::class)->args([service(QueryCount::class)])->tag('doctrine.middleware');
                $container->services()->set(HostSettingsSection::class)->tag(NowoInstanceSettingsBundle::SECTION_TAG);
            },
            security: true,
            ui: true,
            instanceSettings: $instanceSettings,
        );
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

    private function help(Crawler $crawler, string $name): string
    {
        return trim($crawler->filter('#' . $this->field($crawler, $name)->attr('id') . '_help')->text());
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

    /**
     * @return array{int, int}
     */
    private function queriesOfTheListAndOfACreate(bool $instanceSettings): array
    {
        $this->boot($instanceSettings);
        $this->create('https://example.com');
        $this->listedLinks();
        $queries = $this->service(QueryCount::class);
        self::assertInstanceOf(QueryCount::class, $queries);
        $queries->statements = 0;
        $this->listedLinks();
        $list                = $queries->statements;
        $queries->statements = 0;
        $this->create('https://example.com/another');

        return [$list, $queries->statements];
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

    private function click(ShortLinkView $link, string $at, ?string $referrer = null): void
    {
        $clock = $this->kernel->getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        self::assertGreaterThan(new DateTimeImmutable($at), $clock->now());
        $this->host()->connection($this->kernel)->insert('nowo_short_link_click', [
            'link_id' => $link->id->value, 'tenant_key' => TenantKey::default()->value, 'clicked_at' => $at, 'machine' => 0, 'referrer_host' => $referrer,
        ]);
    }

    private function assertClicks(int $expected, string $message = ''): void
    {
        self::assertEquals($expected, $this->host()->connection($this->kernel)->fetchOne('SELECT COUNT(*) FROM nowo_short_link_click'), $message);
    }
}
