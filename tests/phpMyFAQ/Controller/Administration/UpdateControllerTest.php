<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Administration\AdminMenuBuilder;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\System;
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
#[CoversClass(UpdateController::class)]
#[UsesNamespace('phpMyFAQ')]
final class UpdateControllerTest extends TestCase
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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-update-controller-');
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
    public function testIndexRendersNightlyUpdatePage(): void
    {
        $this->configuration->set('upgrade.releaseEnvironment', 'nightly');
        $this->configuration->set('upgrade.dateLastChecked', '2026-03-08 09:00:00');
        $this->configuration->set('main.currentVersion', '4.2.0-alpha');

        $controller = new UpdateController($this->createSystemStub());
        $controller->setContainer($this->createControllerContainer());

        $request = Request::create('https://localhost/admin/update');
        $request->attributes->set('_route', 'admin.update');
        $response = $controller->index($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('pmf-button-check-updates', (string) $response->getContent());
        self::assertStringContainsString('versionCurrent', (string) $response->getContent());
        self::assertStringContainsString('Nightly', (string) $response->getContent());
        self::assertStringContainsString('4.2.0-alpha', (string) $response->getContent());
    }

    private function createControllerContainer(
        ?AdminMenuBuilder $adminHelper = null,
        ?System $system = null,
    ): ContainerInterface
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
        if (!$adminHelper instanceof AdminMenuBuilder) {
            $adminHelper = $this->createStub(AdminMenuBuilder::class);
        $adminHelper->method('canAccessContent')->willReturn(true);
        $adminHelper->method('addMenuEntry')->willReturn('');
        $adminHelper->method('setUser')->willReturnSelf();
        }

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session, $adminLog, $adminHelper, $system) {
                return match ($id) {
                    'phpmyfaq.configuration' => $this->configuration,
                    'phpmyfaq.user.current_user' => $currentUser,
                    'session' => $session,
                    'phpmyfaq.admin.admin-log' => $adminLog,
                    'phpmyfaq.admin.helper' => $adminHelper,
                    'phpmyfaq.system' => $system,
                    default => null,
                };
            });

        return $container;
    }

    private function createSystemStub(bool $isMasterInstance = true): System
    {
        $system = $this->createStub(System::class);
        $system->method('isMasterInstance')->willReturn($isMasterInstance);

        return $system;
    }

    /**
     * @throws \Exception
     */
    public function testIndexIsForbiddenOnATenantInstance(): void
    {
        $controller = new UpdateController($this->createSystemStub(isMasterInstance: false));
        $controller->setContainer($this->createControllerContainer());

        $request = Request::create('https://localhost/admin/update');
        $request->attributes->set('_route', 'admin.update');

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('The online update is only available on the master instance.');
        $controller->index($request);
    }

    /**
     * @return list<string> the pages the menu links to
     * @throws \Exception
     */
    private function menuPages(bool $isMasterInstance): array
    {
        $this->configuration->set('upgrade.onlineUpdateEnabled', 'true');

        $pages = [];
        $adminHelper = $this->createStub(AdminMenuBuilder::class);
        $adminHelper->method('canAccessContent')->willReturn(true);
        $adminHelper->method('setUser')->willReturnSelf();
        $adminHelper
            ->method('addMenuEntry')
            ->willReturnCallback(static function (string $restrictions, string $caption, ?string $page) use (
                &$pages,
            ): string {
                $pages[] = (string) $page;
                return '';
            });

        // The page itself is open here: only the menu, built from the container, sees the instance.
        $system = $this->createSystemStub($isMasterInstance);
        $controller = new UpdateController($this->createSystemStub());
        $controller->setContainer($this->createControllerContainer($adminHelper, $system));

        $request = Request::create('https://localhost/admin/update');
        $request->attributes->set('_route', 'admin.update');
        $controller->index($request);

        return $pages;
    }

    /**
     * @throws \Exception
     */
    public function testMenuOffersTheOnlineUpdateOnTheMasterInstance(): void
    {
        self::assertContains('update', $this->menuPages(isMasterInstance: true));
    }

    /**
     * @throws \Exception
     */
    public function testMenuHidesTheOnlineUpdateOnATenantInstance(): void
    {
        self::assertNotContains('update', $this->menuPages(isMasterInstance: false));
    }
}
