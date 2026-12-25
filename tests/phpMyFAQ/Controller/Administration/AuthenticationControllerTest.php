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
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use phpMyFAQ\User\TwoFactor;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(AuthenticationController::class)]
#[UsesNamespace('phpMyFAQ')]
final class AuthenticationControllerTest extends TestCase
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
        Token::resetInstanceForTests();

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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-auth-page-controller-');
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
        $_COOKIE = [];
        $_SERVER['SCRIPT_NAME'] = '/admin/index.php';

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
     * @throws Exception
     * @throws \Exception
     */
    private function createController(): AuthenticationController
    {
        return new AuthenticationController(new CurrentUser($this->configuration), $this->createStub(TwoFactor::class));
    }

    /**
     * @throws \Exception
     */
    public function testAuthenticateRedirectsToLoginWhenCredentialsAreMissing(): void
    {
        $request = new Request([], ['faqusername' => '', 'faqpassword' => '']);
        $controller = $this->createController();

        $response = $controller->authenticate($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./login', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testAuthenticateRedirectsToDashboardWhenUserIsAlreadyLoggedIn(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(currentUser: $this->createLoggedInCurrentUser(), configurationValues: []));

        $response = $controller->authenticate(new Request([], ['faqusername' => 'admin', 'faqpassword' => 'secret']));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testAuthenticateRedirectsToLoginWhenAuthenticationFails(): void
    {
        $request = new Request([], ['faqusername' => 'missing-user', 'faqpassword' => 'wrong-password']);
        $controller = $this->createController();

        $response = $controller->authenticate($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./login', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testLoginReturnsResponse(): void
    {
        $request = new Request();
        $controller = $this->createController();

        $response = $controller->login($request);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testLoginRendersKeycloakSignInButtonWhenEnabled(): void
    {
        $request = new Request();
        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(currentUser: $this->createLoggedOutCurrentUser(), configurationValues: [
            'keycloak.enable' => true,
        ]));

        $response = $controller->login($request);

        self::assertInstanceOf(Response::class, $response);
        self::assertStringContainsString('../auth/keycloak/authorize', (string) $response->getContent());
        self::assertStringContainsString('Sign in with Keycloak', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testLoginRendersOidcSignInButtonWhenEnabled(): void
    {
        $request = new Request();
        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(currentUser: $this->createLoggedOutCurrentUser(), configurationValues: [
            'oidc.enable' => true,
            'oidc.providerName' => 'Authentik',
        ]));

        $response = $controller->login($request);

        self::assertInstanceOf(Response::class, $response);
        self::assertStringContainsString('../auth/oidc/authorize', (string) $response->getContent());
        self::assertStringContainsString('Sign in with Authentik', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testLogoutRequiresAuthentication(): void
    {
        $request = new Request([], ['csrf' => 'test-token']);
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'logout', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testLogoutRedirectsToAdminLoginWhenCsrfIsValid(): void
    {
        $currentUser = $this->createLoggedInCurrentUser();
        $currentUser->expects(self::once())->method('deleteFromSession')->with(true);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = $this->seedAdminLogoutToken($session);

        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(
            currentUser: $currentUser,
            configurationValues: [],
            session: $session,
        ));

        ob_start();
        $response = $controller->logout(new Request([], ['csrf' => $csrfToken]));
        ob_end_clean();

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame($this->configuration->getDefaultUrl() . 'admin/login', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testLogoutIgnoresCsrfTokenInQueryString(): void
    {
        $currentUser = $this->createLoggedInCurrentUser();
        $currentUser->expects(self::never())->method('deleteFromSession');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = $this->seedAdminLogoutToken($session);

        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(
            currentUser: $currentUser,
            configurationValues: [],
            session: $session,
        ));

        ob_start();
        $response = $controller->logout(new Request(['csrf' => $csrfToken]));
        ob_end_clean();

        self::assertSame($this->configuration->getDefaultUrl() . 'admin/login', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testLogoutUsesSsoRedirectWhenConfigured(): void
    {
        $currentUser = $this->createLoggedInCurrentUser();
        $currentUser->expects(self::once())->method('deleteFromSession')->with(true);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = $this->seedAdminLogoutToken($session);

        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(
            currentUser: $currentUser,
            configurationValues: [
                'security.ssoSupport' => true,
                'security.ssoLogoutRedirect' => 'https://idp.example.test/logout',
            ],
            session: $session,
        ));

        ob_start();
        $response = $controller->logout(new Request([], ['csrf' => $csrfToken]));
        ob_end_clean();

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('https://idp.example.test/logout', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testLogoutRedirectsToKeycloakLogoutWhenKeycloakUserLogsOut(): void
    {
        $currentUser = $this->createLoggedInCurrentUser('keycloak');
        $currentUser->expects(self::once())->method('deleteFromSession')->with(true);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = $this->seedAdminLogoutToken($session);

        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(
            currentUser: $currentUser,
            configurationValues: ['keycloak.enable' => true],
            session: $session,
        ));

        ob_start();
        $response = $controller->logout(new Request([], ['csrf' => $csrfToken]));
        ob_end_clean();

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame($this->configuration->getDefaultUrl() . 'auth/keycloak/logout', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testLogoutRedirectsToOidcLogoutWhenOidcUserLogsOut(): void
    {
        $currentUser = $this->createLoggedInCurrentUser('oidc');
        $currentUser->expects(self::once())->method('deleteFromSession')->with(true);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = $this->seedAdminLogoutToken($session);

        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(
            currentUser: $currentUser,
            configurationValues: ['oidc.enable' => true],
            session: $session,
        ));

        ob_start();
        $response = $controller->logout(new Request([], ['csrf' => $csrfToken]));
        ob_end_clean();

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame($this->configuration->getDefaultUrl() . 'auth/oidc/logout', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testLogoutStaysLocalWhenKeycloakIsEnabledButUserUsesDifferentAuthSource(): void
    {
        $currentUser = $this->createLoggedInCurrentUser('local');
        $currentUser->expects(self::once())->method('deleteFromSession')->with(true);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = $this->seedAdminLogoutToken($session);

        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(
            currentUser: $currentUser,
            configurationValues: ['keycloak.enable' => true],
            session: $session,
        ));

        ob_start();
        $response = $controller->logout(new Request([], ['csrf' => $csrfToken]));
        ob_end_clean();

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame($this->configuration->getDefaultUrl() . 'admin/login', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testLogoutStaysLocalWhenKeycloakUserLogsOutButKeycloakIsDisabled(): void
    {
        $currentUser = $this->createLoggedInCurrentUser('keycloak');
        $currentUser->expects(self::once())->method('deleteFromSession')->with(true);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = $this->seedAdminLogoutToken($session);

        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(
            currentUser: $currentUser,
            configurationValues: ['keycloak.enable' => false],
            session: $session,
        ));

        ob_start();
        $response = $controller->logout(new Request([], ['csrf' => $csrfToken]));
        ob_end_clean();

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame($this->configuration->getDefaultUrl() . 'admin/login', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testLogoutStaysLocalWhenOidcUserLogsOutButOidcIsDisabled(): void
    {
        $currentUser = $this->createLoggedInCurrentUser('oidc');
        $currentUser->expects(self::once())->method('deleteFromSession')->with(true);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = $this->seedAdminLogoutToken($session);

        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(
            currentUser: $currentUser,
            configurationValues: ['oidc.enable' => false],
            session: $session,
        ));

        ob_start();
        $response = $controller->logout(new Request([], ['csrf' => $csrfToken]));
        ob_end_clean();

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame($this->configuration->getDefaultUrl() . 'admin/login', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testTokenReturnsResponse(): void
    {
        $request = new Request(['user-id' => '1']);
        $controller = $this->createController();

        $response = $controller->token($request);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testTokenRedirectsToDashboardWhenUserIsAlreadyLoggedIn(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(currentUser: $this->createLoggedInCurrentUser(), configurationValues: []));

        $response = $controller->token(new Request(['user-id' => '1']));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testLoginRedirectsToAuthenticateWhenSsoUserIsPresent(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(currentUser: $this->createLoggedOutCurrentUser(), configurationValues: [
            'security.ssoSupport' => true,
        ]));

        $request = new Request(server: ['REMOTE_USER' => 'thorsten']);

        $response = $controller->login($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./authenticate', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testCheckRedirectsBackToTokenWhenTokenLengthIsInvalid(): void
    {
        $currentUserService = $this->createMock(CurrentUser::class);
        $currentUserService->expects(self::once())->method('getUserById')->with(42);

        $twoFactor = $this->createMock(TwoFactor::class);
        $twoFactor->expects(self::never())->method('validateToken');

        $session = new Session(new MockArraySessionStorage());
        $session->set('2fa_pending_user_id', 42);

        $controller = new AuthenticationController($currentUserService, $twoFactor);
        $controller->setContainer($this->createControllerContainer(
            currentUser: $this->createLoggedOutCurrentUser(),
            configurationValues: [],
            session: $session,
        ));

        $request = new Request([], ['token' => '123', 'user-id' => '42']);

        $response = $controller->check($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./token?user-id=42', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testCheckRedirectsToDashboardWhenTwoFactorTokenIsValid(): void
    {
        $currentUserService = $this->createMock(CurrentUser::class);
        $currentUserService->expects(self::once())->method('getUserById')->with(42);
        $currentUserService->expects(self::once())->method('twoFactorSuccess');
        $currentUserService->method('getLogin')->willReturn('admin');

        $twoFactor = $this->createMock(TwoFactor::class);
        $twoFactor->expects(self::once())->method('validateToken')->with('123456', 42)->willReturn(true);

        $session = new Session(new MockArraySessionStorage());
        $session->set('2fa_pending_user_id', 42);

        $controller = new AuthenticationController($currentUserService, $twoFactor);
        $controller->setContainer($this->createControllerContainer(
            currentUser: $this->createLoggedOutCurrentUser(),
            configurationValues: [],
            session: $session,
        ));

        $request = new Request([], ['token' => '123456', 'user-id' => '42']);

        $response = $controller->check($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testCheckRedirectsBackToTokenWhenTwoFactorTokenIsInvalid(): void
    {
        $currentUserService = $this->createMock(CurrentUser::class);
        $currentUserService->expects(self::once())->method('getUserById')->with(42);
        $currentUserService->expects(self::never())->method('twoFactorSuccess');
        $currentUserService->expects(self::once())->method('twoFactorFailure');
        $currentUserService->expects(self::never())->method('issueRememberMeCookie');
        $currentUserService->method('getLogin')->willReturn('admin');

        $twoFactor = $this->createMock(TwoFactor::class);
        $twoFactor->expects(self::once())->method('validateToken')->with('123456', 42)->willReturn(false);

        $session = new Session(new MockArraySessionStorage());
        $session->set('2fa_pending_user_id', 42);

        $controller = new AuthenticationController($currentUserService, $twoFactor);
        $controller->setContainer($this->createControllerContainer(
            currentUser: $this->createLoggedOutCurrentUser(),
            configurationValues: [],
            session: $session,
        ));

        $response = $controller->check(new Request([], ['token' => '123456', 'user-id' => '42']));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./token?user-id=42', $response->getTargetUrl());
        self::assertSame(42, $session->get('2fa_pending_user_id'));
    }

    /**
     * @throws \Exception
     */
    public function testCheckRejectsRequestWithoutPendingSession(): void
    {
        $currentUserService = $this->createMock(CurrentUser::class);
        $currentUserService->expects(self::never())->method('twoFactorSuccess');

        $twoFactor = $this->createMock(TwoFactor::class);
        $twoFactor->expects(self::never())->method('validateToken');

        $controller = new AuthenticationController($currentUserService, $twoFactor);
        $controller->setContainer($this->createControllerContainer(
            currentUser: $this->createLoggedOutCurrentUser(),
            configurationValues: [],
            session: new Session(new MockArraySessionStorage()),
        ));

        $response = $controller->check(new Request([], ['token' => '123456', 'user-id' => '42']));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./login', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testCheckRejectsMismatchedUserId(): void
    {
        $currentUserService = $this->createMock(CurrentUser::class);
        $currentUserService->expects(self::never())->method('twoFactorSuccess');

        $twoFactor = $this->createMock(TwoFactor::class);
        $twoFactor->expects(self::never())->method('validateToken');

        $session = new Session(new MockArraySessionStorage());
        $session->set('2fa_pending_user_id', 7);

        $controller = new AuthenticationController($currentUserService, $twoFactor);
        $controller->setContainer($this->createControllerContainer(
            currentUser: $this->createLoggedOutCurrentUser(),
            configurationValues: [],
            session: $session,
        ));

        $response = $controller->check(new Request([], ['token' => '123456', 'user-id' => '42']));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./login', $response->getTargetUrl());
    }

    /**
     * The lockout is a property of the account, so a brand-new session, such as the
     * one an attacker gets by re-authenticating with the password, is still refused.
     *
     * @throws \Exception
     */
    public function testCheckLocksOutWhenTheAccountExceededItsBudget(): void
    {
        $currentUserService = $this->createMock(CurrentUser::class);
        $currentUserService->expects(self::once())->method('getUserById')->with(42);
        $currentUserService->method('isTwoFactorLockedOut')->willReturn(true);
        $currentUserService->expects(self::never())->method('twoFactorSuccess');
        $currentUserService->expects(self::never())->method('twoFactorFailure');

        $twoFactor = $this->createMock(TwoFactor::class);
        $twoFactor->expects(self::never())->method('validateToken');

        $session = new Session(new MockArraySessionStorage());
        $session->set('2fa_pending_user_id', 42);
        $session->set('2fa_pending_remember_me', true);

        $controller = new AuthenticationController($currentUserService, $twoFactor);
        $controller->setContainer($this->createControllerContainer(
            currentUser: $this->createLoggedOutCurrentUser(),
            configurationValues: [],
            session: $session,
        ));

        $response = $controller->check(new Request([], ['token' => '000000', 'user-id' => '42']));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./login', $response->getTargetUrl());
        self::assertNull($session->get('2fa_pending_user_id'));
        self::assertNull($session->get('2fa_pending_remember_me'));
    }

    /**
     * @throws \Exception
     */
    public function testCheckRecordsFailureForATokenOfWrongLength(): void
    {
        $currentUserService = $this->createMock(CurrentUser::class);
        $currentUserService->expects(self::once())->method('getUserById')->with(42);
        $currentUserService->expects(self::once())->method('twoFactorFailure');
        $currentUserService->expects(self::never())->method('twoFactorSuccess');
        $currentUserService->method('getLogin')->willReturn('admin');

        $twoFactor = $this->createMock(TwoFactor::class);
        $twoFactor->expects(self::never())->method('validateToken');

        $session = new Session(new MockArraySessionStorage());
        $session->set('2fa_pending_user_id', 42);

        $controller = new AuthenticationController($currentUserService, $twoFactor);
        $controller->setContainer($this->createControllerContainer(
            currentUser: $this->createLoggedOutCurrentUser(),
            configurationValues: [],
            session: $session,
        ));

        $response = $controller->check(new Request([], ['token' => '12345', 'user-id' => '42']));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./token?user-id=42', $response->getTargetUrl());
    }

    /**
     * The remember-me cookie must only ever appear after the second factor has
     * been verified, otherwise a password-only attacker could replay it.
     *
     * @throws \Exception
     */
    public function testCheckIssuesRememberMeCookieOnlyAfterSuccessfulSecondFactor(): void
    {
        $currentUserService = $this->createMock(CurrentUser::class);
        $currentUserService->expects(self::once())->method('getUserById')->with(42);
        $currentUserService->expects(self::once())->method('twoFactorSuccess');
        $currentUserService->expects(self::once())->method('issueRememberMeCookie');
        $currentUserService->method('getLogin')->willReturn('admin');

        $twoFactor = $this->createMock(TwoFactor::class);
        $twoFactor->expects(self::once())->method('validateToken')->with('123456', 42)->willReturn(true);

        $session = new Session(new MockArraySessionStorage());
        $session->set('2fa_pending_user_id', 42);
        $session->set('2fa_pending_remember_me', true);

        $controller = new AuthenticationController($currentUserService, $twoFactor);
        $controller->setContainer($this->createControllerContainer(
            currentUser: $this->createLoggedOutCurrentUser(),
            configurationValues: [],
            session: $session,
        ));

        $response = $controller->check(new Request([], ['token' => '123456', 'user-id' => '42']));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./', $response->getTargetUrl());
        self::assertNull($session->get('2fa_pending_user_id'));
        self::assertNull($session->get('2fa_pending_remember_me'));
    }

    private function createControllerContainer(
        CurrentUser $currentUser,
        array $configurationValues,
        ?Session $session = null,
    ): ContainerInterface {
        $this->configuration->getAll();

        $reflection = new \ReflectionClass(Configuration::class);
        $property = $reflection->getProperty('config');
        $config = $property->getValue($this->configuration);
        foreach ($configurationValues as $key => $value) {
            $config[$key] = $value;
        }
        $property->setValue($this->configuration, $config);

        $session ??= new Session(new MockArraySessionStorage());
        $adminLog = $this->createStub(AdminLog::class);
        $adminHelper = $this->createMock(AdminMenuBuilder::class);
        $adminHelper->method('setUser');
        $adminHelper->method('canAccessContent')->willReturn(false);
        $adminHelper->method('addMenuEntry')->willReturn('');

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

    /**
     * @throws \Exception
     */
    private function seedAdminLogoutToken(Session $session): string
    {
        $_SERVER['SCRIPT_NAME'] = '/admin/index.php';

        $tokenValue = 'test-admin-logout-token';
        $token = new \ReflectionClass(Token::class)->newInstanceWithoutConstructor();
        $token
            ->setPage('admin-logout')
            ->setExpiry(time() + 600)
            ->setSessionToken($tokenValue)
            ->setCookieToken($tokenValue);

        $session->set(Token::PMF_SESSION_NAME . '.admin-logout', $token);
        $_COOKIE[Token::PMF_SESSION_NAME . '-' . substr(md5('admin-logout'), 0, 10)] = $tokenValue;

        return $tokenValue;
    }

    private function createLoggedOutCurrentUser(): CurrentUser
    {
        $permission = $this->createMock(PermissionInterface::class);

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(false);
        $currentUser->method('isSuperAdmin')->willReturn(false);
        $currentUser->method('getUserId')->willReturn(0);
        $currentUser->method('getUserData')->willReturn('');
        $currentUser->method('getLogin')->willReturn('');

        return $currentUser;
    }

    private function createLoggedInCurrentUser(string $authSource = 'local'): CurrentUser
    {
        $permission = $this->createMock(PermissionInterface::class);

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('isSuperAdmin')->willReturn(false);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserData')->willReturn('');
        $currentUser->method('getLogin')->willReturn('admin');
        $currentUser->method('getUserAuthSource')->willReturn($authSource);

        return $currentUser;
    }

    /**
     * @throws \Exception
     */
    public function testAuthenticateRedirectsToDashboardAfterASuccessfulLogin(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(
            currentUser: new CurrentUser($this->configuration),
            configurationValues: [],
            session: $session,
        ));

        $response = $controller->authenticate(new Request([], ['faqusername' => 'admin', 'faqpassword' => 'password']));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testAuthenticateRedirectsToTheTokenStepWhenTwoFactorAuthenticationIsEnabled(): void
    {
        $currentUser = $this->createTwoFactorCurrentUser(lockedOut: false);

        $session = new Session(new MockArraySessionStorage());
        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(
            currentUser: $currentUser,
            configurationValues: [],
            session: $session,
        ));

        $response = $controller->authenticate(
            new Request([], [
                'faqusername' => 'admin',
                'faqpassword' => 'password',
                'faqrememberme' => 'true',
            ]),
        );

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./token?user-id=1', $response->getTargetUrl());
        self::assertSame(1, $session->get('2fa_pending_user_id'));
        self::assertTrue($session->get('2fa_pending_remember_me'));
    }

    /**
     * @throws \Exception
     */
    public function testAuthenticateRedirectsToLoginWhenTheTwoFactorAccountIsLockedOut(): void
    {
        $currentUser = $this->createTwoFactorCurrentUser(lockedOut: true);

        $session = new Session(new MockArraySessionStorage());
        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(
            currentUser: $currentUser,
            configurationValues: [],
            session: $session,
        ));

        $response = $controller->authenticate(new Request([], ['faqusername' => 'admin', 'faqpassword' => 'password']));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./login', $response->getTargetUrl());
        self::assertFalse($session->has('2fa_pending_user_id'));
    }

    /**
     * @throws \Exception
     */
    public function testAuthenticateTakesTheUsernameFromTheSsoRemoteUser(): void
    {
        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $this->createMock(PermissionInterface::class);
        $currentUser->method('isLoggedIn')->willReturn(false);
        $currentUser->method('getUserId')->willReturn(0);
        $currentUser->expects(self::once())->method('login')->with('sso-user', '')->willReturn(false);
        $currentUser->errors = [];

        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(currentUser: $currentUser, configurationValues: [
            'security.ssoSupport' => true,
        ]));

        $response = $controller->authenticate(
            new Request(
                [],
                ['faqusername' => 'ignored', 'faqpassword' => 'ignored'],
                server: ['REMOTE_USER' => 'sso-user'],
            ),
        );

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('./login', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testLogoutRedirectsWithoutLoggingWhenTheCsrfTokenIsInvalid(): void
    {
        $currentUser = $this->createLoggedInCurrentUser();
        $currentUser->expects(self::never())->method('deleteFromSession');

        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(currentUser: $currentUser, configurationValues: []));

        ob_start();
        $response = $controller->logout(new Request([], ['csrf' => 'invalid-token']));
        ob_end_clean();

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame($this->configuration->getDefaultUrl() . 'admin/login', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testCheckRedirectsToDashboardWhenUserIsAlreadyLoggedIn(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(currentUser: $this->createLoggedInCurrentUser(), configurationValues: []));

        $response = $controller->check(new Request([], ['token' => '123456', 'user-id' => 1]));

        self::assertSame('./', $response->getTargetUrl());
    }

    /**
     * @throws \Exception
     */
    public function testLoginFallsBackToAGenericOidcProviderName(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createControllerContainer(currentUser: $this->createLoggedOutCurrentUser(), configurationValues: [
            'oidc.enable' => true,
            'oidc.providerName' => '  ',
        ]));

        $response = $controller->login(new Request());

        self::assertStringContainsString('Sign in with OpenID Connect', (string) $response->getContent());
    }

    /**
     * A user whose credentials are accepted and who has two-factor authentication enabled.
     */
    private function createTwoFactorCurrentUser(bool $lockedOut): CurrentUser
    {
        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $this->createMock(PermissionInterface::class);
        $currentUser->method('isLoggedIn')->willReturn(false);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getLogin')->willReturn('admin');
        $currentUser->expects(self::once())->method('login')->with('admin', 'password')->willReturn(true);
        $currentUser->expects(self::atLeastOnce())->method('getUserData')->with('twofactor_enabled')->willReturn(1);
        $currentUser->method('isTwoFactorLockedOut')->willReturn($lockedOut);

        return $currentUser;
    }
}
