<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Settings;

use Closure;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Nowo\ShortLinkBundle\Domain\Port\TransientFailureDetectorInterface;
use Nowo\ShortLinkBundle\Infrastructure\Persistence\ClickTables;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * {@see ShortLinkConfigProviderInterface} over the `short_link` Instance Settings section
 * ({@see ShortLinkRuntimeSettingsSection}), selected with `runtime_settings.source: instance_settings`. An empty field
 * keeps the configured value. Only the keys of {@see ShortLinkSettings::runtimeKeys()} are read.
 *
 * Each value is read when it is asked for, so whoever asks only for a limit does not touch the store. Nothing is kept:
 * Instance Settings memoizes per request and forgets when a section is saved.
 *
 * When the store fails, each value has its own answer. The page size and the days of the statistics fall back to the
 * configured value. The retention becomes unusable, so the purge deletes nothing: the configured one could delete clicks
 * an administrator chose to keep.
 */
final readonly class InstanceSettingsShortLinkConfigProvider implements ShortLinkConfigProviderInterface
{
    /**
     * @param InstanceSettingsInterface $settings the store
     * @param ShortLinkConfigProviderInterface $configured the values of the fields left empty
     * @param ClickTables $tables names the connection whose open transaction a failed read may have broken
     */
    public function __construct(
        private InstanceSettingsInterface $settings,
        private ShortLinkConfigProviderInterface $configured,
        private TransientFailureDetectorInterface $transient,
        private ClickTables $tables,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Stored values over the configured ones.
     */
    public function current(): ShortLinkConfig
    {
        $configured = $this->configured->current();

        return $configured->with(
            clickRetention: fn (): ClickRetention => $this->read(ShortLinkSettings::CLICK_LOG_RETENTION, $this->clickRetention(...), 'nothing is purged', ClickRetention::unreadable()) ?? $configured->clickRetention(),
            pageSize: fn (): int => $this->storedInt(ShortLinkSettings::PAGE_SIZE) ?? $configured->pageSize(),
            statsDefaultDays: fn (): int => $this->storedInt(ShortLinkSettings::STATS_DEFAULT_DAYS) ?? $configured->statsDefaultDays(),
        );
    }

    private function storedInt(string $field): ?int
    {
        return $this->read($field, fn (): ?int => $this->settings->getInt(self::key($field)), 'the configured value applies');
    }

    /**
     * What is stored, or null for "nothing, use the configured value".
     *
     * @template T
     *
     * @param Closure(): (T|null) $stored
     * @param string $consequence what happens to this value when the store cannot be read, for the log
     * @param T|null $onFailure the answer then
     *
     * @return T|null
     */
    private function read(string $field, Closure $stored, string $consequence, mixed $onFailure = null): mixed
    {
        try {
            return $stored();
        } catch (Throwable $exception) {
            // A lock conflict, or any failure inside an open transaction, may have lost that transaction: the caller must
            // not go on with it (REQ-RUNTIME-003 rule 8).
            if ($this->transient->isTransient($exception) || $this->tables->linkConnection()->isTransactionActive()) {
                throw $exception;
            }
            $this->logger?->warning('nowo_short_link: the setting {setting} could not be read ({exception_class}); {consequence}.', ['setting' => self::key($field), 'exception_class' => $exception::class, 'consequence' => $consequence]);

            return $onFailure;
        }
    }

    /**
     * Null = nothing stored. Instance Settings answers null for a row whose value is not a text, too: that row is not
     * "empty", so it must not give way to the configured retention.
     */
    private function clickRetention(): ?ClickRetention
    {
        $key    = self::key(ShortLinkSettings::CLICK_LOG_RETENTION);
        $stored = $this->settings->getString($key);
        if ($stored !== null && $stored !== '') {
            return new ClickRetention($stored);
        }

        return $this->settings->isOverridden($key) ? ClickRetention::unreadable() : null;
    }

    private static function key(string $field): string
    {
        return ShortLinkSettings::SECTION . '.' . $field;
    }
}
