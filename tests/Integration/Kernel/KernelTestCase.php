<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Tests\Integration\Kernel;

use Closure;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;

use function count;
use function preg_replace;
use function sha1;

/**
 * Boots a fresh {@see TestKernel} per call (own cache directory), shut down and removed after each test.
 */
abstract class KernelTestCase extends TestCase
{
    /** @var list<TestKernel> */
    private array $kernels = [];

    protected function tearDown(): void
    {
        try {
            foreach ($this->kernels as $kernel) {
                $kernel->shutdown();
            }
        } finally {
            $this->kernels = [];
            (new Filesystem())->remove(TestKernel::baseDir());
        }
    }

    /**
     * @param array<string, mixed> $config `nowo_short_link` configuration
     * @param (Closure(ContainerConfigurator, string): void)|null $configure host configuration
     */
    protected function bootKernel(array $config = [], ?string $databaseUrl = null, ?Closure $configure = null, bool $security = false, bool $ui = false, ?string $projectDir = null, bool $instanceSettings = false): TestKernel
    {
        // The data set is part of the id: two cases never share a compiled container.
        $id              = preg_replace('/\W+/', '_', static::class . '_' . $this->name() . '_' . count($this->kernels)) . '_' . sha1($this->nameWithDataSet());
        $kernel          = new TestKernel($id, $config, $databaseUrl, $configure, $security, $ui, false, $projectDir, $instanceSettings);
        $this->kernels[] = $kernel;
        self::assertDirectoryDoesNotExist($kernel->getCacheDir(), 'a container left by another case would prove nothing');
        $kernel->boot();

        return $kernel;
    }
}
