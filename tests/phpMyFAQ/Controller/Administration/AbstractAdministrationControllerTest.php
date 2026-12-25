<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Administration\AdminMenuBuilder;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Kernel;
use phpMyFAQ\Plugin\AdminNavigationEntry;
use phpMyFAQ\Plugin\PluginCapability;
use phpMyFAQ\Plugin\PluginManager;
use phpMyFAQ\Plugin\PluginPermission;
use phpMyFAQ\Plugin\PluginRegistrationsTestTrait;
use phpMyFAQ\Plugin\PluginRegistrations;
use phpMyFAQ\Security\Attribute\IsGranted;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\System;
use phpMyFAQ\Translation;
use phpMyFAQ\Twig\TwigWrapper;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(AbstractAdministrationController::class)]
#[UsesNamespace('phpMyFAQ')]
final class AbstractAdministrationControllerTest extends TestCase
{
    use PluginRegistrationsTestTrait;

    private Configuration $configuration;
    private Sqlite3 $dbHandle;
    private string $databasePath;
    private ?Configuration $previousConfiguration = null;

    /** @var array<string, string> the permission each menu entry was requested with, by route */
    private array $menuPermissions = [];

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        Strings::init();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $configurationReflection = new \ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $this->previousConfiguration = $configurationProperty->getValue();
        $configurationProperty->setValue(null, null);

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-abstract-controller-');
        self::assertNotFalse($databasePath);
        self::assertTrue(copy(PMF_TEST_DIR . '/test.db', $databasePath));
        $this->databasePath = $databasePath;

        $this->dbHandle = new Sqlite3();
        $this->dbHandle->connect($this->databasePath, '', '');
        $this->configuration = new Configuration($this->dbHandle);

        $databaseReflection = new \ReflectionClass(Database::class);
        $databaseDriverProperty = $databaseReflection->getProperty('databaseDriver');
        $databaseDriverProperty->setValue(null, $this->dbHandle);
        $dbTypeProperty = $databaseReflection->getProperty('dbType');
        $dbTypeProperty->setValue(null, 'sqlite3');
        Database::setTablePrefix('');

