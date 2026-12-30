<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Tests\Integration\Database;

use Closure;
use Nowo\ShortLinkBundle\Domain\Model\TenantKey;
use Nowo\ShortLinkBundle\Settings\ClickRetention;
use Nowo\ShortLinkBundle\Settings\ShortLinkConfig;
use Nowo\ShortLinkBundle\Settings\ShortLinkConfigProviderInterface;
use Nowo\ShortLinkBundle\Tests\Fixtures\MutableShortLinkConfigProvider;
use Nowo\ShortLinkBundle\Tests\Integration\Kernel\Host;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserProviderInterface;

use function array_replace_recursive;
use function assert;
use function explode;
use function trim;

/**
 * Management UI on the standard host: single tenant `default`, roles through SecurityBundle (`ROLE_SL_VIEW` views,
 * `ROLE_ADMIN` manages), plan limit from `quota.default_limit`.
 */
final class UiStandardHostTest extends UiTestCase
{
    private const ADMIN_ROLES = ['ROLE_ADMIN', 'ROLE_SL_VIEW'];

    /** Whether the host application serves the runtime settings with its own provider. */
    private bool $hostSettings = false;

    /** Whether the UiKit theme prints Cancel before the primary button. */
    private bool $cancelFirst = false;

    protected function setUp(): void
    {
        $this->tenant      = TenantKey::default();
        $this->otherTenant = TenantKey::fromString('other');
    }

    /**
     * REQ-RUNTIME-004: a host application aliases the settings port to its own provider; a value changed there applies to
     * the next request of the same kernel, without a rebuild.
     */
    public function testRuntimeSettingsOfTheHostApplicationApplyToTheNextRequest(): void
    {
        $this->hostSettings = true;
        $this->boot(['quota' => ['default_limit' => 1], 'ui' => ['page_size' => 100]]);
        $settings = $this->container()->get(MutableShortLinkConfigProvider::class);
        self::assertInstanceOf(MutableShortLinkConfigProvider::class, $settings);
        $link = $this->create('https://example.com/0');
        for ($i = 1; $i < 12; ++$i) {
            $this->create('https://example.com/' . $i);
        }

        $settings->config = new ShortLinkConfig(new ClickRetention('P90D'), 12, pageSize: 10, statsDefaultDays: 7, csvMaxDays: 3);
        self::assertCount(10, $this->client->request('GET', self::BASE)->filter('tbody tr'));
        self::assertCount(1, $this->client->request('GET', self::BASE . '/new')->filter('[data-testid="short-link-quota-full"]'));
        $this->client->request('GET', self::BASE . '/' . $link->id->value . '/stats');
        self::assertStringContainsString('From 2026-11-06 to 2026-11-12', $this->html());
        $csv = self::BASE . '/' . $link->id->value . '/stats.csv?dimension=daily&from=2026-10-01&to=2026-11-12';
        self::assertCount(3, $this->section(explode("\n", trim($this->csv($csv))), 'day'));

        $settings->config = new ShortLinkConfig(new ClickRetention('P90D'), 13, pageSize: 20, statsDefaultDays: 1, csvMaxDays: 5);
        self::assertCount(12, $this->client->request('GET', self::BASE)->filter('tbody tr'));
        self::assertCount(1, $this->client->request('GET', self::BASE . '/new')->filter('form[name="short_link"]'));
        $this->client->request('GET', self::BASE . '/' . $link->id->value . '/stats');
        self::assertStringContainsString('From 2026-11-12 to 2026-11-12', $this->html());
        self::assertCount(5, $this->section(explode("\n", trim($this->csv($csv))), 'day'));
    }

    public function testTheDialogButtonsFollowTheOrderOfTheTheme(): void
    {
        $order = function (): array {
            $this->boot();

            return $this->client->request('GET', self::BASE . '/new', [], [], self::DIALOG)->filter('[data-nowo-ui-dialog-actions] button')->extract(['type']);
        };
        self::assertSame(['submit', 'button'], $order());
        $this->cancelFirst = true;
        self::assertSame(['button', 'submit'], $order());
    }

    protected function host(): Host
    {
        return Host::standard();
    }

    /**
     * @param array<string, mixed> $config
     */
    protected function boot(array $config = []): void
    {
        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive(['access' => ['view_role' => 'ROLE_SL_VIEW', 'manage_role' => 'ROLE_ADMIN'], 'quota' => ['default_limit' => null]], $config);
        parent::boot($merged);
    }

    protected function hostConfigure(): Closure
    {
        $configure    = parent::hostConfigure();
        $hostSettings = $this->hostSettings;
        $cancelFirst  = $this->cancelFirst;

        return static function (ContainerConfigurator $container, string $url) use ($configure, $hostSettings, $cancelFirst): void {
            $configure($container, $url);
            if ($cancelFirst) {
                $container->extension('nowo_ui_kit', ['theme' => ['form_actions_order' => 'cancel_first']]);
            }
            if ($hostSettings) {
                $container->services()->set(MutableShortLinkConfigProvider::class)->public()->alias(ShortLinkConfigProviderInterface::class, MutableShortLinkConfigProvider::class)->public();
            }
            $container->extension('security', [
                'providers' => ['users' => ['memory' => ['users' => [
                    'ui-viewer'  => ['roles' => ['ROLE_SL_VIEW']],
                    'ui-manager' => ['roles' => self::ADMIN_ROLES],
                ]]]],
            ]);
        };
    }

    protected function grant(?TenantKey $tenant, bool $manage = true): void
    {
        $this->client->getCookieJar()->clear();
        if (!$tenant instanceof TenantKey) {
            return;
        }
        // The user of the provider itself (its generated password), so the firewall's refresh keeps the token.
        $users = $this->client->getContainer()->get('security.user.provider.concrete.users');
        assert($users instanceof UserProviderInterface);
        $this->client->loginUser($users->loadUserByIdentifier($manage ? 'ui-manager' : 'ui-viewer'), 'main');
    }

    protected function grantOutsideRequest(TenantKey $tenant): void
    {
        $services = $this->container()->get('test.service_container');
        assert($services instanceof ContainerInterface);
        $tokens = $services->get('security.token_storage');
        assert($tokens instanceof TokenStorageInterface);
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('ui-manager', null, self::ADMIN_ROLES), 'main', self::ADMIN_ROLES));
    }

    protected function setLimit(int $limit): void
    {
        $this->boot(['quota' => ['default_limit' => $limit]]);
    }
}
