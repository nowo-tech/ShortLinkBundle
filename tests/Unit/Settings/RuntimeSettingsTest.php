<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Tests\Unit\Settings;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Nowo\InstanceSettingsBundle\NowoInstanceSettingsBundle;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use Nowo\ShortLinkBundle\Application\Default\ConfigQuota;
use Nowo\ShortLinkBundle\DependencyInjection\Configuration;
use Nowo\ShortLinkBundle\DependencyInjection\NowoShortLinkExtension;
use Nowo\ShortLinkBundle\Domain\Port\TransientFailureDetectorInterface;
use Nowo\ShortLinkBundle\Infrastructure\Console\PurgeCommand;
use Nowo\ShortLinkBundle\Infrastructure\Console\RollupCommand;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\DbalTransientFailureDetector;
use Nowo\ShortLinkBundle\Presentation\Controller\ShortLinkUiController;
use Nowo\ShortLinkBundle\Settings\ClickRetention;
use Nowo\ShortLinkBundle\Settings\ConfiguredShortLinkConfigProvider;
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
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Validator\Validation;

use function array_map;
use function array_pop;
use function array_values;
use function count;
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
        self::assertEquals(new ShortLinkConfig(), (new ConfiguredShortLinkConfigProvider())->current());
        $config = new ShortLinkConfig();
        self::assertNull($config->quotaDefaultLimit);
        self::assertSame('P90D', $config->clickRetention->duration);
        self::assertSame([25, 30, 366], [$config->pageSize, $config->statsDefaultDays, $config->csvMaxDays]);
    }

    public function testNumbersAreClampedToTheConfigurationBounds(): void
    {
        $low = new ShortLinkConfig(-1, pageSize: 0, statsDefaultDays: 0, csvMaxDays: -5);
        self::assertSame([0, 10, 1, 1], [$low->quotaDefaultLimit, $low->pageSize, $low->statsDefaultDays, $low->csvMaxDays]);
        $high = new ShortLinkConfig(1_000_000, pageSize: 5000, statsDefaultDays: 5000, csvMaxDays: 5000);
        self::assertSame([1_000_000, 100, 366, 366], [$high->quotaDefaultLimit, $high->pageSize, $high->statsDefaultDays, $high->csvMaxDays]);
    }

    public function testOverridesReplaceOnlyWhatTheyName(): void
    {
        $base = new ShortLinkConfig(5, new ClickRetention('P30D'), 20, 7, 14);
        self::assertEquals($base, $base->with());
        self::assertEquals(new ShortLinkConfig(0, new ClickRetention('P60D'), 50, 90, 200), $base->with(0, new ClickRetention('P60D'), 50, 90, 200));
    }

    /**
     * @return iterable<string, array{ClickRetention, string|null, non-empty-string|null}>
     */
    public static function retentions(): iterable
    {
        yield 'default' => [new ClickRetention(), null, null];
        yield 'keep raw clicks' => [new ClickRetention(null), null, null];
        yield 'exactly lag_days + 1' => [new ClickRetention('P3D'), null, null];
        yield 'as long as the rollups' => [new ClickRetention('P90D'), 'P90D', null];
        yield 'unreadable' => [ClickRetention::unreadable(), null, 'click_log.retention could not be read.'];
        yield 'empty' => [new ClickRetention(''), null, 'click_log.retention must be an ISO 8601 duration'];
        yield 'not a duration' => [new ClickRetention('90 days'), null, 'click_log.retention must be an ISO 8601 duration'];
        yield 'number that overflows' => [new ClickRetention('P9999999999D'), null, 'click_log.retention must be an ISO 8601 duration'];
        yield 'over 1000 years' => [new ClickRetention('P1100Y'), null, 'click_log.retention must be an ISO 8601 duration'];
        yield 'shorter than the lag' => [new ClickRetention('PT71H'), null, 'click_log.retention must keep raw clicks at least'];
        yield 'rollups not a duration' => [new ClickRetention('P90D'), 'long', 'click_log.rollup.retention must be an ISO 8601 duration'];
        yield 'rollups shorter' => [new ClickRetention('P90D'), 'P30D', 'click_log.rollup.retention must be at least click_log.retention'];
        yield 'rollups end, raw clicks do not' => [new ClickRetention(null), 'P5Y', 'click_log.rollup.retention must be at least click_log.retention'];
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
        $configured = new ConfiguredShortLinkConfigProvider(5, 'P30D', 20, 7, 14);
        $settings   = new RecordingInstanceSettings();
        $provider   = $this->provider($settings, $configured);
        self::assertEquals($configured->current(), $provider->current(), 'empty fields keep the configuration');

        $settings->values = ['short_link.quota_default_limit' => 0, 'short_link.click_log_retention' => 'P60D', 'short_link.page_size' => 50, 'short_link.stats_default_days' => 90, 'short_link.csv_max_days' => 5000];
        self::assertEquals(new ShortLinkConfig(0, new ClickRetention('P60D'), 50, 90, 366), $provider->current());

        $settings->values = ['short_link.click_log_retention' => ''];
        self::assertEquals($configured->current(), $provider->current());

        $settings->values = ['short_link.click_log_retention' => 'soon'];
        self::assertNotNull($provider->current()->clickRetention->problem(2, null), 'a wrong retention is reported, not replaced');
    }

    public function testOnlyTheRuntimeKeysAreRead(): void
    {
        $settings = new RecordingInstanceSettings(['short_link.click_log.rollup.lag_days' => 0, 'short_link.quota.lock_timeout' => 1]);
        $this->provider($settings)->current();

        self::assertSame(array_map(static fn (string $key): string => 'short_link.' . $key, ShortLinkSettings::runtimeKeys()), $settings->keys);
        self::assertSame([], $settings->secretKeys);
    }

    public function testAnUnreadableStoreKeepsTheConfigurationExceptTheRetention(): void
    {
        $logger   = new MemoryLogger();
        $settings = new RecordingInstanceSettings([], new RuntimeException('detail that must not leak'));
        $config   = $this->provider($settings, new ConfiguredShortLinkConfigProvider(5, 'P30D', 20, 7, 14), $logger)->current();

        self::assertSame([5, 20, 7, 14], [$config->quotaDefaultLimit, $config->pageSize, $config->statsDefaultDays, $config->csvMaxDays]);
        self::assertSame('click_log.retention could not be read.', $config->clickRetention->problem(2, null), 'the configured P30D could delete clicks an administrator chose to keep');
        self::assertCount(count(ShortLinkSettings::runtimeKeys()), $logger->records);
        self::assertSame(['key' => 'quota_default_limit', 'exception_class' => RuntimeException::class], $logger->records[0]['context']);
        self::assertStringNotContainsString('must not leak', json_encode($logger->records, JSON_THROW_ON_ERROR));

        self::assertEquals($config, $this->provider($settings, new ConfiguredShortLinkConfigProvider(5, 'P30D', 20, 7, 14))->current(), 'no logger');
    }

    public function testALockConflictOfTheStoreIsNotSwallowed(): void
    {
        $deadlock = new DeadlockException(new class('deadlock', '40001', 1213) extends AbstractException {
        }, null);
        $this->expectExceptionObject($deadlock);
        $this->provider(new RecordingInstanceSettings([], $deadlock))->current();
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
        self::assertSame(['quota_default_limit', 'click_log_retention', 'page_size', 'stats_default_days', 'csv_max_days'], ShortLinkSettings::runtimeKeys());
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
        $section = new ShortLinkRuntimeSettingsSection();
        self::assertSame('short_link', $section->getName());
        self::assertSame('NowoShortLinkBundle', $section->getTranslationDomain());
        self::assertSame('settings.short_link.label', $section->getLabel());
        self::assertSame('settings.short_link.intro', $section->getIntro());
        self::assertSame('tabler:link', $section->getIcon());
        self::assertSame(ShortLinkSettings::runtimeKeys(), array_map(static fn (SettingField $field): string => $field->name, iterator_to_array($section->getFields(), false)));
    }

    /**
     * @return iterable<string, array{string, int|string|null, bool}>
     */
    public static function fieldValues(): iterable
    {
        yield 'empty quota' => ['quota_default_limit', null, true];
        yield 'quota 0' => ['quota_default_limit', 0, true];
        yield 'negative quota' => ['quota_default_limit', -1, false];
        yield 'empty retention' => ['click_log_retention', null, true];
        yield 'blank retention' => ['click_log_retention', '', true];
        yield 'retention' => ['click_log_retention', 'P1Y', true];
        yield 'retention below the lag' => ['click_log_retention', 'P2D', false];
        yield 'retention over the rollups' => ['click_log_retention', 'P3Y', false];
        yield 'retention in words' => ['click_log_retention', '90 days', false];
        yield 'page size' => ['page_size', 100, true];
        yield 'page size too small' => ['page_size', 9, false];
        yield 'statistics days' => ['stats_default_days', 367, false];
        yield 'export days' => ['csv_max_days', 0, false];
    }

    #[DataProvider('fieldValues')]
    public function testTheFormRefusesWhatWouldNotApply(string $field, int|string|null $value, bool $valid): void
    {
        $constraints = [];
        foreach ((new ShortLinkRuntimeSettingsSection(2, 'P2Y'))->getFields() as $candidate) {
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
        self::assertSame([7, 'P30D', 50, 7, 60], $container->getDefinition(ConfiguredShortLinkConfigProvider::class)->getArguments());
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
        self::assertSame([5, 'P2Y'], $section->getArguments());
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

    private function provider(RecordingInstanceSettings $settings, ShortLinkConfigProviderInterface $configured = new ConfiguredShortLinkConfigProvider(), ?LoggerInterface $logger = null): InstanceSettingsShortLinkConfigProvider
    {
        return new InstanceSettingsShortLinkConfigProvider($settings, $configured, new DbalTransientFailureDetector(), $logger);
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
     */
    private function loaded(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        (new NowoShortLinkExtension())->load([$config], $container);

        return $container;
    }
}
