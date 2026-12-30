<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Tests\Fixtures;

use Nowo\ShortLinkBundle\Settings\ClickRetention;
use Nowo\ShortLinkBundle\Settings\ShortLinkConfig;
use Nowo\ShortLinkBundle\Settings\ShortLinkConfigProviderInterface;

/**
 * A host application's settings provider whose values change while the kernel stays booted (REQ-RUNTIME-004 tests).
 */
final class MutableShortLinkConfigProvider implements ShortLinkConfigProviderInterface
{
    public function __construct(public ShortLinkConfig $config = new ShortLinkConfig(new ClickRetention('P90D')))
    {
    }

    public function current(): ShortLinkConfig
    {
        return $this->config;
    }
}
