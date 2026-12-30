<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Settings;

use function array_filter;
use function array_keys;

/**
 * Every setting of the bundle (1.3, REQ-RUNTIME-004 rule 5): one entry per leaf of the `nowo_short_link` configuration
 * tree. The table in docs/CONFIGURATION.md has the same rows; a test compares the tree, this list and the table.
 *
 * - `source: port`: may come from the database. The key is the Instance Settings field name (section
 *   {@see self::SECTION}); `config` is the path of the value that applies when the field is empty.
 * - `source: config`: env-only, never read from the database by this bundle; `why` is the reason. Two of them are limits
 *   that {@see ShortLinkConfigProviderInterface} serves too (`quota.default_limit`, `ui.csv_max_days`), so a host
 *   application can decide them in its own provider.
 *
 * The bundle has no secret and makes no HTTP request, so no entry is a secret or an outbound endpoint.
 */
final class ShortLinkSettings
{
    /** Instance Settings section of the runtime settings. */
    public const SECTION = 'short_link';

    public const CLICK_LOG_RETENTION = 'click_log_retention';

    public const PAGE_SIZE = 'page_size';

    public const STATS_DEFAULT_DAYS = 'stats_default_days';

    /** `source` of the settings that may come from the database. */
    public const SOURCE_PORT = 'port';

    /** `source` of the env-only settings. */
    public const SOURCE_CONFIG = 'config';

    /** Display value: DB-capable. */
    public const WHY_DISPLAY = 'display';

    /** Product decision (a retention period): DB-capable. */
    public const WHY_BUSINESS = 'business';

    /** Which services, routes, templates or tables exist. */
    public const WHY_WIRING = 'wiring';

    /** Security control. */
    public const WHY_SECURITY = 'security';

    /** What is stored about a visitor. */
    public const WHY_PRIVACY = 'privacy';

    /** Size, usage limit, rate limit or timeout. */
    public const WHY_LIMIT = 'limit';

    /** Fixed bound another setting is checked against. */
    public const WHY_BOUND = 'bound';

