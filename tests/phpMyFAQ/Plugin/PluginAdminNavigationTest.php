<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use phpMyFAQ\Administration\AdminMenuBuilder;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Security\AccessMode;
use phpMyFAQ\Security\AccessRequirement;
use phpMyFAQ\Security\Attribute\Authenticated;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Security\Attribute\IsGrantedAny;
use phpMyFAQ\Security\Attribute\SuperAdmin;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

#[CoversClass(PluginAdminNavigation::class)]
#[UsesClass(PluginRegistrations::class)]
#[UsesClass(PluginManifest::class)]
#[UsesClass(PluginCapability::class)]
#[UsesClass(PluginPermission::class)]
#[UsesClass(AdminNavigationEntry::class)]
#[UsesClass(PluginRoutes::class)]
#[UsesClass(PluginOutput::class)]
#[UsesClass(RouteContext::class)]
#[UsesClass(AccessRequirement::class)]
#[UsesClass(AccessMode::class)]
#[UsesClass(IsGranted::class)]
#[UsesClass(IsGrantedAny::class)]
#[UsesClass(Authenticated::class)]
#[UsesClass(SuperAdmin::class)]
#[UsesClass(AdminMenuBuilder::class)]
#[UsesClass(Translation::class)]
#[UsesClass(VersionConstraint::class)]
#[UsesClass(PluginLanguageFiles::class)]
#[UsesClass(PluginFileHashes::class)]
#[UsesClass(IncludablePluginFile::class)]
#[UsesClass(ExcludedFile::class)]
final class PluginAdminNavigationTest extends TestCase
{
    use PluginRegistrationsTestTrait;

    protected function tearDown(): void
    {
        Translation::resetInstance();

        parent::tearDown();
    }

    /**
     * @return array<string, PluginRegistrations>
     */
    private function registrations(AdminNavigationEntry ...$entries): array
    {
        return [
            'DemoPlugin' => new PluginRegistrations(
                manifest: $this->manifest('DemoPlugin', PluginCapability::AdminNavigation),
                permissions: [
                    new PluginPermission('demo-plugin', 'manage'),
                    new PluginPermission('demo-plugin', 'other'),
                ],
                controllerDirectories: ['admin' => [sys_get_temp_dir()]],
                adminNavigation: array_values($entries),
            ),
        ];
    }

    private function adminRoute(string $path, string $method = 'settings'): Route
    {
        return new Route($path, ['_controller' => AdminNavigationFixtureController::class . '::' . $method]);
    }

    private function routes(): RouteCollection
    {
        $routes = new RouteCollection();
        $routes->add('plugin.demo-plugin.settings', $this->adminRoute('/plugins/demo-plugin/settings'));
        $routes->add('plugin.demo-plugin.item', $this->adminRoute('/plugins/demo-plugin/items/{itemId}'));
        $routes->add('plugin.demo-plugin.either', $this->adminRoute('/plugins/demo-plugin/either', 'either'));
        $routes->add('plugin.demo-plugin.both', $this->adminRoute('/plugins/demo-plugin/both', 'both'));
        $routes->add('plugin.demo-plugin.open', $this->adminRoute('/plugins/demo-plugin/open', 'open'));
        $routes->add('plugin.demo-plugin.other', $this->adminRoute('/plugins/demo-plugin/other', 'other'));
        $routes->add('plugin.demo-plugin.super', $this->adminRoute('/plugins/demo-plugin/super', 'superAdminOnly'));
        $routes->add('plugin.demo-plugin.nocontroller', new Route('/plugins/demo-plugin/nocontroller'));
        $routes->add('plugin.demo-plugin.shadow', $this->adminRoute('/configuration'));
        $routes->add('plugin.demo-plugin.api', $this->adminRoute('/api/plugins/demo-plugin/x'));
        $routes->add('plugin.demo-plugin-pro.settings', $this->adminRoute('/plugins/demo-plugin-pro/settings'));
        $routes->add('admin.configuration.plugins', $this->adminRoute('/plugins'));

        return $routes;
    }

    private function entry(string $routeName, ?PluginPermission $permission = null, ?string $labelKey = null): AdminNavigationEntry
    {
        return new AdminNavigationEntry(
            $labelKey ?? 'plugin.demo-plugin.menu',
            $routeName,
            $permission ?? new PluginPermission('demo-plugin', 'manage'),
        );
    }

