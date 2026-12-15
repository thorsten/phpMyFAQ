<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use Monolog\Handler\TestHandler;
use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Auth\AuthDatabase;
use phpMyFAQ\Auth\AuthException;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User;
use phpMyFAQ\User\CurrentUser;
use phpMyFAQ\User\UserData;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(UserController::class)]
#[UsesNamespace('phpMyFAQ')]
final class UserControllerTest extends TestCase
{
    use AccessControlTestTrait;

    private Configuration $configuration;
    private Sqlite3 $dbHandle;
    private string $databasePath;
    private ?Configuration $previousConfiguration = null;
    private string $sessionId = '';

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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-user-controller-');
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

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $this->sessionId = 'pmf-admin-user-' . bin2hex(random_bytes(8));
        session_id($this->sessionId);
        session_start();
        $_SERVER['REQUEST_TIME'] = time();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
            session_id($this->sessionId);
            session_start();
            $_SESSION = [];
            session_destroy();
        }
        session_id('');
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

    private function createController(): UserController
    {
        return new UserController($this->createStub(CurrentUser::class));
    }

    private function createAuthenticatedContainer(): ContainerInterface
    {
        return $this->createAuthenticatedContainerWithAdminLog($this->createStub(AdminLog::class));
    }

    private function createAuthenticatedContainerWithAdminLog(
        AdminLog $adminLog,
        ?CurrentUser $currentUser = null,
    ): ContainerInterface {
        $currentUser ??= $this->createActingUserMock();

        $session = new Session(new MockArraySessionStorage());

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session, $adminLog) {
                return match ($id) {
                    'phpmyfaq.configuration' => $this->configuration,
                    'phpmyfaq.user.current_user' => $currentUser,
                    'session' => $session,
                    'phpmyfaq.admin.admin-log' => $adminLog,
                    default => null,
                };
            });

        return $container;
    }

    private function createActingUserMock(): CurrentUser&MockObject
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => $userId === 1
                && in_array(
                    $right,
                    [
                        PermissionType::USER_ADD->value,
                        PermissionType::USER_EDIT->value,
                        PermissionType::USER_DELETE->value,
                    ],
                    true,
                ),
            );

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('isSuperAdmin')->willReturn(true);

        return $currentUser;
    }

    /**
     * The acting user is user 1, so passing user 1 as the target drives the
     * self-service branch of overwritePassword(). Its auth driver accepts
     * $verifiablePassword and throws for everything else, exactly like
     * AuthDatabase::checkCredentials().
     */
    private function createSelfServiceContainer(
        string $verifiablePassword,
        bool $stepUpLockedOut = false,
    ): ContainerInterface {
        $authDriver = $this->createMock(AuthDatabase::class);
        $authDriver
            ->method('checkCredentials')
            ->willReturnCallback(static function (string $login, string $password) use ($verifiablePassword): bool {
                if (hash_equals($verifiablePassword, $password)) {
                    return true;
                }

                throw new AuthException('ERROR_USER_INCORRECT_PASSWORD');
            });

        $currentUser = $this->createActingUserMock();
        $currentUser->method('getLogin')->willReturn('admin');
        $currentUser->method('getAuthContainer')->willReturn([$authDriver]);
        $currentUser->method('isStepUpLockedOut')->willReturn($stepUpLockedOut);

        return $this->createAuthenticatedContainerWithAdminLog($this->createStub(AdminLog::class), $currentUser);
    }

    private function seedCurrentUserSession(): void
    {
        $_SESSION[CurrentUser::SESSION_CURRENT_USER] = 1;
        $_SESSION[CurrentUser::SESSION_ID_TIMESTAMP] = (int) $_SERVER['REQUEST_TIME'];

        $this->dbHandle->query(sprintf(
            "UPDATE faquser SET session_id = '%s', session_timestamp = %d, ip = '127.0.0.1' WHERE user_id = 1",
            $this->sessionId,
            (int) $_SERVER['REQUEST_TIME'],
        ));
    }

    private function seedManagedUser(
        string $login = 'managed-user',
        string $status = 'active',
        int $isSuperAdmin = 0,
        int $twoFactorEnabled = 0,
        string $lastModified = '20260101010101',
    ): int {
        $userId = (int) $this->dbHandle->nextId('faquser', 'user_id');

        self::assertNotFalse($this->dbHandle->query(sprintf(
            "INSERT INTO faquser (
                user_id, login, session_id, session_timestamp, ip, account_status, last_login, auth_source, member_since,
                remember_me, success, is_superadmin, login_attempts, refresh_token, access_token, code_verifier, jwt, webauthnkeys
            ) VALUES (
                %d, '%s', '', 0, '', '%s', '20230101120000', 'local', '20230101120000',
                '', 1, %d, 0, NULL, NULL, NULL, NULL, NULL
            )",
            $userId,
            $this->dbHandle->escape($login),
            $this->dbHandle->escape($status),
            $isSuperAdmin,
        )));

        self::assertNotFalse($this->dbHandle->query(sprintf(
            "INSERT INTO faquserdata (user_id, last_modified, display_name, email, is_visible, twofactor_enabled, secret)
             VALUES (%d, '%s', '%s', '%s', 1, %d, 'test-secret')",
            $userId,
            $this->dbHandle->escape($lastModified),
            $this->dbHandle->escape('Display ' . $login),
            $this->dbHandle->escape($login . '@example.com'),
            $twoFactorEnabled,
        )));

        return $userId;
    }

    /**
     * @throws \Exception
     */
    private function createValidCsrfToken(Session $session, string $page): string
    {
        Token::resetInstanceForTests();
        $token = Token::getInstance($session)->getTokenString($page);
        $_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)] = $token;

        return $token;
    }

    /**
     * Builds a non-SuperAdmin acting user that holds the USER_EDIT permission gate.
     */
    private function buildActingUser(int $userId, bool $isSuperAdmin): CurrentUser
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);

        $actingUser = $this->createMock(CurrentUser::class);
        $actingUser->perm = $permission;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn($userId);
        $actingUser->method('isSuperAdmin')->willReturn($isSuperAdmin);

        return $actingUser;
    }

    /**
     * Builds a controller whose container exposes the given session and acting user.
     *
     * @throws \Exception
     */
    private function buildController(
        Session $session,
        CurrentUser $actingUser,
        ?CurrentUser $userService = null,
    ): UserController {
        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($actingUser, $session) {
                return match ($id) {
                    'phpmyfaq.configuration' => $this->configuration,
                    'phpmyfaq.user.current_user' => $actingUser,
                    'session' => $session,
                    'phpmyfaq.admin.admin-log' => $this->createStub(AdminLog::class),
                    default => null,
                };
            });

        $controller = new UserController($userService ?? $this->createStub(CurrentUser::class));
        $controller->setContainer($container);

        return $controller;
    }

    /**
     * Primes a valid CSRF token for the given page in the supplied session.
     *
     * @throws \Exception
     */
    private function primeCsrf(Session $session, string $page): string
    {
        Token::resetInstanceForTests();
        $token = Token::getInstance($session)->getTokenString($page);
        $_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)] = $token;

        return $token;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws \JsonException
     */
    private function jsonRequest(array $data): Request
    {
        return new Request([], [], [], [], [], [], json_encode($data, JSON_THROW_ON_ERROR));
    }

    /**
     * @throws \Exception
     */
    public function testListRequiresUserPermission(): void
    {
        $request = new Request();
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'list', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testCsvExportRequiresUserPermission(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'csvExport', $this->createGuestContainer(), new Request());
        $controller->csvExport();
    }

    /**
     * @throws \Exception
     */
    public function testUserDataRequiresUserPermission(): void
    {
        $request = new Request([], [], ['userId' => 1]);
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'userData', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testUserPermissionsRequiresUserPermission(): void
    {
        $request = new Request([], [], ['userId' => 1]);
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'userPermissions', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testActivateRequiresUserPermission(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'test-token',
            'userId' => 1,
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'activate', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testOverwritePasswordRequiresUserPermission(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'userId' => 1,
            'csrf' => 'test-token',
            'newPassword' => 'password123',
            'passwordRepeat' => 'password123',
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'overwritePassword', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteUserRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'test-token',
            'userId' => 1,
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'deleteUser', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testAddUserRequiresUserPermission(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'test-token',
            'userName' => 'new-user',
            'realName' => 'New User',
            'email' => 'new-user@example.com',
            'automaticPassword' => true,
            'password' => '',
            'passwordConfirm' => '',
            'isSuperAdmin' => false,
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'addUser', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testListReturnsUsersForAuthenticatedUser(): void
    {
        $this->seedCurrentUserSession();

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->list(new Request());
        $payload = json_decode((string) $response->getContent(), false, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertNotEmpty($payload);
        self::assertSame('admin', $payload[1]->userName);
    }

    /**
     * @throws \Exception
     */
    public function testCsvExportReturnsCsvForAuthenticatedUser(): void
    {
        $this->seedCurrentUserSession();

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->csvExport();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('text/csv', $response->headers->get('Content-Type'));
        self::assertStringContainsString('Username', (string) $response->getContent());
        self::assertStringContainsString('admin', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testUserDataReturnsMappedUserDataForAuthenticatedUser(): void
    {
        $userService = $this->createMock(CurrentUser::class);
        $userData = $this->createMock(UserData::class);
        $userData
            ->expects($this->once())
            ->method('get')
            ->with('*')
            ->willReturn([
                'display_name' => 'Admin User',
                'is_visible' => 1,
                'twofactor_enabled' => 0,
                'last_modified' => '20260101010101',
            ]);
        $userService->method('userData')->willReturn($userData);
        $userService->method('getUserById')->willReturn(true);
        $userService->method('getUserId')->willReturn(1);
        $userService->method('getStatus')->willReturn('protected');
        $userService->method('getLogin')->willReturn('admin');
        $userService->method('isSuperAdmin')->willReturn(true);
        $userService->method('getUserAuthSource')->willReturn('local');
        $userService->method('getWebAuthnKeys')->willReturn('[{"key":"K","id":[1]}]');

        $controller = new UserController($userService);
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->userData(new Request([], [], ['userId' => 1]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(1, $payload['userId']);
        self::assertSame('admin', $payload['login']);
        self::assertSame('Admin User', $payload['displayName']);
        self::assertTrue($payload['isSuperadmin']);
        // Only the fact that passkeys exist is exposed, never the keys themselves.
        self::assertTrue($payload['hasPasskeys']);
        self::assertArrayNotHasKey('webauthnkeys', $payload);
    }

    /**
     * An administrator can strip every passkey from an account, e.g. one planted while the
     * account was compromised.
     *
     * @throws \Exception
     */
    public function testEditUserRevokesThePasskeysWhenAsked(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser(login: 'passkey-user', lastModified: '20260228093848');
        self::assertNotFalse($this->dbHandle->query(sprintf(
            "UPDATE faquser SET webauthnkeys = '[{\"id\":[9],\"key\":\"planted\"}]' WHERE user_id = %d",
            $managedUserId,
        )));

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-data');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'userId' => $managedUserId,
            'display_name' => 'Passkey User',
            'email' => 'passkey-user@example.com',
            'last_modified' => '20260228093848',
            'user_status' => 'active',
            'is_superadmin' => false,
            'overwrite_twofactor' => 'off',
            'revoke_passkeys' => 'on',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->editUser($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $result = $this->dbHandle->query(sprintf(
            'SELECT webauthnkeys FROM faquser WHERE user_id = %d',
            $managedUserId,
        ));
        self::assertSame('', (string) $this->dbHandle->fetchArray($result)['webauthnkeys']);
    }

    /**
     * @throws \Exception
     */
    public function testActivateReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $this->seedCurrentUserSession();

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'invalid-token',
            'userId' => 1,
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->activate($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testOverwritePasswordReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $this->seedCurrentUserSession();

        $request = new Request([], [], [], [], [], [], json_encode([
            'userId' => 1,
            'csrf' => 'invalid-token',
            'newPassword' => 'password123',
            'passwordRepeat' => 'password123',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->overwritePassword($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteUserReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $this->seedCurrentUserSession();

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'invalid-token',
            'userId' => 2,
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->deleteUser($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testListReturnsFilteredUsersForAuthenticatedUser(): void
    {
        $this->seedCurrentUserSession();

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->list(new Request(['filter' => 'adm']));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertNotEmpty($payload);
        self::assertSame('admin', $payload[0]['label']);
        self::assertSame(1, $payload[0]['value']);
    }

    /**
     * @throws \Exception
     */
    public function testUserPermissionsReturnsRightsForAuthenticatedUser(): void
    {
        $this->seedCurrentUserSession();

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->userPermissions(new Request([], [], ['userId' => 1]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertIsArray($payload);
    }

    /**
     * @throws \Exception
     */
    public function testOverwritePasswordReturnsBadRequestForShortPasswordWithValidCsrf(): void
    {
        $this->seedCurrentUserSession();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'overwrite-password');

        $request = new Request([], [], [], [], [], [], json_encode([
            'userId' => 1,
            'csrf' => $token,
            'newPassword' => 'short',
            'passwordRepeat' => 'short',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->overwritePassword($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgPasswordTooShort'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testActivateReturnsBadRequestForAlreadyActiveUserWithValidCsrf(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser(login: 'active-user', status: 'active');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'activate-user');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'userId' => $managedUserId,
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->activate($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('active', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testOverwritePasswordReturnsBadRequestForMismatchedPasswordsWithValidCsrf(): void
    {
        $this->seedCurrentUserSession();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'overwrite-password');

        $request = new Request([], [], [], [], [], [], json_encode([
            'userId' => 1,
            'csrf' => $token,
            'newPassword' => 'password123',
            'passwordRepeat' => 'password124',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->overwritePassword($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgPasswordsMustBeEqual'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testAddUserReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $this->seedCurrentUserSession();

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
            'userName' => 'new-user',
            'realName' => 'New User',
            'email' => 'new-user@example.com',
            'automaticPassword' => true,
            'password' => '',
            'passwordConfirm' => '',
            'isSuperAdmin' => false,
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->addUser($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testAddUserReturnsValidationErrorsWithValidCsrf(): void
    {
        $this->seedCurrentUserSession();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'add-user');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'userName' => '***',
            'realName' => '',
            'email' => 'invalid-email',
            'automaticPassword' => false,
            'password' => 'short',
            'passwordConfirm' => 'tiny',
            'isSuperAdmin' => false,
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->addUser($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertContains(Translation::get('ad_user_error_loginInvalid'), $payload);
        self::assertContains(Translation::get('ad_user_error_noRealName'), $payload);
        self::assertContains(Translation::get('ad_user_error_noEmail'), $payload);
        self::assertContains(Translation::get('ad_passwd_fail'), $payload);
    }

    /**
     * @throws \Exception
     */
    public function testOverwritePasswordReturnsSuccessWithValidCsrf(): void
    {
        $this->seedCurrentUserSession();
        // A self-service change proved the current password: the user's own passkeys stay.
        self::assertNotFalse($this->dbHandle->query(
            "UPDATE faquser SET webauthnkeys = '[{\"id\":[1],\"key\":\"own\"}]' WHERE user_id = 1",
        ));

        $container = $this->createSelfServiceContainer('current-password-123');
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'overwrite-password');

        $currentUser = $container->get('phpmyfaq.user.current_user');
        self::assertInstanceOf(MockObject::class, $currentUser);
        $currentUser->expects($this->once())->method('stepUpSuccess')->willReturn(true);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userId' => 1,
            'csrf' => $token,
            'currentPassword' => 'current-password-123',
            'newPassword' => 'updatedPassword123',
            'passwordRepeat' => 'updatedPassword123',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->overwritePassword($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_passwdsuc'), $payload['success']);

        $result = $this->dbHandle->query('SELECT webauthnkeys FROM faquser WHERE user_id = 1');
        self::assertSame('[{"id":[1],"key":"own"}]', $this->dbHandle->fetchArray($result)['webauthnkeys']);
    }

    /**
     * Changing your own password requires the current one, so a stolen session or
     * CSRF token alone cannot take the account over (CWE-620).
     *
     * @throws \Exception
     */
    public function testOverwritePasswordRejectsSelfServiceWithoutTheCurrentPassword(): void
    {
        $this->seedCurrentUserSession();

        $container = $this->createSelfServiceContainer('current-password-123');
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'overwrite-password');

        $currentUser = $container->get('phpmyfaq.user.current_user');
        self::assertInstanceOf(MockObject::class, $currentUser);
        $currentUser->expects($this->once())->method('stepUpFailure')->willReturn(true);
        $currentUser->expects($this->never())->method('updateSessionId');

        $request = new Request([], [], [], [], [], [], json_encode([
            'userId' => 1,
            'csrf' => $token,
            'newPassword' => 'updatedPassword123',
            'passwordRepeat' => 'updatedPassword123',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->overwritePassword($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('ad_passwd_fail'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testOverwritePasswordConsumesTheFailureBudgetOnAWrongCurrentPassword(): void
    {
        $this->seedCurrentUserSession();

        $container = $this->createSelfServiceContainer('current-password-123');
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'overwrite-password');

        $currentUser = $container->get('phpmyfaq.user.current_user');
        self::assertInstanceOf(MockObject::class, $currentUser);
        $currentUser->expects($this->once())->method('stepUpFailure')->willReturn(true);
        $currentUser->expects($this->never())->method('stepUpSuccess');

        $request = new Request([], [], [], [], [], [], json_encode([
            'userId' => 1,
            'csrf' => $token,
            'currentPassword' => 'wrong-password-123',
            'newPassword' => 'updatedPassword123',
            'passwordRepeat' => 'updatedPassword123',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->overwritePassword($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('ad_passwd_fail'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testOverwritePasswordRefusesSelfServiceWhileStepUpIsLockedOut(): void
    {
        $this->seedCurrentUserSession();

        $container = $this->createSelfServiceContainer('current-password-123', stepUpLockedOut: true);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'overwrite-password');

        $currentUser = $container->get('phpmyfaq.user.current_user');
        self::assertInstanceOf(MockObject::class, $currentUser);
        $currentUser->expects($this->never())->method('stepUpFailure');
        $currentUser->expects($this->never())->method('updateSessionId');

        $request = new Request([], [], [], [], [], [], json_encode([
            'userId' => 1,
            'csrf' => $token,
            'currentPassword' => 'current-password-123',
            'newPassword' => 'updatedPassword123',
            'passwordRepeat' => 'updatedPassword123',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->overwritePassword($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
        self::assertSame(Translation::get('msgStepUpLockedOut'), $payload['error']);
    }

    /**
     * A SuperAdmin resetting someone else's password is an admin reset, not a
     * step-up: it must keep working without a current password.
     *
     * @throws \Exception
     */
    public function testOverwritePasswordForAnotherUserNeedsNoCurrentPassword(): void
    {
        $this->seedCurrentUserSession();
        $targetUserId = $this->seedManagedUser('password-reset-target');
        self::assertNotFalse($this->dbHandle->query(
            "INSERT INTO faquserlogin (login, pass, domain) VALUES ('password-reset-target', 'old-hash', '')",
        ));
        // A passkey whoever held the account before may have planted; the reset must remove it.
        self::assertNotFalse($this->dbHandle->query(sprintf(
            "UPDATE faquser SET webauthnkeys = '[{\"id\":[9],\"key\":\"planted\"}]' WHERE user_id = %d",
            $targetUserId,
        )));

        $container = $this->createSelfServiceContainer('current-password-123');
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'overwrite-password');

        $currentUser = $container->get('phpmyfaq.user.current_user');
        self::assertInstanceOf(MockObject::class, $currentUser);
        $currentUser->expects($this->never())->method('stepUpFailure');
        $currentUser->expects($this->never())->method('stepUpSuccess');

        $request = new Request([], [], [], [], [], [], json_encode([
            'userId' => $targetUserId,
            'csrf' => $token,
            'newPassword' => 'updatedPassword123',
            'passwordRepeat' => 'updatedPassword123',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->overwritePassword($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_passwdsuc'), $payload['success']);

        $result = $this->dbHandle->query(sprintf('SELECT webauthnkeys FROM faquser WHERE user_id = %d', $targetUserId));
        self::assertSame('', (string) $this->dbHandle->fetchArray($result)['webauthnkeys']);
    }

    /**
     * @throws \Exception
     */
    public function testEditUserReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $this->seedCurrentUserSession();

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'invalid-token',
            'userId' => 2,
            'display_name' => 'Editor User',
            'email' => 'editor@example.com',
            'last_modified' => '20260101010101',
            'user_status' => 'active',
            'is_superadmin' => false,
            'overwrite_twofactor' => 'off',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->editUser($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testEditUserReturnsBadRequestForMissingUserIdWithValidCsrf(): void
    {
        $this->seedCurrentUserSession();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-data');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'userId' => 0,
            'display_name' => 'Editor User',
            'email' => 'editor@example.com',
            'last_modified' => '20260101010101',
            'user_status' => 'active',
            'is_superadmin' => false,
            'overwrite_twofactor' => 'off',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->editUser($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_error_noId'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testEditUserReturnsSuccessWithValidCsrf(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser(login: 'test-user-edit', status: 'active');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-data');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'userId' => $managedUserId,
            'display_name' => 'Edited Test User',
            'email' => 'edited-test-user@example.com',
            'last_modified' => '20260101010101',
            'user_status' => 'active',
            'is_superadmin' => false,
            'overwrite_twofactor' => 'off',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->editUser($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
        self::assertStringContainsString('test-user-edit', $payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testEditUserResetsTwoFactorAndLogsPrivilegeChanges(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser(
            login: 'privileged-user',
            status: 'active',
            isSuperAdmin: 0,
            twoFactorEnabled: 1,
            lastModified: '20260228093848',
        );

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->exactly(4))
            ->method('log')
            ->with($this->anything(), $this->callback(static function (string $message): bool {
                static $expectedFragments = [
                    'auth-2fa-reset:',
                    'user-status-changed:',
                    'user-superadmin-granted:',
                    'user-edit:',
                ];

                $expectedFragment = array_shift($expectedFragments);
                return $expectedFragment !== null && str_contains($message, $expectedFragment);
            }));

        $container = $this->createAuthenticatedContainerWithAdminLog($adminLog);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-data');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'userId' => $managedUserId,
            'display_name' => 'Privileged Test User',
            'email' => 'privileged-test-user@example.com',
            'last_modified' => '20260228093848',
            'user_status' => 'protected',
            'is_superadmin' => true,
            'overwrite_twofactor' => 'on',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->editUser($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateUserRightsReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $this->seedCurrentUserSession();

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'invalid-token',
            'userId' => 2,
            'userRights' => [1, 2],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->updateUserRights($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateUserRightsReturnsBadRequestForMissingUserIdWithValidCsrf(): void
    {
        $this->seedCurrentUserSession();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-rights');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'userId' => 0,
            'userRights' => [1, 2],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->updateUserRights($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_error_noId'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteUserReturnsBadRequestForProtectedUserWithValidCsrf(): void
    {
        $this->seedCurrentUserSession();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-user');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'userId' => 1,
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->deleteUser($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_error_protectedAccount'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testAddUserReturnsDuplicateLoginErrorWithValidCsrf(): void
    {
        $this->seedCurrentUserSession();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'add-user');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'userName' => 'admin',
            'realName' => 'Admin Duplicate',
            'email' => 'duplicate-admin@example.com',
            'automaticPassword' => false,
            'password' => 'password123',
            'passwordConfirm' => 'password123',
            'isSuperAdmin' => false,
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->addUser($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertContains(Translation::get('ad_adus_exerr'), $payload);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateUserRightsReturnsSuccessWithValidCsrf(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser(login: 'rights-target');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-rights');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'userId' => $managedUserId,
            'userRights' => [1, 2],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->updateUserRights($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
        self::assertSame([1, 2], $this->userRightIds($managedUserId));
    }

    /**
     * Rights are re-read from the database on every request, so there is no need to
     * terminate the session of the acting admin - doing so logs them out right after
     * saving their own rights (see #4764).
     *
     * @throws \Exception
     */
    public function testUpdateUserRightsKeepsOwnSessionAliveOnSelfEdit(): void
    {
        $this->seedCurrentUserSession();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-rights');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->updateUserRights($this->jsonRequest([
            'csrfToken' => $token,
            'userId' => 1,
            'userRights' => [1, 2],
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame($this->sessionId, $this->sessionIdOfUser(1));
    }

    /**
     * @throws \Exception
     */
    public function testUpdateUserRightsTerminatesSessionOfOtherUser(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser();
        $this->dbHandle->query(sprintf(
            "UPDATE faquser SET session_id = 'managed-session' WHERE user_id = %d",
            $managedUserId,
        ));

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-rights');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->updateUserRights($this->jsonRequest([
            'csrfToken' => $token,
            'userId' => $managedUserId,
            'userRights' => [1],
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertNull($this->sessionIdOfUser($managedUserId));
    }

    /**
     * The rights are written when the session of the account cannot be ended, so the answer stays
     * the success it was and the failure is logged.
     *
     * @throws \Exception
     */
    public function testUpdateUserRightsLogsASessionThatCannotBeEnded(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser();
        $this->dbHandle->query(sprintf(
            "UPDATE faquser SET session_id = 'managed-session' WHERE user_id = %d",
            $managedUserId,
        ));
        self::assertNotFalse($this->dbHandle->query(
            'CREATE TRIGGER refuse_session_end BEFORE UPDATE OF session_id ON faquser '
            . "WHEN NEW.session_id IS NULL BEGIN SELECT RAISE(ABORT, 'refused'); END",
        ));
        $logHandler = new TestHandler();
        $this->configuration->getLogger()->pushHandler($logHandler);

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-rights');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->updateUserRights($this->jsonRequest([
            'csrfToken' => $token,
            'userId' => $managedUserId,
            'userRights' => [1],
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('managed-session', $this->sessionIdOfUser($managedUserId));
        self::assertTrue($logHandler->hasErrorThatContains(sprintf(
            'Terminating session of user %d failed',
            $managedUserId,
        )));
    }

    /**
     * A failed save has already revoked the rights and may have granted some of them again, so
     * the account's rights changed: the change is logged as incomplete and the account's session
     * ends, while the answer stays the error it was.
     *
     * @throws \Exception
     */
    public function testUpdateUserRightsLogsAPartlyWrittenSaveAndTerminatesTheSession(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser();
        $this->dbHandle->query(sprintf(
            "UPDATE faquser SET session_id = 'managed-session' WHERE user_id = %d",
            $managedUserId,
        ));
        self::assertNotFalse($this->dbHandle->query(
            "CREATE TRIGGER refuse_user_rights BEFORE INSERT ON faquser_right BEGIN SELECT RAISE(ABORT, 'refused'); END",
        ));

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->once())
            ->method('log')
            ->with($this->anything(), 'user-change-permissions (incomplete):' . $managedUserId);

        $container = $this->createAuthenticatedContainerWithAdminLog($adminLog);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-rights');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->updateUserRights($this->jsonRequest([
            'csrfToken' => $token,
            'userId' => $managedUserId,
            'userRights' => [1],
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_msg_mysqlerr'), $payload['error']);
        self::assertNull($this->sessionIdOfUser($managedUserId));
    }

    private function sessionIdOfUser(int $userId): ?string
    {
        $result = $this->dbHandle->query(sprintf('SELECT session_id FROM faquser WHERE user_id = %d', $userId));
        $row = $this->dbHandle->fetchArray($result);
        self::assertIsArray($row);

        return $row['session_id'] === null ? null : (string) $row['session_id'];
    }

    /**
     * @throws \Exception
     */
    public function testListUserLanguageRestrictionsRequiresUserPermission(): void
    {
        $request = new Request([], [], ['userId' => 1]);
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'listUserLanguageRestrictions', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testListUserLanguageRestrictionsReturnsEmptyWhenNoneSet(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser();

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->listUserLanguageRestrictions(new Request([], [], ['userId' => $managedUserId]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([], $payload);
    }

    /**
     * @throws \Exception
     */
    public function testSaveUserLanguageRestrictionsRequiresUserPermission(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'saveUserLanguageRestrictions', $this->createGuestContainer(), new Request(content: '{}'));
    }

    /**
     * @throws \Exception
     */
    public function testSaveUserLanguageRestrictionsReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser();

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'invalid-token',
            'userId' => $managedUserId,
            'rightId' => 1,
            'languages' => ['en'],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->saveUserLanguageRestrictions($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testSaveUserLanguageRestrictionsReturnsBadRequestForMissingUserIdWithValidCsrf(): void
    {
        $this->seedCurrentUserSession();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-language-restrictions');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'userId' => 0,
            'rightId' => 1,
            'languages' => ['en'],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->saveUserLanguageRestrictions($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_error_noId'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testSaveUserLanguageRestrictionsSavesAndSkipsUnsupportedLanguagesWithValidCsrf(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-language-restrictions');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'userId' => $managedUserId,
            'rightId' => 1,
            'languages' => ['en', 'not-a-language'],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->saveUserLanguageRestrictions($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);

        $listResponse = $controller->listUserLanguageRestrictions(new Request([], [], ['userId' => $managedUserId]));
        $listPayload = json_decode((string) $listResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['1' => ['en']], $listPayload);
    }

    /**
     * A non-SuperAdmin acting user restricted to 'de' for a right must not be able to grant
     * another user 'fr' access for that same right (privilege escalation via language grant).
     *
     * @throws \Exception
     */
    public function testSaveUserLanguageRestrictionsRejectsLanguageNotHeldByNonSuperAdmin(): void
    {
        $session = new Session(new MockArraySessionStorage());

        $permission = $this->createMock(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission->method('getScopeForRight')->willReturn(RightScope::ofGrants(new RightGrant(languages: ['de'])));

        $actingUser = $this->createMock(CurrentUser::class);
        $actingUser->perm = $permission;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn(5);
        $actingUser->method('isSuperAdmin')->willReturn(false);

        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-language-restrictions');

        $request = $this->jsonRequest([
            'csrfToken' => $csrf,
            'userId' => 1,
            'rightId' => 1,
            'languages' => ['fr'],
        ]);

        $response = $controller->saveUserLanguageRestrictions($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * An empty language list clears every restriction row, which the permission model
     * reads as "all languages". A restricted acting user must not be able to use it to
     * widen a right beyond their own scope.
     *
     * @throws \Exception
     */
    public function testSaveUserLanguageRestrictionsRejectsEmptyListFromRestrictedNonSuperAdmin(): void
    {
        $session = new Session(new MockArraySessionStorage());

        $permission = $this->createMock(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission->method('getScopeForRight')->willReturn(RightScope::ofGrants(new RightGrant(languages: ['de'])));

        $actingUser = $this->createMock(CurrentUser::class);
        $actingUser->perm = $permission;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn(5);
        $actingUser->method('isSuperAdmin')->willReturn(false);

        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-language-restrictions');

        $request = $this->jsonRequest([
            'csrfToken' => $csrf,
            'userId' => 1,
            'rightId' => 1,
            'languages' => [],
        ]);

        $response = $controller->saveUserLanguageRestrictions($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * "German only" through one grant and "category 1 only" through another: a direct user
     * right is never category-restricted, so neither an unrestricted list nor English (held in
     * category 1 only) may be handed out.
     *
     * @param array<string> $languages
     * @throws \Exception
     */
    #[DataProvider('languagesNotHeldInEveryCategoryProvider')]
    public function testSaveUserLanguageRestrictionsRejectsLanguagesNotHeldInEveryCategory(array $languages): void
    {
        $session = new Session(new MockArraySessionStorage());

        $controller = $this->buildController($session, $this->buildSeparatelyGrantedActingUser());
        $csrf = $this->primeCsrf($session, 'update-user-language-restrictions');

        $response = $controller->saveUserLanguageRestrictions($this->jsonRequest([
            'csrfToken' => $csrf,
            'userId' => 1,
            'rightId' => 1,
            'languages' => $languages,
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @return array<string, array{array<string>}>
     */
    public static function languagesNotHeldInEveryCategoryProvider(): array
    {
        return [
            'unrestricted' => [[]],
            'held in one category only' => [['en']],
            'held together with one that is not' => [['de', 'en']],
        ];
    }

    /**
     * Unticking a right keeps its restrictions and the panel then submits an empty list for it.
     * The refusal has to say what stays stored instead of a bare "not authorized".
     *
     * @throws \Exception
     */
    public function testSaveUserLanguageRestrictionsNamesTheStoredRestrictionsThatMayNotBeCleared(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser();

        $managedUser = new User($this->configuration);
        self::assertTrue($managedUser->getUserById($managedUserId));
        self::assertInstanceOf(BasicPermission::class, $managedUser->perm);
        self::assertFalse($managedUser->perm->checkUserRight($managedUserId, 3));
        $managedUser->perm->setUserLanguageRestrictions($managedUserId, 3, ['de']);

        $session = new Session(new MockArraySessionStorage());
        $controller = $this->buildController($session, $this->buildSeparatelyGrantedActingUser());
        $csrf = $this->primeCsrf($session, 'update-user-language-restrictions');

        $response = $controller->saveUserLanguageRestrictions($this->jsonRequest([
            'csrfToken' => $csrf,
            'userId' => $managedUserId,
            'rightId' => 3,
            'languages' => [],
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $rightName = Translation::get('permission::' . $managedUser->perm->getRightData(3)['name']);
        self::assertIsString($rightName);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(
            sprintf(Translation::get('ad_language_restrictions_kept'), $rightName, 'Deutsch'),
            $payload['error'],
        );
        self::assertSame(['de'], $managedUser->perm->getUserLanguageRestrictions($managedUserId, 3));
    }

    /**
     * The German grant is not category-restricted, so German may be handed out.
     *
     * @throws \Exception
     */
    public function testSaveUserLanguageRestrictionsAcceptsLanguageHeldInEveryCategory(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser();

        $session = new Session(new MockArraySessionStorage());

        $controller = $this->buildController($session, $this->buildSeparatelyGrantedActingUser());
        $csrf = $this->primeCsrf($session, 'update-user-language-restrictions');

        $response = $controller->saveUserLanguageRestrictions($this->jsonRequest([
            'csrfToken' => $csrf,
            'userId' => $managedUserId,
            'rightId' => 1,
            'languages' => ['de'],
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);
    }

    /**
     * A non-SuperAdmin holding every right through two separate grants: one limited to German,
     * one limited to category 1.
     */
    private function buildSeparatelyGrantedActingUser(): CurrentUser
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission
            ->method('getScopeForRight')
            ->willReturn(RightScope::ofGrants(new RightGrant(languages: ['de']), new RightGrant([1])));

        $actingUser = $this->createMock(CurrentUser::class);
        $actingUser->perm = $permission;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn(5);
        $actingUser->method('isSuperAdmin')->willReturn(false);

        return $actingUser;
    }

    /**
     * A list of only unsupported codes filters down to an empty set, which would
     * otherwise be persisted as "unrestricted".
     *
     * @throws \Exception
     */
    public function testSaveUserLanguageRestrictionsRejectsOnlyUnsupportedLanguageCodes(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-language-restrictions');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->saveUserLanguageRestrictions($this->jsonRequest([
            'csrfToken' => $token,
            'userId' => $managedUserId,
            'rightId' => 1,
            'languages' => ['not-a-language'],
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('No supported language code provided.', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testSaveUserLanguageRestrictionsRejectsUnknownUserId(): void
    {
        $this->seedCurrentUserSession();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-language-restrictions');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->saveUserLanguageRestrictions($this->jsonRequest([
            'csrfToken' => $token,
            'userId' => 999999,
            'rightId' => 1,
            'languages' => ['en'],
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_error_noId'), $payload['error']);
    }

    public function testEditUserNonSuperAdminCannotGrantSuperAdminFlag(): void
    {
        $session = new Session(new MockArraySessionStorage());
        // Acting user holds USER_EDIT but is NOT a SuperAdmin.
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-data');

        $request = $this->jsonRequest([
            'userId' => 5, // even self-service must not be able to escalate
            'csrfToken' => $csrf,
            'display_name' => 'Editor',
            'email' => 'editor@example.com',
            'last_modified' => '',
            'user_status' => 'active',
            'is_superadmin' => 'on', // privilege escalation attempt
            'overwrite_twofactor' => '',
        ]);

        $response = $controller->editUser($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    /**
     * A USER_EDIT holder must not be able to overwrite the e-mail address or reset the 2FA
     * of an administrator who holds rights the acting user lacks (account takeover).
     *
     * @throws \Exception
     */
    public function testEditUserNonSuperAdminCannotEditUserHoldingRightsTheyLack(): void
    {
        $managedUserId = $this->seedManagedUser(login: 'privileged-admin', twoFactorEnabled: 1);
        $this->grantUserRight($managedUserId, 1);

        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUserWithRights(userId: 5, heldRightIds: []);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-data');

        $response = $controller->editUser($this->jsonRequest([
            'userId' => $managedUserId,
            'csrfToken' => $csrf,
            'display_name' => 'Taken over',
            'email' => 'attacker@example.com',
            'last_modified' => '',
            'user_status' => 'active',
            'is_superadmin' => '',
            'overwrite_twofactor' => true,
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);

        $row = $this->dbHandle->fetchObject($this->dbHandle->query(sprintf(
            'SELECT email, twofactor_enabled FROM faquserdata WHERE user_id = %d',
            $managedUserId,
        )));
        self::assertSame('privileged-admin@example.com', $row->email);
        self::assertSame(1, (int) $row->twofactor_enabled);
    }

    /**
     * @throws \Exception
     */
    public function testEditUserNonSuperAdminCanEditUserWhoseRightsTheyHold(): void
    {
        $managedUserId = $this->seedManagedUser(login: 'peer-editor');
        $this->grantUserRight($managedUserId, 1);

        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUserWithRights(userId: 5, heldRightIds: [1]);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-data');

        $response = $controller->editUser($this->jsonRequest([
            'userId' => $managedUserId,
            'csrfToken' => $csrf,
            'display_name' => 'Peer Editor',
            'email' => 'peer-editor@example.com',
            'last_modified' => '',
            'user_status' => 'active',
            'is_superadmin' => '',
            'overwrite_twofactor' => false,
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
    }

    /**
     * @throws \Exception
     */
    public function testEditUserNonSuperAdminCannotMakeAnAccountProtected(): void
    {
        $managedUserId = $this->seedManagedUser(login: 'to-be-protected');

        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUserWithRights(userId: 5, heldRightIds: []);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-data');

        $response = $controller->editUser($this->jsonRequest([
            'userId' => $managedUserId,
            'csrfToken' => $csrf,
            'display_name' => 'Protected',
            'email' => 'to-be-protected@example.com',
            'last_modified' => '',
            'user_status' => 'protected',
            'is_superadmin' => '',
            'overwrite_twofactor' => false,
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        self::assertSame('active', $this->accountStatus($managedUserId));
    }

    /**
     * @throws \Exception
     */
    public function testEditUserNonSuperAdminCannotMakeTheirOwnAccountProtected(): void
    {
        $actingUserId = $this->seedManagedUser(login: 'acting-editor');

        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUserWithRights(userId: $actingUserId, heldRightIds: []);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-data');

        $response = $controller->editUser($this->jsonRequest([
            'userId' => $actingUserId,
            'csrfToken' => $csrf,
            'display_name' => 'Acting Editor',
            'email' => 'acting-editor@example.com',
            'last_modified' => '',
            'user_status' => 'protected',
            'is_superadmin' => '',
            'overwrite_twofactor' => false,
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        self::assertSame('active', $this->accountStatus($actingUserId));
    }

    /**
     * @throws \Exception
     */
    public function testEditUserSuperAdminCanMakeAnAccountProtected(): void
    {
        $managedUserId = $this->seedManagedUser(login: 'protected-by-superadmin');

        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: true);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-data');

        $response = $controller->editUser($this->jsonRequest([
            'userId' => $managedUserId,
            'csrfToken' => $csrf,
            'display_name' => 'Protected',
            'email' => 'protected-by-superadmin@example.com',
            'last_modified' => '',
            'user_status' => 'protected',
            'is_superadmin' => '',
            'overwrite_twofactor' => false,
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('protected', $this->accountStatus($managedUserId));
    }

    private function accountStatus(int $userId): string
    {
        $row = $this->dbHandle->fetchObject($this->dbHandle->query(sprintf(
            'SELECT account_status FROM faquser WHERE user_id = %d',
            $userId,
        )));

        return (string) $row->account_status;
    }

    /**
     * updateUserRights() replaces the target's rights, so an empty list revokes all of them.
     * A USER_EDIT holder must not be able to strip the rights of an administrator who holds
     * rights the acting user lacks, which would demote them without ever granting anything.
     *
     * @throws \Exception
     */
    public function testUpdateUserRightsCannotStripRightsOfUserHoldingRightsTheyLack(): void
    {
        $managedUserId = $this->seedManagedUser(login: 'privileged-rights-admin');
        $this->grantUserRight($managedUserId, 1);

        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUserWithRights(userId: 5, heldRightIds: []);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-rights');

        $response = $controller->updateUserRights($this->jsonRequest([
            'userId' => $managedUserId,
            'userRights' => [],
            'csrfToken' => $csrf,
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        self::assertSame([1], $this->userRightIds($managedUserId));
    }

    /**
     * A blocked account used to stay unloaded here, so the SuperAdmin guard and the
     * "holds all rights of the target" guard both judged an empty user and let a
     * USER_EDIT holder strip the rights of a blocked SuperAdmin.
     *
     * @throws \Exception
     */
    public function testUpdateUserRightsCannotStripRightsOfBlockedSuperAdmin(): void
    {
        $managedUserId = $this->seedManagedUser(login: 'blocked-superadmin', status: 'blocked', isSuperAdmin: 1);
        $this->grantUserRight($managedUserId, 1);

        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUserWithRights(userId: 5, heldRightIds: [1]);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-rights');

        $response = $controller->updateUserRights($this->jsonRequest([
            'userId' => $managedUserId,
            'userRights' => [],
            'csrfToken' => $csrf,
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        self::assertSame([1], $this->userRightIds($managedUserId));
    }

    /**
     * The same holds for a blocked administrator who is no SuperAdmin but holds rights
     * the acting user lacks.
     *
     * @throws \Exception
     */
    public function testUpdateUserRightsCannotStripRightsOfBlockedUserHoldingRightsTheyLack(): void
    {
        $managedUserId = $this->seedManagedUser(login: 'blocked-rights-admin', status: 'blocked');
        $this->grantUserRight($managedUserId, 1);

        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUserWithRights(userId: 5, heldRightIds: []);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-rights');

        $response = $controller->updateUserRights($this->jsonRequest([
            'userId' => $managedUserId,
            'userRights' => [],
            'csrfToken' => $csrf,
        ]));

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame([1], $this->userRightIds($managedUserId));
    }

    /**
     * @throws \Exception
     */
    public function testUpdateUserRightsReturnsBadRequestForUnknownUser(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUserWithRights(userId: 5, heldRightIds: [1]);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-rights');

        $response = $controller->updateUserRights($this->jsonRequest([
            'userId' => 987654,
            'userRights' => [1],
            'csrfToken' => $csrf,
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_error_noId'), $payload['error']);
        self::assertSame([], $this->userRightIds(987654));
    }

    /**
     * Deleting an account destroys every right it holds, so the same rule applies: a
     * USER_DELETE holder must not be able to remove an administrator holding rights they lack.
     *
     * @throws \Exception
     */
    public function testDeleteUserCannotDeleteUserHoldingRightsTheyLack(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser(login: 'privileged-delete-target');
        $this->grantUserRight($managedUserId, 1);

        $session = new Session(new MockArraySessionStorage());

        // hasPermission() grants the string-keyed USER_DELETE gate but no integer right id,
        // so the acting user holds none of the target's rights.
        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(static fn(int $userId, mixed $right): bool => is_string($right));

        $actingUser = $this->createMock(CurrentUser::class);
        $actingUser->perm = $permission;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn(5);
        $actingUser->method('isSuperAdmin')->willReturn(false);

        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'delete-user');

        $response = $controller->deleteUser($this->jsonRequest([
            'userId' => $managedUserId,
            'csrfToken' => $csrf,
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);

        $row = $this->dbHandle->fetchObject($this->dbHandle->query(sprintf(
            'SELECT COUNT(*) AS count FROM faquser WHERE user_id = %d',
            $managedUserId,
        )));
        self::assertSame(1, (int) $row->count);
    }

    /**
     * Holding a right for some languages only is not holding it: a language-scoped USER_EDIT
     * holder must not be able to repoint the e-mail address or reset the 2FA of a user who
     * holds the same right unrestricted (account takeover into the wider scope).
     *
     * @throws \Exception
     */
    public function testEditUserCannotEditUserHoldingARightInAWiderLanguageScope(): void
    {
        $this->seedCurrentUserSession();
        $faqAdd = $this->seedScopedUserAdministrator(['en']);
        $managedUserId = $this->seedManagedUser(login: 'unrestricted-editor', twoFactorEnabled: 1);
        $this->grantUserRight($managedUserId, $faqAdd);

        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildScopedActingUser(new BasicPermission($this->configuration));
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-data');

        $response = $controller->editUser($this->jsonRequest([
            'userId' => $managedUserId,
            'csrfToken' => $csrf,
            'display_name' => 'Taken over',
            'email' => 'attacker@example.com',
            'user_status' => 'active',
            'overwrite_twofactor' => true,
            'revoke_passkeys' => true,
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);

        $row = $this->dbHandle->fetchObject($this->dbHandle->query(sprintf(
            'SELECT email, twofactor_enabled FROM faquserdata WHERE user_id = %d',
            $managedUserId,
        )));
        self::assertSame('unrestricted-editor@example.com', $row->email);
        self::assertSame(1, (int) $row->twofactor_enabled);
    }

    /**
     * A target restricted to languages the acting user does not hold is out of scope as well.
     *
     * @throws \Exception
     */
    public function testEditUserCannotEditUserHoldingARightInADisjointLanguageScope(): void
    {
        $this->seedCurrentUserSession();
        $faqAdd = $this->seedScopedUserAdministrator(['en']);
        $managedUserId = $this->seedManagedUser(login: 'german-editor');
        $this->grantUserRight($managedUserId, $faqAdd);
        $this->restrictUserRightToLanguage($managedUserId, $faqAdd, 'de');

        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildScopedActingUser(new BasicPermission($this->configuration));
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-data');

        $response = $controller->editUser($this->jsonRequest([
            'userId' => $managedUserId,
            'csrfToken' => $csrf,
            'display_name' => 'Taken over',
            'email' => 'attacker@example.com',
            'user_status' => 'active',
        ]));

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    /**
     * A target whose scope lies within the acting user's own scope stays editable.
     *
     * @throws \Exception
     */
    public function testEditUserCanEditUserHoldingARightWithinTheirLanguageScope(): void
    {
        $this->seedCurrentUserSession();
        $faqAdd = $this->seedScopedUserAdministrator(['en', 'de']);
        $managedUserId = $this->seedManagedUser(login: 'english-editor');
        $this->grantUserRight($managedUserId, $faqAdd);
        $this->restrictUserRightToLanguage($managedUserId, $faqAdd, 'en');

        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildScopedActingUser(new BasicPermission($this->configuration));
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-data');

        $response = $controller->editUser($this->jsonRequest([
            'userId' => $managedUserId,
            'csrfToken' => $csrf,
            'display_name' => 'English Editor',
            'email' => 'english-editor@example.com',
            'user_status' => 'active',
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
    }

    /**
     * A right held only for some categories (through a category-restricted group) does not
     * cover a user holding it as a direct, and therefore unrestricted, right.
     *
     * @throws \Exception
     */
    public function testEditUserCannotEditUserHoldingARightInAWiderCategoryScope(): void
    {
        $managedUserId = $this->seedManagedUser(login: 'all-categories-editor', twoFactorEnabled: 1);
        $this->grantUserRight($managedUserId, 1);

        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUserWithRights(
            userId: 5,
            heldRightIds: [1],
            heldScope: RightScope::ofGrants(new RightGrant([1])),
        );
        self::assertInstanceOf(MockObject::class, $actingUser->perm);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-data');

        $response = $controller->editUser($this->jsonRequest([
            'userId' => $managedUserId,
            'csrfToken' => $csrf,
            'display_name' => 'Taken over',
            'email' => 'attacker@example.com',
            'user_status' => 'active',
            'overwrite_twofactor' => true,
        ]));

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());

        $row = $this->dbHandle->fetchObject($this->dbHandle->query(sprintf(
            'SELECT email, twofactor_enabled FROM faquserdata WHERE user_id = %d',
            $managedUserId,
        )));
        self::assertSame('all-categories-editor@example.com', $row->email);
        self::assertSame(1, (int) $row->twofactor_enabled);
    }

    /**
     * Deleting destroys the target's rights in their full scope, so the scope rule applies too.
     *
     * @throws \Exception
     */
    public function testDeleteUserCannotDeleteUserHoldingARightInAWiderLanguageScope(): void
    {
        $this->seedCurrentUserSession();
        $faqAdd = $this->seedScopedUserAdministrator(['en']);
        $this->grantUserRight(1, $this->rightId(PermissionType::USER_DELETE));
        $managedUserId = $this->seedManagedUser(login: 'unrestricted-delete-target');
        $this->grantUserRight($managedUserId, $faqAdd);

        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildScopedActingUser(new BasicPermission($this->configuration));
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'delete-user');

        $response = $controller->deleteUser($this->jsonRequest([
            'userId' => $managedUserId,
            'csrfToken' => $csrf,
        ]));

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());

        $row = $this->dbHandle->fetchObject($this->dbHandle->query(sprintf(
            'SELECT COUNT(*) AS count FROM faquser WHERE user_id = %d',
            $managedUserId,
        )));
        self::assertSame(1, (int) $row->count);
    }

    private function restrictUserRightToLanguage(int $userId, int $rightId, string $language): void
    {
        self::assertNotFalse($this->dbHandle->query(sprintf(
            "INSERT INTO faquser_right_language (user_id, right_id, language) VALUES (%d, %d, '%s')",
            $userId,
            $rightId,
            $this->dbHandle->escape($language),
        )));
    }

    /**
     * @return array<int>
     */
    private function userRightIds(int $userId): array
    {
        $rightIds = [];
        $result = $this->dbHandle->query(sprintf(
            'SELECT right_id FROM faquser_right WHERE user_id = %d ORDER BY right_id',
            $userId,
        ));
        while ($row = $this->dbHandle->fetchArray($result)) {
            $rightIds[] = (int) $row['right_id'];
        }

        return $rightIds;
    }

    /**
     * Builds a non-SuperAdmin acting user that holds the USER_EDIT gate plus exactly the
     * given right IDs.
     *
     * @param array<int> $heldRightIds
     * @param RightScope|null $heldScope the scope the given rights are held in, null for an unrestricted one
     */
    private function buildActingUserWithRights(
        int $userId,
        array $heldRightIds,
        ?RightScope $heldScope = null,
    ): CurrentUser {
        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $actingUserId, mixed $right): bool => (
                    $actingUserId === $userId
                    && ($right === PermissionType::USER_EDIT->value || in_array($right, $heldRightIds, true))
                ),
            );
        $permission
            ->method('getScopeForRight')
            ->willReturnCallback(static function (int $actingUserId, mixed $right) use (
                $userId,
                $heldRightIds,
                $heldScope,
            ): RightScope {
                if ($actingUserId !== $userId || !in_array($right, $heldRightIds, true)) {
                    return RightScope::none();
                }

                return $heldScope ?? RightScope::unrestricted();
            });

        $actingUser = $this->createMock(CurrentUser::class);
        $actingUser->perm = $permission;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn($userId);
        $actingUser->method('isSuperAdmin')->willReturn(false);

        return $actingUser;
    }

    private function grantUserRight(int $userId, int $rightId): void
    {
        self::assertNotFalse($this->dbHandle->query(sprintf(
            'INSERT INTO faquser_right (user_id, right_id) VALUES (%d, %d)',
            $userId,
            $rightId,
        )));
    }

    /**
     * editUser must clear the 2FA secret and disable the flag when the TS client
     * sends a JSON boolean true (not the legacy 'on' string).
     *
     * @throws \Exception
     */
    public function testEditUserResetsTwoFactorWhenJsonBooleanTrueIsSent(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser(
            login: 'twofactor-user',
            status: 'active',
            isSuperAdmin: 0,
            twoFactorEnabled: 1,
            lastModified: '20260101010101',
        );

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-data');

        // TS client sends a JSON boolean — not the legacy 'on' string.
        $request = $this->jsonRequest([
            'csrfToken' => $token,
            'userId' => $managedUserId,
            'display_name' => 'TwoFactor User',
            'email' => 'twofactor-user@example.com',
            'last_modified' => '20260101010101',
            'user_status' => 'active',
            'is_superadmin' => false,
            'overwrite_twofactor' => true,
        ]);

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->editUser($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        // Assert that the secret was cleared and 2FA disabled in the database.
        $result = $this->dbHandle->query(sprintf(
            'SELECT secret, twofactor_enabled FROM faquserdata WHERE user_id = %d',
            $managedUserId,
        ));
        self::assertNotFalse($result);
        $row = $this->dbHandle->fetchObject($result);
        self::assertNotFalse($row);
        self::assertSame('', $row->secret);
        self::assertSame('0', (string) $row->twofactor_enabled);
    }

    /**
     * editUser must NOT clear 2FA when the TS client sends a JSON boolean false.
     *
     * @throws \Exception
     */
    public function testEditUserDoesNotResetTwoFactorWhenJsonBooleanFalseIsSent(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser(
            login: 'twofactor-user-keep',
            status: 'active',
            isSuperAdmin: 0,
            twoFactorEnabled: 1,
            lastModified: '20260101010101',
        );

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-data');

        $request = $this->jsonRequest([
            'csrfToken' => $token,
            'userId' => $managedUserId,
            'display_name' => 'TwoFactor User Keep',
            'email' => 'twofactor-user-keep@example.com',
            'last_modified' => '20260101010101',
            'user_status' => 'active',
            'is_superadmin' => false,
            'overwrite_twofactor' => false,
        ]);

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->editUser($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        // 2FA secret and flag must be untouched.
        $result = $this->dbHandle->query(sprintf(
            'SELECT secret, twofactor_enabled FROM faquserdata WHERE user_id = %d',
            $managedUserId,
        ));
        self::assertNotFalse($result);
        $row = $this->dbHandle->fetchObject($result);
        self::assertNotFalse($row);
        self::assertSame('test-secret', $row->secret);
        self::assertSame('1', (string) $row->twofactor_enabled);
    }

    public function testUpdateRightsNonSuperAdminCannotGrantRightTheyDoNotHold(): void
    {
        $session = new Session(new MockArraySessionStorage());

        // Acting user holds the permission gates (string-keyed rights such as 'edit_user')
        // but does NOT hold right id 42, which it tries to grant.
        $perm = $this->createMock(PermissionInterface::class);
        $perm->method('hasPermission')->willReturnCallback(
            static fn(int $userId, mixed $right): bool => is_string($right),
        );

        $actingUser = $this->createMock(CurrentUser::class);
        $actingUser->perm = $perm;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn(5);
        $actingUser->method('isSuperAdmin')->willReturn(false);

        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-rights');

        $request = $this->jsonRequest([
            'userId' => 7,
            'csrfToken' => $csrf,
            'userRights' => [42], // a right the acting user does not hold
        ]);

        $response = $controller->updateUserRights($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    /**
     * A non-SuperAdmin holding a right only through a category-restricted group must not be
     * able to turn it into a direct user right: direct user rights carry no category
     * restriction, so the re-grant would widen the right to every category.
     */
    public function testUpdateRightsNonSuperAdminCannotRegrantCategoryRestrictedRight(): void
    {
        // Whether a submitted right is granted or merely kept depends on the rights the target
        // holds, so the target has to exist: this one holds no right, and 42 would be new.
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser();

        $session = new Session(new MockArraySessionStorage());

        $perm = $this->createMock(PermissionInterface::class);
        $perm->method('hasPermission')->willReturn(true);
        $perm->method('getScopeForRight')->willReturn(RightScope::ofGrants(new RightGrant([5])));
        $perm->expects($this->never())->method('refuseAllUserRights');
        $perm->expects($this->never())->method('grantUserRight');

        $actingUser = $this->createMock(CurrentUser::class);
        $actingUser->perm = $perm;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn(5);
        $actingUser->method('isSuperAdmin')->willReturn(false);

        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-rights');

        $response = $controller->updateUserRights($this->jsonRequest([
            'userId' => $managedUserId,
            'csrfToken' => $csrf,
            'userRights' => [42],
        ]));

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame([], new BasicPermission($this->configuration)->getUserRights($managedUserId));
    }

    /**
     * A non-SuperAdmin holding a right for one language only must not be able to widen it to
     * every language by re-saving the rights they already hold: the re-grant must keep the
     * per-right language restriction rows instead of dropping them.
     *
     * @throws \Exception
     */
    public function testUpdateRightsKeepsLanguageScopeWhenNonSuperAdminResavesOwnRights(): void
    {
        $this->seedCurrentUserSession();
        $faqAdd = $this->seedScopedUserAdministrator(['en']);
        $userEdit = $this->rightId(PermissionType::USER_EDIT);

        $permission = new BasicPermission($this->configuration);
        self::assertTrue($permission->getScopeForRight(1, $faqAdd)->allowsLanguageInAnyCategory('en'));
        self::assertFalse($permission->getScopeForRight(1, $faqAdd)->allowsLanguageInAnyCategory('de'));

        $session = new Session(new MockArraySessionStorage());
        $controller = $this->buildController($session, $this->buildScopedActingUser($permission));
        $csrf = $this->primeCsrf($session, 'update-user-rights');

        $response = $controller->updateUserRights($this->jsonRequest([
            'csrfToken' => $csrf,
            'userId' => 1,
            'userRights' => [$userEdit, $faqAdd],
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($permission->getScopeForRight(1, $faqAdd)->allowsLanguageInAnyCategory('en'));
        self::assertFalse($permission->getScopeForRight(1, $faqAdd)->allowsLanguageInAnyCategory('de'));
        self::assertSame(['en'], $permission->getScopeForRight(1, $faqAdd)->languagesInAnyCategory());
    }

    /**
     * Re-saving a user's rights must keep the language restriction of every right that survives
     * the save, even for a SuperAdmin: the rights form does not carry the restrictions, which
     * are edited separately.
     *
     * @throws \Exception
     */
    public function testUpdateRightsKeepsTargetLanguageScopeForSuperAdmin(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser();
        $faqAdd = $this->rightId(PermissionType::FAQ_ADD);
        $faqEdit = $this->rightId(PermissionType::FAQ_EDIT);
        $this->dbHandle->query(sprintf(
            'INSERT INTO faquser_right (user_id, right_id) VALUES (%d, %d), (%d, %d)',
            $managedUserId,
            $faqAdd,
            $managedUserId,
            $faqEdit,
        ));
        $this->dbHandle->query(sprintf(
            "INSERT INTO faquser_right_language (user_id, right_id, language) VALUES (%d, %d, 'de'), (%d, %d, 'fr')",
            $managedUserId,
            $faqAdd,
            $managedUserId,
            $faqEdit,
        ));

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $csrf = $this->createValidCsrfToken($session, 'update-user-rights');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->updateUserRights($this->jsonRequest([
            'csrfToken' => $csrf,
            'userId' => $managedUserId,
            'userRights' => [$faqAdd],
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $permission = new BasicPermission($this->configuration);
        self::assertSame(['de'], $permission->getScopeForRight($managedUserId, $faqAdd)->languagesInAnyCategory());
        self::assertFalse($permission->getScopeForRight($managedUserId, $faqAdd)->allowsLanguageInAnyCategory('en'));
        // The dropped right takes its restriction rows with it.
        self::assertSame([$faqAdd => ['de']], $permission->getAllUserLanguageRestrictions($managedUserId));
    }

    /**
     * A non-SuperAdmin restricted to some languages re-saving the rights of a user who holds a
     * right unrestricted must leave that right as it is: a right the target keeps is not granted
     * again, and narrowing it would take it away in languages the acting user has no say in.
     *
     * @throws \Exception
     */
    public function testUpdateRightsKeepsUnrestrictedTargetRightOutsideNonSuperAdminScope(): void
    {
        $this->seedCurrentUserSession();
        $faqAdd = $this->seedScopedUserAdministrator(['en', 'de']);
        $managedUserId = $this->seedManagedUser();
        $this->dbHandle->query(sprintf(
            'INSERT INTO faquser_right (user_id, right_id) VALUES (%d, %d)',
            $managedUserId,
            $faqAdd,
        ));

        $permission = new BasicPermission($this->configuration);
        $session = new Session(new MockArraySessionStorage());
        $controller = $this->buildController($session, $this->buildScopedActingUser($permission));
        $csrf = $this->primeCsrf($session, 'update-user-rights');

        $response = $controller->updateUserRights($this->jsonRequest([
            'csrfToken' => $csrf,
            'userId' => $managedUserId,
            'userRights' => [$faqAdd],
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([$faqAdd], $permission->getUserRights($managedUserId));
        self::assertTrue($permission->getScopeForRight($managedUserId, $faqAdd)->isUnrestricted());
        self::assertSame([], $permission->getUserLanguageRestrictions($managedUserId, $faqAdd));
    }

    /**
     * A target restriction is kept as it is, including the part outside the acting user's
     * own scope.
     *
     * @throws \Exception
     */
    public function testUpdateRightsKeepsTargetRestrictionReachingOutsideNonSuperAdminScope(): void
    {
        $this->seedCurrentUserSession();
        $faqAdd = $this->seedScopedUserAdministrator(['en', 'de']);
        $managedUserId = $this->seedManagedUser();
        $this->dbHandle->query(sprintf(
            'INSERT INTO faquser_right (user_id, right_id) VALUES (%d, %d)',
            $managedUserId,
            $faqAdd,
        ));
        $this->dbHandle->query(sprintf(
            "INSERT INTO faquser_right_language (user_id, right_id, language) VALUES (%d, %d, 'de'), (%d, %d, 'fr')",
            $managedUserId,
            $faqAdd,
            $managedUserId,
            $faqAdd,
        ));

        $permission = new BasicPermission($this->configuration);
        $session = new Session(new MockArraySessionStorage());
        $controller = $this->buildController($session, $this->buildScopedActingUser($permission));
        $csrf = $this->primeCsrf($session, 'update-user-rights');

        $response = $controller->updateUserRights($this->jsonRequest([
            'csrfToken' => $csrf,
            'userId' => $managedUserId,
            'userRights' => [$faqAdd],
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        // 'fr' is outside the acting user's scope and stays; 'en', which they hold, is not added.
        self::assertEqualsCanonicalizing(
            ['de', 'fr'],
            $permission->getScopeForRight($managedUserId, $faqAdd)->languagesInAnyCategory(),
        );
    }

    /**
     * Nobody revokes what they could not grant: taking a right away from a user who holds it in
     * a wider scope than the acting user is refused, and nothing is written.
     *
     * @param array<string> $targetLanguages
     * @throws \Exception
     */
    #[DataProvider('languageScopesWiderThanEnglishAndGerman')]
    public function testUpdateRightsRejectsRevokingRightHeldInAWiderScope(array $targetLanguages): void
    {
        $this->seedCurrentUserSession();
        $faqAdd = $this->seedScopedUserAdministrator(['en', 'de']);
        $managedUserId = $this->seedManagedUserHoldingRight($faqAdd, $targetLanguages);

        $permission = new BasicPermission($this->configuration);
        $session = new Session(new MockArraySessionStorage());
        $controller = $this->buildController($session, $this->buildScopedActingUser($permission));
        $csrf = $this->primeCsrf($session, 'update-user-rights');

        $response = $controller->updateUserRights($this->jsonRequest([
            'csrfToken' => $csrf,
            'userId' => $managedUserId,
            'userRights' => [],
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('ad_permission_scope_exceeded'), $payload['error']);
        self::assertSame([$faqAdd], $permission->getUserRights($managedUserId));
        self::assertEqualsCanonicalizing($targetLanguages, $permission->getUserLanguageRestrictions(
            $managedUserId,
            $faqAdd,
        ));
    }

    /**
     * @return array<string, array{array<string>}>
     */
    public static function languageScopesWiderThanEnglishAndGerman(): array
    {
        return [
            'every language' => [[]],
            'a language the acting user lacks' => [['de', 'fr']],
        ];
    }

    /**
     * A right the target holds within the acting user's scope can be taken away, and a right
     * the target did not hold is granted in the acting user's own scope.
     *
     * @throws \Exception
     */
    public function testUpdateRightsRevokesAndGrantsWithinNonSuperAdminScope(): void
    {
        $this->seedCurrentUserSession();
        $faqAdd = $this->seedScopedUserAdministrator(['en', 'de']);
        $managedUserId = $this->seedManagedUserHoldingRight($faqAdd, ['de']);

        $permission = new BasicPermission($this->configuration);
        $session = new Session(new MockArraySessionStorage());
        $controller = $this->buildController($session, $this->buildScopedActingUser($permission));

        $response = $controller->updateUserRights($this->jsonRequest([
            'csrfToken' => $this->primeCsrf($session, 'update-user-rights'),
            'userId' => $managedUserId,
            'userRights' => [],
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([], $permission->getUserRights($managedUserId));

        $response = $controller->updateUserRights($this->jsonRequest([
            'csrfToken' => $this->primeCsrf($session, 'update-user-rights'),
            'userId' => $managedUserId,
            'userRights' => [$faqAdd],
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([$faqAdd], $permission->getUserRights($managedUserId));
        self::assertEqualsCanonicalizing(
            ['de', 'en'],
            $permission->getUserLanguageRestrictions($managedUserId, $faqAdd),
        );
    }

    /**
     * The restrictions panel submits the full list of every right. For a right the target holds,
     * only what the save adds or takes away is judged: an unchanged list goes through even where
     * it exceeds the acting user's scope, and so does a change within that scope.
     *
     * @param array<string> $heldLanguages
     * @param array<string> $submittedLanguages
     * @throws \Exception
     */
    #[DataProvider('languageChangesWithinEnglishAndGerman')]
    public function testSaveUserLanguageRestrictionsAcceptsChangeWithinNonSuperAdminScope(
        array $heldLanguages,
        array $submittedLanguages,
    ): void {
        $this->seedCurrentUserSession();
        $faqAdd = $this->seedScopedUserAdministrator(['en', 'de']);
        $managedUserId = $this->seedManagedUserHoldingRight($faqAdd, $heldLanguages);

        $permission = new BasicPermission($this->configuration);
        $response = $this->saveLanguageRestrictionsAsScopedAdministrator(
            $permission,
            $managedUserId,
            $faqAdd,
            $submittedLanguages,
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertEqualsCanonicalizing($submittedLanguages, $permission->getUserLanguageRestrictions(
            $managedUserId,
            $faqAdd,
        ));
    }

    /**
     * @return array<string, array{array<string>, array<string>}>
     */
    public static function languageChangesWithinEnglishAndGerman(): array
    {
        return [
            'unrestricted, submitted back unchanged' => [[], []],
            'wider list, submitted back unchanged' => [['de', 'fr'], ['fr', 'de']],
            'own language swapped, foreign one kept' => [['de', 'fr'], ['en', 'fr']],
            'own language removed, foreign one kept' => [['de', 'fr'], ['fr']],
            'narrowed within own scope' => [['de', 'en'], ['en']],
        ];
    }

    /**
     * Narrowing a right the target holds in a wider scope, removing a language the acting user
     * lacks, or widening the right beyond their own scope is refused, and nothing is written.
     *
     * @param array<string> $heldLanguages
     * @param array<string> $submittedLanguages
     * @throws \Exception
     */
    #[DataProvider('languageChangesOutsideEnglishAndGerman')]
    public function testSaveUserLanguageRestrictionsRejectsChangeOutsideNonSuperAdminScope(
        array $heldLanguages,
        array $submittedLanguages,
    ): void {
        $this->seedCurrentUserSession();
        $faqAdd = $this->seedScopedUserAdministrator(['en', 'de']);
        $managedUserId = $this->seedManagedUserHoldingRight($faqAdd, $heldLanguages);

        $permission = new BasicPermission($this->configuration);
        $response = $this->saveLanguageRestrictionsAsScopedAdministrator(
            $permission,
            $managedUserId,
            $faqAdd,
            $submittedLanguages,
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        // Clearing a stored restriction is refused with a message that names what stays stored
        $expectedError =
            $submittedLanguages === [] && $heldLanguages !== []
                ? sprintf(
                    Translation::get('ad_language_restrictions_kept'),
                    Translation::get('permission::' . $permission->getRightData($faqAdd)['name']),
                    'Deutsch',
                )
                : Translation::get('ad_permission_scope_exceeded');

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame($expectedError, $payload['error']);
        self::assertEqualsCanonicalizing($heldLanguages, $permission->getUserLanguageRestrictions(
            $managedUserId,
            $faqAdd,
        ));
    }

    /**
     * @return array<string, array{array<string>, array<string>}>
     */
    public static function languageChangesOutsideEnglishAndGerman(): array
    {
        return [
            'unrestricted narrowed to own scope' => [[], ['de', 'en']],
            'foreign language removed' => [['de', 'fr'], ['de']],
            'foreign language added' => [['de'], ['de', 'fr']],
            'restricted widened to every language' => [['de'], []],
        ];
    }

    /**
     * Creates a managed user holding the right directly, restricted to the given languages
     * (none meaning every language), and returns the user id.
     *
     * @param array<string> $languages
     */
    private function seedManagedUserHoldingRight(int $rightId, array $languages): int
    {
        $managedUserId = $this->seedManagedUser();
        $this->dbHandle->query(sprintf(
            'INSERT INTO faquser_right (user_id, right_id) VALUES (%d, %d)',
            $managedUserId,
            $rightId,
        ));
        foreach ($languages as $language) {
            $this->dbHandle->query(sprintf(
                "INSERT INTO faquser_right_language (user_id, right_id, language) VALUES (%d, %d, '%s')",
                $managedUserId,
                $rightId,
                $language,
            ));
        }

        return $managedUserId;
    }

    /**
     * @param array<string> $languages
     * @throws \Exception
     */
    private function saveLanguageRestrictionsAsScopedAdministrator(
        BasicPermission $permission,
        int $userId,
        int $rightId,
        array $languages,
    ): Response {
        $session = new Session(new MockArraySessionStorage());
        $controller = $this->buildController($session, $this->buildScopedActingUser($permission));

        return $controller->saveUserLanguageRestrictions($this->jsonRequest([
            'csrfToken' => $this->primeCsrf($session, 'update-user-language-restrictions'),
            'userId' => $userId,
            'rightId' => $rightId,
            'languages' => $languages,
        ]));
    }

    /**
     * Turns user 1 into a non-SuperAdmin user administrator holding USER_EDIT unrestricted and
     * FAQ_ADD restricted to the given languages. Returns the FAQ_ADD right id.
     *
     * @param array<string> $languages
     */
    private function seedScopedUserAdministrator(array $languages): int
    {
        $this->dbHandle->query("UPDATE faquser SET is_superadmin = 0, account_status = 'active' WHERE user_id = 1");
        $this->dbHandle->query('DELETE FROM faquser_right WHERE user_id = 1');
        $userEdit = $this->rightId(PermissionType::USER_EDIT);
        $faqAdd = $this->rightId(PermissionType::FAQ_ADD);
        $this->dbHandle->query(sprintf(
            'INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d), (1, %d)',
            $userEdit,
            $faqAdd,
        ));
        foreach ($languages as $language) {
            $this->dbHandle->query(sprintf(
                "INSERT INTO faquser_right_language (user_id, right_id, language) VALUES (1, %d, '%s')",
                $faqAdd,
                $language,
            ));
        }

        return $faqAdd;
    }

    /**
     * Acting user 1 as a non-SuperAdmin backed by the real permission object, so the language
     * scopes the controller consults come from the database.
     */
    private function buildScopedActingUser(BasicPermission $permission): CurrentUser
    {
        $actingUser = $this->createStub(CurrentUser::class);
        $actingUser->perm = $permission;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn(1);
        $actingUser->method('isSuperAdmin')->willReturn(false);

        return $actingUser;
    }

    private function rightId(PermissionType $permissionType): int
    {
        $result = $this->dbHandle->query(sprintf(
            "SELECT right_id FROM faqright WHERE name = '%s'",
            $permissionType->value,
        ));
        $row = $this->dbHandle->fetchArray($result);
        self::assertIsArray($row);

        return (int) $row['right_id'];
    }

    public function testAddUserNonSuperAdminCannotGrantSuperAdminFlag(): void
    {
        $session = new Session(new MockArraySessionStorage());
        // Acting user holds USER_ADD/EDIT/DELETE but is NOT a SuperAdmin.
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'add-user');

        $request = $this->jsonRequest([
            'csrf' => $csrf,
            'userName' => 'evil_superadmin',
            'realName' => 'Evil SA',
            'email' => 'evil@example.test',
            'automaticPassword' => false,
            'password' => 'Sup3rSecret!42',
            'passwordConfirm' => 'Sup3rSecret!42',
            'isSuperAdmin' => true, // privilege escalation attempt
        ]);

        $response = $controller->addUser($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    /**
     * IDOR guard: a delegated admin who is not a SuperAdmin must not be able to read a
     * SuperAdmin account's data through GET admin/api/user/data/{userId}.
     *
     * @throws \Exception
     */
    public function testUserDataNonSuperAdminCannotReadSuperAdminAccount(): void
    {
        $session = new Session(new MockArraySessionStorage());
        // Acting admin holds USER_ADD/EDIT/DELETE but is NOT a SuperAdmin.
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);

        // The requested target (user id 1) is a SuperAdmin.
        $userService = $this->createMock(CurrentUser::class);
        $userService->method('getUserById')->willReturn(true);
        $userService->method('isSuperAdmin')->willReturn(true);
        $userService->method('getStatus')->willReturn('active');
        $userService->expects($this->never())->method('userData');

        $controller = $this->buildController($session, $actingUser, $userService);

        $response = $controller->userData(new Request([], [], ['userId' => 1]));

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertStringContainsString('error', (string) $response->getContent());
    }

    /**
     * The admin read endpoint must never serialise secret material: the live TOTP seed
     * (secret) and the identity-provider links (keycloak_sub, oidc_sub, oidc_iss) have to be stripped from the response.
     *
     * @throws \Exception
     */
    public function testUserDataStripsSecretAndIdentitySubjectsFromResponse(): void
    {
        $session = new Session(new MockArraySessionStorage());
        // A SuperAdmin acting user passes the target guard, isolating the field-stripping.
        $actingUser = $this->buildActingUser(userId: 1, isSuperAdmin: true);

        $userData = $this->createMock(UserData::class);
        $userData
            ->method('get')
            ->willReturn([
                'user_id' => 7,
                'last_modified' => '20260101000000',
                'display_name' => 'Jane Doe',
                'email' => 'jane@example.test',
                'is_visible' => 1,
                'twofactor_enabled' => 1,
                'secret' => 'TOPSECRETTOTPSEEDVALUE',
                'keycloak_sub' => 'kc-subject-uuid-123',
                'oidc_sub' => 'oidc-subject-uuid-456',
                'oidc_iss' => 'https://oidc-issuer.example.test',
            ]);

        $userService = $this->createMock(CurrentUser::class);
        $userService->method('userData')->willReturn($userData);
        $userService->method('getUserById')->willReturn(true);
        $userService->method('isSuperAdmin')->willReturn(false);
        $userService->method('getStatus')->willReturn('active');
        $userService->method('getUserId')->willReturn(7);
        $userService->method('getLogin')->willReturn('jane');
        $userService->method('getUserAuthSource')->willReturn('local');

        $controller = $this->buildController($session, $actingUser, $userService);

        $response = $controller->userData(new Request([], [], ['userId' => 7]));
        $body = (string) $response->getContent();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        // The live TOTP seed and OIDC subject must never leave the server.
        self::assertStringNotContainsString('TOPSECRETTOTPSEEDVALUE', $body);
        self::assertStringNotContainsString('kc-subject-uuid-123', $body);
        self::assertStringNotContainsString('secret', $body);
        self::assertStringNotContainsString('keycloak_sub', $body);
        self::assertStringNotContainsString('oidc-subject-uuid-456', $body);
        self::assertStringNotContainsString('oidc_sub', $body);
        self::assertStringNotContainsString('oidc-issuer.example.test', $body);
        self::assertStringNotContainsString('oidc_iss', $body);
        // Non-sensitive fields must still be present.
        self::assertStringContainsString('jane@example.test', $body);
    }

    /**
     * IDOR guard: a non-SuperAdmin admin must not be able to read a SuperAdmin account's
     * permissions through GET admin/api/user/permissions/{userId}.
     *
     * @throws \Exception
     */
    public function testUserPermissionsNonSuperAdminCannotReadSuperAdminAccount(): void
    {
        $session = new Session(new MockArraySessionStorage());
        // Acting admin holds USER_ADD/EDIT/DELETE but is NOT a SuperAdmin.
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);

        // The target is loaded from the database and is a SuperAdmin.
        $targetUserId = $this->seedManagedUser(login: 'second-superadmin', isSuperAdmin: 1);

        $response = $controller->userPermissions(new Request([], [], ['userId' => $targetUserId]));

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertStringContainsString('error', (string) $response->getContent());
    }

    /**
     * A logged-out caller must trigger UnauthorizedHttpException (translated to a login
     * redirect / 401 by the application), not a bare 403, because the user permission gate
     * authenticates first.
     *
     * @throws \Exception
     */
    public function testListRejectsUnauthenticatedUser(): void
    {
        $session = new Session(new MockArraySessionStorage());

        $actingUser = $this->createMock(CurrentUser::class);
        $actingUser->method('isLoggedIn')->willReturn(false);

        $controller = $this->buildController($session, $actingUser);

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'list', $this->createGuestContainer(), new Request());
    }

    /**
     * @throws \Exception
     */
    public function testOverwritePasswordRejectsBadCsrfTokenForNonSuperAdmin(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);

        $response = $controller->overwritePassword($this->jsonRequest([
            'userId' => 5,
            'csrf' => 'nope',
            'newPassword' => 'longenoughpw',
            'passwordRepeat' => 'longenoughpw',
        ]));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testOverwritePasswordRejectsZeroUserId(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'overwrite-password');

        $response = $controller->overwritePassword($this->jsonRequest([
            'userId' => 0,
            'csrf' => $csrf,
            'newPassword' => 'longenoughpw',
            'passwordRepeat' => 'longenoughpw',
        ]));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testOverwritePasswordRejectsShortPasswordForNonSuperAdmin(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'overwrite-password');

        $response = $controller->overwritePassword($this->jsonRequest([
            'userId' => 5,
            'csrf' => $csrf,
            'newPassword' => 'short',
            'passwordRepeat' => 'short',
        ]));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    /**
     * The IDOR escalation case: an admin with USER_EDIT but without the SuperAdmin flag must
     * not be able to overwrite the SuperAdmin's password.
     *
     * @throws \Exception
     */
    public function testOverwritePasswordNonSuperAdminCannotChangeSuperAdminPassword(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'overwrite-password');

        $response = $controller->overwritePassword($this->jsonRequest([
            'userId' => 1,
            'csrf' => $csrf,
            'newPassword' => 'NewSuperAdminP@ss123!',
            'passwordRepeat' => 'NewSuperAdminP@ss123!',
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testOverwritePasswordNonSuperAdminCannotChangeArbitraryOtherUsersPassword(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'overwrite-password');

        $response = $controller->overwritePassword($this->jsonRequest([
            'userId' => 42,
            'csrf' => $csrf,
            'newPassword' => 'longenoughpw',
            'passwordRepeat' => 'longenoughpw',
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteUserRemovesAManagedUserAndItsGroupMemberships(): void
    {
        $this->seedCurrentUserSession();
        self::assertTrue($this->configuration->set('security.permLevel', 'medium'));

        $victim = new User($this->configuration);
        self::assertTrue($victim->createUser('to-be-deleted', 'password-1234'));
        $victimId = $victim->getUserId();
        self::assertGreaterThan(1, $victimId);

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->once())
            ->method('log')
            ->with($this->anything(), $this->stringEndsWith(':' . $victimId));
        $container = $this->createAuthenticatedContainerWithAdminLog($adminLog);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-user');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->deleteUser(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'userId' => $victimId,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_deleted'), $payload['success']);
        self::assertFalse(new User($this->configuration)->getUserById($victimId, true));
    }

    /**
     * @throws \Exception
     */
    public function testDeleteUserRejectsAMissingUserId(): void
    {
        $this->seedCurrentUserSession();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-user');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->deleteUser(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'userId' => 'not-a-number',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_error_noId'), $payload['error']);
    }

    /**
     * An id that loads no account must not leave the acting user's own account as the target.
     *
     * @throws \Exception
     */
    public function testDeleteUserRejectsAnUnknownUserAndKeepsTheActingAccount(): void
    {
        $this->seedCurrentUserSession();
        $this->seedScopedUserAdministrator([]);
        $this->grantUserRight(1, $this->rightId(PermissionType::USER_DELETE));

        $session = new Session(new MockArraySessionStorage());
        $controller = $this->buildController(
            $session,
            $this->buildScopedActingUser(new BasicPermission($this->configuration)),
        );

        $response = $controller->deleteUser($this->jsonRequest([
            'userId' => 987654,
            'csrfToken' => $this->primeCsrf($session, 'delete-user'),
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_error_noId'), $payload['error']);
        $row = $this->dbHandle->fetchObject($this->dbHandle->query('SELECT COUNT(*) AS count FROM faquser WHERE user_id = 1'));
        self::assertSame(1, (int) $row->count);
    }

    /**
     * @throws \Exception
     */
    public function testActivateRejectsAnUnknownUser(): void
    {
        $this->seedCurrentUserSession();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'activate-user');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->activate($this->jsonRequest(['csrfToken' => $token, 'userId' => 987654]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_error_noId'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testActivateForbidsANonSuperAdminToTouchASuperAdminAccount(): void
    {
        $this->seedCurrentUserSession();
        $superAdminId = $this->seedManagedUser(login: 'blocked-superadmin', status: 'blocked', isSuperAdmin: 1);

        $session = new Session(new MockArraySessionStorage());
        $token = $this->primeCsrf($session, 'activate-user');
        $controller = $this->buildController($session, $this->buildActingUser(42, false));

        $response = $controller->activate($this->jsonRequest(['csrfToken' => $token, 'userId' => $superAdminId]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        self::assertSame(
            'blocked',
            $this->dbHandle->fetchArray($this->dbHandle->query('SELECT account_status FROM faquser WHERE user_id = '
            . $superAdminId))['account_status'],
        );
    }

    /**
     * Activating a blocked account rotates its password and puts its rights back into
     * circulation, so the "only rights you hold" rule applies as it does to edit and delete.
     *
     * @throws \Exception
     */
    public function testActivateCannotActivateUserHoldingRightsTheyLack(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser(login: 'privileged-activate-target', status: 'blocked');
        $this->grantUserRight($managedUserId, 1);

        $session = new Session(new MockArraySessionStorage());

        // hasPermission() grants the string-keyed user permission gate but no integer right id,
        // so the acting user holds none of the target's rights.
        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(static fn(int $userId, mixed $right): bool => is_string($right));

        $actingUser = $this->createMock(CurrentUser::class);
        $actingUser->perm = $permission;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn(5);
        $actingUser->method('isSuperAdmin')->willReturn(false);

        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'activate-user');

        $response = $controller->activate($this->jsonRequest(['csrfToken' => $csrf, 'userId' => $managedUserId]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        self::assertSame(
            'blocked',
            $this->dbHandle->fetchArray($this->dbHandle->query('SELECT account_status FROM faquser WHERE user_id = '
            . $managedUserId))['account_status'],
        );
    }

    /**
     * Activation acts on the target's rights in their full scope, so the scope rule applies too.
     *
     * @throws \Exception
     */
    public function testActivateCannotActivateUserHoldingARightInAWiderLanguageScope(): void
    {
        $this->seedCurrentUserSession();
        $faqAdd = $this->seedScopedUserAdministrator(['en']);
        $this->grantUserRight(1, $this->rightId(PermissionType::USER_ADD));
        $this->grantUserRight(1, $this->rightId(PermissionType::USER_DELETE));
        $managedUserId = $this->seedManagedUser(login: 'wider-scope-activate-target', status: 'blocked');
        $this->grantUserRight($managedUserId, $faqAdd);

        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildScopedActingUser(new BasicPermission($this->configuration));
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'activate-user');

        $response = $controller->activate($this->jsonRequest(['csrfToken' => $csrf, 'userId' => $managedUserId]));

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testActivateForbidsANonSuperAdminToActivateAnAccountHoldingRightsTheyLack(): void
    {
        $blockedId = $this->seedManagedUser(login: 'blocked-privileged', status: 'blocked');
        $this->grantUserRight($blockedId, 1);
        // Without the login row an unguarded activation would fail on the new password, not on the rights.
        self::assertNotFalse($this->dbHandle->query(
            "INSERT INTO faquserlogin (login, pass, domain) VALUES ('blocked-privileged', '', '')",
        ));

        $session = new Session(new MockArraySessionStorage());
        $token = $this->primeCsrf($session, 'activate-user');
        $controller = $this->buildController($session, $this->buildActingUserWithRights(userId: 42, heldRightIds: []));

        $response = $controller->activate($this->jsonRequest(['csrfToken' => $token, 'userId' => $blockedId]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        self::assertSame('blocked', $this->accountStatus($blockedId));
    }

    /**
     * At the basic level the scope of a blocked account reads as empty, so a delegated administrator
     * holding the right for one language only must not count as covering it.
     *
     * @throws \Exception
     */
    public function testActivateForbidsALanguageScopedAdministratorToActivateABlockedAccountAtBasicLevel(): void
    {
        $this->seedCurrentUserSession();
        $faqAdd = $this->seedScopedUserAdministrator(['de']);
        $blockedId = $this->seedManagedUser(login: 'blocked-unrestricted', status: 'blocked');
        $this->grantUserRight($blockedId, $faqAdd);
        // Without the login row an unguarded activation would fail on the new password, not on the rights.
        self::assertNotFalse($this->dbHandle->query(
            "INSERT INTO faquserlogin (login, pass, domain) VALUES ('blocked-unrestricted', '', '')",
        ));

        $session = new Session(new MockArraySessionStorage());
        $token = $this->primeCsrf($session, 'activate-user');
        $controller = $this->buildController(
            $session,
            $this->buildScopedActingUser(new BasicPermission($this->configuration)),
        );

        $response = $controller->activate($this->jsonRequest(['csrfToken' => $token, 'userId' => $blockedId]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('basic', $this->configuration->get('security.permLevel'));
        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        self::assertSame('blocked', $this->accountStatus($blockedId));
    }

    /**
     * @throws \Exception
     */
    public function testActivatePassesTheAuthorizationForANonSuperAdminHoldingTheRightsOfTheAccount(): void
    {
        // An account that is already active makes the activation itself answer 400 without sending
        // a mail, so reaching that answer instead of 403 shows the authorization let the request pass.
        $activeId = $this->seedManagedUser(login: 'active-covered', status: 'active');
        $this->grantUserRight($activeId, 1);

        $session = new Session(new MockArraySessionStorage());
        $token = $this->primeCsrf($session, 'activate-user');
        $controller = $this->buildController(
            $session,
            $this->buildActingUserWithRights(userId: 42, heldRightIds: [1]),
        );

        $response = $controller->activate($this->jsonRequest(['csrfToken' => $token, 'userId' => $activeId]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('active', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testEditUserRejectsAnUnknownUser(): void
    {
        $this->seedCurrentUserSession();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-data');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->editUser($this->jsonRequest([
            'csrfToken' => $token,
            'userId' => 987654,
            'display_name' => 'Nobody',
            'email' => 'nobody@example.com',
            'user_status' => 'active',
            'is_superadmin' => false,
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_error_noId'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testEditUserForbidsANonSuperAdminToTouchAProtectedAccount(): void
    {
        $this->seedCurrentUserSession();
        $protectedId = $this->seedManagedUser(login: 'protected-account', status: 'protected');

        $session = new Session(new MockArraySessionStorage());
        $token = $this->primeCsrf($session, 'update-user-data');
        $controller = $this->buildController($session, $this->buildActingUser(42, false));

        $response = $controller->editUser($this->jsonRequest([
            'csrfToken' => $token,
            'userId' => $protectedId,
            'display_name' => 'Renamed',
            'email' => 'renamed@example.com',
            'user_status' => 'active',
            'is_superadmin' => false,
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testEditUserRevokesTheSuperAdminFlagAndLogsIt(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser(login: 'former-superadmin', status: 'active', isSuperAdmin: 1);

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->exactly(2))
            ->method('log')
            ->with($this->anything(), $this->callback(static function (string $message): bool {
                static $expectedFragments = ['user-superadmin-revoked:', 'user-edit:'];

                $expectedFragment = array_shift($expectedFragments);
                return $expectedFragment !== null && str_contains($message, $expectedFragment);
            }));

        $container = $this->createAuthenticatedContainerWithAdminLog($adminLog);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-data');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->editUser($this->jsonRequest([
            'csrfToken' => $token,
            'userId' => $managedUserId,
            'display_name' => 'Former Super Admin',
            'email' => 'former-superadmin@example.com',
            'last_modified' => '20260101010101',
            'user_status' => 'active',
            'is_superadmin' => false,
            'overwrite_twofactor' => 'off',
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(
            '0',
            (string) $this->dbHandle->fetchArray($this->dbHandle->query('SELECT is_superadmin FROM faquser WHERE user_id = '
            . $managedUserId))['is_superadmin'],
        );
    }

    /**
     * @throws \Exception
     */
    public function testOverwritePasswordRejectsAnUnknownUser(): void
    {
        $this->seedCurrentUserSession();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'overwrite-password');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->overwritePassword($this->jsonRequest([
            'csrf' => $token,
            'userId' => 987654,
            'newPassword' => 'new-password-1234',
            'passwordRepeat' => 'new-password-1234',
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_error_noId'), $payload['error']);
    }

    /**
     * A protected account cannot change its own password through the administration either.
     *
     * @throws \Exception
     */
    public function testOverwritePasswordForbidsAProtectedNonSuperAdminToChangeItsOwnPassword(): void
    {
        $this->seedCurrentUserSession();
        $protectedId = $this->seedManagedUser(login: 'protected-self', status: 'protected');

        $session = new Session(new MockArraySessionStorage());
        $token = $this->primeCsrf($session, 'overwrite-password');
        $controller = $this->buildController($session, $this->buildActingUser($protectedId, false));

        $response = $controller->overwritePassword($this->jsonRequest([
            'csrf' => $token,
            'userId' => $protectedId,
            'newPassword' => 'new-password-1234',
            'passwordRepeat' => 'new-password-1234',
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * Builds a controller whose database stub records every executed query, so the
     * enumeration SQL issued by list() / csvExport() can be inspected (see #4782).
     *
     * @param string[] $executed
     */
    private function buildControllerWithQueryRecorder(
        Session $session,
        CurrentUser $actingUser,
        array &$executed,
    ): UserController {
        $controller = $this->buildController($session, $actingUser);

        $database = $this->createStub(Sqlite3::class);
        $database->method('escape')->willReturnArgument(0);
        $database
            ->method('query')
            ->willReturnCallback(static function (string $query) use (&$executed): bool {
                $executed[] = $query;
                return true;
            });
        $database->method('numRows')->willReturn(0);
        $database->method('fetchArray')->willReturn(null);

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($database);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['security.permLevel', 'basic'],
            ]);

        $parent = new \ReflectionClass(UserController::class)->getParentClass();
        $parent->getProperty('configuration')->setValue($controller, $configuration);

        return $controller;
    }

    /**
     * @param string[] $executed
     */
    private function findUserEnumerationQuery(array $executed): string
    {
        foreach ($executed as $query) {
            if (str_contains($query, 'faquser') && str_contains($query, 'user_id')) {
                return $query;
            }
        }

        $this->fail('No user enumeration query was executed.');
    }

    /**
     * Enumeration must mirror the 403 guard on userData(): a non-SuperAdmin must not
     * receive SuperAdmin or protected accounts in the user list (see #4782).
     */
    public function testListNonSuperAdminDoesNotEnumeratePrivilegedAccounts(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $executed = [];
        $controller = $this->buildControllerWithQueryRecorder($session, $actingUser, $executed);

        $response = $controller->list(new Request());

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $query = $this->findUserEnumerationQuery($executed);
        $this->assertStringContainsString('COALESCE(is_superadmin, 0) = 0', $query);
        $this->assertStringContainsString("<> 'protected'", $query);
    }

    public function testListSuperAdminEnumeratesAllAccounts(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 1, isSuperAdmin: true);
        $executed = [];
        $controller = $this->buildControllerWithQueryRecorder($session, $actingUser, $executed);

        $response = $controller->list(new Request());

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $query = $this->findUserEnumerationQuery($executed);
        $this->assertStringNotContainsString('is_superadmin', $query);
        $this->assertStringNotContainsString('protected', $query);
    }

    public function testListSearchNonSuperAdminDoesNotEnumeratePrivilegedAccounts(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $executed = [];
        $controller = $this->buildControllerWithQueryRecorder($session, $actingUser, $executed);

        $response = $controller->list(new Request(['filter' => 'adm']));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $query = $this->findUserEnumerationQuery($executed);
        $this->assertStringContainsString('LIKE', $query);
        $this->assertStringContainsString('COALESCE(is_superadmin, 0) = 0', $query);
        $this->assertStringContainsString("<> 'protected'", $query);
    }

    public function testListSearchSuperAdminEnumeratesAllAccounts(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 1, isSuperAdmin: true);
        $executed = [];
        $controller = $this->buildControllerWithQueryRecorder($session, $actingUser, $executed);

        $response = $controller->list(new Request(['filter' => 'adm']));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $query = $this->findUserEnumerationQuery($executed);
        $this->assertStringContainsString('LIKE', $query);
        $this->assertStringNotContainsString('is_superadmin', $query);
    }

    public function testCsvExportNonSuperAdminDoesNotExportPrivilegedAccounts(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $executed = [];
        $controller = $this->buildControllerWithQueryRecorder($session, $actingUser, $executed);

        $response = $controller->csvExport();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $query = $this->findUserEnumerationQuery($executed);
        $this->assertStringContainsString('COALESCE(is_superadmin, 0) = 0', $query);
        $this->assertStringContainsString("<> 'protected'", $query);
    }

    public function testCsvExportSuperAdminExportsAllAccounts(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 1, isSuperAdmin: true);
        $executed = [];
        $controller = $this->buildControllerWithQueryRecorder($session, $actingUser, $executed);

        $response = $controller->csvExport();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $query = $this->findUserEnumerationQuery($executed);
        $this->assertStringNotContainsString('is_superadmin', $query);
        $this->assertStringNotContainsString('protected', $query);
    }

    /**
     * What both login forms do with the typed password before they verify it.
     */
    private function loginAccepts(string $login, string $typedPassword): bool
    {
        $password = Filter::filterVar($typedPassword, FILTER_SANITIZE_SPECIAL_CHARS, '');

        try {
            return new AuthDatabase($this->configuration)->checkCredentials($login, $password);
        } catch (AuthException) {
            return false;
        }
    }

    /**
     * The login forms sanitise the typed password before verifying it. A password set here used
     * to be stored as typed, so one containing a quote or a tag-like part could never log in.
     *
     * @throws \Exception
     */
    public function testOverwritePasswordStoresAPasswordWithQuotesAndTagsSoThatItLogsIn(): void
    {
        $typedPassword = 'Pa\'ss"<b>word</b>123';

        $this->seedCurrentUserSession();
        $targetUserId = $this->seedManagedUser('quoted-password-target');
        self::assertNotFalse($this->dbHandle->query(
            "INSERT INTO faquserlogin (login, pass, domain) VALUES ('quoted-password-target', 'old-hash', '')",
        ));

        $container = $this->createSelfServiceContainer('current-password-123');
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'overwrite-password');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->overwritePassword($this->jsonRequest([
            'userId' => $targetUserId,
            'csrf' => $token,
            'newPassword' => $typedPassword,
            'passwordRepeat' => $typedPassword,
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($this->loginAccepts('quoted-password-target', $typedPassword));
        self::assertFalse($this->loginAccepts('quoted-password-target', 'Password123'));
    }

    /**
     * The stored hash is the one of the sanitised password, so the current password of the
     * step-up check has to be sanitised the same way before it is verified.
     *
     * @throws \Exception
     */
    public function testOverwritePasswordVerifiesACurrentPasswordWithQuotesAndTagsAsLoginDoes(): void
    {
        $typedCurrentPassword = 'Cur\'rent"<b>pass</b>123';

        $this->seedCurrentUserSession();

        $container = $this->createSelfServiceContainer(Filter::filterVar(
            $typedCurrentPassword,
            FILTER_SANITIZE_SPECIAL_CHARS,
            '',
        ));
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'overwrite-password');

        $currentUser = $container->get('phpmyfaq.user.current_user');
        self::assertInstanceOf(MockObject::class, $currentUser);
        $currentUser->expects($this->once())->method('stepUpSuccess')->willReturn(true);
        $currentUser->expects($this->never())->method('stepUpFailure');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->overwritePassword($this->jsonRequest([
            'userId' => 1,
            'csrf' => $token,
            'currentPassword' => $typedCurrentPassword,
            'newPassword' => 'updatedPassword123',
            'passwordRepeat' => 'updatedPassword123',
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * The confirmation used to be length-checked only, so a mistyped password was stored.
     *
     * @throws \Exception
     */
    public function testAddUserRejectsAPasswordConfirmationThatDoesNotMatch(): void
    {
        $this->seedCurrentUserSession();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'add-user');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->addUser($this->jsonRequest([
            'csrf' => $token,
            'userName' => 'mistyped-password-user',
            'realName' => 'Mistyped Password',
            'email' => 'mistyped@example.com',
            'automaticPassword' => false,
            'password' => 'firstPassword123',
            'passwordConfirm' => 'otherPassword123',
            'isSuperAdmin' => false,
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame([Translation::get('msgPasswordsMustBeEqual')], $payload);

        $result = $this->dbHandle->query("SELECT user_id FROM faquser WHERE login = 'mistyped-password-user'");
        self::assertSame(0, $this->dbHandle->numRows($result));
    }

    /**
     * Narrowing or widening the languages of a right changes what the user may do, so it has
     * to leave a trace in the admin log like every other permission change.
     *
     * @throws \Exception
     */
    public function testSaveUserLanguageRestrictionsWritesAnAdminLogEntry(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser();

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->once())
            ->method('log')
            ->with($this->anything(), 'user-change-permissions (languages):' . $managedUserId . ':1');

        $container = $this->createAuthenticatedContainerWithAdminLog($adminLog);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-language-restrictions');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->saveUserLanguageRestrictions($this->jsonRequest([
            'csrfToken' => $token,
            'userId' => $managedUserId,
            'rightId' => 1,
            'languages' => ['en'],
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * A right id listed twice would hit the primary key on the second grant and fail the save.
     *
     * @throws \Exception
     */
    public function testUpdateUserRightsStoresARightListedTwiceOnce(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser(login: 'duplicate-rights-target');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-rights');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->updateUserRights($this->jsonRequest([
            'csrfToken' => $token,
            'userId' => $managedUserId,
            'userRights' => [1, 2, 1, '2'],
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([1, 2], $this->userRightIds($managedUserId));
    }

    /**
     * A non-SuperAdmin cannot read the language restrictions of a SuperAdmin or protected account.
     *
     * @throws \Exception
     */
    public function testListUserLanguageRestrictionsRefusesAPrivilegedAccountToANonSuperAdmin(): void
    {
        $protectedUserId = $this->seedManagedUser(login: 'protected-target', status: 'protected');
        $superAdminId = $this->seedManagedUser(login: 'superadmin-target', isSuperAdmin: 1);
        $controller = $this->buildController(
            new Session(new MockArraySessionStorage()),
            $this->buildActingUser(userId: 5, isSuperAdmin: false),
        );

        foreach ([$protectedUserId, $superAdminId] as $userId) {
            $response = $controller->listUserLanguageRestrictions(new Request([], [], ['userId' => $userId]));
            $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

            self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
            self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        }
    }

    /**
     * Their own account and an ordinary one stay readable for a non-SuperAdmin.
     *
     * @throws \Exception
     */
    public function testListUserLanguageRestrictionsAnswersANonSuperAdminForOwnAndOrdinaryAccounts(): void
    {
        $ordinaryUserId = $this->seedManagedUser(login: 'ordinary-target');
        $this->dbHandle->query(sprintf(
            "INSERT INTO faquser_right_language (user_id, right_id, language) VALUES (%d, 1, 'de')",
            $ordinaryUserId,
        ));
        // User 1 is a protected SuperAdmin account in the test database; here it acts as a non-SuperAdmin.
        $controller = $this->buildController(
            new Session(new MockArraySessionStorage()),
            $this->buildActingUser(userId: 1, isSuperAdmin: false),
        );

        $response = $controller->listUserLanguageRestrictions(new Request([], [], ['userId' => $ordinaryUserId]));
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(
            ['1' => ['de']],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );

        $response = $controller->listUserLanguageRestrictions(new Request([], [], ['userId' => 1]));
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * The acting user and the injected user service are the same shared object in production.
     * Reading another account must not turn the acting user into that account for the rest of
     * the request.
     *
     * @throws \Exception
     */
    public function testUserDataLeavesTheActingUserUnchanged(): void
    {
        $targetUserId = $this->seedManagedUser(login: 'read-target');
        $actingUser = new CurrentUser($this->configuration);
        self::assertTrue($actingUser->getUserById(1, allowBlockedUsers: true));
        $actingLogin = $actingUser->getLogin();
        $actingDisplayName = $actingUser->getUserData('display_name');

        $controller = $this->buildController(new Session(new MockArraySessionStorage()), $actingUser, $actingUser);

        $response = $controller->userData(new Request([], [], ['userId' => $targetUserId]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame($targetUserId, $payload['userId']);
        self::assertSame('read-target', $payload['login']);
        self::assertSame('Display read-target', $payload['displayName']);
        self::assertSame(1, $actingUser->getUserId());
        self::assertSame($actingLogin, $actingUser->getLogin());
        self::assertTrue($actingUser->isSuperAdmin());
        self::assertSame($actingDisplayName, $actingUser->getUserData('display_name'));
    }

    /**
     * An unknown id answers the same for every caller. The copy the target is loaded into
     * starts from the acting user, so a non-SuperAdmin whose own account is protected used to
     * be refused here as if the unknown account were theirs.
     *
     * @throws \Exception
     */
    public function testUserDataAnswersAnUnknownIdAlikeForAProtectedNonSuperAdmin(): void
    {
        $unknownId = new Request([], [], ['userId' => 987654]);

        $ordinaryReader = new CurrentUser($this->configuration);
        self::assertTrue($ordinaryReader->getUserById(
            $this->seedManagedUser(login: 'ordinary-reader'),
            allowBlockedUsers: true,
        ));
        $ordinaryResponse = $this
            ->buildController(new Session(new MockArraySessionStorage()), $ordinaryReader, $ordinaryReader)
            ->userData($unknownId);

        $protectedReader = new CurrentUser($this->configuration);
        self::assertTrue($protectedReader->getUserById(
            $this->seedManagedUser(login: 'protected-reader', status: 'protected'),
            allowBlockedUsers: true,
        ));
        $protectedResponse = $this
            ->buildController(new Session(new MockArraySessionStorage()), $protectedReader, $protectedReader)
            ->userData($unknownId);

        self::assertSame(Response::HTTP_OK, $ordinaryResponse->getStatusCode());
        self::assertSame('[]', $ordinaryResponse->getContent());
        self::assertSame($ordinaryResponse->getStatusCode(), $protectedResponse->getStatusCode());
        self::assertSame($ordinaryResponse->getContent(), $protectedResponse->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testUserDataNonSuperAdminCannotReadAnAccountProtectedInMixedCase(): void
    {
        $reader = new CurrentUser($this->configuration);
        self::assertTrue($reader->getUserById($this->seedManagedUser(login: 'ordinary-reader'), allowBlockedUsers: true));
        $targetUserId = $this->seedManagedUser(login: 'mixed-case-target', status: 'Protected');

        $response = $this
            ->buildController(new Session(new MockArraySessionStorage()), $reader, $reader)
            ->userData(new Request([], [], ['userId' => $targetUserId]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get(key: 'msgNoPermission'), $payload['error']);
    }

    /**
     * The status of a protected account may be stored in any case; the list, the search and the
     * CSV export hide it from a non-SuperAdmin all the same, as the single-account guard does.
     *
     * @throws \Exception
     */
    public function testListAndCsvExportHideAnAccountProtectedInMixedCaseFromANonSuperAdmin(): void
    {
        $protectedUserId = $this->seedManagedUser(login: 'mixed-case-listed', status: 'Protected');
        $controller = $this->buildController(
            new Session(new MockArraySessionStorage()),
            $this->buildActingUser(userId: 5, isSuperAdmin: false),
        );

        self::assertNotContains($protectedUserId, $this->listedUserIds($controller->list(new Request())));
        self::assertSame(
            [],
            json_decode(
                (string) $controller->list(new Request(['filter' => 'mixed-case']))->getContent(),
                true,
                512,
                JSON_THROW_ON_ERROR,
            ),
        );
        self::assertStringNotContainsString('mixed-case-listed', (string) $controller->csvExport()->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testListAndCsvExportShowAnAccountProtectedInMixedCaseToASuperAdmin(): void
    {
        $protectedUserId = $this->seedManagedUser(login: 'mixed-case-listed', status: 'Protected');
        $controller = $this->buildController(
            new Session(new MockArraySessionStorage()),
            $this->buildActingUser(userId: 1, isSuperAdmin: true),
        );

        self::assertContains($protectedUserId, $this->listedUserIds($controller->list(new Request())));
        $found = json_decode(
            (string) $controller->list(new Request(['filter' => 'mixed-case']))->getContent(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertSame([$protectedUserId], array_column($found, 'value'));
        self::assertStringContainsString('mixed-case-listed', (string) $controller->csvExport()->getContent());
    }

    /**
     * @return list<int>
     * @throws \JsonException
     */
    private function listedUserIds(Response $response): array
    {
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        return array_column(
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
            'id',
        );
    }

    /**
     * @throws \Exception
     */
    public function testUserPermissionsNonSuperAdminCannotReadAnAccountProtectedInMixedCase(): void
    {
        $targetUserId = $this->seedManagedUser(login: 'mixed-case-rights', status: 'Protected');
        $controller = $this->buildController(
            new Session(new MockArraySessionStorage()),
            $this->buildActingUser(userId: 5, isSuperAdmin: false),
        );

        $response = $controller->userPermissions(new Request([], [], ['userId' => $targetUserId]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get(key: 'msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteUserRefusesAnAccountProtectedInMixedCase(): void
    {
        $this->seedCurrentUserSession();
        $targetUserId = $this->seedManagedUser(login: 'mixed-case-undeletable', status: 'Protected');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-user');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->deleteUser($this->jsonRequest(['csrfToken' => $token, 'userId' => $targetUserId]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_error_protectedAccount'), $payload['error']);
        self::assertTrue(new User($this->configuration)->getUserById($targetUserId, true));
    }

    /**
     * Reading one's own data is never a privilege problem: a non-SuperAdmin whose own account is
     * protected reads it, but still not another protected account.
     *
     * @throws \Exception
     */
    public function testUserDataAProtectedNonSuperAdminReadsOwnDataButNoOtherProtectedAccount(): void
    {
        $readerId = $this->seedManagedUser(login: 'protected-self-reader', status: 'protected');
        $otherId = $this->seedManagedUser(login: 'protected-other', status: 'protected');
        $reader = new CurrentUser($this->configuration);
        self::assertTrue($reader->getUserById($readerId, allowBlockedUsers: true));
        $controller = $this->buildController(new Session(new MockArraySessionStorage()), $reader, $reader);

        $ownResponse = $controller->userData(new Request([], [], ['userId' => $readerId]));
        $ownPayload = json_decode((string) $ownResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $ownResponse->getStatusCode());
        self::assertSame($readerId, $ownPayload['userId']);
        self::assertSame('protected-self-reader', $ownPayload['login']);
        self::assertSame('protected', $ownPayload['status']);

        $otherResponse = $controller->userData(new Request([], [], ['userId' => $otherId]));
        $otherPayload = json_decode((string) $otherResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $otherResponse->getStatusCode());
        self::assertSame(Translation::get(key: 'msgNoPermission'), $otherPayload['error']);
    }

    /**
     * A language listed twice would hit the primary key of the user-right language table, roll
     * the replace back and leave the restriction unsaved.
     *
     * @throws \Exception
     */
    public function testSaveUserLanguageRestrictionsStoresADuplicatedLanguageOnce(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-language-restrictions');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'userId' => $managedUserId,
            'rightId' => 1,
            'languages' => ['en', 'en'],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->saveUserLanguageRestrictions($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $listResponse = $controller->listUserLanguageRestrictions(new Request([], [], ['userId' => $managedUserId]));

        self::assertSame(
            ['1' => ['en']],
            json_decode((string) $listResponse->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * The supported-language lookup folds the case of the submitted code, so "en" and "EN" both
     * pass the filter and reach the table as two rows for one language.
     *
     * @throws \Exception
     */
    public function testSaveUserLanguageRestrictionsStoresACaseVariantLanguageOnce(): void
    {
        $this->seedCurrentUserSession();
        $managedUserId = $this->seedManagedUser();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-user-language-restrictions');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'userId' => $managedUserId,
            'rightId' => 1,
            'languages' => ['en', 'EN'],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->saveUserLanguageRestrictions($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $listResponse = $controller->listUserLanguageRestrictions(new Request([], [], ['userId' => $managedUserId]));

        self::assertSame(
            ['1' => ['en']],
            json_decode((string) $listResponse->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }
}
