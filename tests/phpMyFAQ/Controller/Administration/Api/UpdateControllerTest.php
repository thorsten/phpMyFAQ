<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Administration\RemoteApiClient;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Setup\EnvironmentConfigurator;
use phpMyFAQ\Setup\Update;
use phpMyFAQ\Setup\Upgrade;
use phpMyFAQ\Strings;
use phpMyFAQ\System;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(UpdateController::class)]
#[UsesNamespace('phpMyFAQ')]
final class UpdateControllerTest extends TestCase
{
    use AccessControlTestTrait;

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
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('update-package'), 0, 10)]);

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

    private function createSystemStub(bool $isMasterInstance = true): System
    {
        $system = $this->createStub(System::class);
        $system->method('isMasterInstance')->willReturn($isMasterInstance);

        return $system;
    }

    private function createController(): UpdateController
    {
        return new UpdateController(
            $this->createStub(Upgrade::class),
            $this->createStub(RemoteApiClient::class),
            $this->createStub(Update::class),
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
    }

    private function createControllerWithDependencies(
        Upgrade $upgrade,
        RemoteApiClient $adminApi,
        Update $update,
        EnvironmentConfigurator $configurator,
        ?System $system = null,
    ): UpdateController {
        return new UpdateController($upgrade, $adminApi, $update, $configurator, $system ?? $this->createSystemStub());
    }

    private function createAuthenticatedContainer(): ContainerInterface
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => (
                    $userId === 42
                    && $right === PermissionType::CONFIGURATION_EDIT->value
                ),
            );

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

        $session = new Session(new MockArraySessionStorage());

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session) {
                return match ($id) {
                    'phpmyfaq.configuration' => $this->configuration,
                    'phpmyfaq.user.current_user' => $currentUser,
                    'session' => $session,
                    default => null,
                };
            });

        return $container;
    }

    private function createAuthenticatedContainerWithoutPermission(): ContainerInterface
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(false);

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(4711);

        $session = new Session(new MockArraySessionStorage());

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session) {
                return match ($id) {
                    'phpmyfaq.configuration' => $this->configuration,
                    'phpmyfaq.user.current_user' => $currentUser,
                    'session' => $session,
                    default => null,
                };
            });

        return $container;
    }

    /**
     * @throws \Exception
     */
    public function testHealthCheckRequiresConfigurationEditPermission(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainerWithoutPermission();
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->enforceAccessControl($controller, 'healthCheck', $container, new Request());
        $controller->healthCheck();
    }

    /**
     * @throws \Exception
     */
    public function testVersionsRequiresConfigurationEditPermission(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainerWithoutPermission();
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->enforceAccessControl($controller, 'versions', $container, new Request());
        $controller->versions();
    }

    /**
     * @throws \Exception
     */
    public function testUpdateCheckRequiresConfigurationEditPermission(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainerWithoutPermission();
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->enforceAccessControl($controller, 'updateCheck', $container, new Request());
        $controller->updateCheck();
    }

    /**
     * Primes a valid 'update-package' CSRF token in the given session (and the
     * matching cookie) so the updater package endpoints accept the request.
     *
     * @throws \Exception
     */
    private function createValidUpdatePackageToken(Session $session): string
    {
        Token::resetInstanceForTests();
        $token = Token::getInstance($session)->getTokenString('update-package');
        $_COOKIE['pmf-csrf-token-' . substr(md5('update-package'), 0, 10)] = $token;

        return $token;
    }

    /**
     * @throws \Exception
     */
    public function testHealthCheckRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'healthCheck', $this->createGuestContainer(), new Request());
        $controller->healthCheck();
    }

    /**
     * @throws \Exception
     */
    public function testVersionsRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'versions', $this->createGuestContainer(), new Request());
        $controller->versions();
    }

    /**
     * @throws \Exception
     */
    public function testUpdateCheckRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'updateCheck', $this->createGuestContainer(), new Request());
        $controller->updateCheck();
    }

    /**
     * @throws \Exception
     */
    public function testDownloadPackageRequiresAuthentication(): void
    {
        $request = new Request([], [], ['versionNumber' => '4.0.0']);
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'downloadPackage', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testExtractPackageRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'extractPackage', $this->createGuestContainer(), new Request());
    }

    /**
     * @throws \Exception
     */
    public function testCreateTemporaryBackupRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'createTemporaryBackup', $this->createGuestContainer(), new Request());
    }

    /**
     * @throws \Exception
     */
    public function testInstallPackageRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'installPackage', $this->createGuestContainer(), new Request());
    }

    /**
     * @throws \Exception
     */
    public function testUpdateDatabaseRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'updateDatabase', $this->createGuestContainer(), new Request());
    }

    /**
     * @throws \Exception
     */
    public function testCleanUpRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'cleanUp', $this->createGuestContainer(), new Request());
    }

    /**
     * @throws \Exception
     */
    public function testHealthCheckReturnsConflictWhenMaintenanceModeIsDisabled(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->method('isMaintenanceEnabled')->willReturn(false);

        $controller = new UpdateController(
            $upgrade,
            $this->createStub(RemoteApiClient::class),
            $this->createStub(Update::class),
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->healthCheck();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame(Translation::get('msgNotInMaintenanceMode'), $payload['warning']);
    }

    /**
     * @throws \Exception
     */
    public function testHealthCheckReturnsSuccessWhenFilesystemCheckPasses(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->method('isMaintenanceEnabled')->willReturn(true);

        $controller = new UpdateController(
            $upgrade,
            $this->createStub(RemoteApiClient::class),
            $this->createStub(Update::class),
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->healthCheck();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('healthCheckOkay'), $payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateCheckReturnsAvailableVersionWhenUpdateExists(): void
    {
        $this->configuration->set('upgrade.releaseEnvironment', 'stable');

        $adminApi = $this->createMock(RemoteApiClient::class);
        $adminApi
            ->method('getVersions')
            ->willReturn([
                'installed' => '4.0.0',
                'stable' => '4.1.0',
            ]);

        $controller = new UpdateController(
            $this->createStub(Upgrade::class),
            $adminApi,
            $this->createStub(Update::class),
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->updateCheck();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('4.1.0', $payload['version']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateDatabaseReturnsBadGatewayWhenUpdateFails(): void
    {
        $update = $this->createMock(Update::class);
        $update->method('applyUpdates')->willReturn(false);

        $controller = new UpdateController(
            $this->createStub(Upgrade::class),
            $this->createStub(RemoteApiClient::class),
            $update,
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $container = $this->createAuthenticatedContainer();
        $controller->setContainer($container);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $csrf = $this->createValidUpdatePackageToken($session);

        $response = $controller->updateDatabase(new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrf,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertSame('Update database failed.', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateDatabaseNamesThePluginsTheUpdateDeactivated(): void
    {
        $update = $this->createMock(Update::class);
        $update->method('applyUpdates')->willReturn(true);
        $update->method('getDeactivatedPlugins')->willReturn(['ReadingTime', 'Sample']);

        $payload = $this->updateDatabasePayload($update);

        self::assertSame('Database successfully updated.', $payload['success']);
        self::assertSame(['ReadingTime', 'Sample'], $payload['deactivatedPlugins']);
        self::assertSame(
            'These plugins do not support this phpMyFAQ version and were deactivated: ReadingTime, Sample. '
            . 'Update them, then activate them again.',
            $payload['warning'],
        );
    }

    /**
     * @throws \Exception
     */
    public function testUpdateDatabaseAddsNothingWhenNoPluginWasDeactivated(): void
    {
        $update = $this->createMock(Update::class);
        $update->method('applyUpdates')->willReturn(true);
        $update->method('getDeactivatedPlugins')->willReturn([]);

        self::assertSame(['success' => 'Database successfully updated.'], $this->updateDatabasePayload($update));
    }

    /**
     * @return array<string, mixed>
     * @throws \Exception
     */
    private function updateDatabasePayload(Update $update): array
    {
        $controller = new UpdateController(
            $this->createStub(Upgrade::class),
            $this->createStub(RemoteApiClient::class),
            $update,
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $container = $this->createAuthenticatedContainer();
        $controller->setContainer($container);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);

        $response = $controller->updateDatabase(new Request([], [], [], [], [], [], json_encode([
            'csrf' => $this->createValidUpdatePackageToken($session),
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @throws \Exception
     */
    public function testCleanUpReturnsSuccessForAuthenticatedUser(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->expects(self::once())->method('cleanUp');

        $controller = new UpdateController(
            $upgrade,
            $this->createStub(RemoteApiClient::class),
            $this->createStub(Update::class),
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $container = $this->createAuthenticatedContainer();
        $controller->setContainer($container);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $csrf = $this->createValidUpdatePackageToken($session);

        $response = $controller->cleanUp(new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrf,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('Cleanup successful.', $payload['message']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateDatabaseRejectsInvalidCsrfToken(): void
    {
        $update = $this->createMock(Update::class);
        $update->expects(self::never())->method('applyUpdates');

        $controller = $this->createControllerWithDependencies(
            $this->createStub(Upgrade::class),
            $this->createStub(RemoteApiClient::class),
            $update,
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->updateDatabase(new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testCleanUpRejectsInvalidCsrfToken(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->expects(self::never())->method('cleanUp');

        $controller = $this->createControllerWithDependencies(
            $upgrade,
            $this->createStub(RemoteApiClient::class),
            $this->createStub(Update::class),
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->cleanUp(new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testUpdateCheckReturnsConflictWhenInstalledIsNewerThanAvailable(): void
    {
        $this->configuration->set('upgrade.releaseEnvironment', 'stable');

        $adminApi = $this->createMock(RemoteApiClient::class);
        $adminApi
            ->method('getVersions')
            ->willReturn([
                'installed' => '4.2.0',
                'stable' => '4.1.0',
            ]);

        $controller = $this->createControllerWithDependencies(
            $this->createStub(Upgrade::class),
            $adminApi,
            $this->createStub(Update::class),
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->updateCheck();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame(Translation::get('msgInstalledNewerThanAvailable'), $payload['message']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateCheckReturnsUpToDateWhenVersionsMatch(): void
    {
        $this->configuration->set('upgrade.releaseEnvironment', 'stable');

        $adminApi = $this->createMock(RemoteApiClient::class);
        $adminApi
            ->method('getVersions')
            ->willReturn([
                'installed' => '4.1.0',
                'stable' => '4.1.0',
            ]);

        $controller = $this->createControllerWithDependencies(
            $this->createStub(Upgrade::class),
            $adminApi,
            $this->createStub(Update::class),
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->updateCheck();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('versionIsUpToDate'), $payload['message']);
    }

    /**
     * @throws \Exception
     */
    public function testDownloadPackageReturnsBadRequestWhenDownloadThrowsException(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->method('downloadPackage')->willThrowException(new Exception('download failed'));

        $controller = $this->createControllerWithDependencies(
            $upgrade,
            $this->createStub(RemoteApiClient::class),
            $this->createStub(Update::class),
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $container = $this->createAuthenticatedContainer();
        $controller->setContainer($container);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $csrf = $this->createValidUpdatePackageToken($session);

        $response = $controller->downloadPackage(
            new Request([], [], ['versionNumber' => '99.0.0'], [], [], [], json_encode([
                'csrf' => $csrf,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
    }

    /**
     * @throws \Exception
     */
    public function testDownloadPackageReturnsBadGatewayWhenVerificationFails(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->method('downloadPackage')->willReturn('/tmp/phpmyfaq.zip');
        $upgrade->method('isNightly')->willReturn(false);
        $upgrade->method('verifyPackage')->willReturn(false);

        $controller = $this->createControllerWithDependencies(
            $upgrade,
            $this->createStub(RemoteApiClient::class),
            $this->createStub(Update::class),
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $container = $this->createAuthenticatedContainer();
        $controller->setContainer($container);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $csrf = $this->createValidUpdatePackageToken($session);

        $response = $controller->downloadPackage(
            new Request([], [], ['versionNumber' => '99.0.0'], [], [], [], json_encode([
                'csrf' => $csrf,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
    }

    /**
     * @throws \Exception
     */
    public function testDownloadPackageVerifiesNightlyPackageAgainstGitHubDigest(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->expects(self::once())->method('downloadPackage')->willReturn('/tmp/phpmyfaq-nightly.zip');
        $upgrade->method('isNightly')->willReturn(true);
        $upgrade->expects(self::never())->method('verifyPackage');
        $upgrade
            ->expects(self::once())
            ->method('verifyNightlyPackage')
            ->with('/tmp/phpmyfaq-nightly.zip')
            ->willReturn(true);

        $controller = $this->createControllerWithDependencies(
            $upgrade,
            $this->createStub(RemoteApiClient::class),
            $this->createStub(Update::class),
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $container = $this->createAuthenticatedContainer();
        $controller->setContainer($container);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $csrf = $this->createValidUpdatePackageToken($session);

        $response = $controller->downloadPackage(
            new Request([], [], ['versionNumber' => 'nightly'], [], [], [], json_encode([
                'csrf' => $csrf,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
    }

    /**
     * @throws \Exception
     */
    public function testDownloadPackageReturnsBadGatewayWhenNightlyDigestDoesNotMatch(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->method('downloadPackage')->willReturn('/tmp/phpmyfaq-nightly.zip');
        $upgrade->method('isNightly')->willReturn(true);
        $upgrade->method('verifyNightlyPackage')->willReturn(false);

        $controller = $this->createControllerWithDependencies(
            $upgrade,
            $this->createStub(RemoteApiClient::class),
            $this->createStub(Update::class),
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $container = $this->createAuthenticatedContainer();
        $controller->setContainer($container);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $csrf = $this->createValidUpdatePackageToken($session);

        $response = $controller->downloadPackage(
            new Request([], [], ['versionNumber' => 'nightly'], [], [], [], json_encode([
                'csrf' => $csrf,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertSame(Translation::get('verificationFailure'), $payload['error']);
        self::assertSame('', $this->configuration->get('upgrade.lastDownloadedPackage'));
    }

    /**
     * @throws \Exception
     */
    public function testDownloadPackageRejectsVersionNumbersWithUnexpectedCharacters(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->expects(self::never())->method('downloadPackage');

        $controller = $this->createControllerWithDependencies(
            $upgrade,
            $this->createStub(RemoteApiClient::class),
            $this->createStub(Update::class),
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $container = $this->createAuthenticatedContainer();
        $controller->setContainer($container);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $csrf = $this->createValidUpdatePackageToken($session);

        foreach (['../../etc/passwd', '4.2.0/..', '4.2.0 rc', '', '4.2.0?x=1'] as $invalidVersion) {
            $response = $controller->downloadPackage(
                new Request([], [], ['versionNumber' => $invalidVersion], [], [], [], json_encode([
                    'csrf' => $csrf,
                ], JSON_THROW_ON_ERROR)),
            );
            $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

            self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), $invalidVersion);
            self::assertSame(Translation::get('msgInvalidVersionNumber'), $payload['error']);
        }
    }

    /**
     * @throws \Exception
     */
    public function testUpdateDatabaseReturnsSuccessWhenUpdatesApplied(): void
    {
        $update = $this->createMock(Update::class);
        $update->method('applyUpdates')->willReturn(true);

        $controller = $this->createControllerWithDependencies(
            $this->createStub(Upgrade::class),
            $this->createStub(RemoteApiClient::class),
            $update,
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $container = $this->createAuthenticatedContainer();
        $controller->setContainer($container);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $csrf = $this->createValidUpdatePackageToken($session);

        $response = $controller->updateDatabase(new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrf,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('Database successfully updated.', $payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateDatabaseReturnsBadGatewayWhenExceptionIsThrown(): void
    {
        $update = $this->createMock(Update::class);
        $update->method('applyUpdates')->willThrowException(new Exception('broken update'));

        $controller = $this->createControllerWithDependencies(
            $this->createStub(Upgrade::class),
            $this->createStub(RemoteApiClient::class),
            $update,
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $container = $this->createAuthenticatedContainer();
        $controller->setContainer($container);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $csrf = $this->createValidUpdatePackageToken($session);

        $response = $controller->updateDatabase(new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrf,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertStringContainsString('broken update', $payload['error']);
    }

    /**
     * Streams the response the way the web server would, capturing the progress lines the
     * callbacks flush as well as the final JSON document.
     *
     * @return list<array<string, mixed>>
     */
    private function streamedDocuments(Response $response): array
    {
        self::assertInstanceOf(StreamedResponse::class, $response);

        // The progress callbacks call ob_flush(), which moves the inner buffer to the outer one.
        ob_start();
        ob_start();
        $response->sendContent();
        $inner = (string) ob_get_clean();
        $outer = (string) ob_get_clean();

        $documents = [];
        foreach (array_filter(explode("\n", $outer . $inner)) as $line) {
            $documents[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        }

        return $documents;
    }

    private function createTokenRequest(string $csrf): Request
    {
        return new Request([], [], [], [], [], [], json_encode(['csrf' => $csrf], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{0: UpdateController, 1: string}
     */
    private function createAuthorizedController(
        Upgrade $upgrade,
        ?EnvironmentConfigurator $configurator = null,
        bool $isMasterInstance = true,
    ): array {
        $controller = $this->createControllerWithDependencies(
            $upgrade,
            $this->createStub(RemoteApiClient::class),
            $this->createStub(Update::class),
            $configurator ?? $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub($isMasterInstance),
        );
        $container = $this->createAuthenticatedContainer();
        $controller->setContainer($container);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);

        return [$controller, $this->createValidUpdatePackageToken($session)];
    }

    /**
     * @throws \Exception
     */
    public function testHealthCheckReturnsBadRequestWhenFilesystemCheckFails(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->method('isMaintenanceEnabled')->willReturn(true);
        $upgrade->method('checkFilesystem')->willThrowException(new Exception('The folder /content/core/data is missing.'));

        $controller = $this->createControllerWithDependencies(
            $upgrade,
            $this->createStub(RemoteApiClient::class),
            $this->createStub(Update::class),
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->healthCheck();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('The folder /content/core/data is missing.', $payload['error']);
        self::assertArrayHasKey('dateLastChecked', $payload);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateCheckReturnsBadRequestWhenTheApiIsUnreachable(): void
    {
        $adminApi = $this->createMock(RemoteApiClient::class);
        $adminApi->method('getVersions')->willThrowException(new TransportException('api.phpmyfaq.de is unreachable.'));

        $controller = $this->createControllerWithDependencies(
            $this->createStub(Upgrade::class),
            $adminApi,
            $this->createStub(Update::class),
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->updateCheck();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('api.phpmyfaq.de is unreachable.', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDownloadPackageRejectsInvalidCsrfToken(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->expects($this->never())->method('downloadPackage');

        $controller = $this->createControllerWithDependencies(
            $upgrade,
            $this->createStub(RemoteApiClient::class),
            $this->createStub(Update::class),
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $request = $this->createTokenRequest('wrong-token');
        $request->attributes->set('versionNumber', '4.0.1');
        $response = $controller->downloadPackage($request);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testExtractPackageStreamsProgressAndSuccess(): void
    {
        $this->configuration->set('upgrade.lastDownloadedPackage', urlencode('/tmp/phpMyFAQ-4.0.1.zip'));
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade
            ->expects($this->once())
            ->method('extractPackage')
            ->with('/tmp/phpMyFAQ-4.0.1.zip', $this->isCallable())
            ->willReturnCallback(static function (string $path, callable $progressCallback): bool {
                $progressCallback('50%');
                return true;
            });
        [$controller, $csrf] = $this->createAuthorizedController($upgrade);

        $documents = $this->streamedDocuments($controller->extractPackage($this->createTokenRequest($csrf)));

        self::assertSame([
            ['progress' => '50%'],
            ['message' => Translation::get('extractSuccessful')],
        ], $documents);
    }

    /**
     * @throws \Exception
     */
    public function testExtractPackageStreamsAFailure(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->method('extractPackage')->willReturn(false);
        [$controller, $csrf] = $this->createAuthorizedController($upgrade);

        $documents = $this->streamedDocuments($controller->extractPackage($this->createTokenRequest($csrf)));

        self::assertSame([['error' => Translation::get('extractFailure')]], $documents);
    }

    /**
     * @throws \Exception
     */
    public function testExtractPackageStreamsTheExceptionMessage(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->method('extractPackage')->willThrowException(new Exception('Cannot open zipped download package.'));
        [$controller, $csrf] = $this->createAuthorizedController($upgrade);

        $documents = $this->streamedDocuments($controller->extractPackage($this->createTokenRequest($csrf)));

        self::assertCount(1, $documents);
        self::assertStringEndsWith('Cannot open zipped download package.', $documents[0]['error']);
    }

    /**
     * @throws \Exception
     */
    public function testExtractPackageRejectsInvalidCsrfToken(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->expects($this->never())->method('extractPackage');
        [$controller] = $this->createAuthorizedController($upgrade);

        $response = $controller->extractPackage($this->createTokenRequest('wrong-token'));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testCreateTemporaryBackupStreamsProgressAndSuccess(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade
            ->expects($this->once())
            ->method('createTemporaryBackup')
            ->with($this->matchesRegularExpression('/^[0-9a-f]{32}\.zip$/'), $this->isCallable())
            ->willReturnCallback(static function (string $name, callable $progressCallback): bool {
                $progressCallback('25%');
                return true;
            });
        [$controller, $csrf] = $this->createAuthorizedController($upgrade);

        $documents = $this->streamedDocuments($controller->createTemporaryBackup($this->createTokenRequest($csrf)));

        self::assertSame([['progress' => '25%'], ['success' => 'Backup successful']], $documents);
    }

    /**
     * @throws \Exception
     */
    public function testCreateTemporaryBackupStreamsAFailure(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->method('createTemporaryBackup')->willReturn(false);
        [$controller, $csrf] = $this->createAuthorizedController($upgrade);

        $documents = $this->streamedDocuments($controller->createTemporaryBackup($this->createTokenRequest($csrf)));

        self::assertSame([['error' => 'Backup failed']], $documents);
    }

    /**
     * @throws \Exception
     */
    public function testCreateTemporaryBackupStreamsTheExceptionMessage(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->method('createTemporaryBackup')->willThrowException(new Exception('Backup file already exists.'));
        [$controller, $csrf] = $this->createAuthorizedController($upgrade);

        $documents = $this->streamedDocuments($controller->createTemporaryBackup($this->createTokenRequest($csrf)));

        self::assertSame([['error' => 'Backup failed: Backup file already exists.']], $documents);
    }

    /**
     * @throws \Exception
     */
    public function testCreateTemporaryBackupRejectsInvalidCsrfToken(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->expects($this->never())->method('createTemporaryBackup');
        [$controller] = $this->createAuthorizedController($upgrade);

        $response = $controller->createTemporaryBackup($this->createTokenRequest('wrong-token'));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testInstallPackageStreamsProgressAndSuccess(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade
            ->expects($this->once())
            ->method('installPackage')
            ->willReturnCallback(static function (callable $progressCallback): bool {
                $progressCallback('10%');
                return true;
            });
        $configurator = $this->createMock(EnvironmentConfigurator::class);
        $configurator->expects($this->once())->method('adjustRewriteBaseHtaccess')->willReturn(true);
        [$controller, $csrf] = $this->createAuthorizedController($upgrade, $configurator);

        $documents = $this->streamedDocuments($controller->installPackage($this->createTokenRequest($csrf)));

        self::assertSame([['progress' => '10%'], ['success' => 'Package successfully installed.']], $documents);
    }

    /**
     * @throws \Exception
     */
    public function testInstallPackageStreamsAFailureWhenTheHtaccessCannotBeAdjusted(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->method('installPackage')->willReturn(true);
        $configurator = $this->createMock(EnvironmentConfigurator::class);
        $configurator->method('adjustRewriteBaseHtaccess')->willReturn(false);
        [$controller, $csrf] = $this->createAuthorizedController($upgrade, $configurator);

        $documents = $this->streamedDocuments($controller->installPackage($this->createTokenRequest($csrf)));

        self::assertSame([['error' => 'Install package failed']], $documents);
    }

    /**
     * @throws \Exception
     */
    public function testInstallPackageStreamsTheExceptionMessage(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->method('installPackage')->willThrowException(new Exception('The extracted package is missing.'));
        $configurator = $this->createMock(EnvironmentConfigurator::class);
        $configurator->expects($this->never())->method('adjustRewriteBaseHtaccess');
        [$controller, $csrf] = $this->createAuthorizedController($upgrade, $configurator);

        $documents = $this->streamedDocuments($controller->installPackage($this->createTokenRequest($csrf)));

        self::assertSame([['error' => 'Install package failed: The extracted package is missing.']], $documents);
    }

    /**
     * @throws \Exception
     */
    public function testInstallPackageRejectsInvalidCsrfToken(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->expects($this->never())->method('installPackage');
        [$controller] = $this->createAuthorizedController($upgrade);

        $response = $controller->installPackage($this->createTokenRequest('wrong-token'));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    /**
     * Builds a request as sent by the updater JavaScript of phpMyFAQ <= 4.1.8, which posts
     * to update-database without a body after install-package already replaced the PHP files.
     *
     * @param array<string, string|null> $headers
     */
    private function createLegacyUpdateDatabaseRequest(array $headers = []): Request
    {
        $server = [
            'HTTP_HOST' => 'faq.example.org',
            'HTTPS' => 'on',
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ];

        foreach ($headers as $name => $value) {
            if ($value === null) {
                unset($server[$name]);
                continue;
            }

            $server[$name] = $value;
        }

        return new Request([], [], [], [], [], $server, '');
    }

    private function createLegacyUpdateController(Update $update, bool $maintenanceMode): UpdateController
    {
        $this->configuration->set('main.maintenanceMode', $maintenanceMode ? 'true' : 'false');

        $controller = $this->createControllerWithDependencies(
            $this->createStub(Upgrade::class),
            $this->createStub(RemoteApiClient::class),
            $update,
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        return $controller;
    }

    public function testUpdateDatabaseAcceptsLegacyRequestWithoutBodyDuringMaintenance(): void
    {
        $update = $this->createMock(Update::class);
        $update->expects($this->once())->method('applyUpdates')->willReturn(true);
        $controller = $this->createLegacyUpdateController($update, true);

        $response = $controller->updateDatabase($this->createLegacyUpdateDatabaseRequest());

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertFalse(filter_var($this->configuration->get('main.maintenanceMode'), FILTER_VALIDATE_BOOLEAN));
    }

    public function testUpdateDatabaseAcceptsLegacyRequestWithMatchingOriginWithoutFetchMetadata(): void
    {
        $update = $this->createMock(Update::class);
        $update->expects($this->once())->method('applyUpdates')->willReturn(true);
        $controller = $this->createLegacyUpdateController($update, true);

        $response = $controller->updateDatabase($this->createLegacyUpdateDatabaseRequest([
            'HTTP_SEC_FETCH_SITE' => null,
            'HTTP_ORIGIN' => 'https://faq.example.org',
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * @return array<string, array{0: array<string, string|null>, 1: bool}>
     */
    public static function rejectedLegacyRequestProvider(): array
    {
        return [
            'cross-site fetch metadata' => [['HTTP_SEC_FETCH_SITE' => 'cross-site'], true],
            'same-site fetch metadata' => [['HTTP_SEC_FETCH_SITE' => 'same-site'], true],
            'foreign origin without fetch metadata' => [
                ['HTTP_SEC_FETCH_SITE' => null, 'HTTP_ORIGIN' => 'https://evil.example.com'],
                true,
            ],
            'no fetch metadata and no origin' => [['HTTP_SEC_FETCH_SITE' => null], true],
            'form content type' => [['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], true],
            'text/plain content type' => [['CONTENT_TYPE' => 'text/plain'], true],
            'maintenance mode disabled' => [[], false],
        ];
    }

    /**
     * @param array<string, string|null> $headers
     */
    #[DataProvider('rejectedLegacyRequestProvider')]
    public function testUpdateDatabaseRejectsUnsafeLegacyRequest(array $headers, bool $maintenanceMode): void
    {
        $update = $this->createMock(Update::class);
        $update->expects($this->never())->method('applyUpdates');
        $controller = $this->createLegacyUpdateController($update, $maintenanceMode);

        $response = $controller->updateDatabase($this->createLegacyUpdateDatabaseRequest($headers));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    public function testUpdateDatabaseRejectsSameOriginRequestWithBodyButWithoutCsrfToken(): void
    {
        $update = $this->createMock(Update::class);
        $update->expects($this->never())->method('applyUpdates');
        $controller = $this->createLegacyUpdateController($update, true);

        $request = $this->createLegacyUpdateDatabaseRequest();
        $request->initialize([], [], [], [], [], $request->server->all(), json_encode(['csrf' => '']));

        $response = $controller->updateDatabase($request);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function packageStepProvider(): array
    {
        return [
            'download-package' => ['downloadPackage', 'downloadPackage'],
            'extract-package' => ['extractPackage', 'extractPackage'],
            'create-temporary-backup' => ['createTemporaryBackup', 'createTemporaryBackup'],
            'install-package' => ['installPackage', 'installPackage'],
            'cleanup' => ['cleanUp', 'cleanUp'],
        ];
    }

    /**
     * The package steps write to the document root every instance of a multisite installation runs from.
     *
     * @throws \Exception
     */
    #[DataProvider('packageStepProvider')]
    public function testPackageStepIsForbiddenOnATenantInstance(string $action, string $upgradeMethod): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->expects($this->never())->method($upgradeMethod);
        [$controller, $csrf] = $this->createAuthorizedController($upgrade, isMasterInstance: false);

        $request = $this->createTokenRequest($csrf);
        $request->attributes->set('versionNumber', '99.0.0');

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('The online update is only available on the master instance.');
        $controller->{$action}($request);
    }

    /**
     * A tenant keeps its own tables in step with the code the master installed.
     *
     * @throws \Exception
     */
    public function testUpdateDatabaseIsAllowedOnATenantInstance(): void
    {
        $update = $this->createMock(Update::class);
        $update->expects($this->once())->method('applyUpdates')->willReturn(true);

        $controller = $this->createControllerWithDependencies(
            $this->createStub(Upgrade::class),
            $this->createStub(RemoteApiClient::class),
            $update,
            $this->createStub(EnvironmentConfigurator::class),
            $this->createSystemStub(isMasterInstance: false),
        );
        $container = $this->createAuthenticatedContainer();
        $controller->setContainer($container);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);

        $response = $controller->updateDatabase($this->createTokenRequest($this->createValidUpdatePackageToken(
            $session,
        )));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testDownloadPackageRefusesAReleaseOlderThanTheInstalledOne(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->method('isNightly')->willReturn(false);
        $upgrade->expects($this->never())->method('downloadPackage');
        [$controller, $csrf] = $this->createAuthorizedController($upgrade);

        $request = $this->createTokenRequest($csrf);
        $request->attributes->set('versionNumber', '4.0.16');
        $response = $controller->downloadPackage($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(
            sprintf(Translation::getString('msgDowngradeNotAllowed'), '4.0.16', System::getVersion()),
            $payload['error'],
        );
    }

    /**
     * @throws \Exception
     */
    public function testDownloadPackageAcceptsTheInstalledRelease(): void
    {
        $upgrade = $this->createMock(Upgrade::class);
        $upgrade->method('isNightly')->willReturn(false);
        $upgrade
            ->expects($this->once())
            ->method('downloadPackage')
            ->with(System::getVersion())
            ->willReturn('/tmp/phpmyfaq.zip');
        $upgrade->method('verifyPackage')->willReturn(true);
        [$controller, $csrf] = $this->createAuthorizedController($upgrade);

        $request = $this->createTokenRequest($csrf);
        $request->attributes->set('versionNumber', System::getVersion());
        $response = $controller->downloadPackage($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }
}
