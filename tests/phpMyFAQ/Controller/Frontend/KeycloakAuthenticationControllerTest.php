<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use OpenSSLAsymmetricKey;
use phpMyFAQ\Auth\Keycloak\KeycloakProviderConfigFactory;
use phpMyFAQ\Auth\LoginPseudonym;
use phpMyFAQ\Auth\Oidc\OidcClient;
use phpMyFAQ\Auth\Oidc\OidcDiscoveryService;
use phpMyFAQ\Auth\Oidc\OidcIdTokenValidator;
use phpMyFAQ\Auth\Oidc\OidcPkceGenerator;
use phpMyFAQ\Auth\Oidc\OidcSession;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception as CoreException;
use phpMyFAQ\Seo;
use phpMyFAQ\Strings;
use phpMyFAQ\System;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use phpMyFAQ\User;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(KeycloakAuthenticationController::class)]
#[UsesClass(OidcIdTokenValidator::class)]
#[UsesClass(LoginPseudonym::class)]
#[UsesNamespace('phpMyFAQ')]
final class KeycloakAuthenticationControllerTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;
    private OpenSSLAsymmetricKey $privateKey;

    /** @var array<string, mixed> */
    private array $jwk;

    /**
     * @throws CoreException
     */
    protected function setUp(): void
    {
        parent::setUp();

        Strings::init('en');
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $this->configuration = $this->createTestConfiguration();

        $reflection = new \ReflectionClass(Configuration::class);
        $property = $reflection->getProperty('config');
        /** @var array<string, mixed> $config */
        $config = $property->getValue($this->configuration);
        $config['keycloak.enable'] = 'true';
        $config['keycloak.baseUrl'] = 'https://sso.example.test';
        $config['keycloak.realm'] = 'phpmyfaq';
        $config['keycloak.clientId'] = 'phpmyfaq';
        $config['keycloak.clientSecret'] = 'secret';
        $config['keycloak.redirectUri'] = 'https://faq.example.test/auth/keycloak/callback';
        $config['keycloak.scopes'] = 'openid profile email';
        $config['keycloak.autoProvision'] = 'true';
        $config['keycloak.logoutRedirectUrl'] = 'https://faq.example.test/';
        $property->setValue($this->configuration, $config);

        set_error_handler(static fn(): bool => true);
        try {
            $privateKey = openssl_pkey_new([
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'private_key_bits' => 2048,
            ]);
        } finally {
            restore_error_handler();
        }

        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $privateKey);
        $details = openssl_pkey_get_details($privateKey);
        self::assertIsArray($details);
        self::assertIsArray($details['rsa'] ?? null);

        $this->privateKey = $privateKey;
        $this->jwk = [
            'kty' => 'RSA',
            'kid' => 'test-key',
            'alg' => 'RS256',
            'use' => 'sig',
            'n' => $this->base64UrlEncode($details['rsa']['n']),
            'e' => $this->base64UrlEncode($details['rsa']['e']),
        ];
    }

    public function testAuthorizeReturnsRedirectResponse(): void
    {
        $controller = $this->createController([
            new MockResponse(
                '{"issuer":"https://sso.example.test/realms/phpmyfaq","authorization_endpoint":"https://sso.example.test/auth","token_endpoint":"https://sso.example.test/token","userinfo_endpoint":"https://sso.example.test/userinfo","jwks_uri":"https://sso.example.test/jwks","end_session_endpoint":"https://sso.example.test/logout"}',
            ),
        ]);

        $response = $controller->authorize();

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringStartsWith('https://sso.example.test/auth?', (string) $response->headers->get('Location'));
        $this->assertStringContainsString('client_id=phpmyfaq', (string) $response->headers->get('Location'));
    }

    public function testLogoutReturnsProviderLogoutResponse(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setIdToken('session-id-token');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->expects($this->never())->method('getUserData');
        $currentUser->expects($this->once())->method('deleteFromSession');

        $controller = $this->createController(
            [
                new MockResponse(
                    '{"issuer":"https://sso.example.test/realms/phpmyfaq","authorization_endpoint":"https://sso.example.test/auth","token_endpoint":"https://sso.example.test/token","userinfo_endpoint":"https://sso.example.test/userinfo","jwks_uri":"https://sso.example.test/jwks","end_session_endpoint":"https://sso.example.test/logout"}',
                ),
            ],
            $oidcSession,
            static fn(): CurrentUser => $currentUser,
        );

        $response = $controller->logout();

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(
            'https://sso.example.test/logout?client_id=phpmyfaq&post_logout_redirect_uri=https%3A%2F%2Ffaq.example.test%2F&id_token_hint=session-id-token',
            $response->headers->get('Location'),
        );
        $this->assertSame('', $oidcSession->getIdToken());
    }

    public function testLogoutClearsLocalSessionWhenProviderIsDisabled(): void
    {
        $reflection = new \ReflectionClass(Configuration::class);
        $property = $reflection->getProperty('config');
        /** @var array<string, mixed> $config */
        $config = $property->getValue($this->configuration);
        $previousEnable = $config['keycloak.enable'] ?? null;
        $config['keycloak.enable'] = 'false';
        $property->setValue($this->configuration, $config);

        try {
            $session = new Session(new MockArraySessionStorage());
            $session->start();
            $oidcSession = new OidcSession($session, 'keycloak');
            $oidcSession->setIdToken('session-id-token');

            $currentUser = $this->createMock(CurrentUser::class);
            $currentUser->expects($this->once())->method('deleteFromSession');

            $controller = $this->createController([], $oidcSession, static fn(): CurrentUser => $currentUser);

            $response = $controller->logout();

            $this->assertInstanceOf(RedirectResponse::class, $response);
            $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
            $this->assertSame('', $oidcSession->getIdToken());
        } finally {
            /** @var array<string, mixed> $restoredConfig */
            $restoredConfig = $property->getValue($this->configuration);
            if ($previousEnable === null) {
                unset($restoredConfig['keycloak.enable']);
            } else {
                $restoredConfig['keycloak.enable'] = $previousEnable;
            }
            $property->setValue($this->configuration, $restoredConfig);
        }
    }

    public function testLogoutFallsBackToPersistedJwtIdToken(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser
            ->expects($this->once())
            ->method('getUserData')
            ->with('jwt')
            ->willReturn('{"id_token":"persisted-id-token","userinfo":{"sub":"123"}}');
        $currentUser->expects($this->once())->method('deleteFromSession');

        $controller = $this->createController(
            [
                new MockResponse(
                    '{"issuer":"https://sso.example.test/realms/phpmyfaq","authorization_endpoint":"https://sso.example.test/auth","token_endpoint":"https://sso.example.test/token","userinfo_endpoint":"https://sso.example.test/userinfo","jwks_uri":"https://sso.example.test/jwks","end_session_endpoint":"https://sso.example.test/logout"}',
                ),
            ],
            $oidcSession,
            static fn(): CurrentUser => $currentUser,
        );

        $response = $controller->logout();

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(
            'https://sso.example.test/logout?client_id=phpmyfaq&post_logout_redirect_uri=https%3A%2F%2Ffaq.example.test%2F&id_token_hint=persisted-id-token',
            $response->headers->get('Location'),
        );
    }

    /**
     * @throws \Exception
     */
    public function testCallbackReturnsErrorResponseWhenProviderErrorIsSet(): void
    {
        $controller = $this->createController();

        $response = $controller->callback(new Request(['error_description' => 'Denied by provider']));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
    }

    public function testCallbackProvisionsNewUserAndStoresSessionDataOnSuccessfulLogin(): void
    {
        $idToken = $this->signToken([
            'iss' => 'https://sso.example.test/realms/phpmyfaq',
            'sub' => '123',
            'aud' => ['phpmyfaq'],
            'azp' => 'phpmyfaq',
            'nonce' => 'nonce-456',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setAuthorizationState('state-123', 'nonce-456', 'verifier-789');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->expects($this->once())->method('getUserByLogin')->with('john')->willReturn(true);
        $currentUser
            ->expects($this->exactly(2))
            ->method('getUserData')
            ->willReturnMap([
                ['keycloak_sub',      '123'],
                ['twofactor_enabled', 0],
            ]);
        $currentUser->expects($this->never())->method('setUserData');
        $currentUser->expects($this->once())->method('setLoggedIn')->with(true);
        $currentUser->expects($this->once())->method('setAuthSource')->with('keycloak');
        $currentUser->expects($this->once())->method('updateSessionId')->with(true);
        $currentUser->expects($this->once())->method('saveToSession');
        $currentUser
            ->expects($this->once())
            ->method('setTokenData')
            ->with([
                'refresh_token' => 'refresh',
                'access_token' => 'access',
                'code_verifier' => 'verifier-789',
                'jwt' => [
                    'id_token' => $idToken,
                    'userinfo' => [
                        'sub' => '123',
                        'preferred_username' => 'john',
                        'email' => 'john@example.com',
                        'name' => 'John Doe',
                    ],
                ],
            ]);
        $currentUser->expects($this->once())->method('setSuccess')->with(true);

        $authUser = $this->createMock(User::class);
        $authUser->expects($this->once())->method('getUserIdByKeycloakSub')->with('123')->willReturn(0);
        $authUser->expects($this->exactly(2))->method('getUserByLogin')->with('john', false)->willReturn(false);
        $authUser->expects($this->once())->method('getUserIdByEmail')->with('john@example.com')->willReturn(0);
        $authUser->expects($this->once())->method('createUser')->with('john', '', '')->willReturn(true);
        $authUser
            ->expects($this->once())
            ->method('setUserData')
            ->with(['display_name' => 'John Doe', 'email' => 'john@example.com', 'keycloak_sub' => '123'])
            ->willReturn(true);

        $controller = $this->createController(
            [
                new MockResponse(
                    '{"issuer":"https://sso.example.test/realms/phpmyfaq","authorization_endpoint":"https://sso.example.test/auth","token_endpoint":"https://sso.example.test/token","userinfo_endpoint":"https://sso.example.test/userinfo","jwks_uri":"https://sso.example.test/jwks","end_session_endpoint":"https://sso.example.test/logout"}',
                ),
                new MockResponse('{"access_token":"access","refresh_token":"refresh","id_token":"' . $idToken . '"}'),
                new MockResponse(json_encode(['keys' => [$this->jwk]], JSON_THROW_ON_ERROR)),
                new MockResponse(
                    '{"sub":"123","preferred_username":"john","email":"john@example.com","name":"John Doe"}',
                ),
            ],
            $oidcSession,
            static fn(): CurrentUser => $currentUser,
            static fn(): User => $authUser,
        );

        $response = $controller->callback(new Request([
            'code' => 'test-code',
            'state' => 'state-123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertSame('', $oidcSession->getAuthorizationState()['state']);
        $this->assertSame($idToken, $oidcSession->getIdToken());
    }

    public function testCallbackResolvesLocalLoginFromStoredKeycloakSubject(): void
    {
        $idToken = $this->signToken([
            'iss' => 'https://sso.example.test/realms/phpmyfaq',
            'sub' => 'subject-123',
            'aud' => ['phpmyfaq'],
            'azp' => 'phpmyfaq',
            'nonce' => 'nonce-456',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setAuthorizationState('state-123', 'nonce-456', 'verifier-789');

        $resolverUser = $this->createMock(User::class);
        $resolverUser->expects($this->once())->method('getUserIdByKeycloakSub')->with('subject-123')->willReturn(55);
        $resolverUser->expects($this->once())->method('getUserById')->with(55)->willReturn(true);
        $resolverUser->expects($this->once())->method('getLogin')->willReturn('linked-user');
        $resolverUser->expects($this->once())->method('getUserByLogin')->with('linked-user', false)->willReturn(true);
        $resolverUser->expects($this->once())->method('getUserData')->with('keycloak_sub')->willReturn('subject-123');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->expects($this->once())->method('getUserByLogin')->with('linked-user')->willReturn(true);
        $currentUser
            ->expects($this->exactly(2))
            ->method('getUserData')
            ->willReturnMap([
                ['keycloak_sub',      'subject-123'],
                ['twofactor_enabled', 0],
            ]);
        $currentUser->expects($this->once())->method('setLoggedIn')->with(true);
        $currentUser->expects($this->once())->method('setAuthSource')->with('keycloak');
        $currentUser->expects($this->once())->method('updateSessionId')->with(true);
        $currentUser->expects($this->once())->method('saveToSession');
        $currentUser->expects($this->never())->method('setUserData');
        $currentUser->expects($this->once())->method('setTokenData');
        $currentUser->expects($this->once())->method('setSuccess')->with(true);

        $controller = $this->createController(
            [
                new MockResponse(
                    '{"issuer":"https://sso.example.test/realms/phpmyfaq","authorization_endpoint":"https://sso.example.test/auth","token_endpoint":"https://sso.example.test/token","userinfo_endpoint":"https://sso.example.test/userinfo","jwks_uri":"https://sso.example.test/jwks","end_session_endpoint":"https://sso.example.test/logout"}',
                ),
                new MockResponse('{"access_token":"access","refresh_token":"refresh","id_token":"' . $idToken . '"}'),
                new MockResponse(json_encode(['keys' => [$this->jwk]], JSON_THROW_ON_ERROR)),
                new MockResponse(
                    '{"sub":"subject-123","preferred_username":"john","email":"john@example.com","name":"John Doe"}',
                ),
            ],
            $oidcSession,
            static fn(): CurrentUser => $currentUser,
            static fn(): User => $resolverUser,
        );

        $response = $controller->callback(new Request([
            'code' => 'test-code',
            'state' => 'state-123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
    }

    /**
     * A Keycloak identity is the first factor only: an account with TOTP two-factor
     * authentication enabled must be sent through the token step instead of receiving
     * a fully authenticated session from the callback.
     */
    public function testCallbackDefersToTokenStepWhenTwoFactorIsEnabled(): void
    {
        $idToken = $this->signToken([
            'iss' => 'https://sso.example.test/realms/phpmyfaq',
            'sub' => 'subject-123',
            'aud' => ['phpmyfaq'],
            'azp' => 'phpmyfaq',
            'nonce' => 'nonce-456',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $oidcSession = new OidcSession($this->createStartedSession(), 'keycloak');
        $oidcSession->setAuthorizationState('state-123', 'nonce-456', 'verifier-789');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('getUserId')->willReturn(55);
        $currentUser->expects($this->once())->method('getUserByLogin')->with('linked-user')->willReturn(true);
        $currentUser
            ->expects($this->exactly(2))
            ->method('getUserData')
            ->willReturnMap([
                ['keycloak_sub',      'subject-123'],
                ['twofactor_enabled', 1],
            ]);
        $currentUser->expects($this->once())->method('isTwoFactorLockedOut')->willReturn(false);
        $currentUser->expects($this->once())->method('setAuthSource')->with('keycloak');
        $currentUser->expects($this->once())->method('setTokenData');
        // No session is granted before the second factor has been verified.
        $currentUser->expects($this->never())->method('setLoggedIn');
        $currentUser->expects($this->never())->method('updateSessionId');
        $currentUser->expects($this->never())->method('saveToSession');
        // setSuccess() clears the failure budget, so it must not run before the token step.
        $currentUser->expects($this->never())->method('setSuccess');

        $resolverUser = $this->createLinkedResolverUser();
        $controllerSession = $this->createStartedSession();
        $controller = $this->createController(
            $this->createSuccessfulProviderResponses(
                $idToken,
                '{"sub":"subject-123","preferred_username":"john","email":"john@example.com","name":"John Doe"}',
            ),
            $oidcSession,
            static fn(): CurrentUser => $currentUser,
            static fn(): User => $resolverUser,
        );
        $controller->setContainer($this->createControllerContainer($controllerSession, $currentUser));

        $response = $controller->callback(new Request([
            'code' => 'test-code',
            'state' => 'state-123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(
            $this->configuration->getDefaultUrl() . 'token?user-id=55',
            $response->headers->get('Location'),
        );
        // The 2FA step is bound to the account the Keycloak subject resolved to.
        $this->assertSame(55, $controllerSession->get('2fa_pending_user_id'));
        // Single sign-on has no remember-me option.
        $this->assertFalse($controllerSession->get('2fa_pending_remember_me'));
    }

    public function testCallbackRefusesLoginWhenSecondFactorIsLockedOut(): void
    {
        $idToken = $this->signToken([
            'iss' => 'https://sso.example.test/realms/phpmyfaq',
            'sub' => 'subject-123',
            'aud' => ['phpmyfaq'],
            'azp' => 'phpmyfaq',
            'nonce' => 'nonce-456',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $oidcSession = new OidcSession($this->createStartedSession(), 'keycloak');
        $oidcSession->setAuthorizationState('state-123', 'nonce-456', 'verifier-789');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('getUserId')->willReturn(55);
        $currentUser->expects($this->once())->method('getUserByLogin')->with('linked-user')->willReturn(true);
        $currentUser
            ->expects($this->exactly(2))
            ->method('getUserData')
            ->willReturnMap([
                ['keycloak_sub',      'subject-123'],
                ['twofactor_enabled', 1],
            ]);
        $currentUser->expects($this->once())->method('isTwoFactorLockedOut')->willReturn(true);
        $currentUser->expects($this->never())->method('setLoggedIn');
        $currentUser->expects($this->never())->method('saveToSession');
        $currentUser->expects($this->never())->method('setSuccess');

        $resolverUser = $this->createLinkedResolverUser();
        $controllerSession = $this->createStartedSession();
        $controller = $this->createController(
            $this->createSuccessfulProviderResponses(
                $idToken,
                '{"sub":"subject-123","preferred_username":"john","email":"john@example.com","name":"John Doe"}',
            ),
            $oidcSession,
            static fn(): CurrentUser => $currentUser,
            static fn(): User => $resolverUser,
        );
        $controller->setContainer($this->createControllerContainer($controllerSession, $currentUser));

        $response = $controller->callback(new Request([
            'code' => 'test-code',
            'state' => 'state-123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertNull($controllerSession->get('2fa_pending_user_id'));
    }

    public function testCallbackReturnsFailureWhenStoredKeycloakSubjectDoesNotMatch(): void
    {
        $idToken = $this->signToken([
            'iss' => 'https://sso.example.test/realms/phpmyfaq',
            'sub' => 'subject-123',
            'aud' => ['phpmyfaq'],
            'azp' => 'phpmyfaq',
            'nonce' => 'nonce-456',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setAuthorizationState('state-123', 'nonce-456', 'verifier-789');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->expects($this->once())->method('getUserByLogin')->with('john')->willReturn(true);
        $currentUser
            ->expects($this->once())
            ->method('getUserData')
            ->with('keycloak_sub')
            ->willReturn('different-subject');
        $this->expectNoLogin($currentUser);

        $authUser = $this->createMock(User::class);
        $authUser->expects($this->once())->method('getUserIdByKeycloakSub')->with('subject-123')->willReturn(55);
        $authUser->expects($this->once())->method('getUserById')->with(55)->willReturn(true);
        $authUser->expects($this->once())->method('getLogin')->willReturn('john');
        $authUser->expects($this->once())->method('getUserByLogin')->with('john', false)->willReturn(true);
        $authUser->expects($this->once())->method('getUserData')->with('keycloak_sub')->willReturn('subject-123');

        $controller = $this->createController(
            $this->createSuccessfulProviderResponses(
                $idToken,
                '{"sub":"subject-123","preferred_username":"john","email":"john@example.com","name":"John Doe"}',
            ),
            $oidcSession,
            static fn(): CurrentUser => $currentUser,
            static fn(): User => $authUser,
        );

        $response = $controller->callback(new Request([
            'code' => 'test-code',
            'state' => 'state-123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertSame('', $oidcSession->getAuthorizationState()['state']);
        $this->assertSame('', $oidcSession->getIdToken());
    }

    public function testCallbackRejectsUnlinkedLocalAccountMatchedByPreferredUsername(): void
    {
        $idToken = $this->signToken([
            'iss' => 'https://sso.example.test/realms/phpmyfaq',
            'sub' => 'attacker-subject',
            'aud' => ['phpmyfaq'],
            'azp' => 'phpmyfaq',
            'nonce' => 'nonce-456',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setAuthorizationState('state-123', 'nonce-456', 'verifier-789');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->expects($this->never())->method('getUserByLogin');
        $this->expectNoLogin($currentUser);

        $authUser = $this->createMock(User::class);
        $authUser->expects($this->once())->method('getUserIdByKeycloakSub')->with('attacker-subject')->willReturn(0);
        $authUser->expects($this->never())->method('getUserIdByEmail');
        $authUser->expects($this->once())->method('getUserByLogin')->with('admin', false)->willReturn(true);
        $authUser->expects($this->never())->method('createUser');
        $authUser->expects($this->never())->method('setUserData');

        $controller = $this->createController(
            $this->createSuccessfulProviderResponses(
                $idToken,
                '{"sub":"attacker-subject","preferred_username":"admin","email":"attacker@example.com","name":"Attacker"}',
            ),
            $oidcSession,
            static fn(): CurrentUser => $currentUser,
            static fn(): User => $authUser,
        );

        $response = $controller->callback(new Request([
            'code' => 'test-code',
            'state' => 'state-123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertSame('', $oidcSession->getAuthorizationState()['state']);
        $this->assertSame('', $oidcSession->getIdToken());
    }

    public function testCallbackRejectsUnlinkedLocalAccountMatchedByEmail(): void
    {
        $idToken = $this->signToken([
            'iss' => 'https://sso.example.test/realms/phpmyfaq',
            'sub' => 'attacker-subject',
            'aud' => ['phpmyfaq'],
            'azp' => 'phpmyfaq',
            'nonce' => 'nonce-456',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setAuthorizationState('state-123', 'nonce-456', 'verifier-789');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->expects($this->never())->method('getUserByLogin');
        $this->expectNoLogin($currentUser);

        $authUser = $this->createMock(User::class);
        $authUser->expects($this->once())->method('getUserIdByKeycloakSub')->with('attacker-subject')->willReturn(0);
        $authUser->expects($this->once())->method('getUserByLogin')->with('attacker', false)->willReturn(false);
        $authUser->expects($this->once())->method('getUserIdByEmail')->with('admin@example.com')->willReturn(1);
        $authUser->expects($this->never())->method('getUserById');
        $authUser->expects($this->never())->method('createUser');
        $authUser->expects($this->never())->method('setUserData');

        $controller = $this->createController(
            $this->createSuccessfulProviderResponses(
                $idToken,
                '{"sub":"attacker-subject","preferred_username":"attacker","email":"admin@example.com","name":"Attacker"}',
            ),
            $oidcSession,
            static fn(): CurrentUser => $currentUser,
            static fn(): User => $authUser,
        );

        $response = $controller->callback(new Request([
            'code' => 'test-code',
            'state' => 'state-123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertSame('', $oidcSession->getAuthorizationState()['state']);
        $this->assertSame('', $oidcSession->getIdToken());
    }

    public function testCallbackReturnsFailureWhenIdTokenSubjectDoesNotMatchUserInfoSubject(): void
    {
        $idToken = $this->signToken([
            'iss' => 'https://sso.example.test/realms/phpmyfaq',
            'sub' => 'id-token-subject',
            'aud' => ['phpmyfaq'],
            'azp' => 'phpmyfaq',
            'nonce' => 'nonce-456',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setAuthorizationState('state-123', 'nonce-456', 'verifier-789');

        $controller = $this->createController([
            new MockResponse(
                '{"issuer":"https://sso.example.test/realms/phpmyfaq","authorization_endpoint":"https://sso.example.test/auth","token_endpoint":"https://sso.example.test/token","userinfo_endpoint":"https://sso.example.test/userinfo","jwks_uri":"https://sso.example.test/jwks","end_session_endpoint":"https://sso.example.test/logout"}',
            ),
            new MockResponse('{"access_token":"access","refresh_token":"refresh","id_token":"' . $idToken . '"}'),
            new MockResponse(json_encode(['keys' => [$this->jwk]], JSON_THROW_ON_ERROR)),
            new MockResponse(
                '{"sub":"userinfo-subject","preferred_username":"john","email":"john@example.com","name":"John Doe"}',
            ),
        ], $oidcSession);

        $response = $controller->callback(new Request([
            'code' => 'test-code',
            'state' => 'state-123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertSame('', $oidcSession->getAuthorizationState()['state']);
    }

    public function testCallbackReturnsFailureWhenIdTokenIssuerDoesNotMatch(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setAuthorizationState('state-123', 'nonce-456', 'verifier-789');

        $controller = $this->createController([
            new MockResponse(
                '{"issuer":"https://sso.example.test/realms/phpmyfaq","authorization_endpoint":"https://sso.example.test/auth","token_endpoint":"https://sso.example.test/token","userinfo_endpoint":"https://sso.example.test/userinfo","jwks_uri":"https://sso.example.test/jwks","end_session_endpoint":"https://sso.example.test/logout"}',
            ),
            new MockResponse(
                '{"access_token":"access","refresh_token":"refresh","id_token":"'
                . $this->signToken([
                    'iss' => 'https://issuer.invalid/realms/phpmyfaq',
                    'aud' => ['phpmyfaq'],
                    'azp' => 'phpmyfaq',
                    'nonce' => 'nonce-456',
                    'exp' => time() + 300,
                ])
                . '"}',
            ),
            new MockResponse(json_encode(['keys' => [$this->jwk]], JSON_THROW_ON_ERROR)),
        ], $oidcSession);

        $response = $controller->callback(new Request([
            'code' => 'test-code',
            'state' => 'state-123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertSame('', $oidcSession->getAuthorizationState()['state']);
    }

    public function testCallbackReturnsFailureWhenIdTokenAudienceDoesNotMatch(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setAuthorizationState('state-123', 'nonce-456', 'verifier-789');

        $controller = $this->createController([
            new MockResponse(
                '{"issuer":"https://sso.example.test/realms/phpmyfaq","authorization_endpoint":"https://sso.example.test/auth","token_endpoint":"https://sso.example.test/token","userinfo_endpoint":"https://sso.example.test/userinfo","jwks_uri":"https://sso.example.test/jwks","end_session_endpoint":"https://sso.example.test/logout"}',
            ),
            new MockResponse(
                '{"access_token":"access","refresh_token":"refresh","id_token":"'
                . $this->signToken([
                    'iss' => 'https://sso.example.test/realms/phpmyfaq',
                    'aud' => ['different-client'],
                    'azp' => 'different-client',
                    'nonce' => 'nonce-456',
                    'exp' => time() + 300,
                ])
                . '"}',
            ),
            new MockResponse(json_encode(['keys' => [$this->jwk]], JSON_THROW_ON_ERROR)),
        ], $oidcSession);

        $response = $controller->callback(new Request([
            'code' => 'test-code',
            'state' => 'state-123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertSame('', $oidcSession->getAuthorizationState()['state']);
    }

    public function testCallbackReturnsFailureWhenIdTokenNonceDoesNotMatch(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setAuthorizationState('state-123', 'nonce-456', 'verifier-789');

        $controller = $this->createController([
            new MockResponse(
                '{"issuer":"https://sso.example.test/realms/phpmyfaq","authorization_endpoint":"https://sso.example.test/auth","token_endpoint":"https://sso.example.test/token","userinfo_endpoint":"https://sso.example.test/userinfo","jwks_uri":"https://sso.example.test/jwks","end_session_endpoint":"https://sso.example.test/logout"}',
            ),
            new MockResponse(
                '{"access_token":"access","refresh_token":"refresh","id_token":"'
                . $this->signToken([
                    'iss' => 'https://sso.example.test/realms/phpmyfaq',
                    'aud' => ['phpmyfaq'],
                    'azp' => 'phpmyfaq',
                    'nonce' => 'unexpected-nonce',
                    'exp' => time() + 300,
                ])
                . '"}',
            ),
            new MockResponse(json_encode(['keys' => [$this->jwk]], JSON_THROW_ON_ERROR)),
        ], $oidcSession);

        $response = $controller->callback(new Request([
            'code' => 'test-code',
            'state' => 'state-123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertSame('', $oidcSession->getAuthorizationState()['state']);
    }

    public function testCallbackReturnsFailureWhenIdTokenAuthorizedPartyDoesNotMatch(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setAuthorizationState('state-123', 'nonce-456', 'verifier-789');

        $controller = $this->createController([
            new MockResponse(
                '{"issuer":"https://sso.example.test/realms/phpmyfaq","authorization_endpoint":"https://sso.example.test/auth","token_endpoint":"https://sso.example.test/token","userinfo_endpoint":"https://sso.example.test/userinfo","jwks_uri":"https://sso.example.test/jwks","end_session_endpoint":"https://sso.example.test/logout"}',
            ),
            new MockResponse(
                '{"access_token":"access","refresh_token":"refresh","id_token":"'
                . $this->signToken([
                    'iss' => 'https://sso.example.test/realms/phpmyfaq',
                    'aud' => ['phpmyfaq', 'account'],
                    'azp' => 'different-client',
                    'nonce' => 'nonce-456',
                    'exp' => time() + 300,
                ])
                . '"}',
            ),
            new MockResponse(json_encode(['keys' => [$this->jwk]], JSON_THROW_ON_ERROR)),
        ], $oidcSession);

        $response = $controller->callback(new Request([
            'code' => 'test-code',
            'state' => 'state-123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertSame('', $oidcSession->getAuthorizationState()['state']);
    }

    public function testCallbackReturnsFailureWhenIdTokenAuthorizedPartyIsMissingForMultipleAudiences(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setAuthorizationState('state-123', 'nonce-456', 'verifier-789');

        $controller = $this->createController([
            new MockResponse(
                '{"issuer":"https://sso.example.test/realms/phpmyfaq","authorization_endpoint":"https://sso.example.test/auth","token_endpoint":"https://sso.example.test/token","userinfo_endpoint":"https://sso.example.test/userinfo","jwks_uri":"https://sso.example.test/jwks","end_session_endpoint":"https://sso.example.test/logout"}',
            ),
            new MockResponse(
                '{"access_token":"access","refresh_token":"refresh","id_token":"'
                . $this->signToken([
                    'iss' => 'https://sso.example.test/realms/phpmyfaq',
                    'aud' => ['phpmyfaq', 'account'],
                    'nonce' => 'nonce-456',
                    'exp' => time() + 300,
                ])
                . '"}',
            ),
            new MockResponse(json_encode(['keys' => [$this->jwk]], JSON_THROW_ON_ERROR)),
        ], $oidcSession);

        $response = $controller->callback(new Request([
            'code' => 'test-code',
            'state' => 'state-123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertSame('', $oidcSession->getAuthorizationState()['state']);
    }

    public function testCallbackReturnsDefaultRedirectWhenStateDoesNotMatch(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setAuthorizationState('expected-state', 'nonce-456', 'verifier-789');

        $controller = $this->createController([], $oidcSession);
        $response = $controller->callback(new Request([
            'code' => 'test-code',
            'state' => 'different-state',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertSame('', $oidcSession->getAuthorizationState()['state']);
    }

    /**
     * @param list<MockResponse> $responses
     */
    /**
     * A Keycloak on another site sends the browser back without the SameSite=Strict session
     * cookie; the state then comes from the lax fallback cookie set by authorize().
     */
    public function testCallbackReadsTheStateFromTheFallbackCookieWhenTheSessionWasNotSent(): void
    {
        $discoveryDocument = '{"issuer":"https://sso.example.test/realms/phpmyfaq","authorization_endpoint":"https://sso.example.test/auth","token_endpoint":"https://sso.example.test/token","userinfo_endpoint":"https://sso.example.test/userinfo","jwks_uri":"https://sso.example.test/jwks","end_session_endpoint":"https://sso.example.test/logout"}';
        $authorizeResponse = $this->createController([new MockResponse($discoveryDocument)])->authorize();

        $cookies = $authorizeResponse->headers->getCookies();
        $this->assertCount(1, $cookies);
        $cookie = $cookies[0];
        $this->assertSame('pmf-oidc-keycloak-authorization', $cookie->getName());
        $this->assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());

        parse_str((string) parse_url((string) $authorizeResponse->headers->get('Location'), PHP_URL_QUERY), $query);

        // The state matches, so the code is exchanged with the verifier from the cookie; the ID
        // token carries the nonce of another login and must still be refused.
        $tokenRequestBody = '';
        $idToken = $this->signToken([
            'iss' => 'https://sso.example.test/realms/phpmyfaq',
            'sub' => 'subject-123',
            'aud' => ['phpmyfaq'],
            'azp' => 'phpmyfaq',
            'nonce' => 'nonce-of-another-login',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $currentUser = $this->createMock(CurrentUser::class);
        $this->expectNoLogin($currentUser);

        $controller = $this->createController(
            [
                new MockResponse($discoveryDocument),
                static function (string $method, string $url, array $options) use (&$tokenRequestBody, $idToken) {
                    $tokenRequestBody = (string) ($options['body'] ?? '');

                    return new MockResponse('{"access_token":"access","id_token":"' . $idToken . '"}');
                },
                new MockResponse(json_encode(['keys' => [$this->jwk]], JSON_THROW_ON_ERROR)),
            ],
            new OidcSession($this->createStartedSession(), 'keycloak'),
            static fn(): CurrentUser => $currentUser,
        );

        $response = $controller->callback(new Request(query: [
            'code' => 'test-code',
            'state' => $query['state'],
        ], cookies: [$cookie->getName() => (string) $cookie->getValue()]));

        $carried = json_decode((string) base64_decode(strtr((string) $cookie->getValue(), '-_', '+/')), true);
        parse_str($tokenRequestBody, $tokenRequest);
        $this->assertNotSame('', $carried['verifier']);
        $this->assertSame($carried['verifier'], $tokenRequest['code_verifier'] ?? null);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $cleared = $response->headers->getCookies();
        $this->assertCount(1, $cleared);
        $this->assertTrue($cleared[0]->isCleared());
    }

    public function testCallbackRejectsAStateThatDoesNotMatchTheFallbackCookie(): void
    {
        $discoveryDocument = '{"issuer":"https://sso.example.test/realms/phpmyfaq","authorization_endpoint":"https://sso.example.test/auth","token_endpoint":"https://sso.example.test/token","userinfo_endpoint":"https://sso.example.test/userinfo","jwks_uri":"https://sso.example.test/jwks","end_session_endpoint":"https://sso.example.test/logout"}';
        $cookie = $this
            ->createController([new MockResponse($discoveryDocument)])
            ->authorize()
            ->headers->getCookies()[0];

        $currentUser = $this->createMock(CurrentUser::class);
        $this->expectNoLogin($currentUser);

        $controller = $this->createController(
            [],
            new OidcSession($this->createStartedSession(), 'keycloak'),
            static fn(): CurrentUser => $currentUser,
        );

        $response = $controller->callback(new Request(query: [
            'code' => 'test-code',
            'state' => 'forged-state',
        ], cookies: [$cookie->getName() => (string) $cookie->getValue()]));

        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertTrue($response->headers->getCookies()[0]->isCleared());
    }

    private function expectNoLogin(CurrentUser&MockObject $currentUser): void
    {
        $currentUser->expects($this->never())->method('setUserData');
        $currentUser->expects($this->never())->method('setLoggedIn');
        $currentUser->expects($this->never())->method('setAuthSource');
        $currentUser->expects($this->never())->method('updateSessionId');
        $currentUser->expects($this->never())->method('saveToSession');
        $currentUser->expects($this->never())->method('setTokenData');
        $currentUser->expects($this->never())->method('setSuccess');
    }

    /**
     * @return array<MockResponse>
     */
    private function createSuccessfulProviderResponses(string $idToken, string $userInfo): array
    {
        return [
            new MockResponse(
                '{"issuer":"https://sso.example.test/realms/phpmyfaq","authorization_endpoint":"https://sso.example.test/auth","token_endpoint":"https://sso.example.test/token","userinfo_endpoint":"https://sso.example.test/userinfo","jwks_uri":"https://sso.example.test/jwks","end_session_endpoint":"https://sso.example.test/logout"}',
            ),
            new MockResponse('{"access_token":"access","refresh_token":"refresh","id_token":"' . $idToken . '"}'),
            new MockResponse(json_encode(['keys' => [$this->jwk]], JSON_THROW_ON_ERROR)),
            new MockResponse($userInfo),
        ];
    }

    private function createStartedSession(): Session
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();

        return $session;
    }

    /**
     * Resolves login "linked-user" from the stored Keycloak subject "subject-123".
     */
    private function createLinkedResolverUser(): User&MockObject
    {
        $resolverUser = $this->createMock(User::class);
        $resolverUser->expects($this->once())->method('getUserIdByKeycloakSub')->with('subject-123')->willReturn(55);
        $resolverUser->expects($this->once())->method('getUserById')->with(55)->willReturn(true);
        $resolverUser->expects($this->once())->method('getLogin')->willReturn('linked-user');
        // AuthKeycloak::isValidLogin()/checkCredentials() re-resolve the account and its subject.
        $resolverUser->expects($this->once())->method('getUserByLogin')->with('linked-user', false)->willReturn(true);
        $resolverUser->expects($this->once())->method('getUserData')->with('keycloak_sub')->willReturn('subject-123');

        return $resolverUser;
    }

    private function createControllerContainer(Session $session, CurrentUser $currentUser): ContainerInterface
    {
        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(fn(string $id): mixed => match ($id) {
                'phpmyfaq.configuration' => $this->configuration,
                'phpmyfaq.user.current_user' => $currentUser,
                'session' => $session,
                'phpmyfaq.system' => new System(),
                'phpmyfaq.seo' => new Seo($this->configuration),
                default => null,
            });

        return $container;
    }

    private function createController(
        array $responses = [],
        ?OidcSession $oidcSession = null,
        ?\Closure $currentUserFactory = null,
        ?\Closure $userFactory = null,
    ): KeycloakAuthenticationController {
        $httpClient = new MockHttpClient($responses);
        $session = new Session(new MockArraySessionStorage());
        $session->start();

        $controller = new KeycloakAuthenticationController(
            new KeycloakProviderConfigFactory($this->configuration),
            new OidcDiscoveryService($httpClient),
            new OidcPkceGenerator(),
            $oidcSession ?? new OidcSession($session, 'keycloak'),
            new OidcClient($httpClient),
            new OidcIdTokenValidator($httpClient),
        );

        $controller->setCurrentUserFactory($currentUserFactory);
        $controller->setUserFactory($userFactory);

        return $controller;
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function signToken(array $claims): string
    {
        $header = [
            'alg' => 'RS256',
            'typ' => 'JWT',
            'kid' => 'test-key',
        ];

        $encodedHeader = $this->base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR));
        $encodedPayload = $this->base64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR));
        $signingInput = $encodedHeader . '.' . $encodedPayload;

        $signature = '';
        openssl_sign($signingInput, $signature, $this->privateKey, OPENSSL_ALGO_SHA256);

        return $signingInput . '.' . $this->base64UrlEncode($signature);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * The configuration instance is private to this test, so the override needs no restore.
     */
    private function disableProvider(): void
    {
        $property = new \ReflectionProperty(Configuration::class, 'config');
        /** @var array<string, mixed> $config */
        $config = $property->getValue($this->configuration);
        $config['keycloak.enable'] = 'false';
        $property->setValue($this->configuration, $config);
    }

    public function testAuthorizeRedirectsHomeWhenTheProviderIsDisabled(): void
    {
        $this->disableProvider();
        $controller = $this->createController([
            new MockResponse('', ['http_code' => 500]),
        ]);

        $response = $controller->authorize();

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
    }

    public function testAuthorizeRedirectsHomeWhenDiscoveryFails(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $controller = $this->createController([new MockResponse('unavailable', ['http_code' => 503])], $oidcSession);

        $response = $controller->authorize();

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertNull(
            $session->get('pmf-oidc-keycloak-state'),
            'No authorization state is stored when discovery fails.',
        );
    }

    public function testLogoutClearsTheLocalSessionWhenDiscoveryFails(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setIdToken('session-id-token');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->expects($this->atLeastOnce())->method('deleteFromSession');

        $controller = $this->createController(
            [new MockResponse('unavailable', ['http_code' => 503])],
            $oidcSession,
            static fn(): CurrentUser => $currentUser,
        );

        $response = $controller->logout();

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertSame('', $oidcSession->getIdToken());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableJwtProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'not json' => ['not json'];
        yield 'scalar json' => ['"just-a-string"'];
        yield 'no id token' => ['{"userinfo":{"sub":"123"}}'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableJwtProvider')]
    public function testLogoutWithoutAUsableIdTokenStillEndsTheProviderSession(string $jwt): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->expects($this->once())->method('getUserData')->with('jwt')->willReturn($jwt);
        $currentUser->expects($this->once())->method('deleteFromSession');

        $controller = $this->createController(
            [
                new MockResponse(
                    '{"issuer":"https://sso.example.test/realms/phpmyfaq","authorization_endpoint":"https://sso.example.test/auth","token_endpoint":"https://sso.example.test/token","userinfo_endpoint":"https://sso.example.test/userinfo","jwks_uri":"https://sso.example.test/jwks","end_session_endpoint":"https://sso.example.test/logout"}',
                ),
            ],
            $oidcSession,
            static fn(): CurrentUser => $currentUser,
        );

        $response = $controller->logout();

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://sso.example.test/logout?client_id=phpmyfaq', $location);
        $this->assertStringNotContainsString('id_token_hint', $location);
    }

    public function testCallbackRefusesToProvisionAnIdentityWithoutUsernameAndEmail(): void
    {
        $idToken = $this->signToken([
            'iss' => 'https://sso.example.test/realms/phpmyfaq',
            'sub' => '123',
            'aud' => ['phpmyfaq'],
            'azp' => 'phpmyfaq',
            'nonce' => 'nonce-456',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setAuthorizationState('state-123', 'nonce-456', 'verifier-789');

        $currentUser = $this->createMock(CurrentUser::class);
        $this->expectNoLogin($currentUser);

        $authUser = $this->createMock(User::class);
        $authUser->expects($this->once())->method('getUserIdByKeycloakSub')->with('123')->willReturn(0);
        $authUser->expects($this->never())->method('createUser');

        $controller = $this->createController(
            [
                new MockResponse(
                    '{"issuer":"https://sso.example.test/realms/phpmyfaq","authorization_endpoint":"https://sso.example.test/auth","token_endpoint":"https://sso.example.test/token","userinfo_endpoint":"https://sso.example.test/userinfo","jwks_uri":"https://sso.example.test/jwks","end_session_endpoint":"https://sso.example.test/logout"}',
                ),
                new MockResponse('{"access_token":"access","refresh_token":"refresh","id_token":"' . $idToken . '"}'),
                new MockResponse(json_encode(['keys' => [$this->jwk]], JSON_THROW_ON_ERROR)),
                new MockResponse('{"sub":"123","name":"Nameless Subject"}'),
            ],
            $oidcSession,
            static fn(): CurrentUser => $currentUser,
            static fn(): User => $authUser,
        );

        $response = $controller->callback(new Request(['code' => 'test-code', 'state' => 'state-123']));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertSame('', $oidcSession->getAuthorizationState()['state']);
    }

    public function testCallbackRedirectsHomeWhenTheProviderIsDisabled(): void
    {
        $this->disableProvider();

        $response = $this->createController()->callback(new Request(['code' => 'x', 'state' => 'y']));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
    }

    /**
     * The linked account is resolved by its stored subject, but the credential check re-reads
     * the subject and finds a different one. A blank login is masked as "<empty>" in the log.
     */
    public function testCallbackRefusesLoginWhenTheCredentialCheckFindsAnUnlinkedAccount(): void
    {
        $idToken = $this->signToken([
            'iss' => 'https://sso.example.test/realms/phpmyfaq',
            'sub' => 'subject-123',
            'aud' => ['phpmyfaq'],
            'azp' => 'phpmyfaq',
            'nonce' => 'nonce-456',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setAuthorizationState('state-123', 'nonce-456', 'verifier-789');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->expects($this->never())->method('getUserByLogin');
        $this->expectNoLogin($currentUser);

        $authUser = $this->createMock(User::class);
        $authUser->expects($this->once())->method('getUserIdByKeycloakSub')->with('subject-123')->willReturn(55);
        $authUser->expects($this->once())->method('getUserById')->with(55)->willReturn(true);
        $authUser->expects($this->once())->method('getLogin')->willReturn(' ');
        $authUser->expects($this->once())->method('getUserByLogin')->with(' ', false)->willReturn(true);
        $authUser->expects($this->once())->method('getUserData')->with('keycloak_sub')->willReturn('different-subject');
        $authUser->expects($this->never())->method('createUser');

        $controller = $this->createController(
            $this->createSuccessfulProviderResponses(
                $idToken,
                '{"sub":"subject-123","preferred_username":"john","email":"john@example.com","name":"John Doe"}',
            ),
            $oidcSession,
            static fn(): CurrentUser => $currentUser,
            static fn(): User => $authUser,
        );

        $response = $controller->callback(new Request(['code' => 'test-code', 'state' => 'state-123']));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertSame('', $oidcSession->getAuthorizationState()['state']);
        $this->assertSame('', $oidcSession->getIdToken());
    }

    public function testCallbackRefusesLoginWhenTheProvisionedUserCannotBeLoaded(): void
    {
        $idToken = $this->signToken([
            'iss' => 'https://sso.example.test/realms/phpmyfaq',
            'sub' => '123',
            'aud' => ['phpmyfaq'],
            'azp' => 'phpmyfaq',
            'nonce' => 'nonce-456',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $oidcSession = new OidcSession($session, 'keycloak');
        $oidcSession->setAuthorizationState('state-123', 'nonce-456', 'verifier-789');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->expects($this->once())->method('getUserByLogin')->with('john')->willReturn(false);
        $this->expectNoLogin($currentUser);

        $authUser = $this->createMock(User::class);
        $authUser->expects($this->once())->method('getUserIdByKeycloakSub')->with('123')->willReturn(0);
        $authUser->expects($this->exactly(2))->method('getUserByLogin')->with('john', false)->willReturn(false);
        $authUser->expects($this->once())->method('getUserIdByEmail')->with('john@example.com')->willReturn(0);
        $authUser->expects($this->once())->method('createUser')->with('john', '', '')->willReturn(true);
        $authUser->expects($this->once())->method('setUserData')->willReturn(true);

        $controller = $this->createController(
            $this->createSuccessfulProviderResponses(
                $idToken,
                '{"sub":"123","preferred_username":"john","email":"john@example.com","name":"John Doe"}',
            ),
            $oidcSession,
            static fn(): CurrentUser => $currentUser,
            static fn(): User => $authUser,
        );

        $response = $controller->callback(new Request(['code' => 'test-code', 'state' => 'state-123']));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
        $this->assertSame('', $oidcSession->getAuthorizationState()['state']);
        $this->assertSame('', $oidcSession->getIdToken());
    }
}
