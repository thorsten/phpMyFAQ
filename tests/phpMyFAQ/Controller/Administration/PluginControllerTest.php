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
use phpMyFAQ\Plugin\PluginCatalogue;
use phpMyFAQ\Plugin\PluginDiscovery;
use phpMyFAQ\Plugin\PluginFixtures;
use phpMyFAQ\Plugin\PluginManager;
use phpMyFAQ\Plugin\PluginManifest;
use phpMyFAQ\Plugin\PluginRegistrations;
use phpMyFAQ\Plugin\PluginRepository;
use phpMyFAQ\Plugin\PluginRootPath;
use phpMyFAQ\Plugin\PluginSetting;
use phpMyFAQ\Plugin\PluginSettings;
use phpMyFAQ\Plugin\PluginSettingType;
use phpMyFAQ\Plugin\PluginState;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(PluginController::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginControllerTest extends TestCase
{
    use PluginFixtures;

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
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('plugin-management'), 0, 10)]);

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
            $controller = $this->controller($pluginRoot, $repository);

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
            $controller = $this->controller($pluginRoot, new PluginRepository($this->configuration));

            $request = Request::create('https://localhost/admin/plugins');
            $request->attributes->set('_route', 'admin.configuration.plugins');
            $response = $controller->index($request);
        } finally {
            new \Symfony\Component\Filesystem\Filesystem()->remove($pluginRoot);
        }

        $content = (string) $response->getContent();
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('The list of installed plugins could not be read', $content);
        // The help dialog of the page names HelloWorld as an example: only the list must not show it
        self::assertSame(1, preg_match('#<tbody>(.*?)</tbody>#s', $content, $list));
        self::assertStringNotContainsString('HelloWorld', $list[1]);
    }

    /**
     * @throws \Exception
     */
    public function testIndexShowsTheButtonsEachStatusAllows(): void
    {
        $repository = new PluginRepository($this->configuration);

        $this->writePlugin('Fresh');
        $this->writePlugin('Running', ['capabilities' => ['settings']]);
        $this->writePlugin('Stopped');
        $this->writePlugin('Newer', ['version' => '1.1.0']);
        mkdir($this->pluginRoot . '/Legacy');
        mkdir($this->pluginRoot . '/Broken');
        file_put_contents($this->pluginRoot . '/Broken/plugin.json', '[]');

        foreach (['Running', 'Stopped', 'Newer', 'Gone'] as $name) {
            $repository->add($name, '1.0.0', str_repeat('a', 64));
        }

        $repository->changeState('Running', PluginState::Active);
        $repository->changeState('Stopped', PluginState::Deactivated, 'Requires phpMyFAQ >=9.0');
        $repository->changeState('Gone', PluginState::Active);

        $content = $this->indexContent($this->controller($this->pluginRoot, $repository));

        self::assertStringContainsString('data-pmf-plugin="Fresh" data-pmf-transition="install"', $content);
        self::assertStringContainsString('data-pmf-plugin="Running" data-pmf-transition="deactivate"', $content);
        self::assertStringNotContainsString('data-pmf-plugin="Running" data-pmf-transition="uninstall"', $content);
        self::assertStringContainsString('href="./plugin-settings/Running"', $content);
        self::assertStringNotContainsString('href="./plugin-settings/Stopped"', $content);
        self::assertStringContainsString('data-pmf-plugin="Stopped" data-pmf-transition="activate"', $content);
        self::assertStringContainsString('data-pmf-plugin="Stopped" data-pmf-transition="uninstall"', $content);
        self::assertStringContainsString('data-pmf-plugin="Newer" data-pmf-transition="update"', $content);
        self::assertStringContainsString('installed: 1.0.0', $content);
        self::assertStringContainsString('Needs migration to plugin API v2', $content);
        self::assertStringContainsString('This plugin has no plugin.json and is not loaded.', $content);
        self::assertStringNotContainsString('data-pmf-plugin="Legacy"', $content);
        self::assertStringContainsString('Invalid plugin.json', $content);
        self::assertStringNotContainsString('data-pmf-plugin="Broken"', $content);
        self::assertMatchesRegularExpression('/data-pmf-csrf-token="[0-9a-f]{16,}"/', $content);
        self::assertStringContainsString('data-pmf-confirm="Uninstalling &quot;Stopped&quot; deletes', $content);
        self::assertStringContainsString(
            'data-pmf-reload-hint="The state of this plugin changed. Reload the page to see what you can do with it now."',
            $content,
        );
    }

    /**
     * The list offers a transition only to a user who holds the right the transition needs, and the
     * settings link only with the right to change settings: each of the four rights opens its own
     * controls and nothing else.
     *
     * @param list<PermissionType> $rights
     * @param list<string> $offered the transitions that are shown, besides the ones that are hidden
     *
     * @throws \Exception
     */
    #[DataProvider('rightsProvider')]
    public function testIndexOffersOnlyWhatTheUserHoldsTheRightFor(array $rights, array $offered, bool $settings): void
    {
        $content = $this->indexContentOfEveryStatus($rights);

        $all = ['install', 'update', 'activate', 'deactivate', 'uninstall'];
        foreach ($all as $transition) {
            $button = 'data-pmf-transition="' . $transition . '"';
            if (in_array($transition, $offered, true)) {
                self::assertStringContainsString($button, $content, $transition);
            } else {
                self::assertStringNotContainsString($button, $content, $transition);
            }
        }

        if ($settings) {
            self::assertStringContainsString('href="./plugin-settings/Running"', $content);
        } else {
            self::assertStringNotContainsString('plugin-settings/', $content);
        }
    }

    /**
     * @return iterable<string, array{list<PermissionType>, list<string>, bool}>
     */
    public static function rightsProvider(): iterable
    {
        yield 'every right' => [
            [
                PermissionType::PLUGIN_INSTALL,
                PermissionType::PLUGIN_ACTIVATE,
                PermissionType::PLUGIN_UNINSTALL,
                PermissionType::PLUGIN_SETTINGS,
            ],
            ['install', 'update', 'activate', 'deactivate', 'uninstall'],
            true,
        ];
        yield 'install only' => [[PermissionType::PLUGIN_INSTALL], ['install', 'update'], false];
        yield 'activate only' => [[PermissionType::PLUGIN_ACTIVATE], ['activate', 'deactivate'], false];
        yield 'uninstall only' => [[PermissionType::PLUGIN_UNINSTALL], ['uninstall'], false];
        yield 'settings only' => [[PermissionType::PLUGIN_SETTINGS], [], true];
        yield 'no plugin right' => [[PermissionType::CONFIGURATION_EDIT], [], false];
    }

    /**
     * A list with a plugin in every status that offers a button: Fresh (install), Running (deactivate,
     * settings), Stopped (activate, uninstall), Newer (update).
     *
     * @param list<PermissionType> $rights
     *
     * @throws \Exception
     */
    private function indexContentOfEveryStatus(array $rights): string
    {
        $repository = new PluginRepository($this->configuration);

        $this->writePlugin('Fresh');
        $this->writePlugin('Running', ['capabilities' => ['settings']]);
        $this->writePlugin('Stopped');
        $this->writePlugin('Newer', ['version' => '1.1.0']);

        foreach (['Running', 'Stopped', 'Newer'] as $name) {
            $repository->add($name, '1.0.0', str_repeat('a', 64));
        }

        $repository->changeState('Running', PluginState::Active);
        $repository->changeState('Stopped', PluginState::Deactivated, 'Requires phpMyFAQ >=9.0');

        $controller = $this->controller(
            $this->pluginRoot,
            $repository,
            ['Running' => $this->readingTimeRegistrations()],
            rights: $rights,
        );

        return $this->indexContent($controller);
    }

    /**
     * Review Focus 5: the directory of an active plugin was deleted by hand. The list still
     * renders, shows the plugin and offers to remove it.
     *
     * @throws \Exception
     */
    public function testAnActivePluginWithoutDirectoryIsListedAndCanBeUninstalled(): void
    {
        $repository = new PluginRepository($this->configuration);
        $repository->add('Gone', '2.0.0', str_repeat('a', 64));
        $repository->changeState('Gone', PluginState::Active);

        $content = $this->indexContent($this->controller($this->pluginRoot, $repository));

        self::assertStringContainsString('Gone', $content);
        self::assertStringContainsString('2.0.0', $content);
        self::assertStringContainsString('Files missing', $content);
        self::assertStringContainsString('The plugin directory no longer exists.', $content);
        self::assertStringContainsString('data-pmf-plugin="Gone" data-pmf-transition="uninstall"', $content);
        self::assertSame(1, substr_count($content, 'data-pmf-plugin="Gone"'));
    }

    /**
     * @throws \Exception
     */
    public function testADeactivatedPluginIsAnnouncedAboveTheList(): void
    {
        $repository = new PluginRepository($this->configuration);
        $this->writePlugin('Stopped');
        $repository->add('Stopped', '1.0.0', str_repeat('a', 64));
        $repository->changeState('Stopped', PluginState::Deactivated, 'Requires phpMyFAQ >=9.0');

        $content = $this->indexContent($this->controller($this->pluginRoot, $repository));

        self::assertStringContainsString(
            'The plugin &quot;Stopped&quot; is deactivated: Requires phpMyFAQ &gt;=9.0',
            $content,
        );
        self::assertLessThan(strpos($content, 'id="pmf-plugin-list"'), strpos($content, 'is deactivated:'));
    }

    /**
     * A plugin that is active in faqplugins but was not loaded in this request, for example
     * because a plugin it requires was deactivated, says why.
     *
     * @throws \Exception
     */
    public function testAnActivePluginThatWasNotLoadedSaysWhy(): void
    {
        $repository = new PluginRepository($this->configuration);
        $this->writePlugin('Running');
        $repository->add('Running', '1.0.0', str_repeat('a', 64));
        $repository->changeState('Running', PluginState::Active);

        $content = $this->indexContent($this->controller(
            $this->pluginRoot,
            $repository,
            skipped: ['Running' => 'it requires plugin "<Base>" >=1.0'],
        ));

        self::assertStringContainsString(
            'The plugin is active, but it was not loaded: it requires plugin &quot;&lt;Base&gt;&quot; &gt;=1.0',
            $content,
        );
    }

    /**
     * The list runs the full integrity check: tampered files and files that cannot be read now
     * are told apart, and a long list of violations is cut short.
     *
     * @throws \Exception
     */
    public function testTheIntegrityViolationsOfAPluginAreListedByKind(): void
    {
        $repository = new PluginRepository($this->configuration);
        $this->writePlugin('Changed', files: ['Gone.php' => '<?php']);
        $repository->add('Changed', '1.0.0', str_repeat('a', 64));
        unlink($this->pluginRoot . '/Changed/Gone.php');
        for ($i = 0; $i < 12; $i++) {
            file_put_contents(sprintf('%s/Changed/dropped%02d.php', $this->pluginRoot, $i), '<?php');
        }

        $content = $this->indexContent($this->controller($this->pluginRoot, $repository));

        self::assertStringContainsString('The files of the plugin do not match its plugin.json:', $content);
        self::assertStringContainsString('The file &quot;dropped00.php&quot; is not listed in plugin.json.', $content);
        self::assertStringContainsString('The file &quot;dropped09.php&quot; is not listed in plugin.json.', $content);
        self::assertStringNotContainsString('dropped10.php', $content);
        self::assertStringContainsString('and 2 more', $content);
        self::assertStringContainsString('Files of the plugin cannot be read right now:', $content);
        self::assertStringContainsString('The file &quot;Gone.php&quot; is listed but missing.', $content);
    }

    /**
     * @throws \Exception
     */
    public function testAnIntactPluginShowsNoViolation(): void
    {
        $repository = new PluginRepository($this->configuration);
        $this->writePlugin('Intact');

        $content = $this->indexContent($this->controller($this->pluginRoot, $repository));

        self::assertStringNotContainsString('do not match its plugin.json', $content);
        self::assertStringNotContainsString('cannot be read right now', $content);
    }

    /**
     * @throws \Exception
     */
    public function testThePageShowsNoAbsolutePathOfThePluginDirectory(): void
    {
        mkdir($this->pluginRoot . '/Broken');
        file_put_contents($this->pluginRoot . '/Broken/plugin.json', '[]');

        $content = $this->indexContent($this->controller(
            $this->pluginRoot,
            new PluginRepository($this->configuration),
        ));

        self::assertStringContainsString('content/plugins/Broken/plugin.json', $content);
        self::assertStringNotContainsString($this->pluginRoot, $content);
        self::assertStringNotContainsString((string) realpath($this->pluginRoot), $content);
    }

    /**
     * An installed plugin offers activation and removal; what its plugin.json says about itself
     * is shown as text.
     *
     * @throws \Exception
     */
    public function testAnInstalledPluginIsListedWithItsManifestTextEscaped(): void
    {
        $repository = new PluginRepository($this->configuration);
        $this->writePlugin('Waiting', [
            'description' => '<script>alert("description")</script>',
            'author' => '<script>alert("author")</script>',
        ]);
        $repository->add('Waiting', '1.0.0', str_repeat('a', 64));

        $content = $this->indexContent($this->controller($this->pluginRoot, $repository));

        self::assertMatchesRegularExpression('/badge text-bg-info">\s*Installed\s*</', $content);
        self::assertStringContainsString('data-pmf-plugin="Waiting" data-pmf-transition="activate"', $content);
        self::assertStringContainsString('data-pmf-plugin="Waiting" data-pmf-transition="uninstall"', $content);
        self::assertStringContainsString('&lt;script&gt;alert(&quot;description&quot;)&lt;/script&gt;', $content);
        self::assertStringContainsString('&lt;script&gt;alert(&quot;author&quot;)&lt;/script&gt;', $content);
        self::assertStringNotContainsString('<script>alert(', $content);
    }

    /**
     * Twig's HTML escaping replaces invalid UTF-8 in a stored reason; the page stays valid UTF-8.
     *
     * @throws \Exception
     */
    public function testAReasonWithInvalidUtf8RendersAsValidUtf8(): void
    {
        $repository = new PluginRepository($this->configuration);
        $this->writePlugin('Stopped');
        $repository->add('Stopped', '1.0.0', str_repeat('a', 64));
        $repository->changeState('Stopped', PluginState::Deactivated, "Broken \xff\xfe file");

        $content = $this->indexContent($this->controller($this->pluginRoot, $repository));

        self::assertTrue(mb_check_encoding($content, 'UTF-8'));
        self::assertStringContainsString("Broken \u{FFFD}\u{FFFD} file", $content);
    }

    /**
     * @throws \Exception
     */
    public function testSettingsRendersOneControlPerSettingWithItsStoredValue(): void
    {
        new PluginSettings($this->configuration)->save('reading-time', 'wordsPerMinute', '250');

        $controller = $this->controller($this->pluginRoot, new PluginRepository($this->configuration), [
            'ReadingTime' => $this->readingTimeRegistrations(),
        ]);

        $request = Request::create('https://localhost/admin/plugin-settings/ReadingTime');
        $request->attributes->set('_route', 'admin.configuration.plugins.settings');
        $content = (string) $controller->settings($request, 'ReadingTime')->getContent();

        self::assertStringContainsString('<form id="pmf-plugin-settings-form" data-pmf-plugin="ReadingTime"', $content);
        self::assertMatchesRegularExpression('/<input[^>]+type="number"[^>]+name="wordsPerMinute"[^>]+value="250"/', $content);
        self::assertMatchesRegularExpression('/<input[^>]+type="text"[^>]+name="label"[^>]+value="min read"/', $content);
        self::assertMatchesRegularExpression('/<input[^>]+type="checkbox"[^>]+name="showIcon"[^>]+checked/', $content);
        self::assertSame(3, substr_count($content, '<label'));
    }

    /**
     * A stored value is shown as text in the attribute, never as markup.
     *
     * @throws \Exception
     */
    public function testSettingsEscapesAStoredValue(): void
    {
        new PluginSettings($this->configuration)->save('reading-time', 'label', '"><script>alert(1)</script>');

        $controller = $this->controller($this->pluginRoot, new PluginRepository($this->configuration), [
            'ReadingTime' => $this->readingTimeRegistrations(),
        ]);

        $request = Request::create('https://localhost/admin/plugin-settings/ReadingTime');
        $request->attributes->set('_route', 'admin.configuration.plugins.settings');
        $content = (string) $controller->settings($request, 'ReadingTime')->getContent();

        self::assertStringContainsString('value="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"', $content);
        self::assertStringNotContainsString('<script>alert(1)', $content);
    }

    /**
     * @throws \Exception
     */
    public function testSettingsOfAPluginThatIsNotLoadedIsNotFound(): void
    {
        $controller = $this->controller($this->pluginRoot, new PluginRepository($this->configuration));

        $this->expectException(NotFoundHttpException::class);
        $controller->settings(Request::create('https://localhost/admin/plugin-settings/Nobody'), 'Nobody');
    }

    /**
     * @param array<string, PluginRegistrations> $registrations what the loaded plugins registered
     * @param array<string, string> $skipped active plugins that were not loaded, with the reason
     * @param list<PermissionType>|null $rights the rights the user holds; null: every right
     */
    private function controller(
        string $pluginRoot,
        PluginRepository $repository,
        array $registrations = [],
        array $skipped = [],
        ?array $rights = null,
    ): PluginController {
        $pluginManager = $this->createStub(PluginManager::class);
        $pluginManager->method('registrations')->willReturn($registrations);
        $pluginManager->method('skipped')->willReturn($skipped);

        $controller = new PluginController(
            new PluginCatalogue(new PluginDiscovery($pluginRoot), $repository),
            $pluginManager,
            new PluginSettings($this->configuration),
            rootPath: new PluginRootPath($pluginRoot),
        );
        $controller->setContainer($this->createControllerContainer($rights));

        return $controller;
    }

    /**
     * @throws \Exception
     */
    private function indexContent(PluginController $controller): string
    {
        $request = Request::create('https://localhost/admin/plugins');
        $request->attributes->set('_route', 'admin.configuration.plugins');
        $response = $controller->index($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        return (string) $response->getContent();
    }

    private function readingTimeRegistrations(): PluginRegistrations
    {
        return new PluginRegistrations(
            manifest: PluginManifest::fromArray([
                'name' => 'ReadingTime',
                'version' => '2.0.0',
                'phpmyfaq' => '>=4.3',
                'entry' => 'phpMyFAQ\\Plugin\\ReadingTime\\ReadingTimePlugin',
                'capabilities' => ['settings'],
            ], '/srv/plugins/ReadingTime'),
            settings: [
                new PluginSetting('wordsPerMinute', '200', 'msgPluginName', PluginSettingType::Number),
                new PluginSetting('label', 'min read', 'msgPluginAuthor'),
                new PluginSetting('showIcon', 'true', 'msgPluginVersion', PluginSettingType::Toggle),
            ],
        );
    }

    /**
     * @param list<PermissionType>|null $rights the rights the user holds; null: every right
     */
    private function createControllerContainer(?array $rights = null): ContainerInterface
    {
        $held = $rights === null ? null : array_map(static fn(PermissionType $right): string => $right->value, $rights);
        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(static fn(int $userId, string $right): bool => $held === null || in_array(
                $right,
                $held,
                true,
            ));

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
