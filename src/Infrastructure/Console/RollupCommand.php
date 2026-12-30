<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Infrastructure\Console;

use DateTimeImmutable;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\DbalClickMaintenance;
use Nowo\ShortLinkBundle\Settings\ShortLinkConfigProviderInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

use function count;
use function is_numeric;
use function max;
use function min;
use function sprintf;

/**
 * `nowo:short-link:rollup` (contract §5.3): rolls the raw clicks into the daily table. Run it daily (Beacon: in its
 * maintenance schedule); idempotent. With symfony/lock (a `lock.factory`), concurrent runs are serialised by the lock
 * `nowo_short_link.rollup` (TTL 3600 s); the default `flock` store only serialises runs on one host, so a multi-host
 * schedule needs a shared store (Redis, database). Without a lock, or across hosts, a day written twice at once (unique
 * violation or deadlock) is skipped with a warning instead of crashing; the next run recomputes it. With a retention
 * that cannot be applied, days are still rolled for the first time but none is recomputed: without a cutoff the command
 * cannot tell which days already lost raw clicks.
 */
#[AsCommand(name: 'nowo:short-link:rollup', description: 'Roll raw short-link clicks into daily aggregates')]
final class RollupCommand extends Command
{
    /** Upper bound of `click_log.rollup.referrer_top_n`; the lower one is 1. */
    public const MAX_REFERRERS = 500;

    /**
     * @param ShortLinkConfigProviderInterface $settings `click_log.retention`, read on every run
     * @param int $lagDays `click_log.rollup.lag_days`
     * @param int $topN `click_log.rollup.referrer_top_n`
     * @param string|null $rollupRetention `click_log.rollup.retention`
     */
    public function __construct(
        private readonly DbalClickMaintenance $maintenance,
        private readonly ShortLinkConfigProviderInterface $settings,
        private readonly int $lagDays = 2,
        private readonly int $topN = 50,
        private readonly ?ClockInterface $clock = null,
        private readonly ?string $rollupRetention = null,
        private readonly ?LockFactory $locks = null,
    ) {
        parent::__construct();
    }

    /**
     * Declares `--max-days`.
     */
    protected function configure(): void
    {
        $this->addOption('max-days', null, InputOption::VALUE_REQUIRED, 'Most days rolled in one run', '400');
    }

    /**
     * Rolls the pending days.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $lock = $this->locks?->createLock('nowo_short_link.rollup', 3600.0);
        if ($lock instanceof SharedLockInterface && !$lock->acquire()) {
            $output->writeln('Another rollup is running.');

            return Command::SUCCESS;
        }
        try {
            $max       = $input->getOption('max-days');
            $retention = $this->settings->current()->clickRetention();
            $problem   = $retention->problem($this->lagDays, $this->rollupRetention);
            if ($problem !== null) {
                $output->writeln(sprintf('No day recomputed: %s', $problem));
            }
            $days = $this->maintenance->rollup(
                $this->clock?->now() ?? new DateTimeImmutable(),
                $problem === null ? $this->lagDays : 0,
                max(1, min(self::MAX_REFERRERS, $this->topN)),
                is_numeric($max) ? max(1, (int) $max) : 400,
                $problem === null ? $retention->duration : null,
            );
        } finally {
            $lock?->release();
        }
        $output->writeln(sprintf('Rolled %d day(s).', count($days)));

        return Command::SUCCESS;
    }
}
