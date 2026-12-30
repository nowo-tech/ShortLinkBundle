<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Tests\Fixtures;

use Symfony\Component\DependencyInjection\EnvVarLoaderInterface;

/**
 * Environment variables of one test kernel. Unlike an `env(NAME)` parameter, the container build does not validate them,
 * as with the variables of a real server; and unlike `$_ENV`, they end with the kernel.
 */
final readonly class HostEnvVars implements EnvVarLoaderInterface
{
    /**
     * @param array<string, string> $variables
     */
    public function __construct(private array $variables)
    {
    }

    public function loadEnvVars(): array
    {
        return $this->variables;
    }
}
