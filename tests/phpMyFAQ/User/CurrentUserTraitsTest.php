<?php

namespace phpMyFAQ\User;

use Monolog\Handler\TestHandler;
use phpMyFAQ\Auth\AuthDatabase;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Plugin\PluginException;
use phpMyFAQ\Session\SessionWrapper;
use PHPUnit\Framework\TestCase;

class CurrentUserTraitsTest extends TestCase
{
    private string $databaseFile;
    private Configuration $configuration;

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        session_id('');
        session_start();

        $this->databaseFile = tempnam(sys_get_temp_dir(), 'pmf-user-');
        self::assertNotFalse($this->databaseFile);
        self::assertTrue(copy(PMF_TEST_DIR . '/test.db', $this->databaseFile));

        $dbHandle = new Sqlite3();
        $dbHandle->connect($this->databaseFile, '', '');

        Database::setTablePrefix('');
        $this->configuration = new Configuration($dbHandle);
        $this->configuration->set('security.ipCheck', false);

        $_COOKIE = [];
        $_SERVER['REQUEST_TIME'] = 1_700_000_000;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    protected function tearDown(): void
    {
        $_COOKIE = [];
        unset($_SERVER['REQUEST_TIME'], $_SERVER['REMOTE_ADDR']);

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        Database::setTablePrefix('');

        if (isset($this->databaseFile) && file_exists($this->databaseFile)) {
            unlink($this->databaseFile);
        }

        parent::tearDown();
    }

    public function testCurrentUserClassUsesNewTraits(): void
    {
        $usedTraits = class_uses(CurrentUser::class);

        $this->assertContains(CurrentUserSessionLookupTrait::class, $usedTraits);
        $this->assertContains(CurrentUserAccountStateTrait::class, $usedTraits);
    }

    public function testGetCurrentUserGroupIdWithNullUserReturnsDefaultValues(): void
    {
        $result = CurrentUser::getCurrentUserGroupId(null);

        $this->assertSame([-1, [-1]], $result);
    }

