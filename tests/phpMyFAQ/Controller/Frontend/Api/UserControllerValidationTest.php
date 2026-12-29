<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend\Api;

use phpMyFAQ\Auth\AuthDatabase;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\EventListener\AccessControlListener;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Mail;
use phpMyFAQ\Session\Token;
use phpMyFAQ\StopWords;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use RobThree\Auth\Algorithm;
use RobThree\Auth\Providers\Qr\EndroidQrCodeProvider;
use RobThree\Auth\TwoFactorAuth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[CoversClass(UserController::class)]
#[UsesClass(AccessControlListener::class)]
#[UsesNamespace('phpMyFAQ')]
final class UserControllerValidationTest extends ApiControllerTestCase
{
    use AccessControlTestTrait;

    private function createController(): UserController
    {
        return new UserController($this->createStub(StopWords::class), $this->createStub(Mail::class));
    }

    private function createValidCsrfToken(
        \Symfony\Component\HttpFoundation\Session\Session $session,
        string $page,
    ): string {
        $csrfToken = Token::getInstance($session)->getTokenString($page);
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5($page), 0, 10))] = $csrfToken;

        return $csrfToken;
    }

    public function testExportUserDataReturnsUnauthorizedForInvalidCsrfToken(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $request = new Request([], [
            'pmf-csrf-token' => 'invalid',
            'userid' => 1,
        ]);

        $response = $controller->exportUserData($request);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertStringContainsString('error', (string) $response->getContent());
    }

    public function testUpdateDataReturnsBadRequestForUserIdMismatchWithValidCsrf(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = Token::getInstance($session)->getTokenString('ucp');
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('ucp'), 0, 10))] = $csrfToken;
        $currentUser = $this->createAuthenticatedUserMock(1);
        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 2,
            'name' => 'Test User',
            'email' => 'test@example.com',
            'is_visible' => 'on',
            'faqpassword' => 'password123',
            'faqpassword_confirm' => 'password123',
            'twofactor_enabled' => 'off',
            'secret' => '',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"error":"User ID mismatch!"}', (string) $response->getContent());
    }

    public function testUpdateDataReturnsUnauthorizedForInvalidCsrf(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(1), $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Test User',
            'email' => 'test@example.com',
            'is_visible' => 'on',
            'faqpassword' => 'password123',
            'faqpassword_confirm' => 'password123',
            'twofactor_enabled' => 'off',
            'secret' => '',
            'pmf-csrf-token' => 'invalid',
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertStringContainsString('error', (string) $response->getContent());
    }

    public function testUpdateDataReturnsConflictWhenPasswordsDoNotMatch(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('local');

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Test User',
            'email' => 'test@example.com',
            'is_visible' => 'on',
            'faqpassword' => 'password123',
            'faqpassword_confirm' => 'different123',
            'twofactor_enabled' => 'off',
            'secret' => '',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_error_passwordsDontMatch'), $payload['error']);
    }

    public function testUpdateDataReturnsConflictWhenPasswordIsTooShortForLocalUser(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('local');

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Test User',
            'email' => 'test@example.com',
            'is_visible' => 'on',
            'faqpassword' => 'short',
            'faqpassword_confirm' => 'short',
            'twofactor_enabled' => 'off',
            'secret' => '',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame(Translation::get('ad_passwd_fail'), $payload['error']);
    }

    public function testUpdateDataRejectsPasswordChangeWithoutCurrentPassword(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        // The auth driver must never be touched: verification fails before any write.
        $authDriver = $this
            ->getMockBuilder(AuthDatabase::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['checkCredentials', 'update'])
            ->getMock();
        $authDriver->expects($this->never())->method('update');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('local');
        $currentUser->method('getLogin')->willReturn('testuser');
        $currentUser->method('getAuthContainer')->willReturn([$authDriver]);
        $currentUser->expects($this->never())->method('setUserData');

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Test User',
            'email' => 'test@example.com',
            'is_visible' => 'on',
            'faqpassword' => 'password123',
            'faqpassword_confirm' => 'password123',
            'twofactor_enabled' => 'off',
            'secret' => '',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('ad_passwd_fail'), $payload['error']);
    }

    public function testUpdateDataRejectsPasswordChangeWithWrongCurrentPassword(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        // A wrong current password makes checkCredentials() throw; the change must be
        // rejected before update() is ever reached.
        $authDriver = $this
            ->getMockBuilder(AuthDatabase::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['checkCredentials', 'update'])
            ->getMock();
        $authDriver
            ->method('checkCredentials')
            ->willThrowException(new \phpMyFAQ\Auth\AuthException('incorrect password'));
        $authDriver->expects($this->never())->method('update');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('local');
        $currentUser->method('getLogin')->willReturn('testuser');
        $currentUser->method('getAuthContainer')->willReturn([$authDriver]);
        $currentUser->expects($this->never())->method('setUserData');

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Test User',
            'email' => 'test@example.com',
            'is_visible' => 'on',
            'faqpassword' => 'password123',
            'faqpassword_confirm' => 'password123',
            'faqpassword_current' => 'wrong-old-password',
            'twofactor_enabled' => 'off',
            'secret' => '',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('ad_passwd_fail'), $payload['error']);
    }

    /**
     * Regression guard for the unthrottled step-up: a hijacked session must not be able to
     * guess the current password without limit, so a locked-out account is rejected before
     * the password is even checked.
     */
    public function testUpdateDataRejectsPasswordChangeWhileStepUpIsLockedOut(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $authDriver = $this
            ->getMockBuilder(AuthDatabase::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['checkCredentials', 'update'])
            ->getMock();
        $authDriver->expects($this->never())->method('checkCredentials');
        $authDriver->expects($this->never())->method('update');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('local');
        $currentUser->method('getLogin')->willReturn('testuser');
        $currentUser->method('getAuthContainer')->willReturn([$authDriver]);
        $currentUser->method('isStepUpLockedOut')->willReturn(true);
        $currentUser->expects($this->never())->method('stepUpFailure');
        $currentUser->expects($this->never())->method('setUserData');

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Test User',
            'email' => 'test@example.com',
            'is_visible' => 'on',
            'faqpassword' => 'password123',
            'faqpassword_confirm' => 'password123',
            'faqpassword_current' => 'oldpass123',
            'twofactor_enabled' => 'off',
            'secret' => '',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
        self::assertSame(Translation::get('msgStepUpLockedOut'), $payload['error']);
    }

    public function testUpdateDataWrongCurrentPasswordConsumesTheFailureBudget(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $authDriver = $this
            ->getMockBuilder(AuthDatabase::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['checkCredentials', 'update'])
            ->getMock();
        $authDriver
            ->method('checkCredentials')
            ->willThrowException(new \phpMyFAQ\Auth\AuthException('incorrect password'));
        $authDriver->expects($this->never())->method('update');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('local');
        $currentUser->method('getLogin')->willReturn('testuser');
        $currentUser->method('getAuthContainer')->willReturn([$authDriver]);
        $currentUser->method('isStepUpLockedOut')->willReturn(false);
        $currentUser->expects($this->once())->method('stepUpFailure');
        $currentUser->expects($this->never())->method('stepUpSuccess');
        $currentUser->expects($this->never())->method('setUserData');

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Test User',
            'email' => 'test@example.com',
            'is_visible' => 'on',
            'faqpassword' => 'password123',
            'faqpassword_confirm' => 'password123',
            'faqpassword_current' => 'wrong-old-password',
            'twofactor_enabled' => 'off',
            'secret' => '',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testUpdateDataCorrectCurrentPasswordClearsTheFailureBudget(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $authDriver = $this
            ->getMockBuilder(AuthDatabase::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'disableReadOnly',
                'update',
                'checkCredentials',
            ])
            ->getMock();
        $authDriver->method('disableReadOnly')->willReturn(false);
        $authDriver->method('update')->willReturn(true);
        $authDriver->expects($this->once())->method('checkCredentials')->with('testuser', 'oldpass123')->willReturn(true);

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('local');
        $currentUser->method('getLogin')->willReturn('testuser');
        $currentUser->method('getAuthContainer')->willReturn([$authDriver]);
        $currentUser->method('setUserData')->willReturn(true);
        $currentUser->method('isStepUpLockedOut')->willReturn(false);
        $currentUser->expects($this->never())->method('stepUpFailure');
        $currentUser->expects($this->once())->method('stepUpSuccess');

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Test User',
            'email' => 'test@example.com',
            'is_visible' => 'on',
            'faqpassword' => 'password123',
            'faqpassword_confirm' => 'password123',
            'faqpassword_current' => 'oldpass123',
            'twofactor_enabled' => 'off',
            'secret' => '',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * The e-mail address is the trust anchor of the anonymous password-reset flow, so
     * repointing it needs the same current-password step-up as a password change. These
     * guard the e-mail-swap account-takeover path (CWE-620): a hijacked session must not
     * be able to move the address and then reset the password through the public flow.
     */
    public function testUpdateDataUnchangedEmailNeedsNoStepUp(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $authDriver = $this
            ->getMockBuilder(AuthDatabase::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['checkCredentials', 'update'])
            ->getMock();
        $authDriver->expects($this->never())->method('checkCredentials');
        $authDriver->expects($this->never())->method('update');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('local');
        $currentUser->method('getLogin')->willReturn('testuser');
        $currentUser->method('getAuthContainer')->willReturn([$authDriver]);
        $currentUser
            ->expects($this->atLeast(2))
            ->method('getUserData')
            ->willReturnMap([['email', 'jane@example.com'], ['twofactor_enabled', 0]]);
        $currentUser->expects($this->never())->method('stepUpFailure');
        $currentUser
            ->expects($this->once())
            ->method('setUserData')
            ->with([
                'display_name' => 'Jane Doe',
                'is_visible' => 1,
                'email' => 'jane@example.com',
                'twofactor_enabled' => 0,
            ])
            ->willReturn(true);

        $this->injectControllerState($controller, $currentUser, $session);

        $response = $controller->updateData($this->createProfileUpdateRequest($csrfToken, 'jane@example.com'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testUpdateDataEmptyEmailNeedsNoStepUp(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $authDriver = $this
            ->getMockBuilder(AuthDatabase::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['checkCredentials', 'update'])
            ->getMock();
        $authDriver->expects($this->never())->method('checkCredentials');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('local');
        $currentUser->method('getLogin')->willReturn('testuser');
        $currentUser->method('getAuthContainer')->willReturn([$authDriver]);
        $currentUser->expects($this->atLeast(1))->method('getUserData')->willReturnMap([['email', 'jane@example.com']]);
        $currentUser->expects($this->never())->method('stepUpFailure');
        $currentUser
            ->expects($this->once())
            ->method('setUserData')
            ->with([
                'display_name' => 'Jane Doe',
                'is_visible' => 1,
                'twofactor_enabled' => 0,
            ])
            ->willReturn(true);

        $this->injectControllerState($controller, $currentUser, $session);

        // An invalid submitted address is not written at all, so the stored one stays; it must
        // not trip the step-up either.
        $response = $controller->updateData($this->createProfileUpdateRequest($csrfToken, 'not-an-email'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testUpdateDataRejectsEmailChangeWithWrongCurrentPassword(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $authDriver = $this
            ->getMockBuilder(AuthDatabase::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['checkCredentials', 'update'])
            ->getMock();
        $authDriver
            ->method('checkCredentials')
            ->willThrowException(new \phpMyFAQ\Auth\AuthException('incorrect password'));
        $authDriver->expects($this->never())->method('update');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('local');
        $currentUser->method('getLogin')->willReturn('testuser');
        $currentUser->method('getAuthContainer')->willReturn([$authDriver]);
        $currentUser->expects($this->atLeast(1))->method('getUserData')->willReturnMap([['email', 'jane@example.com']]);
        $currentUser->method('isStepUpLockedOut')->willReturn(false);
        $currentUser->expects($this->once())->method('stepUpFailure');
        // The new address must never be written when the step-up fails.
        $currentUser->expects($this->never())->method('setUserData');

        $this->injectControllerState($controller, $currentUser, $session);

        $response = $controller->updateData(
            $this->createProfileUpdateRequest($csrfToken, 'attacker@evil.example', 'wrong-password'),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('ad_passwd_fail'), $payload['error']);
    }

    public function testUpdateDataAllowsEmailChangeWithCorrectCurrentPassword(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $authDriver = $this
            ->getMockBuilder(AuthDatabase::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['checkCredentials', 'update'])
            ->getMock();
        $authDriver
            ->expects($this->once())
            ->method('checkCredentials')
            ->with('testuser', 'correct-password')
            ->willReturn(true);
        // No password change was requested, so the driver must not rotate the password.
        $authDriver->expects($this->never())->method('update');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('local');
        $currentUser->method('getLogin')->willReturn('testuser');
        $currentUser->method('getAuthContainer')->willReturn([$authDriver]);
        $currentUser
            ->expects($this->atLeast(2))
            ->method('getUserData')
            ->willReturnMap([['email', 'jane@example.com'], ['twofactor_enabled', 0]]);
        $currentUser->method('isStepUpLockedOut')->willReturn(false);
        $currentUser->expects($this->once())->method('stepUpSuccess');
        $currentUser
            ->expects($this->once())
            ->method('setUserData')
            ->with([
                'display_name' => 'Jane Doe',
                'is_visible' => 1,
                'email' => 'jane@new.example',
                'twofactor_enabled' => 0,
            ])
            ->willReturn(true);

        $this->injectControllerState($controller, $currentUser, $session);

        $response = $controller->updateData(
            $this->createProfileUpdateRequest($csrfToken, 'jane@new.example', 'correct-password'),
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testUpdateDataRejectsEmailChangeWhileStepUpIsLockedOut(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $authDriver = $this
            ->getMockBuilder(AuthDatabase::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['checkCredentials', 'update'])
            ->getMock();
        $authDriver->expects($this->never())->method('checkCredentials');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('local');
        $currentUser->method('getLogin')->willReturn('testuser');
        $currentUser->method('getAuthContainer')->willReturn([$authDriver]);
        $currentUser->expects($this->atLeast(1))->method('getUserData')->willReturnMap([['email', 'jane@example.com']]);
        $currentUser->method('isStepUpLockedOut')->willReturn(true);
        $currentUser->expects($this->never())->method('stepUpFailure');
        $currentUser->expects($this->never())->method('setUserData');

        $this->injectControllerState($controller, $currentUser, $session);

        $response = $controller->updateData(
            $this->createProfileUpdateRequest($csrfToken, 'attacker@evil.example', 'correct-password'),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
        self::assertSame(Translation::get('msgStepUpLockedOut'), $payload['error']);
    }

    /**
     * A profile save that changes no password, so only the e-mail step-up can fire.
     */
    private function createProfileUpdateRequest(
        string $csrfToken,
        string $email,
        string $currentPassword = '',
    ): Request {
        return new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Jane Doe',
            'email' => $email,
            'is_visible' => 'on',
            'faqpassword' => '',
            'faqpassword_confirm' => '',
            'faqpassword_current' => $currentPassword,
            'twofactor_enabled' => 'off',
            'secret' => '',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));
    }

    public function testUpdateDataReturnsSuccessForLocalUserWhenProfileAndAuthUpdateSucceed(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $authDriver = $this
            ->getMockBuilder(AuthDatabase::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'disableReadOnly',
                'update',
                'checkCredentials',
            ])
            ->getMock();
        $authDriver->expects($this->once())->method('disableReadOnly')->willReturn(false);
        $authDriver->expects($this->once())->method('update')->with('testuser', 'password123')->willReturn(true);
        $authDriver->expects($this->once())->method('checkCredentials')->with('testuser', 'oldpass123')->willReturn(true);

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('local');
        $currentUser
            ->expects($this->once())
            ->method('setUserData')
            ->with([
                'display_name' => 'Test User',
                'is_visible' => 1,
                'email' => 'test@example.com',
                'twofactor_enabled' => 0,
            ])
            ->willReturn(true);
        $currentUser->method('getAuthContainer')->willReturn([$authDriver]);
        $currentUser->method('getLogin')->willReturn('testuser');

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Test User',
            'email' => 'test@example.com',
            'is_visible' => 'on',
            'faqpassword' => 'password123',
            'faqpassword_confirm' => 'password123',
            'faqpassword_current' => 'oldpass123',
            'twofactor_enabled' => 'off',
            'secret' => '',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedsuc'), $payload['success']);
    }

    public function testUpdateDataReturnsBadRequestWhenAuthDriverUpdateFails(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $authDriver = $this
            ->getMockBuilder(AuthDatabase::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'disableReadOnly',
                'update',
                'getErrors',
                'checkCredentials',
            ])
            ->getMock();
        $authDriver->expects($this->once())->method('disableReadOnly')->willReturn(false);
        $authDriver->expects($this->once())->method('update')->with('testuser', 'password123')->willReturn(false);
        $authDriver->expects($this->once())->method('getErrors')->willReturn('Driver failed');
        $authDriver->expects($this->once())->method('checkCredentials')->with('testuser', 'oldpass123')->willReturn(true);

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('local');
        $currentUser->expects($this->once())->method('setUserData')->willReturn(true);
        $currentUser->method('getAuthContainer')->willReturn([$authDriver]);
        $currentUser->method('getLogin')->willReturn('testuser');

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Test User',
            'email' => 'test@example.com',
            'is_visible' => 'on',
            'faqpassword' => 'password123',
            'faqpassword_confirm' => 'password123',
            'faqpassword_current' => 'oldpass123',
            'twofactor_enabled' => 'off',
            'secret' => '',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Driver failed', $payload['error']);
    }

    public function testUpdateDataReturnsSuccessForAzureUser(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('azure');
        $currentUser
            ->expects($this->once())
            ->method('setUserData')
            ->with([
                'is_visible' => 1,
                'twofactor_enabled' => 1,
            ])
            ->willReturn(true);

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Azure User',
            'email' => 'azure@example.com',
            'is_visible' => 'on',
            'faqpassword' => '',
            'faqpassword_confirm' => '',
            'twofactor_enabled' => 'on',
            'secret' => 'azure-secret',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedsuc'), $payload['success']);
    }

    public function testUpdateDataReturnsBadRequestWhenAzureProfileSaveFails(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('azure');
        $currentUser->expects($this->once())->method('setUserData')->willReturn(false);

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Azure User',
            'email' => 'azure@example.com',
            'is_visible' => 'on',
            'faqpassword' => '',
            'faqpassword_confirm' => '',
            'twofactor_enabled' => 'on',
            'secret' => 'azure-secret',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedfail'), $payload['error']);
    }

    public function testUpdateDataReturnsSuccessForWebAuthnUserWithoutPasswordLengthCheck(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('webauthn');
        $currentUser
            ->expects($this->once())
            ->method('setUserData')
            ->with([
                'display_name' => 'Passkey User',
                'is_visible' => 1,
            ])
            ->willReturn(true);
        $currentUser->method('getAuthContainer')->willReturn([]);

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Passkey User',
            'email' => 'passkey@example.com',
            'is_visible' => 'on',
            'faqpassword' => 'short',
            'faqpassword_confirm' => 'short',
            'twofactor_enabled' => 'off',
            'secret' => '',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedsuc'), $payload['success']);
    }

    public function testUpdateDataReturnsBadRequestForWebAuthnUserWhenProfileSaveFails(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('webauthn');
        $currentUser
            ->expects($this->once())
            ->method('setUserData')
            ->with([
                'display_name' => 'Passkey User',
                'is_visible' => 1,
            ])
            ->willReturn(false);
        $currentUser->method('getAuthContainer')->willReturn([]);

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Passkey User',
            'email' => 'passkey@example.com',
            'is_visible' => 'on',
            'faqpassword' => 'short',
            'faqpassword_confirm' => 'short',
            'twofactor_enabled' => 'off',
            'secret' => '',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedfail'), $payload['error']);
    }

    public function testExportUserDataReturnsZipArchiveForAuthenticatedUser(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped('ZIP extension not available.');
        }

        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'export-userdata');

        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'userid' => 1,
        ]);

        $response = $controller->exportUserData($request);

        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame('application/zip', $response->headers->get('Content-Type'));
        self::assertStringContainsString('attachment;', (string) $response->headers->get('Content-Disposition'));

        // The archive is only removed once the response has been sent, which never happens here.
        unlink($response->getFile()->getPathname());
    }

    /**
     * Regression test: the GDPR self-service export is a user-facing download that ends up
     * in browsers, download folders and backups. It must never contain credential material —
     * exporting the live TOTP seed would let anyone holding the archive generate valid
     * one-time codes and defeat the account's second factor (CWE-200).
     */
    public function testExportUserDataDoesNotContainTotpSecret(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped('ZIP extension not available.');
        }

        $liveTotpSecret = 'JBSWY3DPEHPK3PXP';

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser
            ->method('getUserData')
            ->willReturnMap([
                ['email',             'test@example.com'],
                ['display_name',      'Test User'],
                ['last_modified',     '20260301120000'],
                ['is_visible',        1],
                ['twofactor_enabled', 1],
                ['secret',            $liveTotpSecret],
            ]);

        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'export-userdata');

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'userid' => 1,
        ]);

        $response = $controller->exportUserData($request);

        self::assertInstanceOf(BinaryFileResponse::class, $response);

        $zipArchive = new \ZipArchive();
        self::assertTrue($zipArchive->open($response->getFile()->getPathname()));
        $json = $zipArchive->getFromName('userdata.json');
        $zipArchive->close();
        unlink($response->getFile()->getPathname());

        self::assertIsString($json);
        $userData = json_decode($json, true);
        self::assertIsArray($userData);
        self::assertArrayNotHasKey('secret', $userData);
        self::assertStringNotContainsString($liveTotpSecret, $json);
        self::assertSame(1, $userData['twofactor_enabled']);
    }

    public function testExportUserDataReturnsBadRequestForUserIdMismatch(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'export-userdata');

        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'userid' => 99,
        ]);

        $response = $controller->exportUserData($request);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertStringContainsString('User ID mismatch!', (string) $response->getContent());
    }

    public function testRequestUserRemovalReturnsSuccessWhenMailCanBeSent(): void
    {
        $this->configuration->getAll();
        $this->overrideConfigurationValues(['main.administrationMail' => 'admin@example.com']);

        $stopWords = $this->createStub(StopWords::class);
        $stopWords->method('checkBannedWord')->willReturn(true);

        $mailer = $this->createMock(Mail::class);
        $mailer->expects($this->once())->method('setReplyTo')->with('test@example.com', 'Test User');
        $mailer->expects($this->once())->method('addTo')->with('admin@example.com');
        $mailer->expects($this->once())->method('send');

        $controller = new UserController($stopWords, $mailer);
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'request-removal');

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getLogin')->willReturn('testuser');
        $currentUser
            ->method('getUserData')
            ->willReturnMap([
                ['email', 'test@example.com'],
            ]);

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userId' => 1,
            'name' => 'Test User',
            'loginname' => 'testuser',
            'email' => 'test@example.com',
            'question' => "Please remove my account.\nThank you.",
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->requestUserRemoval($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('msgMailContact'), $payload['success']);
        // The message is built with HTML line breaks, so it has to be declared as HTML
        self::assertSame('text/html', $mailer->contentType);
        self::assertStringContainsString("<br><br>Please remove my account.<br />\nThank you.", $mailer->message);
    }

    public function testRequestUserRemovalThrowsExceptionForInvalidJson(): void
    {
        $controller = $this->createController();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $this->createSession());

        $this->expectException(\JsonException::class);

        $controller->requestUserRemoval(new Request([], [], [], [], [], [], ''));
    }

    public function testRequestUserRemovalThrowsExceptionWhenCsrfTokenIsMissing(): void
    {
        $controller = $this->createController();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $this->createSession());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Missing CSRF token');

        $controller->requestUserRemoval(new Request([], [], [], [], [], [], json_encode([
            'userId' => 1,
            'name' => 'Test User',
            'loginname' => 'testuser',
            'email' => 'test@example.com',
            'question' => 'Please remove my account.',
        ], JSON_THROW_ON_ERROR)));
    }

    public function testRequestUserRemovalThrowsExceptionWhenCsrfTokenIsInvalid(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid CSRF token');

        $controller->requestUserRemoval(new Request([], [], [], [], [], [], json_encode([
            'userId' => 1,
            'name' => 'Test User',
            'loginname' => 'testuser',
            'email' => 'test@example.com',
            'question' => 'Please remove my account.',
            'pmf-csrf-token' => 'invalid',
        ], JSON_THROW_ON_ERROR)));
    }

    public function testRequestUserRemovalReturnsBadRequestWhenUserValidationFails(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'request-removal');

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getLogin')->willReturn('testuser');
        $currentUser
            ->method('getUserData')
            ->willReturnMap([
                ['email', 'test@example.com'],
            ]);

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userId' => 1,
            'name' => 'Test User',
            'loginname' => 'testuser',
            'email' => 'other@example.com',
            'question' => 'Please remove my account.',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->requestUserRemoval($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_error_loginInvalid'), $payload['error']);
    }

    public function testRequestUserRemovalRejectsRequestForAnotherUser(): void
    {
        $stopWords = $this->createStub(StopWords::class);
        $stopWords->method('checkBannedWord')->willReturn(true);

        $mailer = $this->createMock(Mail::class);
        $mailer->expects($this->never())->method('send');

        $controller = new UserController($stopWords, $mailer);
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'request-removal');

        // The session user is id 1; the request names a different, existing account.
        // The ownership check must compare against the session user, never load the target.
        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->expects($this->never())->method('getUserById');
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getLogin')->willReturn('testuser');

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userId' => 7,
            'name' => 'Victim',
            'loginname' => 'victim',
            'email' => 'victim@example.com',
            'question' => 'Please remove my account.',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->requestUserRemoval($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_error_loginInvalid'), $payload['error']);
    }

    public function testRequestUserRemovalThrowsWhenUserIsNotAuthenticated(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'request-removal');

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(false);

        $this->injectControllerState($controller, $currentUser, $session);

        $this->expectException(UnauthorizedHttpException::class);

        $this->callWithAccessControl($controller, 'requestUserRemoval', $this->createGuestContainer(), new Request([], [], [], [], [], [], json_encode([
            'userId' => 1,
            'name' => 'Test User',
            'loginname' => 'testuser',
            'email' => 'test@example.com',
            'question' => 'Please remove my account.',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR)));
    }

    public function testRequestUserRemovalReturnsBadRequestWhenStopWordValidationFails(): void
    {
        $stopWords = $this->createStub(StopWords::class);
        $stopWords->method('checkBannedWord')->willReturn(false);

        $controller = new UserController($stopWords, $this->createStub(Mail::class));
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'request-removal');

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getLogin')->willReturn('testuser');
        $currentUser
            ->method('getUserData')
            ->willReturnMap([
                ['email', 'test@example.com'],
            ]);

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userId' => 1,
            'name' => 'Test User',
            'loginname' => 'testuser',
            'email' => 'test@example.com',
            'question' => 'Please remove my account.',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->requestUserRemoval($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('err_sendMail'), $payload['error']);
    }

    public function testRequestUserRemovalReturnsBadRequestWhenMailerFails(): void
    {
        $this->configuration->getAll();
        $this->overrideConfigurationValues(['main.administrationMail' => 'admin@example.com']);

        $stopWords = $this->createStub(StopWords::class);
        $stopWords->method('checkBannedWord')->willReturn(true);

        $mailer = $this->createMock(Mail::class);
        $mailer->expects($this->once())->method('setReplyTo')->with('test@example.com', 'Test User');
        $mailer->expects($this->once())->method('addTo')->with('admin@example.com');
        $mailer
            ->expects($this->once())
            ->method('send')
            ->willThrowException(new \phpMyFAQ\Core\Exception('SMTP failed'));

        $controller = new UserController($stopWords, $mailer);
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'request-removal');

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getLogin')->willReturn('testuser');
        $currentUser
            ->method('getUserData')
            ->willReturnMap([
                ['email', 'test@example.com'],
            ]);

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userId' => 1,
            'name' => 'Test User',
            'loginname' => 'testuser',
            'email' => 'test@example.com',
            'question' => 'Please remove my account.',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->requestUserRemoval($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('SMTP failed', $payload['error']);
    }

    public function testRemoveTwofactorConfigReturnsSuccessWhenSecretIsReset(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'remove-twofactor');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser
            ->expects($this->once())
            ->method('setUserData')
            ->with($this->callback(static function (array $data): bool {
                return (
                    isset($data['secret'], $data['twofactor_enabled'])
                    && $data['secret'] !== ''
                    && $data['twofactor_enabled'] === 0
                );
            }))
            ->willReturn(true);

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->removeTwofactorConfig($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('msgRemoveTwofactorConfigSuccessful'), $payload['success']);
    }

    public function testRemoveTwofactorConfigThrowsExceptionForInvalidJson(): void
    {
        $controller = $this->createController();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $this->createSession());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid JSON data');

        $controller->removeTwofactorConfig(new Request([], [], [], [], [], [], ''));
    }

    public function testRemoveTwofactorConfigThrowsExceptionWhenCsrfTokenIsMissing(): void
    {
        $controller = $this->createController();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $this->createSession());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Missing CSRF token');

        $controller->removeTwofactorConfig(
            new Request([], [], [], [], [], [], json_encode(new \stdClass(), JSON_THROW_ON_ERROR)),
        );
    }

    public function testRemoveTwofactorConfigThrowsExceptionWhenCsrfTokenIsInvalid(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid CSRF token');

        $controller->removeTwofactorConfig(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'invalid',
        ], JSON_THROW_ON_ERROR)));
    }

    public function testRemoveTwofactorConfigThrowsExceptionWhenUserIsNotLoggedIn(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'remove-twofactor');

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(false);

        $this->injectControllerState($controller, $currentUser, $session);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('The user is not logged in.');

        $controller->removeTwofactorConfig(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
        ], JSON_THROW_ON_ERROR)));
    }

    public function testRemoveTwofactorConfigReturnsBadRequestWhenSecretResetFails(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'remove-twofactor');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->expects($this->once())->method('setUserData')->willReturn(false);

        $this->injectControllerState($controller, $currentUser, $session);

        $response = $controller->removeTwofactorConfig(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgErrorOccurred'), $payload['error']);
    }

    public function testRemoveTwofactorConfigDeniesRemovalWhenEnabledAndCodeMissing(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'remove-twofactor');

        // 2FA is on, so removal must prove the factor. The exploit sends only a CSRF token
        // and no code; the second factor must survive and no write must happen.
        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->expects($this->atLeast(1))->method('getUserData')->willReturnMap([
            ['twofactor_enabled', 1],
        ]);
        $currentUser->expects($this->never())->method('setUserData');

        $this->injectControllerState($controller, $currentUser, $session);

        $response = $controller->removeTwofactorConfig(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgTwofactorErrorToken'), $payload['error']);
    }

    public function testRemoveTwofactorConfigDeniesRemovalWhenEnabledAndCodeInvalid(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'remove-twofactor');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->expects($this->atLeast(1))->method('getUserData')->willReturnMap([
            ['twofactor_enabled', 1],
        ]);
        $currentUser->expects($this->never())->method('setUserData');

        $this->injectControllerState($controller, $currentUser, $session);

        $response = $controller->removeTwofactorConfig(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
            'code' => 'abc',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgTwofactorErrorToken'), $payload['error']);
    }

    public function testRemoveTwofactorConfigRejectsGuessWhileLockedOut(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'remove-twofactor');

        // The account has exhausted its second-factor budget. The code must not even be
        // looked at: no further failure is recorded, nothing is written, and the caller
        // gets a 429 instead of an oracle for the next guess.
        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->expects($this->atLeast(1))->method('getUserData')->willReturnMap([
            ['twofactor_enabled', 1],
        ]);
        $currentUser->method('isTwoFactorLockedOut')->willReturn(true);
        $currentUser->expects($this->never())->method('twoFactorFailure');
        $currentUser->expects($this->never())->method('setSuccess');
        $currentUser->expects($this->never())->method('setUserData');

        $this->injectControllerState($controller, $currentUser, $session);

        $response = $controller->removeTwofactorConfig(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
            'code' => '123456',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
        self::assertSame(Translation::get('msgTwofactorLockedOut'), $payload['error']);
    }

    public function testRemoveTwofactorConfigRecordsFailedGuessAgainstAccount(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'remove-twofactor');

        // A wrong code consumes the same per-account budget as a wrong login-flow token, so
        // an authenticated session cannot brute-force the six digits on this route either.
        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->expects($this->atLeast(2))->method('getUserData')->willReturnMap([
            ['twofactor_enabled', 1],
            ['secret', ''],
        ]);
        $currentUser->method('isTwoFactorLockedOut')->willReturn(false);
        // A step-up check, not a login: it must not announce user.login_failed.
        $currentUser->expects($this->once())->method('stepUpFailure')->willReturn(true);
        $currentUser->expects($this->never())->method('twoFactorFailure');
        $currentUser->expects($this->never())->method('setSuccess');
        $currentUser->expects($this->never())->method('stepUpSuccess');
        $currentUser->expects($this->never())->method('setUserData');

        $this->injectControllerState($controller, $currentUser, $session);

        $response = $controller->removeTwofactorConfig(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
            'code' => '000000',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgTwofactorErrorToken'), $payload['error']);
    }

    public function testRemoveTwofactorConfigClearsFailureBudgetAfterProvenFactor(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'remove-twofactor');

        $twoFactorAuth = new TwoFactorAuth(new EndroidQrCodeProvider(), 'test', 6, 30, Algorithm::Sha1);
        $secret = $twoFactorAuth->createSecret();

        // A legitimate owner who mistyped a few codes must not stay locked out of the login
        // once the factor is proven, so a correct code resets the budget like the login flow.
        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->expects($this->atLeast(2))->method('getUserData')->willReturnMap([
            ['twofactor_enabled', 1],
            ['secret', $secret],
        ]);
        $currentUser->method('isTwoFactorLockedOut')->willReturn(false);
        // A step-up check, not a login: it must not announce user.logged_in.
        $currentUser->expects($this->never())->method('twoFactorFailure');
        $currentUser->expects($this->never())->method('setSuccess');
        $currentUser->expects($this->never())->method('stepUpFailure');
        $currentUser->expects($this->once())->method('stepUpSuccess')->willReturn(true);
        $currentUser->expects($this->once())->method('setUserData')->willReturn(true);

        $this->injectControllerState($controller, $currentUser, $session);

        // Only the current 30-second slice is accepted, so do not generate the code right
        // before a slice boundary that the request could then cross.
        while (time() % 30 >= 27) {
            usleep(200_000);
        }

        $response = $controller->removeTwofactorConfig(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
            'code' => $twoFactorAuth->getCode($secret),
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testRemoveTwofactorConfigDoesNotTouchFailureBudgetWhenTwoFactorIsOff(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'remove-twofactor');

        // With the factor off there is nothing to prove, so the lockout must not be consulted
        // and no attempt is recorded; the secret is simply rotated.
        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->expects($this->atLeast(1))->method('getUserData')->willReturnMap([
            ['twofactor_enabled', 0],
        ]);
        $currentUser->expects($this->never())->method('isTwoFactorLockedOut');
        $currentUser->expects($this->never())->method('twoFactorFailure');
        $currentUser->expects($this->never())->method('setSuccess');
        $currentUser->expects($this->once())->method('setUserData')->willReturn(true);

        $this->injectControllerState($controller, $currentUser, $session);

        $response = $controller->removeTwofactorConfig(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testUpdateDataCannotDisableEnabledTwoFactor(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        // The bulk profile form asks to switch 2FA off while it is currently on. This route
        // must not honour that downgrade: the stored flag stays 1 and disabling is left to the
        // dedicated, code-protected endpoint.
        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('local');
        // The submitted address equals the stored one, so the e-mail step-up stays out of the
        // way and this test keeps asserting only the 2FA flag behaviour.
        $currentUser->expects($this->atLeast(2))->method('getUserData')->willReturnMap([
            ['twofactor_enabled', 1],
            ['email', 'test@example.com'],
        ]);
        $currentUser
            ->expects($this->once())
            ->method('setUserData')
            ->with([
                'display_name' => 'Test User',
                'is_visible' => 1,
                'email' => 'test@example.com',
                'twofactor_enabled' => 1,
            ])
            ->willReturn(true);

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Test User',
            'email' => 'test@example.com',
            'is_visible' => 'on',
            'faqpassword' => '',
            'faqpassword_confirm' => '',
            'twofactor_enabled' => 'off',
            'secret' => '',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedsuc'), $payload['success']);
    }

    public function testUpdateDataReturnsBadRequestWhenLocalProfileSaveFailsWithoutWritableAuthDriver(): void
    {
        $controller = $this->createController();
        $session = $this->createSession();
        $csrfToken = $this->createValidCsrfToken($session, 'ucp');

        $authDriver = $this
            ->getMockBuilder(AuthDatabase::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'disableReadOnly',
                'checkCredentials',
            ])
            ->getMock();
        $authDriver->expects($this->once())->method('disableReadOnly')->willReturn(true);
        $authDriver->expects($this->once())->method('checkCredentials')->with('testuser', 'oldpass123')->willReturn(true);

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('getUserAuthSource')->willReturn('local');
        $currentUser->expects($this->once())->method('setUserData')->willReturn(false);
        $currentUser->method('getAuthContainer')->willReturn([$authDriver]);
        $currentUser->method('getLogin')->willReturn('testuser');

        $this->injectControllerState($controller, $currentUser, $session);

        $request = new Request([], [], [], [], [], [], json_encode([
            'userid' => 1,
            'name' => 'Test User',
            'email' => 'test@example.com',
            'is_visible' => 'on',
            'faqpassword' => 'password123',
            'faqpassword_confirm' => 'password123',
            'faqpassword_current' => 'oldpass123',
            'twofactor_enabled' => 'off',
            'secret' => '',
            'pmf-csrf-token' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->updateData($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedfail'), $payload['error']);
    }
}
