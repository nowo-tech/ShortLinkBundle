<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Settings;

use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Nowo\ShortLinkBundle\Domain\Port\TransientFailureDetectorInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * {@see ShortLinkConfigProviderInterface} over the `short_link` Instance Settings section
 * ({@see ShortLinkRuntimeSettingsSection}), selected with `runtime_settings.source: instance_settings`. An empty field
 * keeps the configured value. Only the keys of {@see ShortLinkSettings::runtimeKeys()} are read.
 *
 * Reads the store on every call and keeps nothing: Instance Settings memoizes per request and forgets when a section is
 * saved. A value that cannot be read falls back to the configured one with a warning (key and exception class only), with
 * two exceptions: the retention becomes unusable, because falling back could delete clicks an administrator chose to
 * keep; and a lock conflict is rethrown, because the transaction the caller is in may already be lost
 * (REQ-RUNTIME-003 rule 8).
 */
final readonly class InstanceSettingsShortLinkConfigProvider implements ShortLinkConfigProviderInterface
{
    /**
     * @param InstanceSettingsInterface $settings the store
     * @param ShortLinkConfigProviderInterface $configured the values of the fields left empty
     */
    public function __construct(
        private InstanceSettingsInterface $settings,
        private ShortLinkConfigProviderInterface $configured,
        private TransientFailureDetectorInterface $transient,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Stored values over the configured ones.
     */
    public function current(): ShortLinkConfig
    {
        return $this->configured->current()->with(
            quotaDefaultLimit: $this->int(ShortLinkSettings::QUOTA_DEFAULT_LIMIT),
            clickRetention: $this->clickRetention(),
            pageSize: $this->int(ShortLinkSettings::PAGE_SIZE),
            statsDefaultDays: $this->int(ShortLinkSettings::STATS_DEFAULT_DAYS),
            csvMaxDays: $this->int(ShortLinkSettings::CSV_MAX_DAYS),
        );
    }

    private function int(string $key): ?int
    {
        try {
            return $this->settings->getInt(ShortLinkSettings::SECTION . '.' . $key);
        } catch (Throwable $exception) {
            $this->unreadable($key, $exception);

            return null;
        }
    }

    private function clickRetention(): ?ClickRetention
    {
        try {
            $stored = $this->settings->getString(ShortLinkSettings::SECTION . '.' . ShortLinkSettings::CLICK_LOG_RETENTION);
        } catch (Throwable $exception) {
            $this->unreadable(ShortLinkSettings::CLICK_LOG_RETENTION, $exception);

            return ClickRetention::unreadable();
        }

        return $stored === null || $stored === '' ? null : new ClickRetention($stored);
    }

    private function unreadable(string $key, Throwable $exception): void
    {
        if ($this->transient->isTransient($exception)) {
            throw $exception;
        }
        $this->logger?->warning('nowo_short_link: the setting {key} could not be read from the instance settings ({exception_class}).', ['key' => $key, 'exception_class' => $exception::class]);
    }
}