    /**
     * @throws Exception
     */
    public function testGetCurrentUserGroupIdReturnsFallbackForEmptyMediumPermissionGroups(): void
    {
        $user = new CurrentUser($this->configuration);
        $user->getUserById(1);

        $permission = $this
            ->getMockBuilder(MediumPermission::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getUserGroups'])
            ->getMock();
        $permission->expects($this->once())->method('getUserGroups')->with(1)->willReturn([]);
        $user->perm = $permission;

        $this->assertSame([1, [-1]], CurrentUser::getCurrentUserGroupId($user));
    }

    /**
     * @throws PluginException
     * @throws Exception
     * @throws \Exception
     */
    public function testGetCurrentUserReturnsCurrentUserInstance(): void
    {
        $result = CurrentUser::getCurrentUser($this->configuration);

        $this->assertInstanceOf(CurrentUser::class, $result);
    }

    /**
     * @throws \Exception
     */
    public function testGetCurrentUserReturnsLoggedInUserFromSession(): void
    {
        $currentUser = new CurrentUser($this->configuration);
        $currentUser->login('admin', 'password');

        $result = CurrentUser::getCurrentUser($this->configuration);

        $this->assertTrue($result->isLoggedIn());
        $this->assertSame(1, $result->getUserId());
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testGetFromCookieReturnsCurrentUser(): void
    {
        $currentUser = new CurrentUser($this->configuration);
        $currentUser->login('admin', 'password');
        // The remember-me token is stored hashed at rest; the cookie carries the raw token.
        $currentUser->setRememberMe(hash('sha256', 'cookie-token'));
        $currentUser->deleteFromSession();

        $_COOKIE[UserSession::COOKIE_NAME_REMEMBER_ME] = 'cookie-token';

        $result = CurrentUser::getFromCookie($this->configuration);

        $this->assertInstanceOf(CurrentUser::class, $result);
        $this->assertTrue($result->isLoggedIn());
        $this->assertSame(1, $result->getUserId());
    }

    /**
     * @throws Exception
     */
    public function testGetFromCookieRejectsAnExpiredToken(): void
    {
        $currentUser = new CurrentUser($this->configuration);
        $currentUser->login('admin', 'password');
        $currentUser->setRememberMe(hash('sha256', 'cookie-token'));
        $currentUser->deleteFromSession();

        $this->configuration
            ->getDb()
            ->query(sprintf(
                'UPDATE faquser SET remember_me_expires = %d WHERE user_id = 1',
                $_SERVER['REQUEST_TIME'] - 1,
            ));

        $_COOKIE[UserSession::COOKIE_NAME_REMEMBER_ME] = 'cookie-token';

        $this->assertNull(CurrentUser::getFromCookie($this->configuration));
    }

    /**
     * @throws Exception
     */
    public function testGetFromCookieRejectsATokenIssuedWithoutExpiry(): void
    {
        $currentUser = new CurrentUser($this->configuration);
        $currentUser->login('admin', 'password');
        $currentUser->deleteFromSession();

        $this->configuration
            ->getDb()
            ->query(sprintf("UPDATE faquser SET remember_me = '%s', remember_me_expires = NULL WHERE user_id = 1", hash(
                'sha256',
                'cookie-token',
            )));

        $_COOKIE[UserSession::COOKIE_NAME_REMEMBER_ME] = 'cookie-token';

        $this->assertNull(CurrentUser::getFromCookie($this->configuration));
    }

    /**
     * @throws Exception
     */
    public function testGetFromCookieRejectsATokenAfterAPasswordChange(): void
    {
        $currentUser = new CurrentUser($this->configuration);
        $currentUser->login('admin', 'password');
        $currentUser->setRememberMe(hash('sha256', 'cookie-token'));
        $currentUser->deleteFromSession();

        $this->assertTrue($currentUser->changePassword('password'));

        $_COOKIE[UserSession::COOKIE_NAME_REMEMBER_ME] = 'cookie-token';

        $this->assertNull(CurrentUser::getFromCookie($this->configuration));
    }

    /**
     * @throws Exception
     */
    public function testGetFromCookieReplacesTheTokenItWasGiven(): void
    {
        $this->issueRememberMeToken('cookie-token');
        $_COOKIE[UserSession::COOKIE_NAME_REMEMBER_ME] = 'cookie-token';

        $this->assertInstanceOf(CurrentUser::class, CurrentUser::getFromCookie($this->configuration));

        $row = $this->readAdminRow();
        $this->assertNotSame('', (string) $row['remember_me']);
        $this->assertNotSame(hash('sha256', 'cookie-token'), $row['remember_me']);
        $this->assertSame(hash('sha256', 'cookie-token'), $row['remember_me_previous']);
        $this->assertSame($_SERVER['REQUEST_TIME'], (int) $row['remember_me_rotated']);
        $this->assertSame($_SERVER['REQUEST_TIME'] + 1_209_600, (int) $row['remember_me_expires']);
    }

    /**
     * Several tabs restoring at once all present the token the first of them replaces.
     *
     * @throws Exception
     */
    public function testGetFromCookieAcceptsTheReplacedTokenWithinTheGracePeriod(): void
    {
        $this->issueRememberMeToken('cookie-token');
        $_COOKIE[UserSession::COOKIE_NAME_REMEMBER_ME] = 'cookie-token';
        CurrentUser::getFromCookie($this->configuration);
        $tokenAfterRotation = $this->readAdminRow()['remember_me'];

        $_SERVER['REQUEST_TIME'] += 60;
        $result = CurrentUser::getFromCookie($this->configuration);

        $this->assertInstanceOf(CurrentUser::class, $result);
        $this->assertTrue($result->isLoggedIn());
        $this->assertSame(1, $result->getUserId());
        $this->assertSame($tokenAfterRotation, $this->readAdminRow()['remember_me']);
    }

    /**
     * @throws Exception
     */
    public function testGetFromCookieRevokesAllPersistentLoginsWhenAReplacedTokenIsReused(): void
    {
        $logHandler = new TestHandler();
        $this->configuration->getLogger()->pushHandler($logHandler);

        $this->issueRememberMeToken('cookie-token');
        $_COOKIE[UserSession::COOKIE_NAME_REMEMBER_ME] = 'cookie-token';
        CurrentUser::getFromCookie($this->configuration);

        $_SERVER['REQUEST_TIME'] += 61;
        $this->assertNull(CurrentUser::getFromCookie($this->configuration));

        $row = $this->readAdminRow();
        $this->assertNull($row['remember_me']);
        $this->assertNull($row['remember_me_expires']);
        $this->assertNull($row['remember_me_previous']);
        $this->assertNull($row['remember_me_rotated']);
        $this->assertNull($row['remember_me_series']);
        $this->assertNull($row['session_id']);
        $this->assertTrue($logHandler->hasWarningThatContains('remember-me token was reused'));
    }

    /**
     * Between the token lookup and its replacement another request can revoke the token, e.g.
     * a logout or a password change. The lookup alone must not establish a session then.
     *
     * @throws Exception
     */
    public function testGetFromCookieRefusesTheLoginWhenTheTokenCouldNotBeReplaced(): void
    {
        $this->issueRememberMeToken('cookie-token');
        $_COOKIE[UserSession::COOKIE_NAME_REMEMBER_ME] = 'cookie-token';
        // Lets the replacement match no row, as if the token were gone since the lookup.
        $this->configuration
            ->getDb()
            ->query(
                'CREATE TRIGGER pmf_lose_rotation BEFORE UPDATE OF remember_me ON faquser '
                . 'WHEN NEW.remember_me IS NOT NULL BEGIN SELECT RAISE(IGNORE); END',
            );

        $this->assertNull(CurrentUser::getFromCookie($this->configuration));
        $this->assertNull($this->readAdminRow()['session_id']);
    }

    /**
     * @throws Exception
     */
    public function testGetFromCookieRejectsAnUnknownTokenWithoutRevokingAnything(): void
    {
        $this->issueRememberMeToken('cookie-token');
        $_COOKIE[UserSession::COOKIE_NAME_REMEMBER_ME] = 'some-other-token';

        $this->assertNull(CurrentUser::getFromCookie($this->configuration));
        $this->assertSame(hash('sha256', 'cookie-token'), $this->readAdminRow()['remember_me']);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testGetCurrentUserPrefersTheSessionAndLeavesTheRememberMeTokenAlone(): void
    {
        $currentUser = new CurrentUser($this->configuration);
        $currentUser->login('admin', 'password');
        $currentUser->setRememberMe(hash('sha256', 'cookie-token'));
        $_COOKIE[UserSession::COOKIE_NAME_REMEMBER_ME] = 'cookie-token';
        $before = $this->readAdminRow();

        $_SERVER['REQUEST_TIME'] += 30;
        $result = CurrentUser::getCurrentUser($this->configuration);

        $this->assertTrue($result->isLoggedIn());
        $this->assertSame(1, $result->getUserId());
        $this->assertSame($before, $this->readAdminRow());
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testGetCurrentUserFallsBackToTheCookieWithoutAValidSession(): void
    {
        $this->issueRememberMeToken('cookie-token');
        $_COOKIE[UserSession::COOKIE_NAME_REMEMBER_ME] = 'cookie-token';

        $result = CurrentUser::getCurrentUser($this->configuration);

        $this->assertTrue($result->isLoggedIn());
        $this->assertSame(1, $result->getUserId());
    }

    /**
     * Logs the admin in, stores the hash of the given remember-me token and drops the session,
     * so only the cookie can restore the login.
     *
     * @throws Exception
     */
    private function issueRememberMeToken(string $token): void
    {
        $currentUser = new CurrentUser($this->configuration);
        $currentUser->login('admin', 'password');
        $currentUser->setRememberMe(hash('sha256', $token));
        $currentUser->deleteFromSession();
    }

    /**
     * @return array<string, mixed>
     */
    private function readAdminRow(): array
    {
        $db = $this->configuration->getDb();
        $result = $db->query(
            'SELECT remember_me, remember_me_expires, remember_me_previous, remember_me_rotated, remember_me_series, session_id, '
            . 'session_timestamp, last_login FROM faquser WHERE user_id = 1',
        );
        $row = $db->fetchArray($result);
        self::assertNotEmpty($row, 'The rotation columns must exist in faquser.');

        return $row;
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testGetFromSessionNeverRestoresTheAnonymousUser(): void
    {
        $sessionWrapper = new SessionWrapper();
        $sessionWrapper->set(CurrentUser::SESSION_CURRENT_USER, -1);
        $sessionWrapper->set(CurrentUser::SESSION_ID_TIMESTAMP, $_SERVER['REQUEST_TIME']);
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "UPDATE faquser SET session_id = '%s', session_timestamp = %d WHERE user_id = -1",
                session_id(),
                $_SERVER['REQUEST_TIME'],
            ));

        $this->assertNull(CurrentUser::getFromSession($this->configuration));
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testLoginRefusesADriverAcceptedLoginWithoutALocalAccount(): void
    {
        $driver = $this->createStub(AuthDatabase::class);
        $driver->method('isValidLogin')->willReturn(1);
        $driver->method('checkCredentials')->willReturn(true);

        $currentUser = new CurrentUser($this->configuration);
        $currentUser->addAuth($driver, 'sso');

        try {
            $currentUser->login('ghost-user', '');
            $this->fail('A login without a local account must not succeed.');
        } catch (UserException $exception) {
            $this->assertSame(CurrentUser::ERROR_USER_INCORRECT_LOGIN, $exception->getMessage());
        }

        $this->assertFalse($currentUser->isLoggedIn());
        $this->assertSame(-1, $currentUser->getUserId());
        $this->assertNull(CurrentUser::getFromSession($this->configuration));
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testGetFromSessionReturnsNullWhenSessionIdDoesNotMatch(): void
    {
        $currentUser = new CurrentUser($this->configuration);
        $currentUser->login('admin', 'password');
        $this->configuration->getDb()->query("UPDATE faquser SET session_id = 'stale-session' WHERE user_id = 1");

        $this->assertNull(CurrentUser::getFromSession($this->configuration));
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testGetFromSessionRemovesATimedOutUserFromTheSession(): void
    {
        $currentUser = new CurrentUser($this->configuration);
        $currentUser->login('admin', 'password');

        $sessionWrapper = new SessionWrapper();
        $sessionWrapper->set(
            CurrentUser::SESSION_ID_TIMESTAMP,
            $_SERVER['REQUEST_TIME'] - ((PMF_AUTH_TIMEOUT + 1) * 60),
        );

        $this->assertNull(CurrentUser::getFromSession($this->configuration));
        $this->assertFalse($sessionWrapper->has(CurrentUser::SESSION_CURRENT_USER));
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testGetFromSessionReturnsNullWhenTheClientIpChangedAndIpCheckIsEnabled(): void
    {
        $currentUser = new CurrentUser($this->configuration);
        $currentUser->login('admin', 'password');
        $this->configuration->set('security.ipCheck', true);
        $this->configuration->getDb()->query("UPDATE faquser SET ip = '10.0.0.1' WHERE user_id = 1");

        $this->assertNull(CurrentUser::getFromSession($this->configuration));
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testGetFromSessionRenewsATimedOutSessionId(): void
    {
        $currentUser = new CurrentUser($this->configuration);
        $currentUser->login('admin', 'password');

        $sessionWrapper = new SessionWrapper();
        $sessionWrapper->set(CurrentUser::SESSION_ID_TIMESTAMP, $_SERVER['REQUEST_TIME'] - 120);

        $result = CurrentUser::getFromSession($this->configuration);

        $this->assertInstanceOf(CurrentUser::class, $result);
        $this->assertTrue($result->isLoggedIn());
        $this->assertSame($_SERVER['REQUEST_TIME'], (int) $sessionWrapper->get(CurrentUser::SESSION_ID_TIMESTAMP));
    }

    /**
     * @throws Exception
     */
    public function testIsBlockedReturnsTrueForBlockedUser(): void
    {
        $this->configuration->getDb()->query("UPDATE faquser SET account_status = 'blocked' WHERE user_id = 1");

        $user = new CurrentUser($this->configuration);
        $user->getUserById(1, true);

        $this->assertTrue($user->isBlocked());
    }
}
