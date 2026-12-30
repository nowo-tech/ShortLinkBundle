<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\DependencyInjection;

use LogicException;
use Nowo\InstanceSettingsBundle\NowoInstanceSettingsBundle;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuard;
use Nowo\ShortLinkBundle\Application\Click\ClickRecorder;
use Nowo\ShortLinkBundle\Application\Click\RedirectResolver;
use Nowo\ShortLinkBundle\Application\CodeGenerator;
use Nowo\ShortLinkBundle\Application\Default\BuiltInCodeBlocklist;
use Nowo\ShortLinkBundle\Application\Default\BuiltInUserAgentClassifier;
use Nowo\ShortLinkBundle\Application\Default\ConfigDenylist;
use Nowo\ShortLinkBundle\Application\Default\ConfigQuota;
use Nowo\ShortLinkBundle\Application\Default\ConfigReservedCodes;
use Nowo\ShortLinkBundle\Application\Default\NullCountryResolver;
use Nowo\ShortLinkBundle\Application\Default\SingleTenantContext;
use Nowo\ShortLinkBundle\Application\Default\UnlimitedCustomCodeLimiter;
use Nowo\ShortLinkBundle\Application\Guard\ChainTargetGuard;
use Nowo\ShortLinkBundle\Application\Guard\DenylistGuard;
use Nowo\ShortLinkBundle\Application\Guard\OwnHostGuard;
use Nowo\ShortLinkBundle\Application\Guard\SelfLoopGuard;
use Nowo\ShortLinkBundle\Application\ManagerSettings;
use Nowo\ShortLinkBundle\Application\QuotaReader;
use Nowo\ShortLinkBundle\Application\ShortLinkManager;
use Nowo\ShortLinkBundle\Application\ShortUrlBuilderInterface;
use Nowo\ShortLinkBundle\Application\Store\ClickStoreInterface;
use Nowo\ShortLinkBundle\Application\Store\ShortLinkStoreInterface;
use Nowo\ShortLinkBundle\DependencyInjection\Compiler\ShortLinkCommitTrackingPass;
use Nowo\ShortLinkBundle\Domain\Model\ClickWriteMode;
use Nowo\ShortLinkBundle\Domain\Port\ClickCountryResolverInterface;
use Nowo\ShortLinkBundle\Domain\Port\CodeBlocklistInterface;
use Nowo\ShortLinkBundle\Domain\Port\CustomCodeLimiterInterface;
use Nowo\ShortLinkBundle\Domain\Port\ReservedCodeProviderInterface;
use Nowo\ShortLinkBundle\Domain\Port\ShortLinkAccessInterface;
use Nowo\ShortLinkBundle\Domain\Port\ShortLinkIdGeneratorInterface;
use Nowo\ShortLinkBundle\Domain\Port\ShortLinkQuotaInterface;
use Nowo\ShortLinkBundle\Domain\Port\ShortLinkTenantContextInterface;
use Nowo\ShortLinkBundle\Domain\Port\TargetDenylistInterface;
use Nowo\ShortLinkBundle\Domain\Port\TargetGuardInterface;
use Nowo\ShortLinkBundle\Domain\Port\TenantLockInterface;
use Nowo\ShortLinkBundle\Domain\Port\TransientFailureDetectorInterface;
use Nowo\ShortLinkBundle\Domain\Port\UserAgentClassifierInterface;
use Nowo\ShortLinkBundle\Domain\Service\ShortLinkEraserInterface;
use Nowo\ShortLinkBundle\Domain\Service\ShortLinkManagerInterface;
use Nowo\ShortLinkBundle\Domain\Service\ShortLinkRetentionInterface;
use Nowo\ShortLinkBundle\Domain\Service\ShortLinkStatsReaderInterface;
use Nowo\ShortLinkBundle\Domain\Service\ShortLinkUsageReaderInterface;
use Nowo\ShortLinkBundle\Infrastructure\Console\PurgeCommand;
use Nowo\ShortLinkBundle\Infrastructure\Console\RecheckCommand;
use Nowo\ShortLinkBundle\Infrastructure\Console\RollupCommand;
use Nowo\ShortLinkBundle\Infrastructure\Doctrine\ClickTablesSchemaListener;
use Nowo\ShortLinkBundle\Infrastructure\Doctrine\ShortLinkExactKeyColumns;
use Nowo\ShortLinkBundle\Infrastructure\Doctrine\ShortLinkMetadataListener;
use Nowo\ShortLinkBundle\Infrastructure\Guard\OutboundUrlGuardBridge;
use Nowo\ShortLinkBundle\Infrastructure\Http\ClickTerminateListener;
use Nowo\ShortLinkBundle\Infrastructure\Http\RedirectController;
use Nowo\ShortLinkBundle\Infrastructure\Http\ShortLinkConflictListener;
use Nowo\ShortLinkBundle\Infrastructure\Lock\NoTenantLock;
use Nowo\ShortLinkBundle\Infrastructure\Messenger\RecordShortLinkClickHandler;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\AfterCommitMiddleware;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\AfterCommitQueue;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\AfterCommitQueueResetListener;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\ClickTables;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\DbalClickMaintenance;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\DbalClickStore;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\DbalEraser;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\DbalShortLinkStore;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\DbalSourceRetention;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\DbalStatsReader;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\DbalTransientFailureDetector;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\DbalUsageReader;
use Nowo\ShortLinkBundle\Infrastructure\RateLimit\RateLimiterCustomCodeLimiter;
use Nowo\ShortLinkBundle\Infrastructure\Routing\RedirectRouteLoader;
use Nowo\ShortLinkBundle\Infrastructure\Routing\ShortUrlBuilder;
use Nowo\ShortLinkBundle\Infrastructure\Security\RoleBasedAccess;
use Nowo\ShortLinkBundle\Infrastructure\Uid\UuidV7IdGenerator;
use Nowo\ShortLinkBundle\NowoShortLinkBundle;
use Nowo\ShortLinkBundle\Presentation\Controller\ShortLinkUiController;
use Nowo\ShortLinkBundle\Presentation\Form\ShortLinkActionType;
use Nowo\ShortLinkBundle\Presentation\Form\ShortLinkFilterType;
use Nowo\ShortLinkBundle\Presentation\Form\ShortLinkType;
use Nowo\ShortLinkBundle\Presentation\Form\StatsRangeType;
use Nowo\ShortLinkBundle\Presentation\Routing\UiRouteLoader;
use Nowo\ShortLinkBundle\Settings\ClickRetention;
use Nowo\ShortLinkBundle\Settings\ClickRetentionBounds;
use Nowo\ShortLinkBundle\Settings\ConfiguredShortLinkConfigProvider;
use Nowo\ShortLinkBundle\Settings\InstanceSettingsShortLinkConfigProvider;
use Nowo\ShortLinkBundle\Settings\ShortLinkConfig;
use Nowo\ShortLinkBundle\Settings\ShortLinkConfigProviderInterface;
use Nowo\ShortLinkBundle\Settings\ShortLinkRuntimeSettingsSection;
use Nowo\TransactionDoctrine\Symfony\Conflict\ConflictResponsePolicy;
use Nowo\TransactionDoctrine\WriteUnit\CommitLedger;
use Nowo\TransactionDoctrine\WriteUnit\Dbal\CommitTrackingMiddleware;
use Nowo\UiKitBundle\Dialog\RemoteDialogResponder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function in_array;
use function interface_exists;
use function is_array;
use function is_string;
use function sprintf;

