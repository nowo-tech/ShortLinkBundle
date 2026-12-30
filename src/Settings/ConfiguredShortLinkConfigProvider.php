<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Settings;

/**
 * Default {@see ShortLinkConfigProviderInterface}: the bundle configuration and the `%env()%` values in it. The container
 * passes the values as constructor arguments, so environment variables are resolved at runtime. Immutable (worker safe).
 */
final readonly class ConfiguredShortLinkConfigProvider implements ShortLinkConfigProviderInterface
{
    private ShortLinkConfig $config;

    /**
     * @param int|null $quotaDefaultLimit `quota.default_limit`
     * @param string|null $clickRetention `click_log.retention`
     * @param int $pageSize `ui.page_size`
     * @param int $statsDefaultDays `ui.stats_default_days`
     * @param int $csvMaxDays `ui.csv_max_days`
     */
    public function __construct(
        ?int $quotaDefaultLimit = null,
        ?string $clickRetention = 'P90D',
        int $pageSize = 25,
        int $statsDefaultDays = 30,
        int $csvMaxDays = ShortLinkConfig::MAX_DAYS,
    ) {
        $this->config = new ShortLinkConfig($quotaDefaultLimit, new ClickRetention($clickRetention), $pageSize, $statsDefaultDays, $csvMaxDays);
    }

    /**
     * The configured values.
     */
    public function current(): ShortLinkConfig
    {
        return $this->config;
    }
}
