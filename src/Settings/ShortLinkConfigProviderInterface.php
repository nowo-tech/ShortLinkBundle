<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Settings;

/**
 * Port that serves the runtime settings of the bundle (1.3, REQ-RUNTIME-004). Consumers call {@see self::current()} each
 * time they need a value and never keep the answer, so a value changed in the database applies to the next call, also in
 * a FrankenPHP worker whose kernel is not reset.
 *
 * Implementations: {@see ConfiguredShortLinkConfigProvider} (default: the bundle configuration) and
 * {@see InstanceSettingsShortLinkConfigProvider} (`runtime_settings.source: instance_settings`). A host application may
 * alias the interface to its own implementation.
 */
interface ShortLinkConfigProviderInterface
{
    /**
     * The values in force now.
     */
    public function current(): ShortLinkConfig;
}
