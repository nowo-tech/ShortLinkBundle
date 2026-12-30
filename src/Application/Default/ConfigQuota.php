<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Application\Default;

use Nowo\ShortLinkBundle\Domain\Model\LinkKind;
use Nowo\ShortLinkBundle\Domain\Model\TenantKey;
use Nowo\ShortLinkBundle\Domain\Port\ShortLinkQuotaInterface;
use Nowo\ShortLinkBundle\Settings\ShortLinkConfigProviderInterface;

/**
 * Default quota: `quota.default_limit` for every tenant and counted kind, asked for on every call.
 */
final readonly class ConfigQuota implements ShortLinkQuotaInterface
{
    /**
     * Holds the settings port, never a value of it.
     */
    public function __construct(private ShortLinkConfigProviderInterface $settings)
    {
    }

    /**
     * The limit in force; null = unlimited.
     */
    public function limitFor(TenantKey $tenant, LinkKind $kind): ?int
    {
        return $this->settings->current()->quotaDefaultLimit();
    }
}
