<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Tests\Unit\Settings;

use ArrayObject;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\InstanceSettingsBundle\NowoInstanceSettingsBundle;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use Nowo\ShortLinkBundle\Application\Default\ConfigQuota;
use Nowo\ShortLinkBundle\DependencyInjection\Configuration;
use Nowo\ShortLinkBundle\DependencyInjection\NowoShortLinkExtension;
use Nowo\ShortLinkBundle\Domain\Port\TransientFailureDetectorInterface;
use Nowo\ShortLinkBundle\Infrastructure\Console\PurgeCommand;
use Nowo\ShortLinkBundle\Infrastructure\Console\RollupCommand;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\ClickTables;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\DbalTransientFailureDetector;
use Nowo\ShortLinkBundle\Presentation\Controller\ShortLinkUiController;
use Nowo\ShortLinkBundle\Settings\ClickRetention;
use Nowo\ShortLinkBundle\Settings\ClickRetentionBounds;
use Nowo\ShortLinkBundle\Settings\ConfiguredShortLinkConfigProvider;
use Nowo\ShortLinkBundle\Settings\ConfiguredValueHelp;
use Nowo\ShortLinkBundle\Settings\InstanceSettingsShortLinkConfigProvider;
use Nowo\ShortLinkBundle\Settings\ShortLinkConfig;
use Nowo\ShortLinkBundle\Settings\ShortLinkConfigProviderInterface;
use Nowo\ShortLinkBundle\Settings\ShortLinkRuntimeSettingsSection;
use Nowo\ShortLinkBundle\Settings\ShortLinkSettings;
use Nowo\ShortLinkBundle\Tests\Fixtures\MemoryLogger;
use Nowo\ShortLinkBundle\Tests\Fixtures\RecordingInstanceSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_column;
use function array_map;
use function array_pop;
use function array_values;
use function dirname;
use function file_get_contents;
use function in_array;
use function iterator_to_array;
use function json_encode;
use function ksort;
use function preg_match_all;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const PREG_SET_ORDER;

/**
 * REQ-RUNTIME-004: the settings port, its values, the declared settings (code, configuration tree and documentation say
 * the same) and the Instance Settings provider and section.
 */
final class RuntimeSettingsTest extends TestCase
{
    public function testTheDefaultsAreThoseOfTheConfigurationTree(): void
    {
        $retention = new ClickRetention('P90D');
        $config    = new ShortLinkConfig($retention);
        self::assertNull($config->quotaDefaultLimit());
        self::assertSame($retention, $config->clickRetention());
        self::assertSame([25, 30, 366], [$config->pageSize(), $config->statsDefaultDays(), $config->csvMaxDays()]);
        self::assertSame($config, (new ConfiguredShortLinkConfigProvider($config))->current());
    }

    public function testNumbersAreClampedToTheConfigurationBounds(): void
    {
        $low = new ShortLinkConfig(new ClickRetention(null), -1, pageSize: 0, statsDefaultDays: 0, csvMaxDays: -5);
        self::assertSame([0, 10, 1, 1], [$low->quotaDefaultLimit(), $low->pageSize(), $low->statsDefaultDays(), $low->csvMaxDays()]);
        $high = new ShortLinkConfig(new ClickRetention(null), 1_000_000, pageSize: 5000, statsDefaultDays: 5000, csvMaxDays: 5000);
        self::assertSame([1_000_000, 100, 366, 366], [$high->quotaDefaultLimit(), $high->pageSize(), $high->statsDefaultDays(), $high->csvMaxDays()]);
    }

    public function testOverridesReplaceOnlyWhatTheyName(): void
    {
        $base = new ShortLinkConfig(new ClickRetention('P30D'), 5, 20, 7, 14);
        self::assertEquals($base, $base->with());
        self::assertEquals(new ShortLinkConfig(new ClickRetention('P60D'), 0, 50, 90, 200), $base->with(new ClickRetention('P60D'), 0, 50, 90, 200));
        self::assertEquals(new ShortLinkConfig(new ClickRetention('P30D'), null, 20, 7, 14), $base->withoutQuotaLimit());
    }