    /**
     * Every setting by key.
     *
     * @var array<string, array{type: string, default: bool|int|list<string>|string|null, secret: bool, env_only: bool, source: string, config: string, why: string}>
     */
    public const SETTINGS = [
        // Runtime settings: the configuration or, when the host application opts in, the database.
        self::CLICK_LOG_RETENTION => ['type' => 'duration', 'default' => 'P90D', 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_PORT, 'config' => 'click_log.retention', 'why' => self::WHY_BUSINESS],
        self::PAGE_SIZE           => ['type' => 'int', 'default' => 25, 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_PORT, 'config' => 'ui.page_size', 'why' => self::WHY_DISPLAY],
        self::STATS_DEFAULT_DAYS  => ['type' => 'int', 'default' => 30, 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_PORT, 'config' => 'ui.stats_default_days', 'why' => self::WHY_DISPLAY],

        // Env-only (rule 6): from the bundle configuration, never from the database.
        'public_base_url'                             => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'public_base_url', 'why' => self::WHY_SECURITY],
        'redirect.path_prefix'                        => ['type' => 'string', 'default' => '/s', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'redirect.path_prefix', 'why' => self::WHY_WIRING],
        'redirect.status'                             => ['type' => 'enum', 'default' => 302, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'redirect.status', 'why' => self::WHY_WIRING],
        'redirect.not_found_template'                 => ['type' => 'string', 'default' => '@NowoShortLinkBundle/redirect/not_found.html.twig', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'redirect.not_found_template', 'why' => self::WHY_WIRING],
        'redirect.rate_limit.enabled'                 => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'redirect.rate_limit.enabled', 'why' => self::WHY_LIMIT],
        'redirect.rate_limit.cache_pool'              => ['type' => 'string', 'default' => 'cache.app', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'redirect.rate_limit.cache_pool', 'why' => self::WHY_WIRING],
        'redirect.rate_limit.ipv6_prefix'             => ['type' => 'int', 'default' => 64, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'redirect.rate_limit.ipv6_prefix', 'why' => self::WHY_LIMIT],
        'redirect.rate_limit.misses.limit'            => ['type' => 'int', 'default' => 20, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'redirect.rate_limit.misses.limit', 'why' => self::WHY_LIMIT],
        'redirect.rate_limit.misses.interval'         => ['type' => 'string', 'default' => '1 minute', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'redirect.rate_limit.misses.interval', 'why' => self::WHY_LIMIT],
        'redirect.rate_limit.hits.limit'              => ['type' => 'int', 'default' => 120, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'redirect.rate_limit.hits.limit', 'why' => self::WHY_LIMIT],
        'redirect.rate_limit.hits.interval'           => ['type' => 'string', 'default' => '1 minute', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'redirect.rate_limit.hits.interval', 'why' => self::WHY_LIMIT],
        'redirect.rate_limit.over_limit_hits'         => ['type' => 'enum', 'default' => 'redirect_unlogged', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'redirect.rate_limit.over_limit_hits', 'why' => self::WHY_LIMIT],
        'code.random_length'                          => ['type' => 'int', 'default' => 7, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'code.random_length', 'why' => self::WHY_SECURITY],
        'code.allow_custom'                           => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'code.allow_custom', 'why' => self::WHY_SECURITY],
        'code.reserved'                               => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'code.reserved', 'why' => self::WHY_SECURITY],
        'code.blocklist'                              => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'code.blocklist', 'why' => self::WHY_SECURITY],
        'code.max_attempts'                           => ['type' => 'int', 'default' => 5, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'code.max_attempts', 'why' => self::WHY_LIMIT],
        'code.quarantine'                             => ['type' => 'duration', 'default' => 'P365D', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'code.quarantine', 'why' => self::WHY_SECURITY],
        'code.custom_code_rate_limit.enabled'         => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'code.custom_code_rate_limit.enabled', 'why' => self::WHY_LIMIT],
        'code.custom_code_rate_limit.limit'           => ['type' => 'int', 'default' => 10, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'code.custom_code_rate_limit.limit', 'why' => self::WHY_LIMIT],
        'code.custom_code_rate_limit.interval'        => ['type' => 'string', 'default' => '1 minute', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'code.custom_code_rate_limit.interval', 'why' => self::WHY_LIMIT],
        'code.custom_code_rate_limit.limiter'         => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'code.custom_code_rate_limit.limiter', 'why' => self::WHY_WIRING],
        'target.max_length'                           => ['type' => 'int', 'default' => 2048, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'target.max_length', 'why' => self::WHY_LIMIT],
        'target.guard'                                => ['type' => 'string', 'default' => 'auto', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'target.guard', 'why' => self::WHY_SECURITY],
        'target.recheck_max_unresolvable_percent'     => ['type' => 'int', 'default' => 20, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'target.recheck_max_unresolvable_percent', 'why' => self::WHY_SECURITY],
        'target.recheck_min_sample'                   => ['type' => 'int', 'default' => 20, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'target.recheck_min_sample', 'why' => self::WHY_SECURITY],
        'target.save_resolve_dns'                     => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'target.save_resolve_dns', 'why' => self::WHY_SECURITY],
        'target.self_paths'                           => ['type' => 'list', 'default' => ['/s/'], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'target.self_paths', 'why' => self::WHY_SECURITY],
        'target.own_hosts'                            => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'target.own_hosts', 'why' => self::WHY_SECURITY],
        'target.allow_own_host'                       => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'target.allow_own_host', 'why' => self::WHY_SECURITY],
        'target.denylist.hosts'                       => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'target.denylist.hosts', 'why' => self::WHY_SECURITY],
        'target.denylist.provider'                    => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'target.denylist.provider', 'why' => self::WHY_WIRING],
        'click_log.enabled'                           => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'click_log.enabled', 'why' => self::WHY_PRIVACY],
        'click_log.write'                             => ['type' => 'enum', 'default' => 'terminate', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'click_log.write', 'why' => self::WHY_WIRING],
        'click_log.store.ip_prefix'                   => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'click_log.store.ip_prefix', 'why' => self::WHY_PRIVACY],
        'click_log.store.user_agent_family'           => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'click_log.store.user_agent_family', 'why' => self::WHY_PRIVACY],
        'click_log.store.referrer_host'               => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'click_log.store.referrer_host', 'why' => self::WHY_PRIVACY],
        'click_log.store.country'                     => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'click_log.store.country', 'why' => self::WHY_PRIVACY],
        'click_log.ipv4_prefix'                       => ['type' => 'int', 'default' => 24, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'click_log.ipv4_prefix', 'why' => self::WHY_PRIVACY],
        'click_log.ipv6_prefix'                       => ['type' => 'int', 'default' => 48, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'click_log.ipv6_prefix', 'why' => self::WHY_PRIVACY],
        'click_log.country_resolver'                  => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'click_log.country_resolver', 'why' => self::WHY_WIRING],
        'click_log.honour_gpc'                        => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'click_log.honour_gpc', 'why' => self::WHY_PRIVACY],
        'click_log.rollup.lag_days'                   => ['type' => 'int', 'default' => 2, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'click_log.rollup.lag_days', 'why' => self::WHY_BOUND],
        'click_log.rollup.referrer_top_n'             => ['type' => 'int', 'default' => 50, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'click_log.rollup.referrer_top_n', 'why' => self::WHY_LIMIT],
        'click_log.rollup.retention'                  => ['type' => 'duration', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'click_log.rollup.retention', 'why' => self::WHY_BOUND],
        'tenancy.context'                             => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'tenancy.context', 'why' => self::WHY_WIRING],
        'access.provider'                             => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'access.provider', 'why' => self::WHY_WIRING],
        'access.view_role'                            => ['type' => 'string', 'default' => 'ROLE_ADMIN', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'access.view_role', 'why' => self::WHY_SECURITY],
        'access.manage_role'                          => ['type' => 'string', 'default' => 'ROLE_ADMIN', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'access.manage_role', 'why' => self::WHY_SECURITY],
        'access.enforce_in_manager'                   => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'access.enforce_in_manager', 'why' => self::WHY_SECURITY],
        'quota.provider'                              => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'quota.provider', 'why' => self::WHY_WIRING],
        'quota.default_limit'                         => ['type' => 'int', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'quota.default_limit', 'why' => self::WHY_LIMIT],
        'quota.counted_kinds'                         => ['type' => 'list', 'default' => ['manual'], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'quota.counted_kinds', 'why' => self::WHY_WIRING],
        'quota.lock_timeout'                          => ['type' => 'int', 'default' => 10, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'quota.lock_timeout', 'why' => self::WHY_LIMIT],
        'kinds.*.allow_custom_code'                   => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'kinds.*.allow_custom_code', 'why' => self::WHY_SECURITY],
        'kinds.*.show_in_ui'                          => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'kinds.*.show_in_ui', 'why' => self::WHY_SECURITY],
        'kinds.*.counted'                             => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'kinds.*.counted', 'why' => self::WHY_WIRING],
        'ui.enabled'                                  => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ui.enabled', 'why' => self::WHY_WIRING],
        'ui.path_prefix'                              => ['type' => 'string', 'default' => '/short-links', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ui.path_prefix', 'why' => self::WHY_WIRING],
        'ui.tenant_route_parameter'                   => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ui.tenant_route_parameter', 'why' => self::WHY_WIRING],
        'ui.layout_template'                          => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ui.layout_template', 'why' => self::WHY_WIRING],
        'ui.csv_max_days'                             => ['type' => 'int', 'default' => 366, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ui.csv_max_days', 'why' => self::WHY_LIMIT],
        'doctrine.entity_manager'                     => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'doctrine.entity_manager', 'why' => self::WHY_WIRING],
        'doctrine.connection'                         => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'doctrine.connection', 'why' => self::WHY_WIRING],
        'doctrine.table_prefix'                       => ['type' => 'string', 'default' => '', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'doctrine.table_prefix', 'why' => self::WHY_WIRING],
        'doctrine.mapping'                            => ['type' => 'enum', 'default' => 'xml', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'doctrine.mapping', 'why' => self::WHY_WIRING],
        'doctrine.close_open_transaction_at_boundary' => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'doctrine.close_open_transaction_at_boundary', 'why' => self::WHY_WIRING],
        'conflict_response.status'                    => ['type' => 'int', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'conflict_response.status', 'why' => self::WHY_WIRING],
        'conflict_response.retry_after'               => ['type' => 'int', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'conflict_response.retry_after', 'why' => self::WHY_LIMIT],
        'conflict_response.commit_tracking'           => ['type' => 'enum', 'default' => 'bundle', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'conflict_response.commit_tracking', 'why' => self::WHY_WIRING],
        'runtime_settings.source'                     => ['type' => 'enum', 'default' => 'config', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'runtime_settings.source', 'why' => self::WHY_WIRING],
    ];

    /**
     * Every declared setting.
     *
     * @return array<string, array{type: string, default: bool|int|list<string>|string|null, secret: bool, env_only: bool, source: string, config: string, why: string}>
     */
    public static function settings(): array
    {
        return self::SETTINGS;
    }

    /**
     * Keys (Instance Settings field names) of the settings that may come from the database.
     *
     * @return list<string>
     */
    public static function runtimeKeys(): array
    {
        return array_keys(array_filter(self::SETTINGS, static fn (array $setting): bool => $setting['source'] === self::SOURCE_PORT));
    }
}
