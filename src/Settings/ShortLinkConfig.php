<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Settings;

use Closure;

use function max;
use function min;

/**
 * The runtime settings in force (1.3, REQ-RUNTIME-004), served by {@see ShortLinkConfigProviderInterface}. Immutable.
 * Numbers are clamped to the bounds of the configuration tree here, so no source can hand a consumer a value the
 * configuration would refuse. The retention is not clamped: a wrong one must stop the purge ({@see ClickRetention}).
 *
 * The retention is the only value that deletes data, so it has no default: whoever builds a config says how long clicks
 * are kept.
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
     *
     * @param ClickRetention|(Closure(): ClickRetention) $clickRetention a closure is called when the retention is asked for
     */
    public function __construct(
        private ClickRetention|Closure $clickRetention,
        ?int $quotaDefaultLimit = null,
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
     * How long raw clicks are kept. Resolved on demand, so an environment variable that only the purge needs is not
     * required by the pages.
     */
    public function clickRetention(): ClickRetention
    {
        return $this->clickRetention instanceof Closure ? ($this->clickRetention)() : $this->clickRetention;
    }

    /**
     * A copy with the given overrides; null keeps the current value ({@see self::withoutQuotaLimit()} for "no limit",
     * `new ClickRetention(null)` for "keep raw clicks").
     */
    public function with(
        ?ClickRetention $clickRetention = null,
        ?int $quotaDefaultLimit = null,
        ?int $pageSize = null,
        ?int $statsDefaultDays = null,
        ?int $csvMaxDays = null,
    ): self {
        return new self(
            $clickRetention ?? $this->clickRetention,
            $quotaDefaultLimit ?? $this->quotaDefaultLimit,
            $pageSize ?? $this->pageSize,
            $statsDefaultDays ?? $this->statsDefaultDays,
            $csvMaxDays ?? $this->csvMaxDays,
        );
    }

    /**
     * A copy without a limit of links per tenant.
     */
    public function withoutQuotaLimit(): self
    {
        return new self($this->clickRetention, null, $this->pageSize, $this->statsDefaultDays, $this->csvMaxDays);
    }
}
