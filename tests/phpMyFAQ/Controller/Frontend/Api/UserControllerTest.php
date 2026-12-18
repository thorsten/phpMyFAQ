<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend\Api;

use phpMyFAQ\Auth\AuthDatabase;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\EventListener\AccessControlListener;
use phpMyFAQ\Mail;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Session\Token;
use phpMyFAQ\StopWords;
use phpMyFAQ\Strings;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(UserController::class)]
#[UsesClass(AccessControlListener::class)]
#[UsesNamespace('phpMyFAQ')]
class UserControllerTest extends TestCase
{
    use AccessControlTestTrait;
    use TestDatabaseTrait;

    private Configuration $configuration;
    private StopWords $stopWords;
    private Mail $mailer;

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

        $this->configuration = $this->createTestConfiguration();

        $this->stopWords = $this->createStub(StopWords::class);
        $this->mailer = $this->createStub(Mail::class);
    }

    protected function tearDown(): void
    {
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('ucp'), 0, 10)]);
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('export-userdata'), 0, 10)]);
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('request-removal'), 0, 10)]);
        Token::resetInstanceForTests();

        parent::tearDown();
    }

    private function createController(): UserController
    {
        return new UserController($this->stopWords, $this->mailer);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateDataRequiresAuthentication(): void
    {
        $requestData = json_encode([
            'userid' => 1,
            'name' => 'Test User',
            'email' => 'test@example.com',
            'is_visible' => 'on',
            'pmf-csrf-token' => 'test-token',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'updateData', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateDataWithInvalidJsonThrowsException(): void
    {
        $requestData = 'invalid json';

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = $this->createController();

        $this->expectException(\Exception::class);
        $controller->updateData($request);
    }

    /**
     * @throws \Exception
     */
    public function testExportUserDataRequiresAuthentication(): void
    {
        $request = new Request();
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'exportUserData', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testRequestUserRemovalRequiresValidToken(): void
    {
        $requestData = json_encode([
            'userId' => 1,
            'name' => 'Test User',
            'loginname' => 'testuser',
            'email' => 'test@example.com',
            'question' => 'Please remove my account',
            'pmf-csrf-token' => 'test-token',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = $this->createController();

        $this->expectException(\Exception::class);
        $controller->requestUserRemoval($request);
    }

    /**
     * @throws \Exception
     */
    public function testRequestUserRemovalWithInvalidJsonThrowsException(): void
    {
        $requestData = 'invalid json';

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = $this->createController();

        $this->expectException(\Exception::class);
        $controller->requestUserRemoval($request);
    }

    /**
     * @throws \Exception
     */
    public function testRemoveTwofactorConfigThrowsWithoutAContainer(): void
    {
        $requestData = json_encode([
            'csrfToken' => 'test-token',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = $this->createController();

        $this->expectException(\Exception::class);
        $controller->removeTwofactorConfig($request);
    }

    /**
     * @throws \Exception
     */
    public function testRemoveTwofactorConfigWithInvalidJsonThrowsException(): void
    {
        $requestData = 'invalid json';

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = $this->createController();

        $this->expectException(\Exception::class);
        $controller->removeTwofactorConfig($request);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateDataIgnoresPasswordFieldsForOidcUser(): void
    {
        $currentUser = $this->createCurrentUserWithAuthSource('oidc');
        $currentUser
            ->expects(self::once())
            ->method('setUserData')
            ->with([
                'is_visible' => 1,
                'twofactor_enabled' => 0,
            ])
            ->willReturn(true);
        $currentUser->expects(self::never())->method('getAuthContainer');
        $currentUser->expects(self::never())->method('revokePersistentLogins');

        $response = $this->runProfileUpdate($currentUser, [
            'faqpassword' => 'new-secret-password',
            'faqpassword_confirm' => 'new-secret-password',
            'faqpassword_current' => 'whatever',
        ]);

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function externalIdentityAuthSourceProvider(): array
    {
        return [
            'azure' => ['azure'],
            'oidc' => ['oidc'],
        ];
    }

    /**
     * The two-factor secret is only ever enrolled server-side; a profile update must not
     * overwrite (or wipe) it with a value taken from the request.
     *
     * @throws \Exception
     */
    #[DataProvider('externalIdentityAuthSourceProvider')]
    public function testUpdateDataNeverWritesSecretForExternalIdentityUser(string $authSource): void
    {
        $currentUser = $this->createCurrentUserWithAuthSource($authSource);
        $currentUser
            ->expects(self::once())
            ->method('setUserData')
            ->with(self::callback(static fn(array $data): bool => !array_key_exists('secret', $data)))
            ->willReturn(true);

        $response = $this->runProfileUpdate($currentUser, [
            'secret' => 'attacker-secret',
        ]);

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testUpdateDataKeepsLocalProfileHandlingForKeycloakUser(): void
    {
        $currentUser = $this->createCurrentUserWithAuthSource('keycloak');
        $currentUser
            ->expects(self::once())
            ->method('setUserData')
            ->with([
                'display_name' => 'Test User',
                'is_visible' => 1,
                'twofactor_enabled' => 0,
            ])
            ->willReturn(true);

        $response = $this->runProfileUpdate($currentUser, []);

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * An address that fails validation used to be written back as an empty string, which
     * removed the stored address and with it the target of the password reset mail.
     *
     * @throws \Exception
     */
    #[DataProvider('unusableEmailProvider')]
    public function testUpdateDataKeepsTheStoredEmailWhenTheSubmittedOneIsUnusable(mixed $email): void
    {
        $currentUser = $this->createCurrentUserWithAuthSource('local');
        $currentUser
            ->expects(self::once())
            ->method('setUserData')
            ->with(self::callback(static fn(array $data): bool => !array_key_exists('email', $data)))
            ->willReturn(true);

        $response = $this->runProfileUpdate($currentUser, ['email' => $email]);

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unusableEmailProvider(): array
    {
        return [
            'invalid address' => ['not-an-email'],
            'empty address' => [''],
            'no string' => [['a@example.org']],
        ];
    }

    /**
     * A remember-me token is a password-equivalent credential. The self-service password change
     * writes the new password through the auth drivers directly, so it must revoke the tokens
     * itself: a stolen pmf-remember-me cookie must not survive the rotation meant to lock it out.
     *
     * @throws \Exception
     */
    public function testUpdateDataRevokesPersistentLoginsAfterAPasswordChange(): void
    {
        $driver = $this->createMock(AuthDatabase::class);
        $driver
            ->expects(self::atLeastOnce())
            ->method('checkCredentials')
            ->with('jdoe', 'correct-current')
            ->willReturn(true);
        $driver->method('disableReadOnly')->willReturn(false);
        $driver->expects(self::once())->method('update')->with('jdoe', 'NewPass123!')->willReturn(true);

        $currentUser = $this->createCurrentUserWithAuthSource('local');
        $currentUser->method('getLogin')->willReturn('jdoe');
        $currentUser->method('getAuthContainer')->willReturn([$driver]);
        $currentUser->method('setUserData')->willReturn(true);
        $currentUser->expects(self::once())->method('revokePersistentLogins')->willReturn(true);
        $currentUser->expects(self::once())->method('updateSessionId')->willReturn(true);

        $response = $this->runProfileUpdate($currentUser, [
            'faqpassword_current' => 'correct-current',
            'faqpassword' => 'NewPass123!',
            'faqpassword_confirm' => 'NewPass123!',
        ]);

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * The login form verifies the typed password without trimming it, so the control panel has
     * to store and verify exactly what was typed, blanks included. A trimmed copy could never be
     * entered at the login again.
     *
     * @throws \Exception
     */
    public function testUpdateDataKeepsBlanksAroundThePasswords(): void
    {
        $driver = $this->createMock(AuthDatabase::class);
        $driver
            ->expects(self::atLeastOnce())
            ->method('checkCredentials')
            ->with('jdoe', ' current with blanks ')
            ->willReturn(true);
        $driver->method('disableReadOnly')->willReturn(false);
        $driver->expects(self::once())->method('update')->with('jdoe', '  NewPass123!  ')->willReturn(true);

        $currentUser = $this->createCurrentUserWithAuthSource('local');
        $currentUser->method('getLogin')->willReturn('jdoe');
        $currentUser->method('getAuthContainer')->willReturn([$driver]);
        $currentUser->method('setUserData')->willReturn(true);

        $response = $this->runProfileUpdate($currentUser, [
            'faqpassword_current' => ' current with blanks ',
            'faqpassword' => '  NewPass123!  ',
            'faqpassword_confirm' => '  NewPass123!  ',
        ]);

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * The blanks are part of the password, so a confirmation that differs only in them is a typo.
     *
     * @throws \Exception
     */
    public function testUpdateDataRejectsAConfirmationThatDiffersOnlyInBlanks(): void
    {
        $driver = $this->createMock(AuthDatabase::class);
        $driver->expects(self::never())->method('update');

        $currentUser = $this->createCurrentUserWithAuthSource('local');
        $currentUser->method('getLogin')->willReturn('jdoe');
        $currentUser->method('getAuthContainer')->willReturn([$driver]);

        $response = $this->runProfileUpdate($currentUser, [
            'faqpassword_current' => 'correct-current',
            'faqpassword' => 'NewPass123! ',
            'faqpassword_confirm' => 'NewPass123!',
        ]);

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testUpdateDataDoesNotRevokePersistentLoginsWhenThePasswordChangeFails(): void
    {
        $driver = $this->createMock(AuthDatabase::class);
        $driver
            ->expects(self::atLeastOnce())
            ->method('checkCredentials')
            ->with('jdoe', 'correct-current')
            ->willReturn(true);
        $driver->method('disableReadOnly')->willReturn(false);
        $driver->method('update')->willReturn(false);
        $driver->method('getErrors')->willReturn('driver error');

        $currentUser = $this->createCurrentUserWithAuthSource('local');
        $currentUser->method('getLogin')->willReturn('jdoe');
        $currentUser->method('getAuthContainer')->willReturn([$driver]);
        $currentUser->method('setUserData')->willReturn(true);
        $currentUser->expects(self::never())->method('revokePersistentLogins');
        $currentUser->expects(self::never())->method('updateSessionId');

        $response = $this->runProfileUpdate($currentUser, [
            'faqpassword_current' => 'correct-current',
            'faqpassword' => 'NewPass123!',
            'faqpassword_confirm' => 'NewPass123!',
        ]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    private function createCurrentUserWithAuthSource(string $authSource): CurrentUser
    {
        $permission = $this->createStub(PermissionInterface::class);

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn($authSource);
        $currentUser->method('getUserData')->willReturn(0);

        return $currentUser;
    }

    /**
     * @param array<string, string> $extraFields
     * @throws \Exception
     */
    private function runProfileUpdate(
        CurrentUser $currentUser,
        array $extraFields,
    ): \Symfony\Component\HttpFoundation\JsonResponse {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        Token::resetInstanceForTests();
        $token = Token::getInstance($session)->getTokenString('ucp');
        $_COOKIE['pmf-csrf-token-' . substr(md5('ucp'), 0, 10)] = $token;

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(fn(string $id): mixed => match ($id) {
                'phpmyfaq.configuration' => $this->configuration,
                'phpmyfaq.user.current_user' => $currentUser,
                'session' => $session,
                default => null,
            });

        $controller = $this->createController();
        $controller->setContainer($container);

        $payload = json_encode([
            'userid' => 1,
            'name' => 'Test User',
            'is_visible' => 'on',
            'pmf-csrf-token' => $token,
        ] + $extraFields);

        return $controller->updateData(new Request([], [], [], [], [], [], $payload));
    }

    /**
     * @throws \Exception
     */
    public function testExportUserDataRejectsAForeignUserId(): void
    {
        $currentUser = $this->createCurrentUserWithAuthSource('local');
        [$controller, $token] = $this->createAuthenticatedController($currentUser, 'export-userdata');

        $response = $controller->exportUserData(new Request([], ['pmf-csrf-token' => $token, 'userid' => '2']));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(['error' => 'User ID mismatch!'], $this->decodePayload($response));
    }

    /**
     * @throws \Exception
     */
    public function testExportUserDataFailsWhenTheUserDataCannotBeEncoded(): void
    {
        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $this->createStub(PermissionInterface::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserData')->willReturnCallback(static fn(string $field): mixed => $field
            === 'display_name'
                ? "\xB1\x31"
                : '');
        [$controller, $token] = $this->createAuthenticatedController($currentUser, 'export-userdata');

        $response = $controller->exportUserData(new Request([], ['pmf-csrf-token' => $token, 'userid' => '1']));

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame(['error' => 'Failed to encode userdata.'], $this->decodePayload($response));
    }

    /**
     * @throws \Exception
     */
    public function testRequestUserRemovalRejectsAMissingUserId(): void
    {
        $currentUser = $this->createCurrentUserWithAuthSource('local');
        [$controller, $token] = $this->createAuthenticatedController($currentUser, 'request-removal');

        $response = $controller->requestUserRemoval(new Request([], [], [], [], [], [], json_encode([
            'name' => 'Test User',
            'loginname' => 'testuser',
            'email' => 'test@example.com',
            'question' => 'Please remove my account',
            'pmf-csrf-token' => $token,
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(['error' => Translation::get('ad_user_error_loginInvalid')], $this->decodePayload($response));
    }

    /**
     * @return array{UserController, string} the controller and a valid CSRF token for the given page
     * @throws \Exception
     */
    private function createAuthenticatedController(CurrentUser $currentUser, string $tokenPage): array
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        Token::resetInstanceForTests();
        $token = Token::getInstance($session)->getTokenString($tokenPage);
        $_COOKIE['pmf-csrf-token-' . substr(md5($tokenPage), 0, 10)] = $token;

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(fn(string $id): mixed => match ($id) {
                'phpmyfaq.configuration' => $this->configuration,
                'phpmyfaq.user.current_user' => $currentUser,
                'session' => $session,
                default => null,
            });

        $controller = $this->createController();
        $controller->setContainer($container);

        return [$controller, $token];
    }

    /**
     * @return array<string, mixed>
     * @throws \JsonException
     */
    private function decodePayload(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
