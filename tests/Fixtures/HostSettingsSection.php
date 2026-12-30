<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Tests\Fixtures;

use Nowo\InstanceSettingsBundle\Section\AbstractSettingsSection;
use Nowo\InstanceSettingsBundle\Section\SettingField;

/**
 * A settings section of the host application, next to the one of the bundle.
 */
final class HostSettingsSection extends AbstractSettingsSection
{
    public const NAME = 'host';

    public const MOTTO = 'motto';

    public function getName(): string
    {
        return self::NAME;
    }

    public function getFields(): iterable
    {
        yield SettingField::string(self::MOTTO);
    }
}