/**
 * Loads `nowo_short_link`: validates the strict configuration tree, publishes the container parameters and registers
 * the S1 services (manager, store, ports with their defaults, guards, Doctrine listeners). Every port is a public alias
 * so hosts can replace or decorate it.
 */
final class NowoShortLinkExtension extends Extension implements PrependExtensionInterface
{
    /** Configuration root and extension alias. */
    public const ALIAS = 'nowo_short_link';

    /** Real commits counted by {@see self::COMMIT_TRACKING_MIDDLEWARE}, read by the conflict answer (REQ-RUNTIME-003). */
    public const COMMIT_LEDGER_SERVICE = 'nowo_short_link.commit_ledger';

    /** transaction-doctrine's commit-tracking DBAL middleware (scoped by {@see ShortLinkCommitTrackingPass}). */
    public const COMMIT_TRACKING_MIDDLEWARE = 'nowo_short_link.commit_tracking_middleware';

    /** Container parameter holding the bundle's entity manager name (`doctrine.entity_manager`, null = default). */
    public const ENTITY_MANAGER_PARAMETER = 'nowo_short_link.entity_manager';

    /** Doctrine mapping name of the bundle's entity. */
    public const MAPPING_NAME = 'NowoShortLinkBundle';

    /**
     * Keys read at runtime that accept an env placeholder: their validators let the empty string Symfony checks
     * placeholders with pass, so a literal empty value is refused here.
     */
    public const RUNTIME_STRING_PATHS = [
        ['code', 'quarantine'],
        ['click_log', 'retention'],
        ['click_log', 'rollup', 'retention'],
        ['redirect', 'rate_limit', 'misses', 'interval'],
        ['redirect', 'rate_limit', 'hits', 'interval'],
        ['code', 'custom_code_rate_limit', 'interval'],
        ['ui', 'tenant_route_parameter'],
    ];

    /** Keys used while the container or the routes are compiled: no env placeholder. */
    public const COMPILE_TIME_PATHS = [
        ['redirect', 'path_prefix'],
        ['ui', 'path_prefix'],
        ['doctrine', 'table_prefix'],
        ['target', 'allow_own_host'],
        ['runtime_settings', 'source'],
    ];

    /** FormKit profile of the UI forms (`nowo_form_kit.profiles.short_link`). */
    public const FORM_PROFILE = 'short_link';

    /**
     * @param string $instanceSettingsInterface the interface that proves nowo-tech/instance-settings-bundle is installed
     */
    public function __construct(private readonly string $instanceSettingsInterface = InstanceSettingsInterface::class)
    {
    }

    /**
     * The extension alias, `nowo_short_link`.
     */
    public function getAlias(): string
    {
        return self::ALIAS;
    }

    /**
     * Registers the XML mapping (or its attribute twin) on the configured entity manager when the host uses the ORM.
     */
    public function prepend(ContainerBuilder $container): void
    {
        $this->prependFormKitProfile($container);
        if (!$container->hasExtension('doctrine')) {
            return;
        }
        $hasOrm = false;
        foreach ($container->getExtensionConfig('doctrine') as $doctrine) {
            $hasOrm = $hasOrm || (is_array($doctrine) && isset($doctrine['orm']));
        }
        if (!$hasOrm) {
            return;
        }
        // Only the doctrine subtree is read here: the rest may hold env placeholders that are resolved later.
        $entityManager = 'default';
        $attribute     = false;
        foreach ($container->getExtensionConfig(self::ALIAS) as $config) {
            $doctrine = is_array($config) && is_array($config['doctrine'] ?? null) ? $config['doctrine'] : [];
            if (is_string($doctrine['entity_manager'] ?? null)) {
                $entityManager = $doctrine['entity_manager'];
            }
            if (isset($doctrine['mapping'])) {
                $attribute = $doctrine['mapping'] === 'attribute';
            }
        }
        $mapping = $attribute
            ? ['type' => 'attribute', 'dir' => __DIR__ . '/../Infrastructure/Doctrine/Entity']
            : ['type' => 'xml', 'dir' => __DIR__ . '/../Resources/config/doctrine-mapping'];
        $container->prependExtensionConfig('doctrine', [
            'orm' => ['entity_managers' => [$entityManager => ['mappings' => [
                self::MAPPING_NAME => $mapping + ['prefix' => 'Nowo\ShortLinkBundle\Infrastructure\Doctrine\Entity', 'is_bundle' => false],
            ]]]],
        ]);
    }

