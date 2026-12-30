<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Infrastructure\Console;

use DateTimeImmutable;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\DbalClickMaintenance;
use Nowo\ShortLinkBundle\Settings\ClickRetention;
use Nowo\ShortLinkBundle\Settings\ShortLinkConfigProviderInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function sprintf;

/**
 * `nowo:short-link:purge` (contract §5.3, §10): deletes raw clicks older than `click_log.retention` (rolled days only),
 * rollups older than `click_log.rollup.retention` and tombstones older than `code.quarantine`. Run it daily, after the
 * rollup. A duration that cannot be applied (docs/CONFIGURATION.md, "Validation") stops the command before anything is
 * deleted, and its value is not printed.
 */
#[AsCommand(name: 'nowo:short-link:purge', description: 'Apply the short-link retention (raw clicks, rollups, tombstones)')]
final class PurgeCommand extends Command
{
    /**
     * @param ShortLinkConfigProviderInterface $settings `click_log.retention`, read on every run
     * @param int $lagDays `click_log.rollup.lag_days`
     * @param string|null $quarantine `code.quarantine`
     * @param string|null $rollupRetention `click_log.rollup.retention`
     */
    public function __construct(
        private readonly DbalClickMaintenance $maintenance,
        private readonly ShortLinkConfigProviderInterface $settings,
        private readonly int $lagDays = 2,
        private readonly ?string $quarantine = 'P365D',
        private readonly ?string $rollupRetention = null,
        private readonly ?ClockInterface $clock = null,
    ) {
        parent::__construct();
    }

    /**
     * Purges and prints the counts, or prints why nothing was deleted and fails.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $retention = $this->settings->current()->clickRetention();
        $problem   = $retention->problem($this->lagDays, $this->rollupRetention);
        if ($problem === null && $this->quarantine !== null && !ClickRetention::isUsableDuration($this->quarantine)) {
            $problem = 'code.quarantine must be an ISO 8601 duration such as "P365D", at most 1000 years.';
        }
        if ($problem !== null) {
            $output->writeln(sprintf('Nothing purged: %s', $problem));

            return Command::FAILURE;
        }
        $done = $this->maintenance->purge($this->clock?->now() ?? new DateTimeImmutable(), $retention->duration, $this->quarantine, $this->rollupRetention);
        $output->writeln(sprintf('Purged %d click(s), %d rollup row(s), %d tombstone(s).', $done['clicks'], $done['rollups'], $done['tombstones']));

        return Command::SUCCESS;
    }
}
