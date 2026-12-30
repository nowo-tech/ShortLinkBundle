<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Settings;

/**
 * Default {@see ShortLinkConfigProviderInterface}: the bundle configuration and the `%env()%` values in it, resolved at
 * runtime by the container. Immutable (worker safe).
 */
final readonly class ConfiguredShortLinkConfigProvider implements ShortLinkConfigProviderInterface
{
    /**
     * @param ShortLinkConfig $config the configured values
     */
    public function __construct(private ShortLinkConfig $config)
    {
    }

    /**
     * The configured values.
     */
    public function current(): ShortLinkConfig
    {
        return $this->config;
    }
}
