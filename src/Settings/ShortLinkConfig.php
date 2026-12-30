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
 *
 * A value that may come from the database is a method, and is read when it is asked for; a value that is configuration
 * only is a property. So asking for a limit never reads the store.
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

    /** Longest CSV export. */
    public int $csvMaxDays;

    /**
     * The defaults are those of the configuration tree.
     *
     * @param ClickRetention|(Closure(): ClickRetention) $clickRetention a closure is called when the value is asked for
     * @param (Closure(): int)|int $pageSize
     * @param (Closure(): int)|int $statsDefaultDays
     */
    public function __construct(
        private ClickRetention|Closure $clickRetention,
        ?int $quotaDefaultLimit = null,
        private int|Closure $pageSize = 25,
        private int|Closure $statsDefaultDays = 30,
        int $csvMaxDays = self::MAX_DAYS,
    ) {
        $this->quotaDefaultLimit = $quotaDefaultLimit === null ? null : max(0, $quotaDefaultLimit);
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
     * Rows per page of the list.
     */
    public function pageSize(): int
    {
        $rows = $this->pageSize instanceof Closure ? ($this->pageSize)() : $this->pageSize;

        return max(self::MIN_PAGE_SIZE, min(self::MAX_PAGE_SIZE, $rows));
    }

    /**
     * Days of the statistics page without an explicit range.
     */
    public function statsDefaultDays(): int
    {
        $days = $this->statsDefaultDays instanceof Closure ? ($this->statsDefaultDays)() : $this->statsDefaultDays;

        return max(1, min(self::MAX_DAYS, $days));
    }

    /**
     * A copy with the given overrides; null keeps the current value ({@see self::withoutQuotaLimit()} for "no limit",
     * `new ClickRetention(null)` for "keep raw clicks"). A closure is called when the value is asked for.
     *
     * @param ClickRetention|(Closure(): ClickRetention)|null $clickRetention
     * @param (Closure(): int)|int|null $pageSize
     * @param (Closure(): int)|int|null $statsDefaultDays
     */
    public function with(
        ClickRetention|Closure|null $clickRetention = null,
        ?int $quotaDefaultLimit = null,
        int|Closure|null $pageSize = null,
        int|Closure|null $statsDefaultDays = null,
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
