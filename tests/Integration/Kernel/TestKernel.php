<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Tests\Integration\Kernel;

use Closure;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nowo\DoctrineEncryptBundle\NowoDoctrineEncryptBundle;
use Nowo\FormKitBundle\NowoFormKitBundle;
use Nowo\InstanceSettingsBundle\NowoInstanceSettingsBundle;
use Nowo\ShortLinkBundle\NowoShortLinkBundle;
use Nowo\ShortLinkBundle\Tests\Fixtures\EchoController;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

use function dirname;
use function getenv;
use function is_string;
use function sys_get_temp_dir;

/**
 * Kernel of the integration tests: FrameworkBundle, DoctrineBundle (ORM), optionally SecurityBundle, and the bundle.
 * One host route, `/echo`, answers the request's `X-Test-Tenant` header and the redirect prefix parameter.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $bundleConfig `nowo_short_link` configuration
     * @param string|null $databaseUrl DBAL URL; null = a SQLite file
     * @param (Closure(ContainerConfigurator, string): void)|null $configure host configuration (Doctrine, security, services)
     * @param bool $routingControllersOnly REQ-SF-004 rule 7: the routing is only Symfony's default `routing.controllers`
     *                                     import (no bundle route import)
     * @param string|null $projectDir host project directory (templates/bundles overrides); null = the bundle checkout
     * @param bool $instanceSettings registers InstanceSettingsBundle and its settings page (REQ-RUNTIME-004)
     */
    public function __construct(
        private readonly string $id,
        private readonly array $bundleConfig = [],
        private readonly ?string $databaseUrl = null,
        private readonly ?Closure $configure = null,
        private readonly bool $security = false,
        private readonly bool $ui = false,
        private readonly bool $routingControllersOnly = false,
        private readonly ?string $projectDir = null,
        private readonly bool $instanceSettings = false,
    ) {
        parent::__construct('test', false);
    }

    /**
     * `NOWO_TEST_DATABASE_URL` (CI matrix: MySQL, MariaDB, PostgreSQL) or a SQLite file.
     */
    public static function defaultDatabaseUrl(): string
    {
        $url = getenv('NOWO_TEST_DATABASE_URL');
        if (is_string($url) && $url !== '') {
            return $url;
        }
        (new Filesystem())->mkdir(self::baseDir());

        return 'sqlite:///' . self::baseDir() . '/functional.sqlite';
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new TwigBundle();
        if ($this->security) {
            yield new SecurityBundle();
        }
        if ($this->ui) {
            yield new TwigExtraBundle();
            yield new NowoUiKitBundle();
            yield new NowoFormKitBundle();
        }
        if ($this->instanceSettings) {
            yield new NowoDoctrineEncryptBundle();
            yield new NowoInstanceSettingsBundle();
        }
        yield new NowoShortLinkBundle();
    }

    public function getProjectDir(): string
    {
        return $this->projectDir ?? dirname(__DIR__, 3);
    }

    public function getCacheDir(): string
    {
        return self::baseDir() . '/' . $this->id . '/cache';
    }

    public function getLogDir(): string
    {
        return self::baseDir() . '/' . $this->id . '/log';
    }

    public static function baseDir(): string
    {
        return sys_get_temp_dir() . '/nowo-short-link-tests';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test'                  => true,
            'secret'                => 'S1-' . $this->id,
            'http_method_override'  => false,
            'handle_all_throwables' => true,
            'php_errors'            => ['log' => true],
            'router'                => ['utf8' => true, 'default_uri' => 'https://links.example'],
            'translator'            => ['default_path' => '%kernel.project_dir%/tests/Fixtures/translations', 'fallbacks' => ['en']],
            'cache'                 => ['app' => 'cache.adapter.array'],
        ]);
        $container->extension('twig', ['strict_variables' => true]);
        if ($this->ui) {
            $container->extension('framework', [
                'csrf_protection' => true,
                'form'            => ['enabled' => true],
                'session'         => ['storage_factory_id' => 'session.storage.factory.mock_file'],
                'assets'          => ['enabled' => true],
            ]);
        }
        if ($this->instanceSettings) {
            $container->extension('nowo_doctrine_encrypt', [
                'default_profile'      => 'default',
                'secret_permissions'   => ['enabled' => false],
                'generate_missing_key' => true,
                'profiles'             => ['default' => ['encryptor_class' => 'Halite', 'secret_directory_path' => self::baseDir() . '/' . $this->id . '/keys']],
            ]);
        }
        $url = $this->databaseUrl ?? self::defaultDatabaseUrl();
        if ($this->configure instanceof Closure) {
            ($this->configure)($container, $url);
        } else {
            $container->extension('doctrine', ['dbal' => ['url' => $url], 'orm' => []]);
            // Symfony 8.2 enables the lock component by default; only the standard host has it (Host::configure).
            $container->extension('framework', ['lock' => false]);
        }
        $container->extension('nowo_short_link', $this->bundleConfig);
        $container->services()->set('logger', NullLogger::class);
        $container->services()
            ->set(EchoController::class)
            ->arg('$redirectPrefix', '%nowo_short_link.redirect_path_prefix%')
            ->public()
            ->tag('controller.service_arguments');
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        if ($this->routingControllersOnly) {
            $routes->import('routing.controllers');

            return;
        }
        $routes->add('echo', '/echo')->controller(EchoController::class)->methods(['GET']);
        $routes->import(dirname(__DIR__, 3) . '/src/Resources/config/routes/redirect.php');
        $routes->import(dirname(__DIR__, 3) . '/src/Resources/config/routes/ui.php')->prefix('/t/{workspace}');
        if ($this->instanceSettings) {
            $routes->import('.', 'nowo_instance_settings');
        }
    }
}
