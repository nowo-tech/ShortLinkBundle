<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Settings;

use Closure;
use Nowo\InstanceSettingsBundle\Section\AbstractSettingsSection;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use Nowo\ShortLinkBundle\Domain\TranslationDomain;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Throwable;
use UnexpectedValueException;

use function is_string;

/**
 * The `short_link` Instance Settings section (1.3, REQ-RUNTIME-004): the runtime settings of {@see ShortLinkSettings}.
 * Registered only with `runtime_settings.source: instance_settings`. An empty field keeps the configured value, which its
 * help text shows: emptying the retention can shorten it and delete clicks. The
 * constraints refuse in the form what {@see ShortLinkConfig} would clamp and what {@see ClickRetention} would not apply;
 * both check again when the value is used, because a value can reach the store without this form.
 *
 * Neither the constructor nor {@see self::getFields()} asks for a configured value: Instance Settings calls them for
 * every section of the application, also while the cache is warmed up. That is why both arguments are closures.
 */
final class ShortLinkRuntimeSettingsSection extends AbstractSettingsSection
{
    /**
     * @param Closure(): ShortLinkConfigProviderInterface $configured the values of the fields left empty, asked for when a help text is printed
     * @param Closure(): ClickRetentionBounds $bounds asked for when a retention is submitted
     */
    public function __construct(private readonly Closure $configured, private readonly Closure $bounds)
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
        yield SettingField::string(ShortLinkSettings::CLICK_LOG_RETENTION, null, 'settings.short_link.click_log_retention', constraints: [new Callback($this->checkRetention(...))])
            ->withFormOptions(['help' => new ConfiguredValueHelp('settings.short_link.click_log_retention_help', $this->configuredRetention(...))]);
        yield SettingField::int(ShortLinkSettings::PAGE_SIZE, null, 'settings.short_link.page_size', constraints: [new Range(min: ShortLinkConfig::MIN_PAGE_SIZE, max: ShortLinkConfig::MAX_PAGE_SIZE)])
            ->withFormOptions(['help' => new ConfiguredValueHelp('settings.short_link.configured_help', fn (): int => $this->configured()->pageSize())]);
        yield SettingField::int(ShortLinkSettings::STATS_DEFAULT_DAYS, null, 'settings.short_link.stats_default_days', constraints: [new Range(min: 1, max: ShortLinkConfig::MAX_DAYS)])
            ->withFormOptions(['help' => new ConfiguredValueHelp('settings.short_link.configured_help', fn (): int => $this->configured()->statsDefaultDays())]);
    }

    private function configured(): ShortLinkConfig
    {
        return ($this->configured)()->current();
    }

    /**
     * The configured retention as the purge would apply it. Bounds that are not known here do not hide it.
     */
    private function configuredRetention(): ?string
    {
        $retention = $this->configured()->clickRetention();
        $bounds    = $this->bounds();
        if ($retention->problem($bounds->lagDays ?? 0, $bounds?->rollupRetention) !== null) {
            throw new UnexpectedValueException('The purge would refuse the configured retention.');
        }

        return $retention->duration;
    }

    /**
     * Null when a retention cannot be compared with them here: a variable that does not exist or is wrong. The reason is
     * dropped, because it can hold the name of the variable and its value.
     */
    private function bounds(): ?ClickRetentionBounds
    {
        try {
            $bounds = ($this->bounds)();
        } catch (Throwable) {
            return null;
        }

        return $bounds->areUsable() ? $bounds : null;
    }

    private function checkRetention(mixed $value, ExecutionContextInterface $context): void
    {
        if (!is_string($value) || $value === '') {
            return;
        }
        $bounds = $this->bounds();
        if (!$bounds instanceof ClickRetentionBounds) {
            $context->buildViolation('settings.short_link.click_log_retention_unchecked')
                ->setTranslationDomain(TranslationDomain::NAME)
                ->addViolation();

            return;
        }
        if ((new ClickRetention($value))->problem($bounds->lagDays, $bounds->rollupRetention) === null) {
            return;
        }
        $context->buildViolation('settings.short_link.click_log_retention_invalid', ['%days%' => (string) ($bounds->lagDays + 1)])
            ->setTranslationDomain(TranslationDomain::NAME)
            ->addViolation();
    }
}