    public function testAnEntryBecomesAMenuRowWithItsRightAndRelativePath(): void
    {
        $entries = PluginAdminNavigation::entries(
            $this->registrations($this->entry('plugin.demo-plugin.settings')),
            $this->routes(),
            new Logger('test'),
        );

        self::assertSame([
            [
                'right' => 'plugin.demo-plugin.manage',
                'labelKey' => 'plugin.demo-plugin.menu',
                'path' => 'plugins/demo-plugin/settings',
            ],
        ], $entries);
    }

    public function testAnEntryToAMissingRouteOrARouteWithParametersIsSkippedAndLogged(): void
    {
        $handler = new TestHandler();

        $entries = PluginAdminNavigation::entries(
            $this->registrations(
                $this->entry('plugin.demo-plugin.gone'),
                $this->entry('plugin.demo-plugin.item'),
            ),
            $this->routes(),
            new Logger('test', [$handler]),
        );

        self::assertSame([], $entries);
        self::assertTrue($handler->hasRecordThatContains('plugin.demo-plugin.gone', Level::Warning));
        self::assertTrue($handler->hasRecordThatContains('plugin.demo-plugin.item', Level::Warning));
        self::assertTrue($handler->hasRecordThatContains('DemoPlugin', Level::Warning));
    }

    public function testNoPluginsMeansNoEntries(): void
    {
        self::assertSame([], PluginAdminNavigation::entries([], $this->routes(), new Logger('test')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function routesThePluginDidNotRegisterInTheAdminContext(): iterable
    {
        yield 'core route' => ['admin.configuration.plugins'];
        yield 'route of another plugin whose slug starts with this one' => ['plugin.demo-plugin-pro.settings'];
        yield 'plugin-named route outside the plugin path prefix' => ['plugin.demo-plugin.shadow'];
        yield 'plugin-named route in the admin API path space' => ['plugin.demo-plugin.api'];
        yield 'route without a controller to read the access from' => ['plugin.demo-plugin.nocontroller'];
        yield 'route open to every logged-in user' => ['plugin.demo-plugin.open'];
        yield 'route that requires another right of the plugin' => ['plugin.demo-plugin.other'];
        yield 'route reserved for super admins' => ['plugin.demo-plugin.super'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routesThePluginDidNotRegisterInTheAdminContext')]
    public function testAnEntryToAForeignOrUnsuitableRouteIsSkippedAndLogged(string $routeName): void
    {
        $handler = new TestHandler();

        $entries = PluginAdminNavigation::entries(
            $this->registrations($this->entry($routeName)),
            $this->routes(),
            new Logger('test', [$handler]),
        );

        self::assertSame([], $entries);
        self::assertTrue($handler->hasRecordThatContains($routeName, Level::Warning));
        self::assertTrue($handler->hasRecordThatContains('DemoPlugin', Level::Warning));
    }

    public function testARouteReservedForSuperAdminsIsHiddenAndTheLogSaysWhy(): void
    {
        $handler = new TestHandler();

        $entries = PluginAdminNavigation::entries(
            $this->registrations($this->entry('plugin.demo-plugin.super')),
            $this->routes(),
            new Logger('test', [$handler]),
        );

        self::assertSame([], $entries);
        self::assertTrue($handler->hasRecordThatContains('reserved for super admins', Level::Warning));
    }

    public function testAPluginWithoutAdminControllersShowsNothing(): void
    {
        $handler = new TestHandler();
        $registrations = $this->registrations($this->entry('plugin.demo-plugin.settings'));
        $registrations['DemoPlugin'] = new PluginRegistrations(
            manifest: $registrations['DemoPlugin']->manifest,
            permissions: $registrations['DemoPlugin']->permissions,
            adminNavigation: $registrations['DemoPlugin']->adminNavigation,
        );

        self::assertSame([], PluginAdminNavigation::entries($registrations, $this->routes(), new Logger('test', [
            $handler,
        ])));
        self::assertTrue($handler->hasRecordThatContains('plugin.demo-plugin.settings', Level::Warning));
    }

    public function testARightTheEntryDidNotRegisterIsSkippedAndLogged(): void
    {
        $handler = new TestHandler();

        $entries = PluginAdminNavigation::entries(
            $this->registrations(
                $this->entry('plugin.demo-plugin.settings', new PluginPermission('demo-plugin', 'unregistered')),
                $this->entry('plugin.demo-plugin.settings', new PluginPermission('other-plugin', 'manage')),
            ),
            $this->routes(),
            new Logger('test', [$handler]),
        );

        self::assertSame([], $entries);
        self::assertTrue($handler->hasRecordThatContains('plugin.demo-plugin.unregistered', Level::Warning));
        self::assertTrue($handler->hasRecordThatContains('plugin.other-plugin.manage', Level::Warning));
    }

    public function testALabelOutsideThePluginNamespaceIsSkippedAndLogged(): void
    {
        $handler = new TestHandler();

        $entries = PluginAdminNavigation::entries(
            $this->registrations($this->entry('plugin.demo-plugin.settings', labelKey: 'msgPlugins')),
            $this->routes(),
            new Logger('test', [$handler]),
        );

        self::assertSame([], $entries);
        self::assertTrue($handler->hasRecordThatContains('msgPlugins', Level::Warning));
    }

    public function testTheRestrictionFollowsTheAccessModeOfTheRoute(): void
    {
        $entries = PluginAdminNavigation::entries(
            $this->registrations(
                $this->entry('plugin.demo-plugin.either'),
                $this->entry('plugin.demo-plugin.both'),
            ),
            $this->routes(),
            new Logger('test'),
        );

        self::assertSame(
            ['editconfig+plugin.demo-plugin.manage', 'editconfig*plugin.demo-plugin.manage'],
            array_column($entries, 'right'),
        );
    }

    public function testMenuRendersOnlyEntriesWithATranslationAndEscapesTheirText(): void
    {
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();
        $directory = sys_get_temp_dir() . '/pmf-nav-' . bin2hex(random_bytes(6)) . '/DemoPlugin';
        mkdir($directory, 0o777, true);
        // A language file is loaded by its real path only; the temporary directory may be a symbolic link.
        $directory = (string) realpath($directory);
        file_put_contents($directory . '/language_en.php', "<?php\n\$PMF_LANG['menu'] = '<b onclick=\"x\">Demo & co</b>';\n");
        Translation::getInstance()->registerPluginTranslations(
            'demo-plugin',
            $directory,
            \phpMyFAQ\Plugin\ListedPluginManifest::of($directory),
        );

        $handler = new TestHandler();
        $menu = new AdminMenuBuilder();
        new \ReflectionProperty(AdminMenuBuilder::class, 'permission')->setValue($menu, [
            'plugin.demo-plugin.manage' => true,
        ]);
        $rendered = PluginAdminNavigation::menu(
            $this->registrations(
                $this->entry('plugin.demo-plugin.settings'),
                $this->entry('plugin.demo-plugin.settings', labelKey: 'plugin.demo-plugin.untranslated'),
            ),
            $this->routes(),
            new Logger('test', [$handler]),
            $menu,
        );

        self::assertSame(
            "<a class=\"nav-link\" href=\"./plugins/demo-plugin/settings\">&lt;b onclick=&quot;x&quot;&gt;Demo &amp; co&lt;/b&gt;</a>\n",
            $rendered,
        );
        self::assertStringNotContainsString('untranslated', $rendered);
        self::assertTrue($handler->hasRecordThatContains('plugin.demo-plugin.untranslated', Level::Warning));

        unlink($directory . '/language_en.php');
        rmdir($directory);
        rmdir(dirname($directory));
    }
}

final class AdminNavigationFixtureController
{
    #[IsGranted(new PluginPermission('demo-plugin', 'manage'))]
    public function settings(): Response
    {
        return new Response('settings');
    }

    #[IsGrantedAny(PermissionType::CONFIGURATION_EDIT, new PluginPermission('demo-plugin', 'manage'))]
    public function either(): Response
    {
        return new Response('either');
    }

    #[IsGranted(PermissionType::CONFIGURATION_EDIT, new PluginPermission('demo-plugin', 'manage'))]
    public function both(): Response
    {
        return new Response('both');
    }

    #[Authenticated]
    public function open(): Response
    {
        return new Response('open');
    }

    #[IsGranted(new PluginPermission('demo-plugin', 'other'))]
    public function other(): Response
    {
        return new Response('other');
    }

    #[SuperAdmin]
    public function superAdminOnly(): Response
    {
        return new Response('superAdminOnly');
    }
}
