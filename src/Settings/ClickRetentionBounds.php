<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Settings;

/**
 * What a {@see ClickRetention} must respect: raw clicks outlive the days the rollup recomputes, and rollups outlive raw
 * clicks ({@see ClickRetention::problem()}). A service of its own, so its environment variables are resolved only when a
 * retention is checked or shown.
 */
final readonly class ClickRetentionBounds
{
    /**
     * @param int $lagDays `click_log.rollup.lag_days`
     * @param string|null $rollupRetention `click_log.rollup.retention`
     */
    public function __construct(public int $lagDays = 2, public ?string $rollupRetention = null)
    {
    }

    /**
     * Whether a retention can be compared with these bounds at all. False for a wrong environment variable: the fault is
     * then not in the retention.
     */
    public function areUsable(): bool
    {
        return $this->lagDays >= 0
            && ($this->rollupRetention === null || (new ClickRetention($this->rollupRetention))->problem($this->lagDays, null) === null);
    }
}
