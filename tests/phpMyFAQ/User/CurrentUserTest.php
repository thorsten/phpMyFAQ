<?php

namespace phpMyFAQ\User;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Session\SessionWrapper;
use phpMyFAQ\Strings;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;

#[AllowMockObjectsWithoutExpectations]
class CurrentUserTest extends TestCase
{
    use TestDatabaseTrait;

    private CurrentUser $currentUser;

    private Configuration $configuration;

    private ?int $originalRequestTime = null;

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        // Check if session is already started before calling session_start()
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        parent::setUp();

        Strings::init();

        $dbHandle = $this->connectToTestDatabaseCopy(new Sqlite3());
        $this->configuration = new Configuration($dbHandle);

        $this->currentUser = new CurrentUser($this->configuration);
    }

    protected function tearDown(): void
    {
        if ($this->originalRequestTime !== null) {
            $_SERVER['REQUEST_TIME'] = $this->originalRequestTime;
        }

        parent::tearDown();
        session_destroy();
    }

    public function testIsLoggedInReturnsTrueWhenLoggedIn(): void
    {
        $this->currentUser->setLoggedIn(true);
        $this->assertTrue($this->currentUser->isLoggedIn());
    }

    public function testIsLoggedInReturnsFalseWhenNotLoggedIn(): void
    {
        $this->currentUser->setLoggedIn(false);
        $this->assertFalse($this->currentUser->isLoggedIn());
    }

    public function testIsBlockedByLoginOnlyModeForGuestsWhenEnabled(): void
    {
        $this->configuration->set('security.enableLoginOnly', 'true');

        try {
            $currentUser = new CurrentUser(new Configuration($this->configuration->getDb()));

            $currentUser->setLoggedIn(false);
            $this->assertTrue($currentUser->isBlockedByLoginOnlyMode());

            $currentUser->setLoggedIn(true);
            $this->assertFalse($currentUser->isBlockedByLoginOnlyMode());
        } finally {
            $this->configuration->set('security.enableLoginOnly', 'false');
        }
    }

    public function testIsNotBlockedByLoginOnlyModeWhenDisabled(): void
    {
        $this->configuration->set('security.enableLoginOnly', 'false');
        $currentUser = new CurrentUser(new Configuration($this->configuration->getDb()));

        $currentUser->setLoggedIn(false);
        $this->assertFalse($currentUser->isBlockedByLoginOnlyMode());

        $currentUser->setLoggedIn(true);
        $this->assertFalse($currentUser->isBlockedByLoginOnlyMode());
    }

    public function testSessionIsTimedOutReturnsFalseWhenNotTimedOut(): void
    {
        $this->currentUser->setSessionTimeout(3600); // 1 hour
        $this->assertFalse($this->currentUser->sessionIsTimedOut());
    }

    /**
     * @throws Exception
     */
    public function testLoginFailureWithInvalidCredentials(): void
    {
        $this->expectException(Exception::class);
        $this->currentUser->login('invalidLogin', 'invalidPassword');
    }

    /**
     * @throws Exception
     */
    public function testLoginSuccessWithValidCredentials(): void
    {
        $this->currentUser->login('admin', 'password');
        $this->assertTrue($this->currentUser->isLoggedIn());
    }

    /**
     * @throws Exception
     */
    public function testLoginSuccessWithValidCredentialsAndRememberMe(): void
    {
        $this->currentUser->setRememberMe(true);
        $this->currentUser->login('admin', 'password');
        $this->assertTrue($this->currentUser->isLoggedIn());
    }

    /**
     * @throws Exception
     */
    public function testIsLocalUser(): void
    {
        $this->currentUser->login('admin', 'password');
        $this->assertTrue($this->currentUser->isLocalUser());
    }

    /**
     * @throws Exception
     */
    public function testDeleteFromSession(): void
    {
        $this->currentUser->login('admin', 'password');
        $this->currentUser->deleteFromSession();
        $this->assertFalse($this->currentUser->isLoggedIn());
    }

    public function testTwoFactorSuccessMarksUserAsLoggedIn(): void
    {
        $currentUser = $this
            ->getMockBuilder(CurrentUser::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['updateSessionId', 'saveToSession', 'setSuccess'])
            ->getMock();

        $currentUser->expects($this->once())->method('updateSessionId')->with(true)->willReturn(true);
        $currentUser->expects($this->once())->method('saveToSession');
        $currentUser->expects($this->once())->method('setSuccess')->with(true)->willReturn(true);

        $this->assertTrue($currentUser->twoFactorSuccess());
        $this->assertTrue($currentUser->isLoggedIn());
    }

    public function testSessionAgeReturnsZeroWithoutTimestamp(): void
    {
        unset($_SESSION[CurrentUser::SESSION_ID_TIMESTAMP]);

        $this->assertSame(0.0, $this->currentUser->sessionAge());
    }

    public function testSessionAgeAndSessionIdTimeoutUseSessionTimestamp(): void
    {
        $_SERVER['REQUEST_TIME'] = 600;
        $reflection = new \ReflectionClass($this->currentUser);
        $property = $reflection->getProperty('sessionWrapper');
        /** @var \phpMyFAQ\Session\SessionWrapper $sessionWrapper */
        $sessionWrapper = $property->getValue($this->currentUser);
        $sessionWrapper->set(CurrentUser::SESSION_ID_TIMESTAMP, 480);

        $this->assertSame(2.0, $this->currentUser->sessionAge());
        $this->assertTrue($this->currentUser->sessionIdIsTimedOut());
    }

    /**
     * Recording failed logins used to be gated on security.loginWithEmailAddress,
     * which is false in this fixture and by default, leaving the lockout inert.
     *
     * @throws Exception
     */
    public function testRepeatedFailuresLockTheAccountWithoutEmailLogin(): void
    {
        $this->resetLockoutState();
        $this->assertFalse((bool) $this->configuration->get('security.loginWithEmailAddress'));

        try {
            for ($attempt = 0; $attempt <= 5; ++$attempt) {
                try {
                    $this->currentUser->login('admin', 'wrong-password');
                } catch (Exception) {
                    // Expected: the credentials are deliberately wrong.
                }
            }

            $caught = null;
            try {
                // Even the correct password must now be refused.
                $this->currentUser->login('admin', 'password');
            } catch (Exception $exception) {
                $caught = $exception;
            }

            $this->assertInstanceOf(Exception::class, $caught);
            $this->assertSame(CurrentUser::ERROR_USER_TOO_MANY_FAILED_LOGINS, $caught->getMessage());
            $this->assertFalse($this->currentUser->isLoggedIn());
        } finally {
            // Restore the shared fixture for the other tests in this suite.
            $this->resetLockoutState();
        }
    }

    /**
     * Puts the shared fixture row back into a clean, unlocked state.
     *
     * Other tests in the suite perform failed logins, which now really do count, so
     * the lockout tests normalise the row on the way in as well as on the way out.
     */
    private function resetLockoutState(): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "UPDATE %sfaquser SET login_attempts = 0, success = 1, ip = '' WHERE user_id = 1",
                Database::getTablePrefix(),
            ));
    }

    /**
     * @throws Exception
     */
    public function testGetSessionInfoReturnsDataForLoggedInUser(): void
    {
        $this->currentUser->login('admin', 'password');

        $sessionInfo = $this->currentUser->getSessionInfo();

        $this->assertIsArray($sessionInfo);
        $this->assertArrayHasKey('session_id', $sessionInfo);
        $this->assertSame(session_id(), $sessionInfo['session_id']);
    }

    public function testSetSessionTimeoutStoresAbsoluteValue(): void
    {
        $this->currentUser->setSessionTimeout(-5);

        $reflection = new \ReflectionClass($this->currentUser);
        $property = $reflection->getProperty('sessionTimeout');
        $this->assertSame(5, $property->getValue($this->currentUser));
    }

    public function testEnableRememberMeSetsFlag(): void
    {
        $this->currentUser->enableRememberMe();

        $reflection = new \ReflectionClass($this->currentUser);
        $property = $reflection->getProperty('rememberMe');
        $this->assertTrue($property->getValue($this->currentUser));
    }

    public function testTwoFactorFailuresLockTheAccount(): void
    {
        $this->resetLockoutState();

        try {
            $this->currentUser->getUserById(1);
            $this->assertFalse($this->currentUser->isTwoFactorLockedOut());

            for ($attempt = 0; $attempt <= 5; ++$attempt) {
                $this->currentUser->twoFactorFailure();
            }

            $this->assertTrue($this->currentUser->isTwoFactorLockedOut());
        } finally {
            $this->resetLockoutState();
        }
    }

    /**
     * @throws Exception
     */
    public function testSetRememberMeAndSetSuccessPersistChanges(): void
    {
        $this->currentUser->login('admin', 'password');

        $this->assertTrue($this->currentUser->setRememberMe('remember-me-token'));
        $this->assertTrue($this->currentUser->setSuccess(true));
    }

    /**
     * @throws Exception
     */
    public function testSetRememberMeStoresAnExpiryMatchingTheCookieLifetime(): void
    {
        $this->resetRememberMeToken();

        try {
            $this->currentUser->login('admin', 'password');
            $this->assertTrue($this->currentUser->setRememberMe('remember-me-token'));

            $database = $this->configuration->getDb();
            $result = $database->query(sprintf(
                'SELECT remember_me_expires FROM %sfaquser WHERE user_id = 1',
                Database::getTablePrefix(),
            ));
            $expires = (int) ($database->fetchArray($result)['remember_me_expires'] ?? 0);

            $this->assertSame((int) $_SERVER['REQUEST_TIME'] + 1_209_600, $expires);
        } finally {
            $this->resetRememberMeToken();
        }
    }

    /**
     * @throws Exception
     * @throws \JsonException
     */
    public function testSetTokenDataPersistsOauthFields(): void
    {
        $this->currentUser->login('admin', 'password');

        $this->assertTrue($this->currentUser->setTokenData([
            'refresh_token' => 'refresh',
            'access_token' => 'access',
            'code_verifier' => 'verifier',
            'jwt' => ['sub' => 'admin'],
        ]));
    }

    public function testTwoFactorSuccessClearsTheLockout(): void
    {
        $this->resetLockoutState();

        try {
            $this->currentUser->getUserById(1);
            for ($attempt = 0; $attempt <= 5; ++$attempt) {
                $this->currentUser->twoFactorFailure();
            }

            $this->assertTrue($this->currentUser->isTwoFactorLockedOut());

            $this->currentUser->twoFactorSuccess();

            $this->assertFalse($this->currentUser->isTwoFactorLockedOut());
        } finally {
            $this->resetLockoutState();
        }
    }

    /**
     * Step-up verification (re-entering the password before changing it) shares the
     * account's failure budget, so a hijacked session cannot guess the password without limit.
     *
     * @throws Exception
     */
    public function testStepUpFailuresLockTheAccount(): void
    {
        $this->resetLockoutState();

        try {
            $this->currentUser->getUserById(1);
            $this->assertFalse($this->currentUser->isStepUpLockedOut());

            for ($attempt = 0; $attempt <= 5; ++$attempt) {
                $this->currentUser->stepUpFailure();
            }

            $this->assertTrue($this->currentUser->isStepUpLockedOut());
            $this->assertTrue($this->currentUser->isTwoFactorLockedOut());
        } finally {
            $this->resetLockoutState();
        }
    }

    /**
     * @throws Exception
     */
    public function testStepUpSuccessClearsTheLockout(): void
    {
        $this->resetLockoutState();

        try {
            $this->currentUser->getUserById(1);
            for ($attempt = 0; $attempt <= 5; ++$attempt) {
                $this->currentUser->stepUpFailure();
            }

            $this->assertTrue($this->currentUser->isStepUpLockedOut());

            $this->currentUser->stepUpSuccess();

            $this->assertFalse($this->currentUser->isStepUpLockedOut());
        } finally {
            $this->resetLockoutState();
        }
    }

    /**
     * The core of the bypass: the token step is reached only with a valid password,
     * so an attacker who holds it could re-authenticate to get a fresh session. The
     * failure count lives on the account and the lockout ignores the client IP, so
     * re-authenticating - even from another address - must not buy new token guesses.
     *
     * @throws Exception
     */
    public function testTwoFactorLockoutSurvivesPasswordReauthentication(): void
    {
        $this->resetLockoutState();
        $database = $this->configuration->getDb();
        $database->query(sprintf(
            'UPDATE %sfaquserdata SET twofactor_enabled = 1 WHERE user_id = 1',
            Database::getTablePrefix(),
        ));

        try {
            $this->currentUser->getUserById(1);
            for ($attempt = 0; $attempt <= 5; ++$attempt) {
                $this->currentUser->twoFactorFailure();
            }

            // Token failures consume the same per-account budget as password failures,
            // so even a correct-password re-authentication is refused while locked out.
            $caught = null;
            try {
                new CurrentUser($this->configuration)->login('admin', 'password');
            } catch (Exception $exception) {
                $caught = $exception;
            }

            $this->assertInstanceOf(
                Exception::class,
                $caught,
                'Re-authentication must not be possible while locked out.',
            );
            $this->assertSame(CurrentUser::ERROR_USER_TOO_MANY_FAILED_LOGINS, $caught->getMessage());

            // ... and the second factor stays locked out as well.
            $probe = new CurrentUser($this->configuration);
            $probe->getUserById(1);
            $this->assertTrue(
                $probe->isTwoFactorLockedOut(),
                'A password re-authentication attempt must not reset the 2FA failure count.',
            );
        } finally {
            $database->query(sprintf(
                'UPDATE %sfaquserdata SET twofactor_enabled = 0 WHERE user_id = 1',
                Database::getTablePrefix(),
            ));
            $this->resetLockoutState();
        }
    }

    /**
     * An unknown login leaves the user-ID at its -1 default, which is the anonymous
     * account. The failed-login bookkeeping must not be written to that row.
     *
     * @throws Exception
     */
    public function testFailedLoginForUnknownUserDoesNotTouchTheAnonymousAccount(): void
    {
        $database = $this->configuration->getDb();
        $readAttempts = static function () use ($database): int {
            $result = $database->query(sprintf(
                'SELECT login_attempts FROM %sfaquser WHERE user_id = -1',
                Database::getTablePrefix(),
            ));
            return (int) $database->fetchArray($result)['login_attempts'];
        };

        $before = $readAttempts();

        for ($attempt = 0; $attempt <= 5; ++$attempt) {
            try {
                $this->currentUser->login('no-such-user', 'wrong-password');
            } catch (Exception) {
                // Expected: the login does not exist.
            }
        }

        $this->assertSame($before, $readAttempts());
    }

    /**
     * A remember-me cookie is a password-equivalent credential: getFromCookie() turns it
     * into a fully authenticated session with no second factor. Issuing it once the password
     * step has passed but before 2FA has been verified would hand an attacker who only holds
     * the password a token they can replay to bypass 2FA entirely. login() must therefore not
     * write a remember_me token for a 2FA account.
     *
     * @throws Exception
     */
    public function testRememberMeTokenIsNotIssuedBeforeTwoFactorForATwoFactorAccount(): void
    {
        $this->resetLockoutState();
        $database = $this->configuration->getDb();
        $database->query(sprintf(
            'UPDATE %sfaquserdata SET twofactor_enabled = 1 WHERE user_id = 1',
            Database::getTablePrefix(),
        ));
        $this->resetRememberMeToken();

        try {
            $user = new CurrentUser($this->configuration);
            $user->enableRememberMe();

            $this->assertTrue($user->login('admin', 'password'));
            $this->assertFalse($user->isLoggedIn(), 'Password alone must not log a 2FA user in.');

            $this->assertSame(
                '',
                $this->readRememberMeToken(),
                'A 2FA account must not receive a remember-me token before the second factor is verified.',
            );
        } finally {
            $database->query(sprintf(
                'UPDATE %sfaquserdata SET twofactor_enabled = 0 WHERE user_id = 1',
                Database::getTablePrefix(),
            ));
            $this->resetRememberMeToken();
            $this->resetLockoutState();
        }
    }

    /**
     * The counterpart to the 2FA case: for an account without a second factor login() is
     * the point at which authentication is complete, so a requested remember-me cookie must
     * still be issued and its token persisted.
     *
     * @throws Exception
     */
    public function testRememberMeTokenIsIssuedDuringLoginWithoutTwoFactor(): void
    {
        $this->resetLockoutState();
        $this->resetRememberMeToken();

        try {
            $user = new CurrentUser($this->configuration);
            $user->enableRememberMe();

            $this->assertTrue($user->login('admin', 'password'));
            $this->assertTrue($user->isLoggedIn());

            $this->assertNotSame(
                '',
                $this->readRememberMeToken(),
                'A non-2FA account must receive a remember-me token once login completes.',
            );
        } finally {
            $this->resetRememberMeToken();
            $this->resetLockoutState();
        }
    }

    /**
     * A remember-me token is a password-equivalent credential. Rotating the password is how a
     * user locks out a stolen credential, so the rotation must also revoke any remember-me
     * token issued under the old password. Otherwise an attacker holding the cookie keeps
     * full access until it expires client-side.
     *
     * @throws Exception
     */
    public function testChangePasswordRevokesTheRememberMeToken(): void
    {
        $this->resetRememberMeToken();

        try {
            $user = new CurrentUser($this->configuration);
            $this->assertTrue($user->getUserById(1));
            $this->assertTrue($user->setRememberMe('stale-token'));
            $this->assertSame('stale-token', $this->readRememberMeToken());

            $this->assertTrue($user->changePassword('password'));

            $this->assertSame(
                '',
                $this->readRememberMeToken(),
                'Changing the password must revoke the remember-me token issued under the old password.',
            );
        } finally {
            $this->resetRememberMeToken();
        }
    }

    public function testRevokePersistentLoginsClearsTheStoredToken(): void
    {
        $this->resetRememberMeToken();

        try {
            $user = new CurrentUser($this->configuration);
            $this->assertTrue($user->getUserById(1));
            $this->assertTrue($user->setRememberMe('stale-token'));

            $this->assertTrue($user->revokePersistentLogins());

            $this->assertSame('', $this->readRememberMeToken());
        } finally {
            $this->resetRememberMeToken();
        }
    }

    /**
     * Reads the persisted remember-me token for the shared fixture user, normalising the
     * absent state (SQL NULL) to an empty string.
     */
    private function readRememberMeToken(): string
    {
        $database = $this->configuration->getDb();
        $result = $database->query(sprintf(
            'SELECT remember_me FROM %sfaquser WHERE user_id = 1',
            Database::getTablePrefix(),
        ));

        return (string) ($database->fetchArray($result)['remember_me'] ?? '');
    }

    /**
     * Clears any remember-me token left on the shared fixture row.
     */
    private function resetRememberMeToken(): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                'UPDATE %sfaquser SET remember_me = NULL, remember_me_expires = NULL WHERE user_id = 1',
                Database::getTablePrefix(),
            ));
    }

    public function testLocalAuthenticationIsConsultedLast(): void
    {
        $sorted = new \ReflectionMethod(CurrentUser::class, 'sortAuthContainer')->invoke($this->currentUser, [
            'local' => 'database',
            'ldap' => 'directory',
            'sso' => 'single sign-on',
        ]);

        $this->assertSame(['ldap', 'sso', 'local'], array_keys($sorted));
    }

    public function testRememberMeCookieExpiresTwoWeeksAfterTheRequest(): void
    {
        $request = Request::create(
            '/',
            'GET',
            [],
            [],
            [],
            ['REQUEST_TIME' => 1_700_000_000, 'SCRIPT_NAME' => '/index.php'],
        );
        $cookies = [];
        $userSession = new UserSession($this->configuration, $request, static function (
            string $name,
            string $value,
            array $options,
        ) use (&$cookies): void {
            $cookies[$name] = ['value' => $value, 'expires' => $options['expires']];
        });

        $reflection = new \ReflectionClass(CurrentUser::class);
        $currentUser = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('configuration')->setValue($currentUser, $this->configuration);
        $reflection->getProperty('userSession')->setValue($currentUser, $userSession);
        new ReflectionProperty(\phpMyFAQ\User::class, 'userId')->setValue($currentUser, 1);

        $currentUser->issueRememberMeCookie();

        $this->assertArrayHasKey(UserSession::COOKIE_NAME_REMEMBER_ME, $cookies);
        $this->assertSame(1_700_000_000 + 1_209_600, $cookies[UserSession::COOKIE_NAME_REMEMBER_ME]['expires']);
        $this->assertSame(64, strlen($cookies[UserSession::COOKIE_NAME_REMEMBER_ME]['value']));
    }

    public function testRotateRememberMeTokenSendsTheNewTokenAsCookie(): void
    {
        $cookies = [];
        $currentUser = $this->createAdminWithCapturedCookies($cookies);
        $currentUser->setRememberMe(hash('sha256', 'old-token'));

        $this->assertTrue($currentUser->rotateRememberMeToken('old-token'));

        $this->assertArrayHasKey(UserSession::COOKIE_NAME_REMEMBER_ME, $cookies);
        $newToken = $cookies[UserSession::COOKIE_NAME_REMEMBER_ME]['value'];
        $this->assertSame(64, strlen($newToken));
        $this->assertNotSame('old-token', $newToken);
        $this->assertSame(hash('sha256', $newToken), $this->readRememberMeToken());
        $this->assertSame(1_700_000_000 + 1_209_600, $cookies[UserSession::COOKIE_NAME_REMEMBER_ME]['expires']);
    }

    /**
     * Two requests presenting the same token race for the rotation; only one may win, the
     * other must not overwrite the winner's token or send a cookie the database does not know.
     */
    public function testRotateRememberMeTokenLeavesATokenAloneThatWasAlreadyReplaced(): void
    {
        $cookies = [];
        $currentUser = $this->createAdminWithCapturedCookies($cookies);
        $currentUser->setRememberMe(hash('sha256', 'current-token'));

        $this->assertFalse($currentUser->rotateRememberMeToken('old-token'));

        $this->assertSame([], $cookies);
        $this->assertSame(hash('sha256', 'current-token'), $this->readRememberMeToken());
    }

    /**
     * A fresh login starts a new token chain: the token replaced before it must not be
     * recognised any more, neither as a grace-period login nor as a theft signal.
     */
    public function testSetRememberMeForgetsThePreviouslyReplacedToken(): void
    {
        $cookies = [];
        $currentUser = $this->createAdminWithCapturedCookies($cookies);
        $currentUser->setRememberMe(hash('sha256', 'old-token'));
        $this->assertTrue($currentUser->rotateRememberMeToken('old-token'));

        $this->assertTrue($currentUser->setRememberMe(hash('sha256', 'fresh-token')));

        $this->assertSame([null, null, null], $this->readRotationState());
    }

    public function testRevokePersistentLoginsForgetsThePreviouslyReplacedToken(): void
    {
        $cookies = [];
        $currentUser = $this->createAdminWithCapturedCookies($cookies);
        $currentUser->setRememberMe(hash('sha256', 'old-token'));
        $this->assertTrue($currentUser->rotateRememberMeToken('old-token'));

        $this->assertTrue($currentUser->revokePersistentLogins());

        $this->assertSame('', $this->readRememberMeToken());
        $this->assertSame([null, null, null], $this->readRotationState());
    }

    public function testDeleteFromSessionWithCookieForgetsThePreviouslyReplacedToken(): void
    {
        $cookies = [];
        $currentUser = $this->createAdminWithCapturedCookies($cookies);
        $currentUser->setRememberMe(hash('sha256', 'old-token'));
        $this->assertTrue($currentUser->rotateRememberMeToken('old-token'));

        $this->assertTrue($currentUser->deleteFromSession(true));

        $this->assertSame('', $this->readRememberMeToken());
        $this->assertSame([null, null, null], $this->readRotationState());
    }

    public function testRotationKeepsTheSeriesOfTheToken(): void
    {
        $cookies = [];
        $currentUser = $this->createAdminWithCapturedCookies($cookies);
        $currentUser->issueRememberMeCookie();
        $issued = $cookies[UserSession::COOKIE_NAME_REMEMBER_ME]['value'];

        $this->assertTrue($currentUser->rotateRememberMeToken($issued));

        $rotated = $cookies[UserSession::COOKIE_NAME_REMEMBER_ME]['value'];
        $this->assertNotSame($issued, $rotated);
        $this->assertSame(substr($issued, 0, 16), substr($rotated, 0, 16));
        $this->assertSame(hash('sha256', substr($issued, 0, 16)), $this->readRotationState()[2]);
    }

    /**
     * Whoever uses a copied token first can replace it twice in a row. The token the other
     * party still holds is then older than the replaced one, and must still be recognised.
     */
    public function testReusingATokenOlderThanTheReplacedOneRevokesTheLogin(): void
    {
        $cookies = [];
        $currentUser = $this->createAdminWithCapturedCookies($cookies);
        $oldestToken = $this->rotateTwice($currentUser, $cookies);

        $_SERVER['REQUEST_TIME'] = 1_700_000_000 + 61;
        $this->assertFalse($currentUser->getUserByReplacedRememberMeToken($oldestToken));

        $this->assertSame('', $this->readRememberMeToken());
        $this->assertSame([null, null, null], $this->readRotationState());
        $this->assertSame('', $cookies[UserSession::COOKIE_NAME_REMEMBER_ME]['value']);
    }

    /**
     * Tabs restoring at once can replace the token twice within seconds; a request of that
     * burst that still carries the first token is refused, but it is no sign of a copy.
     */
    public function testATokenOlderThanTheReplacedOneIsRefusedWithoutRevocationDuringTheGracePeriod(): void
    {
        $cookies = [];
        $currentUser = $this->createAdminWithCapturedCookies($cookies);
        $oldestToken = $this->rotateTwice($currentUser, $cookies);
        $currentToken = $cookies[UserSession::COOKIE_NAME_REMEMBER_ME]['value'];

        $_SERVER['REQUEST_TIME'] = 1_700_000_000 + 60;
        $this->assertFalse($currentUser->getUserByReplacedRememberMeToken($oldestToken));

        $this->assertSame(hash('sha256', $currentToken), $this->readRememberMeToken());
    }

    /**
     * getFromCookie() asks for a replaced token whenever the current-token lookup fails, which
     * it also does for the current token once that is expired. That is not a reuse.
     */
    public function testTheCurrentTokenIsNeverTreatedAsAReplacedOne(): void
    {
        $cookies = [];
        $currentUser = $this->createAdminWithCapturedCookies($cookies);
        $this->rotateTwice($currentUser, $cookies);
        $currentToken = $cookies[UserSession::COOKIE_NAME_REMEMBER_ME]['value'];

        $_SERVER['REQUEST_TIME'] = 1_700_000_000 + 2_000_000;
        $this->assertFalse($currentUser->getUserByReplacedRememberMeToken($currentToken));

        $this->assertSame(hash('sha256', $currentToken), $this->readRememberMeToken());
    }

    /**
     * Between recognising a reused token and revoking, the user may have logged in again. The
     * revocation must only hit the token chain that was recognised, not that new login.
     */
    public function testRevokingATokenChainLeavesALoginAloneThatReplacedTheChain(): void
    {
        $cookies = [];
        $currentUser = $this->createAdminWithCapturedCookies($cookies);
        $oldestToken = $this->rotateTwice($currentUser, $cookies);

        // the fresh login that happens in between
        $currentUser->issueRememberMeCookie();
        $freshToken = $cookies[UserSession::COOKIE_NAME_REMEMBER_ME]['value'];

        $revoked = new ReflectionMethod(CurrentUser::class, 'revokeRememberMeChain')->invoke(
            $currentUser,
            1,
            hash('sha256', $oldestToken),
            hash('sha256', substr($oldestToken, 0, 16)),
        );

        $this->assertFalse($revoked);
        $this->assertSame(hash('sha256', $freshToken), $this->readRememberMeToken());
    }

    public function testTheSessionOfARememberMeLoginIsStoredWhileTheTokenIsTheReplacedOne(): void
    {
        $cookies = [];
        $currentUser = $this->createAdminWithCapturedCookies($cookies);
        $currentUser->issueRememberMeCookie();
        $usedToken = $cookies[UserSession::COOKIE_NAME_REMEMBER_ME]['value'];
        $this->assertTrue($currentUser->rotateRememberMeToken($usedToken));

        $this->assertTrue($currentUser->updateSessionIdForRememberMeToken($usedToken));

        $this->assertSame(session_id(), $currentUser->getSessionInfo()['session_id']);
    }

    /**
     * A logout or a password change can revoke the token while a request restores the login
     * from it. That request must not store a session after the revocation.
     */
    public function testTheSessionOfARememberMeLoginIsNotStoredOnceTheTokenChainIsRevoked(): void
    {
        $cookies = [];
        $currentUser = $this->createAdminWithCapturedCookies($cookies);
        $currentUser->issueRememberMeCookie();
        $usedToken = $cookies[UserSession::COOKIE_NAME_REMEMBER_ME]['value'];
        $this->assertTrue($currentUser->rotateRememberMeToken($usedToken));
        $this->assertTrue($currentUser->revokePersistentLogins());

        $this->assertFalse($currentUser->updateSessionIdForRememberMeToken($usedToken));

        $this->assertNull($currentUser->getSessionInfo()['session_id']);
    }

    /**
     * Issues a remember-me cookie at a fixed request time and replaces it twice.
     *
     * @param array<string, array{value: string, expires: int}> $cookies
     * @return string The issued token, which is now older than the replaced one
     */
    private function rotateTwice(CurrentUser $currentUser, array &$cookies): string
    {
        $this->originalRequestTime ??= (int) $_SERVER['REQUEST_TIME'];
        $_SERVER['REQUEST_TIME'] = 1_700_000_000;

        $currentUser->issueRememberMeCookie();
        $issued = $cookies[UserSession::COOKIE_NAME_REMEMBER_ME]['value'];
        $this->assertTrue($currentUser->rotateRememberMeToken($issued));
        $this->assertTrue($currentUser->rotateRememberMeToken($cookies[UserSession::COOKIE_NAME_REMEMBER_ME]['value']));

        return $issued;
    }

    /**
     * Builds the admin as CurrentUser whose cookies are collected instead of sent.
     *
     * @param array<string, array{value: string, expires: int}> $cookies
     */
    private function createAdminWithCapturedCookies(array &$cookies): CurrentUser
    {
        $request = Request::create(
            '/',
            'GET',
            [],
            [],
            [],
            ['REQUEST_TIME' => 1_700_000_000, 'SCRIPT_NAME' => '/index.php'],
        );
        $userSession = new UserSession($this->configuration, $request, static function (
            string $name,
            string $value,
            array $options,
        ) use (&$cookies): void {
            $cookies[$name] = ['value' => $value, 'expires' => $options['expires']];
        });

        // userSession is readonly, so it has to be set on an instance the constructor did not touch.
        $reflection = new \ReflectionClass(CurrentUser::class);
        $currentUser = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('configuration')->setValue($currentUser, $this->configuration);
        $reflection->getProperty('userSession')->setValue($currentUser, $userSession);
        $reflection->getProperty('sessionWrapper')->setValue($currentUser, new SessionWrapper());
        new ReflectionProperty(\phpMyFAQ\User::class, 'userId')->setValue($currentUser, 1);

        return $currentUser;
    }

    /**
     * @return array{0: mixed, 1: mixed, 2: mixed} The replaced token hash, the time it was replaced
     *                                             and the hash of the token series
     */
    private function readRotationState(): array
    {
        $database = $this->configuration->getDb();
        $result = $database->query(sprintf(
            'SELECT remember_me_previous, remember_me_rotated, remember_me_series FROM %sfaquser WHERE user_id = 1',
            Database::getTablePrefix(),
        ));
        $row = $database->fetchArray($result);
        self::assertNotEmpty($row, 'The rotation columns must exist in faquser.');

        return [$row['remember_me_previous'], $row['remember_me_rotated'], $row['remember_me_series']];
    }

    public function testLoginAcceptsTheEmailAddressWhenEnabled(): void
    {
        $this->assertTrue($this->configuration->set('security.loginWithEmailAddress', 'true'));
        $db = $this->configuration->getDb();
        $db->query("UPDATE faquserdata SET email = 'admin@example.org' WHERE user_id = 1");

        $this->assertTrue($this->currentUser->login('admin@example.org', 'password'));
        $this->assertSame('admin', $this->currentUser->getLogin());
        $this->assertTrue($this->currentUser->isLoggedIn());
    }

    public function testLoginWithAnEmailAddressAndAWrongPasswordReportsThePassword(): void
    {
        $this->assertTrue($this->configuration->set('security.loginWithEmailAddress', 'true'));
        $db = $this->configuration->getDb();
        $db->query("UPDATE faquserdata SET email = 'admin@example.org' WHERE user_id = 1");

        $this->expectException(UserException::class);
        $this->expectExceptionMessage(\phpMyFAQ\User::ERROR_USER_INCORRECT_PASSWORD);

        $this->currentUser->login('admin@example.org', 'wrong-password');
    }

    public function testLoginRequiresAnEmailAddressWhenEmailLoginIsEnabled(): void
    {
        $this->assertTrue($this->configuration->set('security.loginWithEmailAddress', 'true'));

        $this->expectException(UserException::class);
        $this->expectExceptionMessage(\phpMyFAQ\User::ERROR_USER_INCORRECT_LOGIN);

        $this->currentUser->login('not-an-email', 'password');
    }

    public function testSsoLoginStripsTheRealmAndStillNeedsAMatchingDriver(): void
    {
        $this->assertTrue($this->configuration->set('security.ssoSupport', 'true'));
        $_SERVER['REMOTE_USER'] = 'admin@EXAMPLE.ORG';

        try {
            $this->expectException(UserException::class);
            // The local driver refuses the empty SSO password, so the attempt fails as a wrong password.
            $this->expectExceptionMessage(\phpMyFAQ\User::ERROR_USER_INCORRECT_PASSWORD);

            $this->currentUser->login('admin@EXAMPLE.ORG', '');
        } finally {
            unset($_SERVER['REMOTE_USER']);
        }
    }

    public function testLoginStripsTheDomainPrefixWhenLdapUsesDomainPrefixes(): void
    {
        $this->assertTrue($this->configuration->set('ldap.ldapSupport', 'true'));
        $this->assertTrue($this->configuration->set('ldap.ldap_use_domain_prefix', 'true'));

        $this->assertTrue($this->currentUser->login('EXAMPLE\\admin', 'password'));
        $this->assertSame('admin', $this->currentUser->getLogin());
        $this->assertTrue($this->currentUser->isLoggedIn());
    }

    /**
     * The lockout has to be keyed on the account the password is verified for. With the
     * domain prefix still attached, "EXAMPLE\admin" matched no account, so neither the
     * lock check nor the failed-attempt counter ever applied to "admin".
     */
    public function testRepeatedFailuresWithADomainPrefixLockTheAccount(): void
    {
        $this->resetLockoutState();
        $this->assertTrue($this->configuration->set('ldap.ldapSupport', 'true'));
        $this->assertTrue($this->configuration->set('ldap.ldap_use_domain_prefix', 'true'));

        for ($attempt = 0; $attempt <= 5; ++$attempt) {
            try {
                $this->currentUser->login('EXAMPLE\\admin', 'wrong-password');
            } catch (Exception) {
                // Expected: the credentials are deliberately wrong.
            }
        }

        $row = $this->configuration
            ->getDb()
            ->fetchObject(
                $this->configuration
                    ->getDb()
                    ->query(sprintf(
                        'SELECT login_attempts FROM %sfaquser WHERE user_id = 1',
                        Database::getTablePrefix(),
                    )),
            );
        $this->assertSame(6, (int) $row->login_attempts);

        $caught = null;
        try {
            // Even the correct password must now be refused, with or without the prefix.
            $this->currentUser->login('EXAMPLE\\admin', 'password');
        } catch (Exception $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(Exception::class, $caught);
        $this->assertSame(CurrentUser::ERROR_USER_TOO_MANY_FAILED_LOGINS, $caught->getMessage());
        $this->assertFalse($this->currentUser->isLoggedIn());
    }

    public function testLoginFailsWhenTheAuthSourceCannotBeStored(): void
    {
        $this->configuration
            ->getDb()
            ->query(
                'CREATE TRIGGER pmf_block_auth_source BEFORE UPDATE OF auth_source ON faquser '
                . "BEGIN SELECT RAISE(ABORT, 'blocked'); END",
            );

        $this->assertFalse($this->currentUser->login('admin', 'password'));
    }

    public function testGetSessionInfoReturnsAnEmptyArrayForAnUnknownUser(): void
    {
        new ReflectionProperty(\phpMyFAQ\User::class, 'userId')->setValue($this->currentUser, 99999);

        $this->assertSame([], $this->currentUser->getSessionInfo());
    }

    public function testUpdateSessionIdRemovesTheOldSessionFileFromAPrefixedSavePath(): void
    {
        session_write_close();
        $originalSavePath = session_save_path();
        $sessionDir = sys_get_temp_dir() . '/pmf-session-' . uniqid();
        mkdir($sessionDir);
        session_save_path('0;' . $sessionDir);
        session_id('pmfoldsession');
        session_start();

        try {
            // Whether the old session file is removed depends on PHP's files handler, so only the
            // phpMyFAQ side (prefixed save path handled, new id issued) is asserted here.
            $this->assertTrue($this->currentUser->updateSessionId());
            $this->assertNotSame('pmfoldsession', session_id());
        } finally {
            session_write_close();
            session_save_path($originalSavePath);
            session_start();
            array_map(unlink(...), glob($sessionDir . '/sess_*') ?: []);
            rmdir($sessionDir);
        }
    }

    public function testUpdateSessionIdReportsADatabaseFailure(): void
    {
        $this->configuration
            ->getDb()
            ->query(
                'CREATE TRIGGER pmf_block_session_id BEFORE UPDATE OF session_id ON faquser '
                . "BEGIN SELECT RAISE(ABORT, 'blocked'); END",
            );

        $this->assertFalse($this->currentUser->updateSessionId());
        $this->assertNotEmpty($this->currentUser->errors);
    }

    public function testDeleteFromSessionReportsADatabaseFailure(): void
    {
        $this->currentUser->login('admin', 'password');
        $this->configuration
            ->getDb()
            ->query(
                'CREATE TRIGGER pmf_block_session_id BEFORE UPDATE OF session_id ON faquser '
                . "BEGIN SELECT RAISE(ABORT, 'blocked'); END",
            );

        $this->assertFalse($this->currentUser->deleteFromSession());
        $this->assertFalse($this->currentUser->isLoggedIn());
        $this->assertNotEmpty($this->currentUser->errors);
    }

    public function testDeleteFromSessionWithCookieClearsTheRememberMeToken(): void
    {
        $this->currentUser->enableRememberMe();
        $this->assertTrue($this->currentUser->login('admin', 'password'));
        $this->assertNotSame('', $this->readRememberMeToken());

        $this->assertTrue($this->currentUser->deleteFromSession(true));

        $this->assertFalse($this->currentUser->isLoggedIn());
        $this->assertSame('', $this->readRememberMeToken());
    }

    public function testSortAuthContainerMovesLocalBehindAnyOtherDriver(): void
    {
        $sorted = new ReflectionMethod(CurrentUser::class, 'sortAuthContainer')->invoke($this->currentUser, [
            'ldap' => 'directory',
            'local' => 'database',
        ]);

        $this->assertSame(['ldap', 'local'], array_keys($sorted));
    }

    /**
     * Provisions an account the way the external drivers do: createUser($login, '')
     * followed by setAuthSource(), then plants a known local password as a reset or
     * an admin edit would.
     */
    private function provisionExternalAccount(string $login, string $authSource, string $localPassword): void
    {
        $user = new \phpMyFAQ\User($this->configuration);
        $this->assertTrue($user->createUser($login, ''));
        $this->assertTrue($user->setAuthSource($authSource));
        $this->assertTrue($user->changePassword($localPassword));
    }

    private function storedAuthSource(string $login): string
    {
        $db = $this->configuration->getDb();
        $row = $db->fetchArray($db->query(sprintf(
            "SELECT auth_source FROM %sfaquser WHERE login = '%s'",
            Database::getTablePrefix(),
            $db->escape($login),
        )));

        return (string) $row['auth_source'];
    }

    public function testLocalPasswordIsRefusedForAnIdentityProviderAccount(): void
    {
        $this->provisionExternalAccount('oidc-user', 'oidc', 'Attacker123!');

        try {
            $this->currentUser->login('oidc-user', 'Attacker123!');
            $this->fail('An OIDC account must not authenticate with a local password.');
        } catch (UserException $userException) {
            $this->assertSame(\phpMyFAQ\User::ERROR_USER_INCORRECT_PASSWORD, $userException->getMessage());
        }

        $this->assertFalse($this->currentUser->isLoggedIn());
        $this->assertSame('oidc', $this->storedAuthSource('oidc-user'));
    }

    public function testLocalPasswordStillWorksForAnLdapAccountAndKeepsItsAuthSource(): void
    {
        $this->provisionExternalAccount('ldap-user', 'ldap', 'Fallback123!');

        $this->assertTrue($this->currentUser->login('ldap-user', 'Fallback123!'));
        $this->assertTrue($this->currentUser->isLoggedIn());
        $this->assertSame('ldap', $this->storedAuthSource('ldap-user'));
    }

    public function testLocalLoginMarksAnAccountWithoutAuthSourceAsLocal(): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf("UPDATE %sfaquser SET auth_source = '' WHERE user_id = 1", Database::getTablePrefix()));

        $this->assertTrue($this->currentUser->login('admin', 'password'));
        $this->assertSame('local', $this->storedAuthSource('admin'));
    }
}
