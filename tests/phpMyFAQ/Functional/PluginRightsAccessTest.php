<?php

declare(strict_types=1);

namespace phpMyFAQ\Functional;

use phpMyFAQ\Configuration;
use phpMyFAQ\Container\ContainerRegistry;
use phpMyFAQ\Controller\Administration\Api\PluginController as PluginApiController;
use phpMyFAQ\Controller\Administration\PluginController;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use Symfony\Component\HttpFoundation\Response;

/**
 * The four plugin rights through the real access control of the Kernel: for every route of the
 * plugin management, a user who holds exactly the right of the route is let through, a user who holds
 * only one of the other plugin rights, or none, is refused with 403, and a guest is not served.
 */
#[CoversClass(PluginController::class)]
#[CoversClass(PluginApiController::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginRightsAccessTest extends ControllerWebTestCase
{
    private const array JSON = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    /** The label of a user who holds no plugin right at all */
    private const string NOBODY = 'nobody';

    /** The label of a user who holds the right to edit the configuration, which opened the plugins page once */
    private const string CONFIGURATION_EDITOR = 'configuration-editor';

    /**
     * The routes of the administration: the right each needs and the status a user who is let through gets.
     * The list is opened by every plugin right; the settings page of a plugin that does not exist answers 404
     * only after the access control let the request through.
     *
     * @return iterable<string, array{string, list<PermissionType>, int}>
     */
    public static function pageProvider(): iterable
    {
        yield 'plugin list' => [
            '/plugins',
            [
                PermissionType::PLUGIN_INSTALL,
                PermissionType::PLUGIN_ACTIVATE,
                PermissionType::PLUGIN_UNINSTALL,
                PermissionType::PLUGIN_SETTINGS,
            ],
            Response::HTTP_OK,
        ];
        yield 'plugin settings page' => [
            '/plugin-settings/NoSuchPlugin',
            [PermissionType::PLUGIN_SETTINGS],
            Response::HTTP_NOT_FOUND,
        ];
    }

    /**
     * The routes of the admin API: every transition has the right of its route.
     *
     * @return iterable<string, array{string, PermissionType}>
     */
    public static function apiRouteProvider(): iterable
    {
        yield 'install' => ['/plugin/install', PermissionType::PLUGIN_INSTALL];
        yield 'update' => ['/plugin/update', PermissionType::PLUGIN_INSTALL];
        yield 'activate' => ['/plugin/activate', PermissionType::PLUGIN_ACTIVATE];
        yield 'deactivate' => ['/plugin/deactivate', PermissionType::PLUGIN_ACTIVATE];
        yield 'uninstall' => ['/plugin/uninstall', PermissionType::PLUGIN_UNINSTALL];
        yield 'save settings' => ['/plugin/settings', PermissionType::PLUGIN_SETTINGS];
    }

    /**
     * @param list<PermissionType> $opens the rights that open the page
     */
    #[DataProvider('pageProvider')]
    public function testAPageIsServedToTheHoldersOfItsRightsOnly(string $uri, array $opens, int $served): void
    {
        $users = $this->createUsers($this->getConfiguration('admin'));

        foreach ($users as $label => $userId) {
            $holds = PermissionType::tryFrom($label);
            $expected = $holds instanceof PermissionType && in_array($holds, $opens, true)
                ? $served
                : Response::HTTP_FORBIDDEN;

            self::assertSame(
                $expected,
                $this->requestAs($userId, 'GET', $uri)->getStatusCode(),
                sprintf('GET %s as the user holding "%s"', $uri, $label),
            );
        }
    }

    #[DataProvider('pageProvider')]
    public function testASuperAdminHoldsEveryRight(string $uri, array $opens, int $served): void
    {
        // The rights are not even created in this database: a super admin needs no row for them
        self::assertSame($served, $this->requestAdmin('GET', $uri)->getStatusCode(), $uri);
    }

    #[DataProvider('pageProvider')]
    public function testAGuestIsNotServedAPage(string $uri, array $opens, int $served): void
    {
        $response = $this->requestAdminGuest('GET', $uri);

        self::assertNotSame($served, $response->getStatusCode(), $uri);
        self::assertTrue(
            $response->isRedirect() || in_array($response->getStatusCode(), [401, 403], true),
            sprintf('GET %s as a guest answered %d', $uri, $response->getStatusCode()),
        );
    }

    #[DataProvider('apiRouteProvider')]
    public function testATransitionOrSettingsRouteIsOpenedByItsRightOnly(string $uri, PermissionType $needs): void
    {
        $users = $this->createUsers($this->getConfiguration('admin-api'));

        foreach ($users as $label => $userId) {
            $response = $this->requestAs($userId, 'POST', $uri, 'admin-api', '{}');
            $context = sprintf('POST %s as the user holding "%s"', $uri, $label);

            if ($label === $needs->value) {
                // Let through: the request is then refused for its missing CSRF token, which is no 403
                self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode(), $context);
                self::assertSame(['error' => 'You are not authorized.'], $this->json($response), $context);

                continue;
            }

            self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), $context);
        }
    }

    #[DataProvider('apiRouteProvider')]
    public function testASuperAdminMayCallEveryApiRoute(string $uri, PermissionType $needs): void
    {
        // The rights are not even created in this database: a super admin needs no row for them
        $response = $this->requestAs(1, 'POST', $uri, 'admin-api', '{}');

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode(), $uri);
        self::assertSame(['error' => 'You are not authorized.'], $this->json($response), $uri);
    }

    #[DataProvider('apiRouteProvider')]
    public function testAGuestIsNotServedAnApiRoute(string $uri, PermissionType $needs): void
    {
        $response = $this->requestAdminApi('POST', $uri, server: self::JSON);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode(), $uri);
        self::assertNotSame(['error' => 'You are not authorized.'], $this->json($response), $uri);
    }

    /**
     * No route accepts another transition, whoever asks: the router answers 404 before any access
     * control or lifecycle code runs.
     */
    public function testAnUnknownTransitionHasNoRouteForAnyUser(): void
    {
        $users = $this->createUsers($this->getConfiguration('admin-api'));
        $users['super admin'] = 1;

        foreach ($users as $label => $userId) {
            $response = $this->requestAs($userId, 'POST', '/plugin/explode', 'admin-api', '{}');

            self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode(), $label);
        }
    }

    public function testThePluginsEntryOfTheMenuIsShownForAnyPluginRightOnly(): void
    {
        $users = $this->createUsers($this->getConfiguration('admin'));

        foreach ($users as $label => $userId) {
            $response = $this->requestAs($userId, 'GET', '/');

            self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $label);
            $content = (string) $response->getContent();
            if (PermissionType::tryFrom($label) instanceof PermissionType) {
                self::assertStringContainsString('href="./plugins"', $content, $label);

                continue;
            }

            self::assertStringNotContainsString('href="./plugins"', $content, $label);
        }

        self::assertStringContainsString('href="./plugins"', (string) $this->requestAs(1, 'GET', '/')->getContent());
    }

    /**
     * A request of the given user on a new Kernel: the current user is a service of the container and
     * a container that served another user before would still hold that user.
     */
    private function requestAs(
        int $userId,
        string $method,
        string $uri,
        string $context = 'admin',
        ?string $content = null,
    ): Response {
        ContainerRegistry::reset();
        static::$kernel = new PhpMyFaqTestKernel($context);
        static::$kernel->boot();
        static::$client = new HttpKernelBrowser(static::$kernel);

        return $this->requestAdminAs(
            $userId,
            $method,
            $uri,
            $context,
            $content === null ? [] : self::JSON,
            $content,
        );
    }

    /**
     * One user per plugin right who holds only that right, one who holds none, and one who holds the
     * right to edit the configuration. The rights do not exist in the database of the tests: they are
     * created as the update or the installer does.
     *
     * @return array<string, int> the user id by the name of the right the user holds, or by its label
     */
    private function createUsers(Configuration $configuration): array
    {
        $permission = new BasicPermission($configuration);
        $holdings = [
            PermissionType::PLUGIN_INSTALL->value => PermissionType::PLUGIN_INSTALL,
            PermissionType::PLUGIN_ACTIVATE->value => PermissionType::PLUGIN_ACTIVATE,
            PermissionType::PLUGIN_UNINSTALL->value => PermissionType::PLUGIN_UNINSTALL,
            PermissionType::PLUGIN_SETTINGS->value => PermissionType::PLUGIN_SETTINGS,
            self::NOBODY => null,
            self::CONFIGURATION_EDITOR => PermissionType::CONFIGURATION_EDIT,
        ];

        $users = [];
        foreach ($holdings as $label => $right) {
            $user = new User($configuration);
            self::assertTrue($user->createUser('plugin-rights-' . $label, 'a-long-enough-password'), $label);
            self::assertTrue($user->setStatus('active'), $label);

            if ($right instanceof PermissionType) {
                $rightId = $permission->getRightId($right->value);
                if ($rightId === 0) {
                    $rightId = $permission->addRight(['name' => $right->value, 'description' => $right->value]);
                }
                self::assertGreaterThan(0, $rightId, $label);
                self::assertTrue($permission->grantUserRight($user->getUserId(), $rightId), $label);
            }

            $users[$label] = $user->getUserId();
        }

        return $users;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
