<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Settings;

use function max;
use function min;

/**
 * The runtime settings in force (1.3, REQ-RUNTIME-004), served by {@see ShortLinkConfigProviderInterface}. Immutable.
 * Numbers are clamped to the bounds of the configuration tree here, so no source can hand a consumer a value the
 * configuration would refuse. The retention is not clamped: a wrong one must stop the purge ({@see ClickRetention}).
 */
final readonly class ShortLinkConfig
{
    /** Bounds of `ui.page_size`. */
    public const MIN_PAGE_SIZE = 10;

    public const MAX_PAGE_SIZE = 100;

    /** Longest range in days of `ui.stats_default_days` and `ui.csv_max_days`. */
    public const MAX_DAYS = 366;

    /** Links per tenant and counted kind; null = unlimited, a negative value counts as 0. */
    public ?int $quotaDefaultLimit;

    /** Rows per page of the list. */
    public int $pageSize;

    /** Days of the statistics page without an explicit range. */
    public int $statsDefaultDays;

    /** Longest CSV export. */
    public int $csvMaxDays;

    /**
     * The defaults are those of the configuration tree.
     */
    public function __construct(
        ?int $quotaDefaultLimit = null,
        public ClickRetention $clickRetention = new ClickRetention(),
        int $pageSize = 25,
        int $statsDefaultDays = 30,
        int $csvMaxDays = self::MAX_DAYS,
    ) {
        $this->quotaDefaultLimit = $quotaDefaultLimit === null ? null : max(0, $quotaDefaultLimit);
        $this->pageSize          = max(self::MIN_PAGE_SIZE, min(self::MAX_PAGE_SIZE, $pageSize));
        $this->statsDefaultDays  = max(1, min(self::MAX_DAYS, $statsDefaultDays));
        $this->csvMaxDays        = max(1, min(self::MAX_DAYS, $csvMaxDays));
    }

    /**
     * A copy with the given overrides; null keeps the current value.
     */
    public function with(
        ?int $quotaDefaultLimit = null,
        ?ClickRetention $clickRetention = null,
        ?int $pageSize = null,
        ?int $statsDefaultDays = null,
        ?int $csvMaxDays = null,
    ): self {
        return new self(
            $quotaDefaultLimit ?? $this->quotaDefaultLimit,
            $clickRetention ?? $this->clickRetention,
            $pageSize ?? $this->pageSize,
            $statsDefaultDays ?? $this->statsDefaultDays,
            $csvMaxDays ?? $this->csvMaxDays,
        );
    }
}