        $language = new Language($this->configuration, new Session(new MockArraySessionStorage()));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);
    }

    protected function tearDown(): void
    {
        Token::resetInstanceForTests();

        $configurationReflection = new \ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $configurationProperty->setValue(null, $this->previousConfiguration);

        $this->dbHandle->close();
        $databaseReflection = new \ReflectionClass(Database::class);
        $databaseDriverProperty = $databaseReflection->getProperty('databaseDriver');
        $databaseDriverProperty->setValue(null, null);
        $dbTypeProperty = $databaseReflection->getProperty('dbType');
        $dbTypeProperty->setValue(null, '');
        @unlink($this->databasePath);

        parent::tearDown();
    }

    public function testSetContainerInitializesAdminLog(): void
    {
        $adminLog = $this->createStub(AdminLog::class);
        $controller = new AbstractAdministrationControllerTestStub();

        $controller->setContainer($this->createControllerContainer($adminLog));

        self::assertSame($adminLog, $controller->getAdminLogInstance());
    }

    public function testSetContainerThrowsWhenAdminLogServiceIsMissing(): void
    {
        $controller = new AbstractAdministrationControllerTestStub();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('AdminLog service not found in container.');
        $controller->setContainer($this->createContainerWithoutService('phpmyfaq.admin.admin-log'));
    }

    /**
     * @throws \Exception
     */
    public function testHeaderThrowsWhenAdminMenuBuilderServiceIsMissing(): void
    {
        $controller = new AbstractAdministrationControllerTestStub();
        $controller->setContainer($this->createContainerWithoutService('phpmyfaq.admin.helper'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('AdminMenuBuilder service not found in container.');
        $controller->fetchHeader(new Request(attributes: ['_route' => 'admin.group']));
    }

    /**
     * @throws \Exception
     */
    public function testHeaderBuildsMenuFlagsAndSharedTemplateData(): void
    {
        $controller = new AbstractAdministrationControllerTestStub();
        $controller->setContainer($this->createControllerContainer(configurationValues: [
            'security.permLevel' => 'medium',
            'upgrade.onlineUpdateEnabled' => true,
            'search.enableElasticsearch' => true,
            'search.enableOpenSearch' => true,
            'main.enableGravatarSupport' => false,
            'security.enableAdminSessionTimeoutCounter' => true,
            'seo.metaTagsAdmin' => 'noindex, nofollow',
        ], ldapActive: true));

        $header = $controller->fetchHeader(new Request(attributes: ['_route' => 'admin.group']));

        self::assertSame('noindex, nofollow', $header['metaRobots']);
        self::assertSame($this->configuration->getDefaultUrl() . 'admin/', $header['baseHref']);
        self::assertSame('Admin User', $header['userName']);
        self::assertTrue($header['userPage']);
        self::assertFalse($header['contentPage']);
        self::assertTrue($header['userHasAccessPermission']);
        self::assertTrue($header['isSessionTimeoutCounterEnabled']);
        self::assertSame(['plugin.css'], $header['pluginStylesheets']);
        self::assertSame(['plugin.js'], $header['pluginScripts']);
        self::assertStringContainsString('[group]', $header['secondLevelEntries']['user']);
        self::assertStringContainsString('[update]', $header['secondLevelEntries']['config']);
        self::assertStringContainsString('[elasticsearch]', $header['secondLevelEntries']['config']);
        self::assertStringContainsString('[opensearch]', $header['secondLevelEntries']['config']);
        self::assertStringContainsString('[ldap]', $header['secondLevelEntries']['config']);
    }

    /**
     * @return array{Kernel, \Closure}
     */
    private function pluginNavigation(string $labelKey = 'plugin.demo-plugin.menu'): array
    {
        $registration = new PluginRegistrations(
            manifest: $this->manifest('DemoPlugin', PluginCapability::AdminNavigation),
            permissions: [new PluginPermission('demo-plugin', 'manage')],
            controllerDirectories: ['admin' => [sys_get_temp_dir()]],
            adminNavigation: [
                new AdminNavigationEntry($labelKey, 'plugin.demo-plugin.settings', new PluginPermission(
                    'demo-plugin',
                    'manage',
                )),
            ],
        );
        $routes = new RouteCollection();
        $routes->add('plugin.demo-plugin.settings', new Route('/plugins/demo-plugin/settings', [
            '_controller' => PluginMenuFixtureController::class . '::manage',
        ]));
        $kernel = $this->createStub(Kernel::class);
        $kernel->method('getRoutes')->willReturn($routes);

        return [$kernel, static fn(): array => ['DemoPlugin' => $registration]];
    }

    private function registerDemoPluginLabel(): void
    {
        $directory = sys_get_temp_dir() . '/pmf-admin-nav-' . bin2hex(random_bytes(6)) . '/DemoPlugin';
        mkdir($directory, 0o777, true);
        // A language file is loaded by its real path only; the temporary directory may be a symbolic link.
        $directory = (string) realpath($directory);
        file_put_contents($directory . '/language_en.php', "<?php\n\$PMF_LANG['menu'] = 'Demo';\n");
        Translation::getInstance()->registerPluginTranslations(
            'demo-plugin',
            $directory,
            \phpMyFAQ\Plugin\ListedPluginManifest::of($directory),
        );
        unlink($directory . '/language_en.php');
        rmdir($directory);
        rmdir(dirname($directory));
    }

    /**
     * @throws \Exception
     */
    public function testHeaderShowsThePluginEntriesInTheirOwnSection(): void
    {
        $this->registerDemoPluginLabel();
        [$kernel, $registrations] = $this->pluginNavigation();
        $controller = new AbstractAdministrationControllerTestStub();
        $controller->setContainer($this->createControllerContainer(kernel: $kernel, registrations: $registrations));

        $header = $controller->fetchHeader(new Request(attributes: ['_route' => 'plugin.demo-plugin.settings']));

        self::assertSame('[plugins/demo-plugin/settings]', $header['secondLevelEntries']['plugins']);
        self::assertSame(
            'plugin.demo-plugin.manage',
            $this->menuPermissions['plugins/demo-plugin/settings'],
        );
        self::assertSame('Plugins', $header['menuPlugins']);
        self::assertTrue($header['pluginPage']);
        self::assertStringNotContainsString('demo-plugin', $header['secondLevelEntries']['config']);
    }

    /**
     * @throws \Exception
     */
    public function testHeaderHasNoPluginSectionWithoutPluginsOrAKernel(): void
    {
        [$kernel] = $this->pluginNavigation();
        $controller = new AbstractAdministrationControllerTestStub();

        $controller->setContainer($this->createControllerContainer(kernel: $kernel));
        $withoutPlugins = $controller->fetchHeader(new Request(attributes: ['_route' => 'admin.dashboard']));

        $controller->setContainer($this->createControllerContainer(registrations: $this->pluginNavigation()[1]));
        $withoutKernel = $controller->fetchHeader(new Request(attributes: ['_route' => 'admin.dashboard']));

        self::assertSame('', $withoutPlugins['secondLevelEntries']['plugins']);
        self::assertSame('', $withoutKernel['secondLevelEntries']['plugins']);
        self::assertFalse($withoutPlugins['pluginPage']);
    }

    /**
     * @throws \Exception
     */
    public function testHeaderSurvivesAPluginRegistryThatThrows(): void
    {
        [$kernel] = $this->pluginNavigation();
        $controller = new AbstractAdministrationControllerTestStub();
        $controller->setContainer($this->createControllerContainer(
            kernel: $kernel,
            registrations: static fn(): array => throw new \RuntimeException('registry unreadable'),
        ));

        $header = $controller->fetchHeader(new Request(attributes: ['_route' => 'admin.dashboard']));

        self::assertSame('', $header['secondLevelEntries']['plugins']);
    }

    /**
     * @throws \Exception
     */
    public function testHeaderSurvivesAKernelThatThrows(): void
    {
        $this->registerDemoPluginLabel();
        $kernel = $this->createStub(Kernel::class);
        $kernel->method('getRoutes')->willThrowException(new \LogicException('no routes'));
        $controller = new AbstractAdministrationControllerTestStub();
        $controller->setContainer($this->createControllerContainer(
            kernel: $kernel,
            registrations: $this->pluginNavigation()[1],
        ));

        $header = $controller->fetchHeader(new Request(attributes: ['_route' => 'admin.dashboard']));

        self::assertSame('', $header['secondLevelEntries']['plugins']);
    }

    /**
     * @throws \Exception
     */
    public function testHeaderOmitsTheOnlineUpdateEntryOnATenantInstance(): void
    {
        $controller = new AbstractAdministrationControllerTestStub();
        $controller->setContainer($this->createControllerContainer(configurationValues: [
            'upgrade.onlineUpdateEnabled' => true,
        ], isMasterInstance: false));

        $header = $controller->fetchHeader(new Request(attributes: ['_route' => 'admin.group']));

        self::assertStringNotContainsString('[update]', $header['secondLevelEntries']['config']);
        self::assertStringContainsString('[plugins]', $header['secondLevelEntries']['config']);
    }

    /**
     * @throws \Exception
     */
    public function testHeaderForcesTheConfiguredLayoutMode(): void
    {
        $controller = new AbstractAdministrationControllerTestStub();
        $controller->setContainer($this->createControllerContainer(configurationValues: [
            'layout.defaultLayoutMode' => 'auto',
            'layout.allowUserLayoutMode' => 'true',
            'layout.forceLayoutMode' => 'dark',
        ]));

        $header = $controller->fetchHeader(new Request(attributes: ['_route' => 'admin.dashboard']));

        self::assertSame('auto', $header['defaultLayoutMode']);
        self::assertTrue($header['allowUserLayoutMode']);
        self::assertSame('dark', $header['forcedLayoutMode']);
    }

    /**
     * @throws \Exception
     */
    public function testHeaderDoesNotForceTheLayoutModeByDefault(): void
    {
        $controller = new AbstractAdministrationControllerTestStub();
        $controller->setContainer($this->createControllerContainer(configurationValues: [
            'layout.defaultLayoutMode' => 'auto',
            'layout.allowUserLayoutMode' => 'false',
            'layout.forceLayoutMode' => 'auto',
        ]));

        $header = $controller->fetchHeader(new Request(attributes: ['_route' => 'admin.dashboard']));

        self::assertSame('auto', $header['defaultLayoutMode']);
        self::assertNull($header['forcedLayoutMode']);
    }

    /**
     * @throws \Exception
     */
    public function testHeaderOmitsOptionalEntriesWhenFeaturesAreDisabled(): void
    {
        $controller = new AbstractAdministrationControllerTestStub();
        $controller->setContainer($this->createControllerContainer(configurationValues: [
            'security.permLevel' => 'basic',
            'upgrade.onlineUpdateEnabled' => false,
            'search.enableElasticsearch' => false,
            'search.enableOpenSearch' => false,
            'main.enableGravatarSupport' => false,
        ], ldapActive: false));

        $header = $controller->fetchHeader(new Request(attributes: ['_route' => 'admin.category']));

        self::assertFalse($header['userPage']);
        self::assertTrue($header['contentPage']);
        self::assertStringNotContainsString('[group]', $header['secondLevelEntries']['user']);
        self::assertStringNotContainsString('[update]', $header['secondLevelEntries']['config']);
        self::assertStringNotContainsString('[elasticsearch]', $header['secondLevelEntries']['config']);
        self::assertStringNotContainsString('[opensearch]', $header['secondLevelEntries']['config']);
        self::assertStringNotContainsString('[ldap]', $header['secondLevelEntries']['config']);
        self::assertSame('', $header['gravatarImage']);
    }

    /**
     * @throws \Exception
     */
    public function testHeaderMarksExportsPageAndBuildsGravatarWhenEnabled(): void
    {
        $controller = new AbstractAdministrationControllerTestStub();
        $controller->setContainer($this->createControllerContainer(configurationValues: [
            'main.enableGravatarSupport' => true,
        ]));

        $header = $controller->fetchHeader(new Request(attributes: ['_route' => 'admin.export']));

        self::assertFalse($header['userPage']);
        self::assertFalse($header['contentPage']);
        self::assertFalse($header['statisticsPage']);
        self::assertTrue($header['exportsPage']);
        self::assertFalse($header['backupPage']);
        self::assertFalse($header['configurationPage']);
        self::assertStringContainsString('gravatar.com', $header['gravatarImage']);
    }

    /**
     * @throws \Exception
     */
    public function testHeaderMarksBackupPage(): void
    {
        $controller = new AbstractAdministrationControllerTestStub();
        $controller->setContainer($this->createControllerContainer());

        $header = $controller->fetchHeader(new Request(attributes: ['_route' => 'admin.backup.restore']));

        self::assertFalse($header['userPage']);
        self::assertFalse($header['contentPage']);
        self::assertFalse($header['statisticsPage']);
        self::assertFalse($header['exportsPage']);
        self::assertTrue($header['backupPage']);
        self::assertFalse($header['configurationPage']);
    }

    /**
     * The backup page requires the BACKUP right. The menu entry used to be shown to holders of
     * CONFIGURATION_EDIT instead, who got a 403, and hidden from those who may back up.
     *
     * @throws \Exception
     */
    public function testHeaderGatesTheBackupEntryOnTheBackupRight(): void
    {
        $controller = new AbstractAdministrationControllerTestStub();
        $controller->setContainer($this->createControllerContainer());

        $controller->fetchHeader(new Request(attributes: ['_route' => 'admin.backup']));

        self::assertSame(PermissionType::BACKUP->value, $this->menuPermissions['backup']);
    }

    /**
     * @throws \Exception
     */
    public function testHeaderMarksConfigurationPage(): void
    {
        $controller = new AbstractAdministrationControllerTestStub();
        $controller->setContainer($this->createControllerContainer());

        $header = $controller->fetchHeader(new Request(attributes: ['_route' => 'admin.system']));

        self::assertFalse($header['userPage']);
        self::assertFalse($header['contentPage']);
        self::assertFalse($header['statisticsPage']);
        self::assertFalse($header['exportsPage']);
        self::assertFalse($header['backupPage']);
        self::assertTrue($header['configurationPage']);
    }

    /**
     * Any one of the four plugin rights opens the plugin list, so the entry is requested with the
     * four rights as alternatives ('+' stands for 'or'): no single right and no combination is
     * needed, and the right to edit the configuration is not among them.
     *
     * @throws \Exception
     */
    public function testThePluginListEntryIsOfferedToTheHolderOfAnyPluginRight(): void
    {
        $controller = new AbstractAdministrationControllerTestStub();
        $controller->setContainer($this->createControllerContainer(superAdmin: false));
        $controller->fetchHeader(new Request(attributes: ['_route' => 'admin.system']));

        self::assertArrayHasKey('plugins', $this->menuPermissions);
        $alternatives = explode('+', $this->menuPermissions['plugins']);
        sort($alternatives);
        self::assertSame(
            [
                PermissionType::PLUGIN_ACTIVATE->value,
                PermissionType::PLUGIN_INSTALL->value,
                PermissionType::PLUGIN_SETTINGS->value,
                PermissionType::PLUGIN_UNINSTALL->value,
            ],
            $alternatives,
        );
        self::assertStringNotContainsString('*', $this->menuPermissions['plugins']);
    }

    /**
     * @throws \Exception
     */
    public function testHeaderMarksThePluginSettingsPageAsAConfigurationPage(): void
    {
        $controller = new AbstractAdministrationControllerTestStub();
        $controller->setContainer($this->createControllerContainer());

        $header = $controller->fetchHeader(new Request(attributes: [
            '_route' => 'admin.configuration.plugins.settings',
        ]));

        self::assertTrue($header['configurationPage']);
    }

    public function testFooterReturnsExpectedSharedValues(): void
    {
        $controller = new AbstractAdministrationControllerTestStub();
        $controller->setContainer($this->createControllerContainer());

        $footer = $controller->fetchFooter();

        self::assertSame('en', $footer['currentLanguage']);
        self::assertTrue($footer['isUserLoggedIn']);
        self::assertMatchesRegularExpression('/^\d{4}$/', $footer['currentYear']);
        self::assertNotSame('', $footer['msgPoweredBy']);
        self::assertNotSame('', $footer['documentationUrl']);
    }

    private function createControllerContainer(
        ?AdminLog $adminLog = null,
        array $configurationValues = [],
        bool $ldapActive = false,
        ?Kernel $kernel = null,
        ?\Closure $registrations = null,
        bool $superAdmin = true,
        bool $isMasterInstance = true,
    ): ContainerInterface {
        $this->overrideConfigurationValues($configurationValues);

        $pluginManager = $this->createStub(PluginManager::class);
        $pluginManager->method('getAllPluginStylesheets')->willReturn(['plugin.css']);
        $pluginManager->method('getAllPluginScripts')->willReturn(['plugin.js']);
        $pluginManager->method('registrations')->willReturnCallback($registrations ?? static fn(): array => []);
        $this->forcePluginManager($pluginManager);

        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(static fn(int $userId, mixed $right): bool => (
                $superAdmin || $right === PermissionType::CONFIGURATION_EDIT->value
            ));

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('isSuperAdmin')->willReturn($superAdmin);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser
            ->method('getUserData')
            ->willReturnMap([
                ['display_name', 'Admin User'],
                ['email',        'admin@example.com'],
            ]);

        $session = new Session(new MockArraySessionStorage());
        $adminLog ??= $this->createStub(AdminLog::class);
        $adminHelper = $this->createMock(AdminMenuBuilder::class);
        $adminHelper->method('setUser')->willReturnSelf();
        $adminHelper->method('canAccessContent')->willReturn(true);
        $adminHelper
            ->method('addMenuEntry')
            ->willReturnCallback(function (string $permissionName, string $label, string $route): string {
                $this->menuPermissions[$route] = $permissionName;

                return '[' . $route . ']';
            });

        $system = $this->createStub(System::class);
        $system->method('isMasterInstance')->willReturn($isMasterInstance);

        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn(string $id): bool => (
            $id === 'kernel' && $kernel !== null
        ));
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use (
                $kernel,
                $currentUser,
                $session,
                $adminLog,
                $adminHelper,
                $system,
                $ldapActive,
            ): mixed {
                return match ($id) {
                    'phpmyfaq.configuration' => new class($this->configuration, $ldapActive) extends Configuration {
                        public function __construct(
                            private readonly Configuration $inner,
                            private readonly bool $ldapActive,
                        ) {
                        }

                        public function __call(string $name, array $arguments): mixed
                        {
                            return $this->inner->$name(...$arguments);
                        }

                        public function isLdapActive(): bool
                        {
                            return $this->ldapActive;
                        }

                        public function getTemplateSet(): string
                        {
                            return $this->inner->getTemplateSet();
                        }

                        public function get(string $item): mixed
                        {
                            return $this->inner->get($item);
                        }

                        public function getLanguage(): Language
                        {
                            return $this->inner->getLanguage();
                        }

                        public function getDefaultUrl(): string
                        {
                            return $this->inner->getDefaultUrl();
                        }

                        public function getTitle(): string
                        {
                            return $this->inner->getTitle();
                        }

                        public function getLogger(): \Monolog\Logger
                        {
                            return new \Monolog\Logger('test');
                        }

                        public function getPluginManager(): PluginManager
                        {
                            return $this->inner->getPluginManager();
                        }
                    },
                    'phpmyfaq.user.current_user' => $currentUser,
                    'session' => $session,
                    'phpmyfaq.admin.admin-log' => $adminLog,
                    'phpmyfaq.admin.helper' => $adminHelper,
                    'phpmyfaq.system' => $system,
                    'kernel' => $kernel,
                    default => null,
                };
            });

        return $container;
    }

    /**
     * @throws \Exception
     */
    private function createContainerWithoutService(string $missingServiceId): ContainerInterface
    {
        $inner = $this->createControllerContainer();

        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturnCallback(static fn(string $id): mixed => $id === $missingServiceId
            ? null
            : $inner->get($id));

        return $container;
    }

    private function overrideConfigurationValues(array $configurationValues): void
    {
        $this->configuration->getAll();

        $reflection = new \ReflectionClass(Configuration::class);
        $property = $reflection->getProperty('config');
        $config = $property->getValue($this->configuration);

        foreach ($configurationValues as $key => $value) {
            $config[$key] = $value;
        }

        $property->setValue($this->configuration, $config);
    }

    private function forcePluginManager(PluginManager $pluginManager): void
    {
        $reflection = new \ReflectionClass(Configuration::class);
        $property = $reflection->getProperty('config');
        $config = $property->getValue($this->configuration);
        $config['core.pluginManager'] = $pluginManager;
        $property->setValue($this->configuration, $config);
    }
}

final class AbstractAdministrationControllerTestStub extends AbstractAdministrationController
{
    public function __construct()
    {
    }

    public function getAdminLogInstance(): ?AdminLog
    {
        return $this->adminLog;
    }

    /**
     * @return string[]
     * @throws \Exception
     */
    public function fetchHeader(Request $request): array
    {
        return $this->getHeader($request);
    }

    /**
     * @return string[]
     */
    public function fetchFooter(): array
    {
        return $this->getFooter();
    }
}

final class PluginMenuFixtureController
{
    #[IsGranted(new PluginPermission('demo-plugin', 'manage'))]
    public function manage(): Response
    {
        return new Response('manage');
    }
}