    /**
     * FormKit profile `short_link` of the UI forms (REQ-TWIG-005 rule 11): the bundle's translation domain and UiKit's
     * semantic input class. A host that defines `nowo_form_kit.profiles.short_link` keeps its own.
     */
    private function prependFormKitProfile(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('nowo_form_kit')) {
            return;
        }
        foreach ($container->getExtensionConfig('nowo_form_kit') as $config) {
            if (is_array($config) && is_array($config['profiles'] ?? null) && array_key_exists(self::FORM_PROFILE, $config['profiles'])) {
                return;
            }
        }
        $container->prependExtensionConfig('nowo_form_kit', ['profiles' => [self::FORM_PROFILE => [
            'alias'                           => self::FORM_PROFILE,
            'translation_domain'              => NowoShortLinkBundle::TRANSLATION_DOMAIN,
            'convention_requires_translation' => true,
            'defaults'                        => ['attr' => ['class' => 'nowo-ui-input'], 'row_attr' => []],
        ]]]);
    }

    /**
     * Processes the configuration, sets the `nowo_short_link.*` parameters and registers the services.
     *
     * @param array<array-key, mixed> $configs
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        /** @var array{public_base_url: string|null, redirect: array{path_prefix: string, status: int, not_found_template: string, rate_limit: array{enabled: bool, cache_pool: string, ipv6_prefix: int, misses: array{limit: int, interval: string}, hits: array{limit: int, interval: string}, over_limit_hits: string}}, code: array{random_length: int, allow_custom: bool, reserved: list<string>, blocklist: bool, max_attempts: int, quarantine: string|null, custom_code_rate_limit: array{enabled: bool, limit: int, interval: string, limiter: string|null}}, target: array{max_length: int, guard: string, recheck_max_unresolvable_percent: int, recheck_min_sample: int, save_resolve_dns: bool, self_paths: list<string>, own_hosts: list<string>, allow_own_host: bool, denylist: array{hosts: list<string>, provider: string|null}}, tenancy: array{context: string|null}, access: array{provider: string|null, view_role: string, manage_role: string, enforce_in_manager: bool}, quota: array{provider: string|null, default_limit: int|null, counted_kinds: list<string>, lock_timeout: int}, kinds: array<string, array{allow_custom_code: bool, show_in_ui: bool, counted: bool}>, ui: array{enabled: bool, path_prefix: string, tenant_route_parameter: string|null, page_size: int, stats_default_days: int, csv_max_days: int, layout_template: string|null}, doctrine: array{entity_manager: string|null, connection: string|null, table_prefix: string, close_open_transaction_at_boundary: bool}, click_log: array{enabled: bool, write: string, store: array{ip_prefix: bool, user_agent_family: bool, referrer_host: bool, country: bool}, ipv4_prefix: int, ipv6_prefix: int, honour_gpc: bool, country_resolver: string|null, retention: string|null, rollup: array{lag_days: int, referrer_top_n: int, retention: string|null}}, conflict_response: array{status: int|null, retry_after: int|null, commit_tracking: string}, runtime_settings: array{source: string}} $config */
        $config = $this->processConfiguration(new Configuration(), $configs);
        $this->assertPlaceholders($container, $config);
        $container->setParameter(self::ALIAS . '.redirect_path_prefix', $config['redirect']['path_prefix']);
        $container->setParameter(self::ALIAS . '.ui_enabled', $config['ui']['enabled']);
        $container->setParameter(self::ALIAS . '.ui_path_prefix', $config['ui']['path_prefix']);
        $container->setParameter(self::ALIAS . '.table_prefix', $config['doctrine']['table_prefix']);
        $container->setParameter(self::ALIAS . '.config', $config);

        $logger = new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $prefix = $config['doctrine']['table_prefix'];

        // Persistence (DBAL, after-commit events).
        $container->register(AfterCommitQueue::class, AfterCommitQueue::class)
            ->setArguments([$logger]);
        $reset = $container->register(AfterCommitQueueResetListener::class, AfterCommitQueueResetListener::class)
            ->setArguments([new Reference(AfterCommitQueue::class), new Reference('doctrine'), $config['doctrine']['entity_manager'], $logger, $config['doctrine']['close_open_transaction_at_boundary']])
            ->addTag('kernel.reset', ['method' => 'reset'])
            ->addTag('kernel.event_listener', ['event' => 'kernel.finish_request', 'method' => 'onFinishRequest', 'priority' => -1024])
            ->addTag('kernel.event_listener', ['event' => 'kernel.terminate', 'method' => 'onBoundary', 'priority' => -1024])
            ->addTag('kernel.event_listener', ['event' => 'console.terminate', 'method' => 'onBoundary', 'priority' => -1024]);
        foreach (['Symfony\Component\Messenger\Event\WorkerMessageHandledEvent', 'Symfony\Component\Messenger\Event\WorkerMessageFailedEvent'] as $event) {
            $reset->addTag('kernel.event_listener', ['event' => $event, 'method' => 'onBoundary', 'priority' => -1024]);
        }
        // Scoped to the bundle's connection by ShortLinkCommitTrackingPass (audit UE-CF-1: never every host connection).
        $container->setAlias('nowo_short_link.after_commit', AfterCommitQueueResetListener::class)->setPublic(true);
        $container->register(AfterCommitMiddleware::class, AfterCommitMiddleware::class)
            ->setArguments([new Reference(AfterCommitQueue::class)])
            ->addTag('doctrine.middleware');
        $container->setParameter(self::ENTITY_MANAGER_PARAMETER, $config['doctrine']['entity_manager']);
        $this->registerConflictAnswer($container, $config['conflict_response']);
        $container->register(ShortLinkMetadataListener::class, ShortLinkMetadataListener::class)
            ->setArguments([$prefix])
            ->addTag('doctrine.event_listener', ['event' => 'loadClassMetadata']);
        if ($config['doctrine']['connection'] === null) {
            $container->register(ClickTablesSchemaListener::class, ClickTablesSchemaListener::class)
                ->setArguments([$prefix])
                ->addTag('doctrine.event_listener', ['event' => 'postGenerateSchema']);
        }
        // REQ-SEC-006: the identity / access-key columns, for nowo:migrations:check-key-collations. Autoconfigured, so
        // MigrationsKit tags it when installed and a host registers nothing; harmless when it is not installed.
        $container->register(ShortLinkExactKeyColumns::class, ShortLinkExactKeyColumns::class)
            ->setArguments([$prefix, $config['doctrine']['connection'] === null])
            ->setAutoconfigured(true);
        $container->register(DbalShortLinkStore::class, DbalShortLinkStore::class)
            ->setArguments([new Reference('doctrine'), new Reference(AfterCommitQueue::class), $config['doctrine']['entity_manager'], $prefix, $logger, $config['quota']['lock_timeout']]);
        $container->setAlias(ShortLinkStoreInterface::class, DbalShortLinkStore::class);

        if ($config['tenancy']['context'] !== null && $config['access']['provider'] === null) {
            throw new LogicException('nowo_short_link.tenancy.context is set but access.provider is not: the default role-based access grants a role in every tenant. Set access.provider to an access port that checks the tenant.');
        }

        $this->registerSettings($container, $config);

        // Ports (public aliases: hosts replace them through configuration or decorate them).
        $this->port($container, ShortLinkTenantContextInterface::class, $config['tenancy']['context'], new Definition(SingleTenantContext::class));
        $this->port($container, ShortLinkAccessInterface::class, $config['access']['provider'], (new Definition(RoleBasedAccess::class))->setArguments([
            new Reference('security.authorization_checker', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $config['access']['view_role'],
            $config['access']['manage_role'],
        ]));
        $this->port($container, ShortLinkQuotaInterface::class, $config['quota']['provider'], (new Definition(ConfigQuota::class))->setArguments([new Reference(ShortLinkConfigProviderInterface::class)]));
        $this->port($container, TargetDenylistInterface::class, $config['target']['denylist']['provider'], (new Definition(ConfigDenylist::class))->setArguments([$config['target']['denylist']['hosts']]));
        $this->port($container, ReservedCodeProviderInterface::class, null, (new Definition(ConfigReservedCodes::class))->setArguments([$config['code']['reserved']]));
        $this->port($container, CodeBlocklistInterface::class, null, new Definition(BuiltInCodeBlocklist::class));
        $this->port($container, ShortLinkIdGeneratorInterface::class, null, new Definition(UuidV7IdGenerator::class));
        // TenantLockPass points this alias at the symfony/lock implementation when a lock factory exists.
        $this->port($container, TenantLockInterface::class, null, new Definition(NoTenantLock::class));
        $limit = $config['code']['custom_code_rate_limit'];
        $this->port($container, CustomCodeLimiterInterface::class, $limit['limiter'], $limit['enabled']
            ? (new Definition(RateLimiterCustomCodeLimiter::class))->setArguments([(new Definition(RateLimiterFactory::class))->setArguments([[
                'id'       => self::ALIAS . '_custom_code',
                'policy'   => 'fixed_window',
                'limit'    => $limit['limit'],
                'interval' => $limit['interval'],
            ], (new Definition(CacheStorage::class))->setArguments([new Reference($config['redirect']['rate_limit']['cache_pool'])]), new Reference('lock.factory', ContainerInterface::NULL_ON_INVALID_REFERENCE)])])
            : new Definition(UnlimitedCustomCodeLimiter::class));

        // Target guard: self chain + OutboundUrlGuard (never private; DNS on save / recheck) + denylist.
        $guard     = $config['target']['guard'];
        $selfPaths = array_values(array_unique([...$config['target']['self_paths'], $config['redirect']['path_prefix'] . '/']));
        if ($guard === 'auto' || $guard === 'basic') {
            $container->register(self::ALIAS . '.outbound_url_guard', OutboundUrlGuard::class)->setArguments([false, true]);
            $container->register(ChainTargetGuard::class, ChainTargetGuard::class)->setArguments([[
                (new Definition(SelfLoopGuard::class))->setArguments([$config['target']['own_hosts'], $selfPaths, $config['public_base_url']]),
                (new Definition(OutboundUrlGuardBridge::class))->setArguments([new Reference(self::ALIAS . '.outbound_url_guard'), $guard === 'auto' && $config['target']['save_resolve_dns']]),
                (new Definition(DenylistGuard::class))->setArguments([new Reference(TargetDenylistInterface::class)]),
            ]]);
            $guard = ChainTargetGuard::class;
        }
        if ($config['target']['allow_own_host'] === true) {
            // Own origins (configuration only, never the Host header) are allowed in front of the chain or the host's guard.
            $container->register(OwnHostGuard::class, OwnHostGuard::class)->setArguments([new Reference($guard), $config['target']['own_hosts'], $selfPaths, $config['public_base_url']]);
            $guard = OwnHostGuard::class;
        }
        $container->setAlias(TargetGuardInterface::class, $guard)->setPublic(true);

        // Application services.
        $container->register(CodeGenerator::class, CodeGenerator::class)->setArguments([
            new Reference(ReservedCodeProviderInterface::class),
            $config['code']['blocklist'] ? new Reference(CodeBlocklistInterface::class) : null,
        ]);
        $container->register(ShortUrlBuilder::class, ShortUrlBuilder::class)->setArguments([
            $config['public_base_url'],
            $config['redirect']['path_prefix'],
            new Reference('router.request_context', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
        $container->setAlias(ShortUrlBuilderInterface::class, ShortUrlBuilder::class);
        $container->register(ManagerSettings::class, ManagerSettings::class)->setArguments([
            $config['code']['random_length'],
            $config['code']['allow_custom'],
            $config['code']['max_attempts'],
            $config['target']['max_length'],
            $config['access']['enforce_in_manager'],
            $config['kinds'],
            $config['quota']['counted_kinds'],
        ]);
        $container->register(ShortLinkManager::class, ShortLinkManager::class)->setArguments([
            '$store'       => new Reference(ShortLinkStoreInterface::class),
            '$codes'       => new Reference(CodeGenerator::class),
            '$reserved'    => new Reference(ReservedCodeProviderInterface::class),
            '$guard'       => new Reference(TargetGuardInterface::class),
            '$access'      => new Reference(ShortLinkAccessInterface::class),
            '$quota'       => new Reference(ShortLinkQuotaInterface::class),
            '$lock'        => new Reference(TenantLockInterface::class),
            '$ids'         => new Reference(ShortLinkIdGeneratorInterface::class),
            '$urls'        => new Reference(ShortUrlBuilderInterface::class),
            '$events'      => new Reference('event_dispatcher'),
            '$settings'    => new Reference(ManagerSettings::class),
            '$clock'       => new Reference('clock', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            '$logger'      => $logger,
            '$codeLimiter' => new Reference(CustomCodeLimiterInterface::class),
        ]);
        $container->setAlias(ShortLinkManagerInterface::class, ShortLinkManager::class)->setPublic(true);

        $this->registerRedirect($container, $config, $logger);
        $this->registerStats($container, $config);
        $this->registerUi($container, $config);
    }

    /**
     * REQ-RUNTIME-004: the port that serves the runtime settings. The configured provider always exists; the Instance
     * Settings provider and its section only with `runtime_settings.source: instance_settings`.
     *
     * @param array{quota: array{default_limit: int|null}, ui: array{page_size: int, stats_default_days: int, csv_max_days: int}, click_log: array{retention: string|null, rollup: array{lag_days: int, retention: string|null}}, runtime_settings: array{source: string}} $config
     */
    private function registerSettings(ContainerBuilder $container, array $config): void
    {
        // One closure per value: its env variable is resolved when that value is asked for, so a command does not need the
        // variables of the pages.
        $container->register(ClickRetention::class, ClickRetention::class)->setArguments([$config['click_log']['retention']]);
        $container->register(ConfiguredShortLinkConfigProvider::class, ConfiguredShortLinkConfigProvider::class)->setArguments([
            (new Definition(ShortLinkConfig::class))->setArguments([
                new ServiceClosureArgument(new Reference(ClickRetention::class)),
                new ServiceClosureArgument($config['quota']['default_limit']),
                new ServiceClosureArgument($config['ui']['page_size']),
                new ServiceClosureArgument($config['ui']['stats_default_days']),
                new ServiceClosureArgument($config['ui']['csv_max_days']),
            ]),
        ]);
        $provider = ConfiguredShortLinkConfigProvider::class;
        if ($config['runtime_settings']['source'] === 'instance_settings') {
            if (!interface_exists($this->instanceSettingsInterface)) {
                throw new InvalidConfigurationException('nowo_short_link.runtime_settings.source is "instance_settings", but nowo-tech/instance-settings-bundle is not installed. Install and enable it, or use source "config".');
            }
            $bundles = $container->hasParameter('kernel.bundles') ? $container->getParameter('kernel.bundles') : [];
            if (!in_array(NowoInstanceSettingsBundle::class, (array) $bundles, true)) {
                throw new InvalidConfigurationException('nowo_short_link.runtime_settings.source is "instance_settings", but NowoInstanceSettingsBundle is not enabled in this environment. Add it to config/bundles.php, or use source "config".');
            }
            $container->register(InstanceSettingsShortLinkConfigProvider::class, InstanceSettingsShortLinkConfigProvider::class)->setArguments([
                new Reference(InstanceSettingsInterface::class),
                new Reference(ConfiguredShortLinkConfigProvider::class),
                new Reference(TransientFailureDetectorInterface::class),
                new Reference(ClickTables::class),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]);
            // Closures only: Instance Settings creates every section and asks for its fields also while the cache is warmed up.
            $container->register(ClickRetentionBounds::class, ClickRetentionBounds::class)->setArguments([$config['click_log']['rollup']['lag_days'], $config['click_log']['rollup']['retention']]);
            $container->register(ShortLinkRuntimeSettingsSection::class, ShortLinkRuntimeSettingsSection::class)
                ->setArguments([new ServiceClosureArgument(new Reference(ConfiguredShortLinkConfigProvider::class)), new ServiceClosureArgument(new Reference(ClickRetentionBounds::class))])
                ->addTag(NowoInstanceSettingsBundle::SECTION_TAG);
            $provider = InstanceSettingsShortLinkConfigProvider::class;
        }
        $container->setAlias(ShortLinkConfigProviderInterface::class, $provider)->setPublic(true);
    }

    /**
     * S4: the management UI. The route loader always exists (an import of the UI routes adds nothing while the UI is
     * disabled); the controller and its forms only with `ui.enabled`.
     *
     * @param array{code: array{allow_custom: bool}, kinds: array<string, array{allow_custom_code: bool, show_in_ui: bool, counted: bool}>, ui: array{enabled: bool, path_prefix: string, tenant_route_parameter: string|null, layout_template: string|null}} $config
     */
    private function registerUi(ContainerBuilder $container, array $config): void
    {
        $ui = $config['ui'];
        $container->register(UiRouteLoader::class, UiRouteLoader::class)
            ->setArguments([$ui['enabled'], $ui['path_prefix'], '%kernel.environment%'])
            ->addTag('routing.loader');
        // REQ-SF-004: the redirect route (#[Route] on RedirectController) behind Resources/config/routes/redirect.php.
        $container->register(RedirectRouteLoader::class, RedirectRouteLoader::class)
            ->setArguments(['%kernel.environment%'])
            ->addTag('routing.loader');
        if (!$ui['enabled']) {
            return;
        }
        foreach ([ShortLinkType::class, ShortLinkFilterType::class, StatsRangeType::class, ShortLinkActionType::class] as $type) {
            $container->register($type, $type)->addTag('form.type');
        }
        $container->register(QuotaReader::class, QuotaReader::class)->setArguments([
            new Reference(ShortLinkStoreInterface::class),
            new Reference(ShortLinkQuotaInterface::class),
            new Reference(ManagerSettings::class),
        ]);
        $container->register(ShortLinkUiController::class, ShortLinkUiController::class)
            ->setPublic(true)
            ->addTag('controller.service_arguments')
            ->setArguments([
                '$manager'         => new Reference(ShortLinkManagerInterface::class),
                '$stats'           => new Reference(ShortLinkStatsReaderInterface::class),
                '$tenants'         => new Reference(ShortLinkTenantContextInterface::class),
                '$access'          => new Reference(ShortLinkAccessInterface::class),
                '$quota'           => new Reference(QuotaReader::class),
                '$forms'           => new Reference('form.factory'),
                '$twig'            => new Reference('twig'),
                '$router'          => new Reference('router'),
                '$translator'      => new Reference('translator'),
                '$dialogs'         => new Reference(RemoteDialogResponder::class),
                '$settings'        => new Reference(ShortLinkConfigProviderInterface::class),
                '$customCodes'     => $config['code']['allow_custom'] && $config['kinds']['manual']['allow_custom_code'],
                '$tenantParameter' => $ui['tenant_route_parameter'],
                '$layout'          => $ui['layout_template'],
                '$clock'           => new Reference('clock', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$listedKinds'     => array_keys(array_filter($config['kinds'], static fn (array $flags): bool => $flags['show_in_ui'])),
            ]);
    }

    /**
     * S3: statistics, retention commands, recheck, GDPR erasure, usage counts and source retention.
     *
     * @param array{code: array{quarantine: string|null}, target: array{recheck_max_unresolvable_percent: int, recheck_min_sample: int}, click_log: array{rollup: array{lag_days: int, referrer_top_n: int, retention: string|null}}, doctrine: array{entity_manager: string|null, connection: string|null, table_prefix: string}} $config
     */
    private function registerStats(ContainerBuilder $container, array $config): void
    {
        $clock    = new Reference('clock', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $settings = new Reference(ShortLinkConfigProviderInterface::class);
        $rollup   = $config['click_log']['rollup'];
        $container->register(ClickTables::class, ClickTables::class)
            ->setArguments([new Reference('doctrine'), $config['doctrine']['connection'], $config['doctrine']['entity_manager'], $config['doctrine']['table_prefix']]);
        $container->register(DbalClickMaintenance::class, DbalClickMaintenance::class)->setArguments([new Reference(ClickTables::class), new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE)]);
        $container->register(DbalStatsReader::class, DbalStatsReader::class)->setArguments([new Reference(ClickTables::class), new Reference(DbalClickMaintenance::class)]);
        $container->setAlias(ShortLinkStatsReaderInterface::class, DbalStatsReader::class)->setPublic(true);
        $container->register(DbalEraser::class, DbalEraser::class)->setArguments([new Reference(ClickTables::class), $clock]);
        $container->setAlias(ShortLinkEraserInterface::class, DbalEraser::class)->setPublic(true);
        $container->register(DbalUsageReader::class, DbalUsageReader::class)->setArguments([new Reference(ClickTables::class), $clock]);
        $container->setAlias(ShortLinkUsageReaderInterface::class, DbalUsageReader::class)->setPublic(true);
        $container->register(DbalSourceRetention::class, DbalSourceRetention::class)->setArguments([new Reference(ClickTables::class), $clock, new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE)]);
        $container->setAlias(ShortLinkRetentionInterface::class, DbalSourceRetention::class)->setPublic(true);

        $container->register(RollupCommand::class, RollupCommand::class)->setAutoconfigured(true)->setPublic(true)
            ->setArguments([new Reference(DbalClickMaintenance::class), $settings, $rollup['lag_days'], $rollup['referrer_top_n'], $clock, $rollup['retention'], new Reference('lock.factory', ContainerInterface::NULL_ON_INVALID_REFERENCE)]);
        $container->register(PurgeCommand::class, PurgeCommand::class)->setAutoconfigured(true)->setPublic(true)
            ->setArguments([new Reference(DbalClickMaintenance::class), $settings, $rollup['lag_days'], $config['code']['quarantine'], $rollup['retention'], $clock]);
        $container->register(RecheckCommand::class, RecheckCommand::class)->setAutoconfigured(true)->setPublic(true)
            ->setArguments([new Reference(ShortLinkStoreInterface::class), new Reference(TargetGuardInterface::class), new Reference('event_dispatcher'), $clock, $config['target']['recheck_max_unresolvable_percent'], new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE), $config['target']['recheck_min_sample']]);
    }

    /**
     * S2: the public redirect, its limiters and the click log.
     *
     * @param array{redirect: array{path_prefix: string, status: int, not_found_template: string, rate_limit: array{enabled: bool, cache_pool: string, ipv6_prefix: int, misses: array{limit: int, interval: string}, hits: array{limit: int, interval: string}, over_limit_hits: string}}, click_log: array{enabled: bool, write: string, store: array{ip_prefix: bool, user_agent_family: bool, referrer_host: bool, country: bool}, ipv4_prefix: int, ipv6_prefix: int, honour_gpc: bool, country_resolver: string|null}, doctrine: array{entity_manager: string|null, connection: string|null, table_prefix: string}} $config
     */
    private function registerRedirect(ContainerBuilder $container, array $config, Reference $logger): void
    {
        $clock    = new Reference('clock', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $events   = new Reference('event_dispatcher');
        $redirect = $config['redirect'];
        $clicks   = $config['click_log'];

        $this->port($container, UserAgentClassifierInterface::class, null, new Definition(BuiltInUserAgentClassifier::class));
        $this->port($container, ClickCountryResolverInterface::class, $clicks['country_resolver'], new Definition(NullCountryResolver::class));
        $container->register(DbalClickStore::class, DbalClickStore::class)
            ->setArguments([new Reference('doctrine'), $config['doctrine']['connection'], $config['doctrine']['entity_manager'], $config['doctrine']['table_prefix']]);
        $container->setAlias(ClickStoreInterface::class, DbalClickStore::class);
        $container->register(DbalTransientFailureDetector::class, DbalTransientFailureDetector::class);
        $container->setAlias(TransientFailureDetectorInterface::class, DbalTransientFailureDetector::class);
        $container->register(ClickRecorder::class, ClickRecorder::class)->setArguments([
            '$clicks'    => new Reference(ClickStoreInterface::class),
            '$countries' => new Reference(ClickCountryResolverInterface::class),
            '$events'    => $events,
            '$store'     => $clicks['store'],
            '$honourGpc' => $clicks['honour_gpc'],
            '$logger'    => $logger,
            '$links'     => new Reference(ShortLinkStoreInterface::class),
            '$transient' => new Reference(TransientFailureDetectorInterface::class),
        ]);
        $container->register(RedirectResolver::class, RedirectResolver::class)->setArguments([
            '$store' => new Reference(ShortLinkStoreInterface::class),
            '$guard' => new Reference(TargetGuardInterface::class),
            '$clock' => $clock,
        ]);

        $limiters = ['misses' => null, 'hits' => null];
        if ($redirect['rate_limit']['enabled']) {
            $storage = (new Definition(CacheStorage::class))->setArguments([new Reference($redirect['rate_limit']['cache_pool'])]);
            foreach (['misses', 'hits'] as $name) {
                $id = self::ALIAS . '.redirect_limiter.' . $name;
                $container->register($id, RateLimiterFactory::class)->setArguments([[
                    'id'       => self::ALIAS . '_' . $name,
                    'policy'   => 'fixed_window',
                    'limit'    => $redirect['rate_limit'][$name]['limit'],
                    'interval' => $redirect['rate_limit'][$name]['interval'],
                ], $storage]);
                $limiters[$name] = new Reference($id);
            }
        }

        $mode = $clicks['enabled'] ? ClickWriteMode::from($clicks['write']) : null;
        $container->register(RedirectController::class, RedirectController::class)
            ->setPublic(true)
            ->addTag('controller.service_arguments')
            ->setArguments([
                '$resolver'          => new Reference(RedirectResolver::class),
                '$classifier'        => new Reference(UserAgentClassifierInterface::class),
                '$recorder'          => new Reference(ClickRecorder::class),
                '$twig'              => new Reference('twig'),
                '$misses'            => $limiters['misses'],
                '$hits'              => $limiters['hits'],
                '$blockOverHits'     => $redirect['rate_limit']['over_limit_hits'] === 'block',
                '$writeMode'         => $mode,
                '$bus'               => $mode === ClickWriteMode::Messenger ? new Reference('messenger.default_bus') : null,
                '$status'            => $redirect['status'],
                '$notFoundTemplate'  => $redirect['not_found_template'],
                '$ipv4Prefix'        => $clicks['ipv4_prefix'],
                '$ipv6Prefix'        => $clicks['ipv6_prefix'],
                '$clock'             => $clock,
                '$logger'            => $logger,
                '$limiterIpv6Prefix' => $redirect['rate_limit']['ipv6_prefix'],
                '$honourGpc'         => $clicks['honour_gpc'],
            ]);
        // Always registered: it also dispatches the deferred refused-target event after the response.
        $container->register(ClickTerminateListener::class, ClickTerminateListener::class)
            ->setArguments([new Reference(ClickRecorder::class), $events, $logger])
            ->addTag('kernel.event_listener', ['event' => 'kernel.terminate', 'method' => 'onTerminate']);
        if ($mode === ClickWriteMode::Messenger) {
            $container->register(RecordShortLinkClickHandler::class, RecordShortLinkClickHandler::class)
                ->setArguments([new Reference(ClickRecorder::class)])
                // #[AsMessageHandler] on the class: FrameworkBundle's autoconfiguration adds the Messenger tag (REQ-MSG-001).
                ->setAutoconfigured(true);
        }
        if ($mode === ClickWriteMode::Messenger && $clicks['store']['country'] && $clicks['country_resolver'] !== null) {
            throw new LogicException('nowo_short_link: a country resolver needs the raw IP, which never travels in a Messenger message. Use click_log.write "terminate" or "sync", or set click_log.store.country to false.');
        }
        $container->setParameter(self::ALIAS . '.click_write_mode', $mode?->value);
    }

    /**
     * Env placeholders (audit NY-S4 N1): refused with a clear message where the value is needed while compiling;
     * a literal empty value refused where an env placeholder is allowed (see {@see self::RUNTIME_STRING_PATHS}).
     *
     * @param array<array-key, mixed> $config
     */
    private function assertPlaceholders(ContainerBuilder $container, array $config): void
    {
        foreach (self::COMPILE_TIME_PATHS as $path) {
            $value = $this->at($config, $path);
            if (is_string($value) && $container->resolveEnvPlaceholders($value, '%%env(%s)%%') !== $value) {
                throw new InvalidConfigurationException(sprintf('nowo_short_link.%s cannot be an environment variable: it is used while the container and the routes are compiled.', implode('.', $path)));
            }
        }
        foreach (self::RUNTIME_STRING_PATHS as $path) {
            $last = $path[count($path) - 1];
            if ($this->at($config, $path) === '') {
                throw new InvalidConfigurationException(sprintf('Invalid configuration for path "nowo_short_link.%s": %s.', implode('.', $path), $last === 'tenant_route_parameter' ? 'expected a route parameter name or null, got ""' : 'expected a value, got ""'));
            }
        }
    }

    /**
     * @param array<array-key, mixed> $config
     * @param list<string> $path
     */
    private function at(array $config, array $path): mixed
    {
        $value = $config;
        foreach ($path as $key) {
            $value = is_array($value) ? $value[$key] ?? null : null;
        }

        return $value;
    }

    /**
     * Registers the default implementation of a port, or points the port at the host's service.
     */
    private function port(ContainerBuilder $container, string $interface, ?string $hostService, Definition $default): void
    {
        if ($hostService !== null) {
            $container->setAlias($interface, $hostService)->setPublic(true);

            return;
        }
        $id = (string) $default->getClass();
        $container->setDefinition($id, $default);
        $container->setAlias($interface, $id)->setPublic(true);
    }

    /**
     * REQ-RUNTIME-003 rule 6: 409 (or 503) + CONFLICT_001 / CONFLICT_002 instead of a 500 for lock conflicts on the
     * bundle's routes. Unset options follow transaction-doctrine's policy service when its bundle is registered.
     *
     * Commit tracking (`conflict_response.commit_tracking`): `bundle` (default) registers transaction-doctrine's
     * commit-tracking middleware; {@see ShortLinkCommitTrackingPass} scopes it to the bundle's connection, or drops it and
     * reuses transaction-doctrine's own ledger when that bundle's `commit_detection` is on. `off` registers neither the
     * ledger nor the middleware.
     *
     * @param array{status: int|null, retry_after: int|null, commit_tracking: string} $conflictResponse
     */
    private function registerConflictAnswer(ContainerBuilder $container, array $conflictResponse): void
    {
        $tracking = $conflictResponse['commit_tracking'] !== 'off';
        if ($tracking) {
            $container->setDefinition(self::COMMIT_LEDGER_SERVICE, new Definition(CommitLedger::class));
            $container->setDefinition(self::COMMIT_TRACKING_MIDDLEWARE, (new Definition(CommitTrackingMiddleware::class, [new Reference(self::COMMIT_LEDGER_SERVICE)]))
                ->addTag('doctrine.middleware'));
        }

        $policy = $conflictResponse['status'] === null && $conflictResponse['retry_after'] === null
            ? new Reference(ConflictResponsePolicy::class, ContainerInterface::NULL_ON_INVALID_REFERENCE)
            : new Definition(ConflictResponsePolicy::class, [
                $conflictResponse['status'] ?? ConflictResponsePolicy::STATUS_CONFLICT,
                $conflictResponse['retry_after'] ?? ConflictResponsePolicy::DEFAULT_RETRY_AFTER,
            ]);

        $container->setDefinition(ShortLinkConflictListener::class, (new Definition(ShortLinkConflictListener::class, [
            $policy,
            $tracking ? new Reference(self::COMMIT_LEDGER_SERVICE) : null,
            new Reference('request_stack', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))
            ->addTag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onRequest', 'priority' => ShortLinkConflictListener::REQUEST_PRIORITY])
            ->addTag('kernel.event_listener', ['event' => KernelEvents::EXCEPTION, 'method' => 'onException', 'priority' => ShortLinkConflictListener::PRIORITY]));
    }
}
