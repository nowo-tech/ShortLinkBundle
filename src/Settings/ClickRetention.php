<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Settings;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

use function is_string;
use function preg_match;

/**
 * How long raw clicks are kept (`click_log.retention`): an ISO 8601 duration, or null = keep. It is the only runtime
 * setting that deletes data, so a value that cannot be used is never replaced by another one: {@see self::problem()}
 * says why, and the purge then deletes nothing (REQ-RUNTIME-004 rule 9). The configuration tree applies the same rule to
 * literal values when the container is built.
 */
final readonly class ClickRetention
{
    /** ISO 8601 durations that `DateInterval` accepts (`P90D`, `P1Y`, `PT12H`). */
    public const PATTERN = '/^P(?!$)(\d+Y)?(\d+M)?(\d+W)?(\d+D)?(T(?=\d)(\d+H)?(\d+M)?(\d+S)?)?$/D';

    /** Longest duration, a little over 1000 years: a longer one overflows the dates of the databases. */
    public const MAX_SECONDS = 1000 * 366 * self::DAY;

    /** Upper bound of `click_log.rollup.lag_days`; the lower one is 0. */
    public const MAX_LAG_DAYS = 30;

    private const DAY = 86400;

    /**
     * @param string|null $duration the duration as configured or stored, not validated here; null = keep raw clicks
     * @param bool $readable false = the value could not be read ({@see self::unreadable()})
     */
    public function __construct(public ?string $duration, private bool $readable = true)
    {
    }

    /**
     * A retention that is stored but could not be read, or is stored in a form that is not a text: it always has a
     * problem, so nothing is deleted. "Nothing stored" is something else: the configured retention applies.
     */
    public static function unreadable(): self
    {
        return new self(null, false);
    }

    /**
     * Why this retention cannot be applied, or null. Raw clicks must outlive the days the rollup recomputes
     * (`lag_days` + 1), and rollups must outlive raw clicks. The bounds themselves are checked first: the minimum and
     * maximum of the configuration tree do not reach the value of an environment variable, and a negative `lag_days`
     * would take away the shortest retention allowed.
     *
     * @param int $lagDays `click_log.rollup.lag_days`
     * @param string|null $rollupRetention `click_log.rollup.retention`
     */
    public function problem(int $lagDays, ?string $rollupRetention): ?string
    {
        if (!$this->readable) {
            return 'click_log.retention could not be read, or what is stored is not a text.';
        }
        foreach (['click_log.retention' => $this->duration, 'click_log.rollup.retention' => $rollupRetention] as $path => $duration) {
            if ($duration !== null && !self::isUsableDuration($duration)) {
                return $path . ' must be an ISO 8601 duration such as "P90D", at most 1000 years.';
            }
        }
        if ($lagDays < 0 || $lagDays > self::MAX_LAG_DAYS) {
            return 'click_log.rollup.lag_days must be between 0 and ' . self::MAX_LAG_DAYS . '.';
        }
        $raw = $this->duration === null ? null : self::seconds($this->duration);
        if ($raw !== null && $raw < ($lagDays + 1) * self::DAY) {
            return 'click_log.retention must keep raw clicks at least click_log.rollup.lag_days + 1 days, or a recomputed day loses its clicks.';
        }
        if ($rollupRetention !== null && ($raw === null || self::seconds($rollupRetention) < $raw)) {
            return 'click_log.rollup.retention must be at least click_log.retention (rollups outlive raw clicks).';
        }

        return null;
    }

    /**
     * Whether a value is an ISO 8601 duration that `DateInterval` accepts.
     */
    public static function isDuration(mixed $value): bool
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1;
    }

    /**
     * Whether a duration can be subtracted from a date in every database: ISO 8601, at most 1000 years. Asked for each
     * duration of the purge before it deletes anything.
     */
    public static function isUsableDuration(mixed $value): bool
    {
        return is_string($value) && self::isDuration($value) && preg_match('/\d{10}/', $value) !== 1 && self::seconds($value) <= self::MAX_SECONDS;
    }

    /**
     * Length of an ISO 8601 duration in seconds, from a fixed reference date.
     */
    public static function seconds(string $duration): int
    {
        $start = new DateTimeImmutable('2000-01-01 00:00:00', new DateTimeZone('UTC'));

        return $start->add(new DateInterval($duration))->getTimestamp() - $start->getTimestamp();
    }
}
