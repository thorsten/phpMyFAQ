<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Administration\AdminMenuBuilder;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Plugin\PluginCatalogue;
use phpMyFAQ\Plugin\PluginDiscovery;
use phpMyFAQ\Plugin\PluginRepository;
use phpMyFAQ\Plugin\PluginState;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(PluginController::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginControllerTest extends TestCase
{
    private Configuration $configuration;
    private Sqlite3 $dbHandle;
    private string $databasePath;
    private ?Configuration $previousConfiguration = null;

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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-plugin-controller-');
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

    /**
     * @throws \Exception
     */
    public function testIndexListsEveryPluginWithItsStatus(): void
    {
        $pluginRoot = sys_get_temp_dir() . '/pmf-plugin-controller-' . bin2hex(random_bytes(6));
        mkdir($pluginRoot . '/ExamplePlugin', 0o777, true);
        mkdir($pluginRoot . '/HelloWorld', 0o777, true);
        file_put_contents($pluginRoot . '/ExamplePlugin/plugin.json', json_encode([
            'name' => 'ExamplePlugin',
            'version' => '1.4.0',
            'description' => 'Shows <b>examples</b>',
            'author' => 'Example Team',
            'phpmyfaq' => '>=4.3',
            'entry' => 'phpMyFAQ\\Plugin\\ExamplePlugin\\ExamplePlugin',
        ], JSON_THROW_ON_ERROR));
        $repository = new PluginRepository($this->configuration);
        $repository->add('ExamplePlugin', '1.4.0', str_repeat('a', 64));
        $repository->changeState('ExamplePlugin', PluginState::Deactivated, 'Requires phpMyFAQ >=9.0');

        try {
            $controller = new PluginController(new PluginCatalogue(new PluginDiscovery($pluginRoot), $repository));
            $controller->setContainer($this->createControllerContainer());

            $request = Request::create('https://localhost/admin/plugins');
            $request->attributes->set('_route', 'admin.configuration.plugins');
            $response = $controller->index($request);
        } finally {
            new \Symfony\Component\Filesystem\Filesystem()->remove($pluginRoot);
        }

        $content = (string) $response->getContent();
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('ExamplePlugin', $content);
        self::assertStringContainsString('1.4.0', $content);
        self::assertStringContainsString('Example Team', $content);
        self::assertStringContainsString('Shows &lt;b&gt;examples&lt;/b&gt;', $content);
        self::assertStringContainsString('Deactivated', $content);
        self::assertStringContainsString('Requires phpMyFAQ &gt;=9.0', $content);
        self::assertStringContainsString('HelloWorld', $content);
        self::assertStringContainsString('Needs migration to plugin API v2', $content);
    }

    /**
     * A registry that cannot be read is reported on the page, not as an error page.
     *
     * @throws \Exception
     */
    public function testIndexReportsAPluginRegistryThatCannotBeRead(): void
    {
        $this->configuration->getDb()->query('DROP TABLE faqplugins');
        $pluginRoot = sys_get_temp_dir() . '/pmf-plugin-controller-' . bin2hex(random_bytes(6));
        mkdir($pluginRoot . '/HelloWorld', 0o777, true);

        try {
            $controller = new PluginController(new PluginCatalogue(
                new PluginDiscovery($pluginRoot),
                new PluginRepository($this->configuration),
            ));
            $controller->setContainer($this->createControllerContainer());

            $request = Request::create('https://localhost/admin/plugins');
            $request->attributes->set('_route', 'admin.configuration.plugins');
            $response = $controller->index($request);
        } finally {
            new \Symfony\Component\Filesystem\Filesystem()->remove($pluginRoot);
        }

        $content = (string) $response->getContent();
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('The list of installed plugins could not be read', $content);
        self::assertStringNotContainsString('HelloWorld', $content);
    }

    private function createControllerContainer(): ContainerInterface
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('isSuperAdmin')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(99);
        $currentUser
            ->method('getUserData')
            ->willReturnMap([
                ['display_name', 'Admin User'],
                ['email',        'admin@example.com'],
            ]);

        $session = new Session(new MockArraySessionStorage());
        $adminLog = $this->createStub(AdminLog::class);
        $adminHelper = $this->createStub(AdminMenuBuilder::class);
        $adminHelper->method('canAccessContent')->willReturn(true);
        $adminHelper->method('addMenuEntry')->willReturn('');
        $adminHelper->method('setUser')->willReturnSelf();

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session, $adminLog, $adminHelper) {
                return match ($id) {
                    'phpmyfaq.configuration' => $this->configuration,
                    'phpmyfaq.user.current_user' => $currentUser,
                    'session' => $session,
                    'phpmyfaq.admin.admin-log' => $adminLog,
                    'phpmyfaq.admin.helper' => $adminHelper,
                    default => null,
                };
            });

        return $container;
    }
}