    public function testTheRetentionIsResolvedOnlyWhenAskedFor(): void
    {
        self::assertSame('P30D', (new ShortLinkConfig(static fn (): ClickRetention => new ClickRetention('P30D')))->clickRetention()->duration);

        $config = (new ShortLinkConfig(static fn (): ClickRetention => throw new RuntimeException('asked for')))->with(pageSize: 50)->withoutQuotaLimit();
        self::assertSame(50, $config->pageSize());
        $this->expectExceptionMessage('asked for');
        $config->clickRetention();
    }

    public function testTheOtherValuesOfTheDatabaseAreAlsoReadOnDemandAndClamped(): void
    {
        $base   = new ShortLinkConfig(new ClickRetention('P30D'), pageSize: static fn (): int => 5000, statsDefaultDays: static fn (): int => 0);
        $config = $base->with(quotaDefaultLimit: 3);

        self::assertSame([3, 100, 1], [$config->quotaDefaultLimit(), $config->pageSize(), $config->statsDefaultDays()]);
    }

    public function testAValueThatCannotBeResolvedDoesNotAffectTheOthers(): void
    {
        $missing = static fn (): never => throw new RuntimeException('no such environment variable');
        $config  = new ShortLinkConfig(new ClickRetention('P30D'), $missing, $missing, $missing, $missing);
        self::assertSame('P30D', $config->clickRetention()->duration);

        foreach ([$config->quotaDefaultLimit(...), $config->pageSize(...), $config->statsDefaultDays(...), $config->csvMaxDays(...)] as $value) {
            try {
                $value();
                self::fail('A limit that cannot be resolved must not become another one.');
            } catch (RuntimeException $exception) {
                self::assertSame('no such environment variable', $exception->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{ClickRetention, string|null, non-empty-string|null}>
     */
    public static function retentions(): iterable
    {
        yield 'default' => [new ClickRetention('P90D'), null, null];
        yield 'keep raw clicks' => [new ClickRetention(null), null, null];
        yield 'exactly lag_days + 1' => [new ClickRetention('P3D'), null, null];
        yield 'as long as the rollups' => [new ClickRetention('P90D'), 'P90D', null];
        yield 'unreadable' => [ClickRetention::unreadable(), null, 'click_log.retention could not be read'];
        yield 'empty' => [new ClickRetention(''), null, 'click_log.retention must be an ISO 8601 duration'];
        yield 'not a duration' => [new ClickRetention('90 days'), null, 'click_log.retention must be an ISO 8601 duration'];
        yield 'number that overflows' => [new ClickRetention('P9999999999D'), null, 'click_log.retention must be an ISO 8601 duration'];
        yield 'over 1000 years' => [new ClickRetention('P1100Y'), null, 'click_log.retention must be an ISO 8601 duration'];
        yield 'exactly 1000 years' => [new ClickRetention('P1000Y'), null, null];
        yield 'shorter than the lag' => [new ClickRetention('PT71H'), null, 'click_log.retention must keep raw clicks at least'];
        yield 'rollups not a duration' => [new ClickRetention('P90D'), 'long', 'click_log.rollup.retention must be an ISO 8601 duration'];
        yield 'rollups shorter' => [new ClickRetention('P90D'), 'P30D', 'click_log.rollup.retention must be at least click_log.retention'];
        yield 'rollups end, raw clicks do not' => [new ClickRetention(null), 'P5Y', 'click_log.rollup.retention must be at least click_log.retention'];
    }

    #[DataProvider('unusableLags')]
    public function testALagOutOfItsRangeIsAProblemForEveryRetention(int $lagDays): void
    {
        foreach (['P0D', 'P1D', 'P90D', null] as $duration) {
            self::assertSame('click_log.rollup.lag_days must be between 0 and 30.', (new ClickRetention($duration))->problem($lagDays, null));
        }
    }

    /**
     * @return iterable<array{int}>
     */
    public static function unusableLags(): iterable
    {
        yield [-1];
        yield [-99999];
        yield [31];
    }

    /**
     * @param non-empty-string|null $problem
     */
    #[DataProvider('retentions')]
    public function testARetentionThatCannotBeAppliedSaysWhy(ClickRetention $retention, ?string $rollupRetention, ?string $problem): void
    {
        $actual = $retention->problem(2, $rollupRetention);
        if ($problem === null) {
            self::assertNull($actual);
        } else {
            self::assertStringStartsWith($problem, (string) $actual);
        }
    }

    public function testStoredValuesReplaceTheConfiguredOnesAndTheStoreIsReadOnEveryCall(): void
    {
        $configured = new ShortLinkConfig(new ClickRetention('P30D'), 5, 20, 7, 14);
        $settings   = new RecordingInstanceSettings();
        $provider   = $this->provider($settings, $configured);
        self::assertValues($configured, $provider->current(), 'empty fields keep the configuration');

        $settings->values = ['short_link.click_log_retention' => 'P60D', 'short_link.page_size' => 5000, 'short_link.stats_default_days' => 90];
        self::assertValues(new ShortLinkConfig(new ClickRetention('P60D'), 5, 100, 90, 14), $provider->current());

        $settings->values = ['short_link.click_log_retention' => 'soon'];
        self::assertNotNull($provider->current()->clickRetention()->problem(2, null), 'a wrong retention is reported, not replaced');

        $settings->values = ['short_link.page_size' => '50'];
        self::assertValues($configured, $provider->current(), 'a number of the wrong type counts as empty');
    }

    /**
     * @return iterable<string, array{int|string|null}>
     */
    public static function unusableRows(): iterable
    {
        yield 'a number' => [365];
        yield 'null' => [null];
        yield 'an empty text' => [''];
    }

    /**
     * REQ-RUNTIME-004 rule 9: "a row that cannot be used" is not "no row".
     */
    #[DataProvider('unusableRows')]
    public function testAStoredRetentionOfTheWrongTypeDoesNotGiveWayToTheConfiguredOne(int|string|null $stored): void
    {
        $config = $this->provider(new RecordingInstanceSettings(['short_link.click_log_retention' => $stored, 'short_link.page_size' => 50]))->current();

        self::assertEquals(ClickRetention::unreadable(), $config->clickRetention());
        self::assertSame(50, $config->pageSize(), 'the other values are not affected');
    }

    public function testOnlyTheRuntimeKeysAreRead(): void
    {
        $settings = new RecordingInstanceSettings(['short_link.quota_default_limit' => 1, 'short_link.csv_max_days' => 1, 'short_link.quota.lock_timeout' => 1]);
        $config   = $this->provider($settings)->current();
        self::assertSame([null, 366], [$config->quotaDefaultLimit(), $config->csvMaxDays()], 'limits come from the configuration');
        self::assertSame(0, $settings->reads, 'and asking for them does not read the store');

        self::assertValues(new ShortLinkConfig(new ClickRetention('P90D')), $config);
        self::assertSame(array_map(static fn (string $key): string => 'short_link.' . $key, ShortLinkSettings::runtimeKeys()), $settings->keys);
        self::assertSame([], $settings->secretKeys);
    }

    public function testAFailingStoreKeepsTheConfigurationExceptTheRetention(): void
    {
        $logger     = new MemoryLogger();
        $configured = new ShortLinkConfig(new ClickRetention('P30D'), 5, 20, 7, 14);
        $settings   = new RecordingInstanceSettings([], new RuntimeException('detail that must not leak'));
        $config     = $this->provider($settings, $configured, $logger)->current();

        self::assertSame(20, $config->pageSize());
        self::assertSame(1, $settings->reads);
        $config->clickRetention();
        self::assertSame([
            ['setting' => 'short_link.page_size', 'exception_class' => RuntimeException::class, 'consequence' => 'the configured value applies'],
            ['setting' => 'short_link.click_log_retention', 'exception_class' => RuntimeException::class, 'consequence' => 'nothing is purged'],
        ], array_column($logger->records, 'context'));
        self::assertStringNotContainsString('must not leak', json_encode($logger->records, JSON_THROW_ON_ERROR));

        self::assertValues($configured->with(ClickRetention::unreadable()), $config, 'the configured P30D could delete clicks an administrator chose to keep');
        self::assertValues($config, $this->provider($settings, $configured)->current(), 'no logger');
    }

    public function testALockConflictOfTheStoreIsNotSwallowed(): void
    {
        $deadlock = new DeadlockException(new class('deadlock', '40001', 1213) extends AbstractException {
        }, null);
        $config = $this->provider(new RecordingInstanceSettings([], $deadlock))->current();
        $this->expectExceptionObject($deadlock);
        $config->pageSize();
    }

    public function testAFailureInsideAnOpenTransactionIsNotSwallowed(): void
    {
        $failure = new RuntimeException('the transaction may be lost');
        $config  = $this->provider(new RecordingInstanceSettings([], $failure), openTransaction: true)->current();
        $this->expectExceptionObject($failure);
        $config->clickRetention();
    }

    public function testTheSettingsListIsTheConfigurationTree(): void
    {
        self::assertSame(ShortLinkSettings::SETTINGS, ShortLinkSettings::settings());
        $declared = [];
        foreach (ShortLinkSettings::settings() as $setting) {
            $declared[$setting['config']] = $setting['default'];
        }
        ksort($declared);

        self::assertSame($this->leaves((new Configuration())->getConfigTreeBuilder()->buildTree()), $declared, 'one entry per configuration key, with its default');
    }

    public function testEverySettingServedByThePortIsDbCapableAndNoOther(): void
    {
        self::assertSame(['click_log_retention', 'page_size', 'stats_default_days'], ShortLinkSettings::runtimeKeys());
        $dbCapable = [ShortLinkSettings::WHY_BUSINESS, ShortLinkSettings::WHY_DISPLAY];
        foreach (ShortLinkSettings::settings() as $key => $setting) {
            $runtime = $setting['source'] === ShortLinkSettings::SOURCE_PORT;
            self::assertSame(!$runtime, $setting['env_only'], $key);
            self::assertSame($runtime, in_array($setting['why'], $dbCapable, true), $key . ': limits, security and wiring are env-only');
            self::assertFalse($setting['secret'], $key);
        }
    }

    /**
     * docs/CONFIGURATION.md: `| `path` | type | `default` | secret | env-only | class: reason |`.
     */
    public function testTheDocumentedTableIsTheSettingsList(): void
    {
        $document = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/CONFIGURATION.md');
        preg_match_all('/^\| `([^`]+)` \| (\w+) \| `([^`]*)` \| (yes|no) \| (yes|no) \| (\w+): .+ \|$/m', $document, $rows, PREG_SET_ORDER);
        $documented = array_map(static fn (array $row): array => [$row[1], $row[2], $row[3], $row[4], $row[5], $row[6]], $rows);
        $declared   = array_map(static fn (array $setting): array => [
            $setting['config'],
            $setting['type'],
            json_encode($setting['default'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            $setting['secret'] ? 'yes' : 'no',
            $setting['env_only'] ? 'yes' : 'no',
            $setting['why'],
        ], array_values(ShortLinkSettings::settings()));

        self::assertSame($declared, $documented);
    }

    public function testTheSectionHasOneFieldPerRuntimeSetting(): void
    {
        $section = $this->section(new ClickRetention('P90D'));
        self::assertSame('short_link', $section->getName());
        self::assertSame('NowoShortLinkBundle', $section->getTranslationDomain());
        self::assertSame('settings.short_link.label', $section->getLabel());
        self::assertSame('settings.short_link.intro', $section->getIntro());
        self::assertSame('tabler:link', $section->getIcon());
        self::assertSame(ShortLinkSettings::runtimeKeys(), array_map(static fn (SettingField $field): string => $field->name, iterator_to_array($section->getFields(), false)));
    }

    public function testEachFieldShowsTheConfiguredValueThatAnEmptyOneKeeps(): void
    {
        self::assertSame([
            'settings.short_link.click_log_retention_help {"%configured%":"P90D"}',
            'settings.short_link.configured_help {"%configured%":"25"}',
            'settings.short_link.configured_help {"%configured%":"30"}',
        ], $this->helpTexts($this->section(new ClickRetention('P90D'))));
        self::assertSame('settings.short_link.click_log_retention_help_keep []', $this->helpTexts($this->section(new ClickRetention(null)))[0]);
    }

    /**
     * Instance Settings asks for the fields of every section, also while the cache is warmed up.
     */
    public function testTheSectionAsksForNoConfiguredValueUntilItIsShown(): void
    {
        $asked   = new ArrayObject();
        $missing = static function () use ($asked): never {
            $asked->append(true);
            throw new RuntimeException('no such environment variable');
        };
        $section = new ShortLinkRuntimeSettingsSection($missing, $missing);
        iterator_to_array($section->getFields(), false);
        self::assertCount(0, $asked);

        self::assertSame([
            'settings.short_link.click_log_retention_help_unknown []',
            'settings.short_link.configured_help_unknown []',
            'settings.short_link.configured_help_unknown []',
        ], $this->helpTexts($section));
        self::assertCount(3, $asked);
    }

    /**
     * @return iterable<string, array{string|null, string|null, string}>
     */
    public static function configuredRetentions(): iterable
    {
        yield 'usable' => ['P90D', 'P2Y', 'settings.short_link.click_log_retention_help {"%configured%":"P90D"}'];
        yield 'usable, the bounds are not' => ['P90D', 'soon', 'settings.short_link.click_log_retention_help {"%configured%":"P90D"}'];
        yield 'empty' => ['', null, 'settings.short_link.click_log_retention_help_unknown []'];
        yield 'wrong' => ['soon', null, 'settings.short_link.click_log_retention_help_unknown []'];
        yield 'wrong, and the bounds too' => ['soon', 'soon', 'settings.short_link.click_log_retention_help_unknown []'];
        yield 'shorter than the lag' => ['P1D', null, 'settings.short_link.click_log_retention_help_unknown []'];
        yield 'longer than the rollups' => ['P3Y', 'P2Y', 'settings.short_link.click_log_retention_help_unknown []'];
        yield 'keep, but the rollups end' => [null, 'P2Y', 'settings.short_link.click_log_retention_help_unknown []'];
    }

    #[DataProvider('configuredRetentions')]
    public function testOnlyAConfiguredRetentionThatThePurgeAppliesIsShown(?string $configured, ?string $rollupRetention, string $help): void
    {
        self::assertSame($help, $this->helpTexts($this->section(new ClickRetention($configured), $rollupRetention))[0]);
    }

    /**
     * @return iterable<string, array{Closure(): ClickRetentionBounds}>
     */
    public static function unusableBounds(): iterable
    {
        yield 'not resolved' => [static fn (): ClickRetentionBounds => throw new RuntimeException('no such environment variable')];
        yield 'negative lag' => [static fn (): ClickRetentionBounds => new ClickRetentionBounds(-1)];
        yield 'lag over its maximum' => [static fn (): ClickRetentionBounds => new ClickRetentionBounds(31)];
        yield 'lag over its maximum, with rollups' => [static fn (): ClickRetentionBounds => new ClickRetentionBounds(31, 'P5Y')];
        yield 'empty rollup retention' => [static fn (): ClickRetentionBounds => new ClickRetentionBounds(2, '')];
        yield 'wrong rollup retention' => [static fn (): ClickRetentionBounds => new ClickRetentionBounds(2, 'soon')];
        yield 'no retention fits' => [static fn (): ClickRetentionBounds => new ClickRetentionBounds(2, 'P1D')];
    }

    /**
     * @param Closure(): ClickRetentionBounds $bounds
     */
    #[DataProvider('unusableBounds')]
    public function testARetentionThatCannotBeCheckedIsRefusedWithoutBlamingIt(Closure $bounds): void
    {
        $section     = new ShortLinkRuntimeSettingsSection(static fn (): ConfiguredShortLinkConfigProvider => new ConfiguredShortLinkConfigProvider(new ShortLinkConfig(new ClickRetention('P90D'))), $bounds);
        $constraints = iterator_to_array($section->getFields(), false)[0]->constraints;

        $violations = Validation::createValidator()->validate('P1Y', $constraints);
        self::assertCount(1, $violations);
        self::assertSame('settings.short_link.click_log_retention_unchecked', $violations->get(0)->getMessageTemplate());
        self::assertSame([], $violations->get(0)->getParameters());
        self::assertCount(0, Validation::createValidator()->validate('', $constraints), 'an empty field needs no limits');
    }

    /**
     * @return iterable<string, array{string, int|string|null, bool}>
     */
    public static function fieldValues(): iterable
    {
        yield 'empty retention' => ['click_log_retention', null, true];
        yield 'blank retention' => ['click_log_retention', '', true];
        yield 'retention' => ['click_log_retention', 'P1Y', true];
        yield 'retention below the lag' => ['click_log_retention', 'P2D', false];
        yield 'retention over the rollups' => ['click_log_retention', 'P3Y', false];
        yield 'retention in words' => ['click_log_retention', '90 days', false];
        yield 'page size' => ['page_size', 100, true];
        yield 'page size too small' => ['page_size', 9, false];
        yield 'statistics days' => ['stats_default_days', 367, false];
    }

    #[DataProvider('fieldValues')]
    public function testTheFormRefusesWhatWouldNotApply(string $field, int|string|null $value, bool $valid): void
    {
        $constraints = [];
        foreach ($this->section(new ClickRetention('P90D'), 'P2Y')->getFields() as $candidate) {
            if ($candidate->name === $field) {
                $constraints = $candidate->constraints;
            }
        }
        self::assertNotSame([], $constraints);
        $violations = Validation::createValidator()->validate($value, $constraints);

        self::assertCount($valid ? 0 : 1, $violations);
        if (!$valid && $field === ShortLinkSettings::CLICK_LOG_RETENTION) {
            self::assertSame('settings.short_link.click_log_retention_invalid', $violations->get(0)->getMessageTemplate());
            self::assertSame(['%days%' => '3'], $violations->get(0)->getParameters());
        }
    }

    public function testWithoutOptInTheConfigurationServesThePort(): void
    {
        $container = $this->loaded(['quota' => ['default_limit' => 7], 'click_log' => ['retention' => 'P30D'], 'ui' => ['enabled' => true, 'page_size' => 50, 'stats_default_days' => 7, 'csv_max_days' => 60]]);

        self::assertSame(ConfiguredShortLinkConfigProvider::class, (string) $container->getAlias(ShortLinkConfigProviderInterface::class));
        self::assertTrue($container->getAlias(ShortLinkConfigProviderInterface::class)->isPublic());
        $config = $container->getDefinition(ConfiguredShortLinkConfigProvider::class)->getArgument(0);
        self::assertInstanceOf(Definition::class, $config);
        self::assertEquals([new ServiceClosureArgument(new Reference(ClickRetention::class)), new ServiceClosureArgument(7), new ServiceClosureArgument(50), new ServiceClosureArgument(7), new ServiceClosureArgument(60)], $config->getArguments());
        self::assertSame(['P30D'], $container->getDefinition(ClickRetention::class)->getArguments());
        self::assertFalse($container->hasDefinition(InstanceSettingsShortLinkConfigProvider::class));
        self::assertFalse($container->hasDefinition(ShortLinkRuntimeSettingsSection::class));

        foreach ([ConfigQuota::class => 0, PurgeCommand::class => 1, RollupCommand::class => 1, ShortLinkUiController::class => '$settings'] as $consumer => $argument) {
            $port = $container->getDefinition($consumer)->getArgument($argument);
            self::assertInstanceOf(Reference::class, $port, $consumer);
            self::assertSame(ShortLinkConfigProviderInterface::class, (string) $port, $consumer . ' gets the port, not a value');
        }
    }

    public function testOptInRegistersTheInstanceSettingsProviderAndSection(): void
    {
        $container = $this->loaded(['runtime_settings' => ['source' => 'instance_settings'], 'click_log' => ['rollup' => ['lag_days' => 5, 'retention' => 'P2Y']]]);

        self::assertSame(InstanceSettingsShortLinkConfigProvider::class, (string) $container->getAlias(ShortLinkConfigProviderInterface::class));
        self::assertTrue($container->hasDefinition(ConfiguredShortLinkConfigProvider::class), 'the values of the empty fields');
        $section = $container->getDefinition(ShortLinkRuntimeSettingsSection::class);
        self::assertTrue($section->hasTag(NowoInstanceSettingsBundle::SECTION_TAG));
        self::assertEquals([new ServiceClosureArgument(new Reference(ConfiguredShortLinkConfigProvider::class)), new ServiceClosureArgument(new Reference(ClickRetentionBounds::class))], $section->getArguments());
        self::assertSame([5, 'P2Y'], $container->getDefinition(ClickRetentionBounds::class)->getArguments());
        $transient = $container->getDefinition(InstanceSettingsShortLinkConfigProvider::class)->getArgument(2);
        self::assertInstanceOf(Reference::class, $transient);
        self::assertSame(TransientFailureDetectorInterface::class, (string) $transient);
    }

    public function testOptInWithoutInstanceSettingsFailsTheBuild(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('nowo-tech/instance-settings-bundle is not installed');
        (new NowoShortLinkExtension('App\\Missing\\InstanceSettingsInterface'))->load([['runtime_settings' => ['source' => 'instance_settings']]], new ContainerBuilder());
    }

    public function testOptInWithTheBundleNotEnabledFailsTheBuild(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('NowoInstanceSettingsBundle is not enabled');
        $this->loaded(['runtime_settings' => ['source' => 'instance_settings']], []);
    }

    public function testOptInOutsideAKernelFailsTheBuild(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('NowoInstanceSettingsBundle is not enabled');
        (new NowoShortLinkExtension())->load([['runtime_settings' => ['source' => 'instance_settings']]], new ContainerBuilder());
    }

    private function provider(RecordingInstanceSettings $settings, ?ShortLinkConfig $configured = null, ?LoggerInterface $logger = null, bool $openTransaction = false): InstanceSettingsShortLinkConfigProvider
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn($openTransaction);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager);

        return new InstanceSettingsShortLinkConfigProvider(
            $settings,
            new ConfiguredShortLinkConfigProvider($configured ?? new ShortLinkConfig(new ClickRetention('P90D'))),
            new DbalTransientFailureDetector(),
            new ClickTables($registry),
            $logger,
        );
    }

    private function section(ClickRetention $configured, ?string $rollupRetention = null): ShortLinkRuntimeSettingsSection
    {
        return new ShortLinkRuntimeSettingsSection(
            static fn (): ConfiguredShortLinkConfigProvider => new ConfiguredShortLinkConfigProvider(new ShortLinkConfig($configured)),
            static fn (): ClickRetentionBounds => new ClickRetentionBounds(2, $rollupRetention),
        );
    }

    /**
     * The key and the parameters of each help text, as the form asks the translator for them.
     *
     * @return list<string>
     */
    private function helpTexts(ShortLinkRuntimeSettingsSection $section): array
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static function (string $key, array $parameters, ?string $domain, ?string $locale): string {
            self::assertSame(['NowoShortLinkBundle', 'es'], [$domain, $locale]);

            return $key . ' ' . json_encode($parameters, JSON_THROW_ON_ERROR);
        });
        $texts = [];
        foreach ($section->getFields() as $field) {
            $help = $field->formOptions['help'] ?? null;
            self::assertInstanceOf(ConfiguredValueHelp::class, $help);
            $texts[] = $help->trans($translator, 'es');
        }

        return $texts;
    }

    private static function assertValues(ShortLinkConfig $expected, ShortLinkConfig $actual, string $message = ''): void
    {
        $values = static fn (ShortLinkConfig $config): array => [$config->clickRetention(), $config->pageSize(), $config->statsDefaultDays(), $config->quotaDefaultLimit(), $config->csvMaxDays()];
        self::assertEquals($values($expected), $values($actual), $message);
    }

    /**
     * Path => default of every leaf of the tree; the keys of a map of arrays are `*`.
     *
     * @return array<string, mixed>
     */
    private function leaves(NodeInterface $root): array
    {
        $leaves = [];
        $stack  = [[$root, '']];
        while ($stack !== []) {
            [$node, $path] = array_pop($stack);
            if ($node instanceof PrototypedArrayNode && $node->getPrototype() instanceof ArrayNode) {
                $stack[] = [$node->getPrototype(), $path . '.*'];
            } elseif ($node instanceof ArrayNode && !$node instanceof PrototypedArrayNode) {
                foreach ($node->getChildren() as $name => $child) {
                    $stack[] = [$child, $path === '' ? $name : $path . '.' . $name];
                }
            } else {
                $leaves[$path] = $node->getDefaultValue();
            }
        }
        ksort($leaves);

        return $leaves;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, class-string> $bundles `kernel.bundles`
     */
    private function loaded(array $config, array $bundles = ['NowoInstanceSettingsBundle' => NowoInstanceSettingsBundle::class]): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', $bundles);
        (new NowoShortLinkExtension())->load([$config], $container);

        return $container;
    }
}
