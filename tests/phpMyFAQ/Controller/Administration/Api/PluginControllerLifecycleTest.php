<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Configuration;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Plugin\PluginFixtures;
use phpMyFAQ\Plugin\PluginIntegrity;
use phpMyFAQ\Plugin\PluginLifecycleManager;
use phpMyFAQ\Plugin\PluginManager;
use phpMyFAQ\Plugin\PluginRepository;
use phpMyFAQ\Plugin\PluginRootPath;
use phpMyFAQ\Plugin\PluginSettings;
use phpMyFAQ\Plugin\PluginState;
use phpMyFAQ\Plugin\PluginTransition;
use phpMyFAQ\Plugin\SqliteDatabaseType;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The admin API with the real lifecycle manager: every transition changes faqplugins as the
 * answer says.
 */
#[AllowMockObjectsWithoutExpectations]
#[CoversClass(PluginController::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginControllerLifecycleTest extends TestCase
{
    use PluginFixtures;
    use SqliteDatabaseType;
    use TestDatabaseTrait;

    private const string PAGE = 'plugin-management';

    private Configuration $configuration;

    private PluginRepository $repository;

    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();

        Token::resetInstanceForTests();
        Strings::init();
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $this->configuration = $this->createTestConfiguration();
        $this->repository = new PluginRepository($this->configuration);
        $this->session = new Session(new MockArraySessionStorage());
    }

    protected function tearDown(): void
    {
        Token::resetInstanceForTests();
        unset($_COOKIE['pmf-csrf-token-' . substr(md5(self::PAGE), 0, 10)]);

        parent::tearDown();
    }

    public function testAPluginIsInstalledActivatedDeactivatedAndUninstalledThroughTheApi(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName('Admin'));
        $name = $manifest->name;

        $this->assertTransition('install', $name, Response::HTTP_OK);
        self::assertSame(PluginState::Installed, $this->repository->find($name)?->state);

        $this->assertTransition('activate', $name, Response::HTTP_OK);
        self::assertSame(PluginState::Active, $this->repository->find($name)?->state);

        $this->assertTransition('deactivate', $name, Response::HTTP_OK);
        $deactivated = $this->repository->find($name);
        self::assertSame(PluginState::Deactivated, $deactivated?->state);
        self::assertSame('Deactivated by an administrator.', $deactivated?->deactivationReason);

        $this->assertTransition('uninstall', $name, Response::HTTP_OK);
        self::assertNull($this->repository->find($name));
        self::assertDirectoryDoesNotExist($manifest->directory);
    }

    public function testActivatingAPluginWhoseFilesChangedIsRefusedAndKeepsItsState(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName('Changed'));
        $this->assertTransition('install', $manifest->name, Response::HTTP_OK);
        file_put_contents($manifest->entryFile(), "\n// changed after the installation\n", FILE_APPEND);

        $payload = $this->assertTransition('activate', $manifest->name, Response::HTTP_CONFLICT);

        self::assertSame('The plugin files do not match the hashes in plugin.json.', $payload['error']);
        self::assertArrayNotHasKey('state', $payload);
        self::assertSame(PluginState::Installed, $this->repository->find($manifest->name)?->state);
    }

    public function testAForgedTokenLeavesTheRowAsItIs(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName('Kept'));
        $this->assertTransition('install', $manifest->name, Response::HTTP_OK);
        $this->assertTransition('activate', $manifest->name, Response::HTTP_OK);
        $before = $this->repository->find($manifest->name);

        $response = $this->transition($this->controller(), 
            new Request([], [], [], [], [], [], json_encode([
                'name' => $manifest->name,
                'csrf' => 'forged',
            ], JSON_THROW_ON_ERROR)),
            'deactivate',
        );

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertEquals($before, $this->repository->find($manifest->name));
    }

    /**
     * @return array<string, mixed>
     */
    private function assertTransition(string $transition, string $name, int $status): array
    {
        $response = $this->transition($this->controller(), 
            new Request([], [], [], [], [], [], json_encode([
                'name' => $name,
                'csrf' => $this->validToken(),
            ], JSON_THROW_ON_ERROR)),
            $transition,
        );
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($status, $response->getStatusCode(), $transition . ': ' . json_encode($payload));

        return $payload;
    }

    private function transition(PluginController $controller, Request $request, string $transition): JsonResponse
    {
        return match (PluginTransition::from($transition)->permission()) {
            PermissionType::PLUGIN_INSTALL => $controller->install($request, $transition),
            PermissionType::PLUGIN_ACTIVATE => $controller->activate($request, $transition),
            default => $controller->uninstall($request, $transition),
        };
    }

    private function controller(): PluginController
    {
        $controller = new PluginController(
            PluginLifecycleManager::forConfiguration($this->configuration, new PluginIntegrity(), $this->pluginRoot),
            $this->createStub(PluginManager::class),
            new PluginSettings($this->configuration),
            $this->repository,
            new PluginRootPath($this->pluginRoot),
        );
        $controller->setContainer($this->container());

        return $controller;
    }

    private function container(): ContainerInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('isSuperAdmin')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);

        $adminLog = $this->createStub(AdminLog::class);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(fn(string $id): ?object => match ($id) {
                'phpmyfaq.configuration' => $this->configuration,
                'phpmyfaq.user.current_user' => $currentUser,
                'session' => $this->session,
                'phpmyfaq.admin.admin-log' => $adminLog,
                default => null,
            });

        return $container;
    }

    private function validToken(): string
    {
        Token::resetInstanceForTests();
        $token = Token::getInstance($this->session)->getTokenString(self::PAGE);
        $_COOKIE['pmf-csrf-token-' . substr(md5(self::PAGE), 0, 10)] = $token;

        return $token;
    }
}
