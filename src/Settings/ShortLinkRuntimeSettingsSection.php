<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Settings;

use Nowo\InstanceSettingsBundle\Section\AbstractSettingsSection;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use Nowo\ShortLinkBundle\Domain\TranslationDomain;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\PositiveOrZero;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

use function is_string;

/**
 * The `short_link` Instance Settings section (1.3, REQ-RUNTIME-004): the runtime settings of {@see ShortLinkSettings}.
 * Registered only with `runtime_settings.source: instance_settings`. An empty field keeps the configured value. The
 * constraints refuse in the form what {@see ShortLinkConfig} would clamp and what {@see ClickRetention} would not apply;
 * both check again when the value is used, because a value can reach the store without this form.
 */
final class ShortLinkRuntimeSettingsSection extends AbstractSettingsSection
{
    /**
     * @param int $lagDays `click_log.rollup.lag_days`
     * @param string|null $rollupRetention `click_log.rollup.retention`
     */
    public function __construct(private readonly int $lagDays = 2, private readonly ?string $rollupRetention = null)
    {
    }

    /**
     * `short_link`.
     */
    public function getName(): string
    {
        return ShortLinkSettings::SECTION;
    }

    /**
     * Title key.
     */
    public function getLabel(): string
    {
        return 'settings.short_link.label';
    }

    /**
     * `NowoShortLinkBundle`.
     */
    public function getTranslationDomain(): string
    {
        return TranslationDomain::NAME;
    }

    /**
     * Intro key.
     */
    public function getIntro(): string
    {
        return 'settings.short_link.intro';
    }

    /**
     * UiKit icon.
     */
    public function getIcon(): string
    {
        return 'tabler:link';
    }

    /**
     * Fields in form order.
     *
     * @return iterable<SettingField>
     */
    public function getFields(): iterable
    {
        $days = new Range(min: 1, max: ShortLinkConfig::MAX_DAYS);

        yield SettingField::int(ShortLinkSettings::QUOTA_DEFAULT_LIMIT, null, 'settings.short_link.quota_default_limit', 'settings.short_link.quota_default_limit_help', constraints: [new PositiveOrZero()]);
        yield SettingField::string(ShortLinkSettings::CLICK_LOG_RETENTION, null, 'settings.short_link.click_log_retention', 'settings.short_link.click_log_retention_help', constraints: [new Callback($this->checkRetention(...))]);
        yield SettingField::int(ShortLinkSettings::PAGE_SIZE, null, 'settings.short_link.page_size', constraints: [new Range(min: ShortLinkConfig::MIN_PAGE_SIZE, max: ShortLinkConfig::MAX_PAGE_SIZE)]);
        yield SettingField::int(ShortLinkSettings::STATS_DEFAULT_DAYS, null, 'settings.short_link.stats_default_days', constraints: [$days]);
        yield SettingField::int(ShortLinkSettings::CSV_MAX_DAYS, null, 'settings.short_link.csv_max_days', constraints: [$days]);
    }

    private function checkRetention(mixed $value, ExecutionContextInterface $context): void
    {
        if (!is_string($value) || $value === '' || (new ClickRetention($value))->problem($this->lagDays, $this->rollupRetention) === null) {
            return;
        }
        $context->buildViolation('settings.short_link.click_log_retention_invalid', ['%days%' => (string) ($this->lagDays + 1)])
            ->setTranslationDomain(TranslationDomain::NAME)
            ->addViolation();
    }
}
