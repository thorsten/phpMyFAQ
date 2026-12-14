<?php

/**
 * Manages the authentication process using PHP sessions.
 * The CurrentUser class is an extension of the User class.
 * It provides methods to manage user authentication using multiple database accesses.
 * There are three ways of making a new current user object, using the login(), getFromSession(), getFromCookie() or
 * manually. login(), getFromSession() and getFromCookie() may be combined.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Lars Tiedemann <php@larstiedemann.de>
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2005-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2005-09-28
 */

declare(strict_types=1);

namespace phpMyFAQ\User;

use phpMyFAQ\Auth\AuthDriverInterface;
use phpMyFAQ\Auth\AuthException;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Filter;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Session\SessionWrapper;
use phpMyFAQ\User;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Request;

/* user defined constants */
define('SESSION_CURRENT_USER', 'CURRENT_USER');
define('SESSION_ID_TIMESTAMP', 'SESSION_TIMESTAMP');

/**
 * Class CurrentUser
 *
 * @package   phpMyFAQ
 * @author    Lars Tiedemann <php@larstiedemann.de>
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2005-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2005-09-28
 */
class CurrentUser extends User
{
    private const int PMF_REMEMBER_ME_EXPIRED_TIME = 1209600; // 2 weeks

    private bool $loggedIn = false;

    /**
     * Specifies the timeout for the session in minutes. If the session ID was
     * not updated for the last $this->sessionTimeout minutes, the CurrentUser
     * will be logged out automatically if no cookie was set.
     */
    private int $sessionTimeout = PMF_AUTH_TIMEOUT;

    /**
     * The Session class object
     */
    private readonly UserSession $userSession;

    /**
     * The Session wrapper for Symfony Session
     */
    private readonly SessionWrapper $sessionWrapper;

    /**
     * Specifies the timeout for the session-ID in minutes. If the session ID
     * was not updated for the last $this->sessionIdTimeout minutes, it will
     * be updated. If set to 0, the session ID will be updated on every click.
     * The session ID timeout must not be greater than Session timeout.
     */
    private int $sessionIdTimeout = 1;

    /**
     * Remember me activated or deactivated.
     */
    private bool $rememberMe = false;

    /**
     * Number of failed login attempts
     */
    private int $loginAttempts = 0;

    /**
     * Number of failed attempts tolerated before the account is locked out.
     */
    private const int MAX_LOGIN_ATTEMPTS = 5;

    /**
     * Lockout time in seconds
     */
    private int $lockoutTime = 600;

    /**
     * Constructor.
     *
     * @throws Exception
     * @throws \Exception
     */
    public function __construct(Configuration $configuration)
    {
        parent::__construct($configuration);
        $this->userSession = new UserSession($configuration);
        $this->sessionWrapper = new SessionWrapper();
    }

    /**
     * Checks the given login and password in all auth-objects.
     * Returns true for success, otherwise false.
     * On success, the CurrentUser instance will be labeled as logged in.
     * The name of the successful auth container will be stored in the user table.
     * A new auth object may be added by using addAuth() method.
     * The given password must not be encrypted, since the auth object takes care of the encryption method.
     *
     * @param string $login Login name
     * @param string $password Password
     * @throws Exception
     * @throws \Exception
     */
    public function login(string $login, #[SensitiveParameter] string $password): bool
    {
        $request = Request::createFromGlobals();

        // Check if the login is an email address and convert it to a username if needed
        if (
            $this->configuration->get(item: 'security.loginWithEmailAddress')
            && Filter::filterVar($login, FILTER_VALIDATE_EMAIL)
        ) {
            $userId = $this->getUserIdByEmail($login);
            $this->getUserById($userId);
            $login = $this->getLogin();
        }

        // First check for brute force attack. An unknown login leaves the user-ID at
        // its -1 default, which is the guest account, so the lockout bookkeeping is
        // skipped entirely rather than being applied to the wrong row.
        $userExists = $this->getUserByLogin($login);
        if ($userExists && $this->isFailedLastLoginAttempt()) {
            throw new Exception(parent::ERROR_USER_TOO_MANY_FAILED_LOGINS);
        }

        // Extract domain if LDAP is active and ldap_use_domain_prefix is true
        if (
            $this->configuration->isLdapActive()
            && $this->configuration->get(item: 'ldap.ldap_use_domain_prefix')
            && '' !== $password
            && ($pos = strpos($login, '\\')) !== false
        ) {
            $optData['domain'] = $pos !== 0 ? substr($login, 0, $pos) : '';
            $login = substr($login, $pos + 1);
        }

        // Handle SSO authentication
        if (
            $this->configuration->get(item: 'security.ssoSupport')
            && $request->server->get('REMOTE_USER')
            && '' === $password
        ) {
            $login = strtok($login, '@\\');
        }

        // Attempt to authenticate a user by login and password
        $this->authContainer = $this->sortAuthContainer($this->authContainer);
        foreach ($this->authContainer as $authSource => $auth) {
            try {
                if ($auth->isValidLogin($login, $optData ?? []) === 0) {
                    continue; // Login does not exist, try the next auth method
                }

                if (!$auth->checkCredentials($login, $password, $optData ?? [])) {
                    continue; // Incorrect password, try the next auth method
                }
            } catch (AuthException $authException) {
                // Auth drivers report a rejected login by throwing rather than by
                // returning false. Letting that escape would skip the failed-login
                // bookkeeping below, which is what kept the lockout from ever firing.
                $this->configuration
                    ->getLogger()
                    ->info(sprintf('Authentication via %s failed: %s', $authSource, $authException->getMessage()));
                continue;
            }

            // Login successful, proceed with post-login actions
            $this->getUserByLogin($login);
            if ((int) $this->getUserData('twofactor_enabled') !== 1) {
                $this->setLoggedIn(true);
                $this->updateSessionId(true);
                $this->saveToSession();
            }

            if ($this->rememberMe) {
                // A remember-me cookie is a password-equivalent credential: getFromCookie()
                // grants a full session for it without a second factor. For a 2FA account it
                // must therefore not be issued until the token step has succeeded, otherwise
                // an attacker who only holds the password could obtain the cookie here and
                // replay it to bypass 2FA. The controllers re-issue it via
                // issueRememberMeCookie() once the second factor is verified.
                if ((int) $this->getUserData('twofactor_enabled') !== 1) {
                    $this->issueRememberMeCookie();
                }
            }

            if (!$this->setAuthSource($authSource)) {
                $this->setSuccess(false);
                return false;
            }

            if ((int) $this->getUserData('twofactor_enabled') !== 1) {
                $this->setSuccess(true);
            }

            return true; // Login successful
        }

        // No successful login: count the attempt so the lockout in
        // isFailedLastLoginAttempt() can fire. This used to be gated on
        // security.loginWithEmailAddress, which defaults to false and therefore left
        // the lockout inert on a default installation.
        if ($userExists) {
            $this->setLoginAttempt();
        }

        if (
            $this->configuration->get(item: 'security.loginWithEmailAddress')
            && !Filter::filterVar($login, FILTER_VALIDATE_EMAIL)
        ) {
            throw new Exception(parent::ERROR_USER_INCORRECT_LOGIN);
        }

        if (!$this->isFailedLastLoginAttempt()) {
            throw new Exception(parent::ERROR_USER_INCORRECT_PASSWORD);
        }

        return false;
    }

    /**
     * Verifies a password against the current user's stored credentials.
     *
     * This is the step-up check used before security-sensitive changes such as a
     * password change: it re-authenticates the already logged-in user without
     * altering the session. Auth drivers report a rejected credential by throwing,
     * so any exception is treated as "not verified". An empty password never
     * verifies.
     */
    public function verifyPassword(#[SensitiveParameter] string $password): bool
    {
        if ($password === '') {
            return false;
        }

        $login = $this->getLogin();

        foreach ($this->authContainer as $auth) {
            try {
                if ($auth->checkCredentials($login, $password)) {
                    return true;
                }
            } catch (AuthException $authException) {
                $this->configuration
                    ->getLogger()
                    ->info(sprintf('Password verification failed: %s', $authException->getMessage()));
            }
        }

        return false;
    }

    /**
     * Returns true if CurrentUser is logged in, otherwise false.
     */
    public function isLoggedIn(): bool
    {
        return $this->loggedIn;
    }

    /**
     * Returns true if the "Complete secured FAQ" mode (security.enableLoginOnly)
     * is enabled and this user is not logged in. Every entry point that serves
     * FAQ content without passing through index.php or a controller has to
     * refuse the request in that case.
     */
    public function isBlockedByLoginOnlyMode(): bool
    {
        return !$this->loggedIn && true === $this->configuration->get(item: 'security.enableLoginOnly');
    }

    /**
     * Records a failed second-factor attempt.
     *
     * The token step is part of the login, so its failures consume the same
     * per-account budget as failed passwords. Keeping the count in the database
     * rather than in the session is what makes the throttle effective: an attacker
     * who already holds the password could otherwise reset a session counter at
     * will, simply by authenticating again to obtain a fresh session.
     */
    public function twoFactorFailure(): bool
    {
        return (bool) $this->setLoginAttempt();
    }

    /**
     * Returns true while the account is locked out of the second-factor step.
     *
     * Unlike the password lockout this deliberately ignores the client IP. Reaching
     * this step means the password is already known, so allowing a different IP to
     * start from a clean budget would hand the attacker an unlimited number of
     * guesses for the price of a proxy.
     */
    public function isTwoFactorLockedOut(): bool
    {
        return $this->hasExceededLoginAttempts(null);
    }

    /**
     * Returns true while the account is locked out of step-up verification.
     *
     * Step-up checks (re-entering the current password before a security-sensitive
     * change such as disabling the second factor) share the per-account failure
     * budget of the login. The client IP is ignored on purpose: the caller already
     * holds a session, so a new IP must not grant a fresh set of guesses.
     */
    public function isStepUpLockedOut(): bool
    {
        return $this->hasExceededLoginAttempts(null);
    }

    /**
     * Records a failed step-up verification against the account.
     *
     * The counter lives in the database, so it survives re-authentication and new
     * sessions, and it locks the login as well once the budget is exhausted.
     */
    public function stepUpFailure(): bool
    {
        return (bool) $this->setLoginAttempt();
    }

    /**
     * Clears the failure budget after a successful step-up verification.
     */
    public function stepUpSuccess(): bool
    {
        return $this->setSuccess(true);
    }

    /**
     * Sets loggedIn to true if the 2FA-auth was successful and saves the login to session.
     *
     * setSuccess() clears the failed-attempt counter, so a completed second factor
     * is the only thing that releases the lockout early.
     */
    public function twoFactorSuccess(): bool
    {
        $this->setLoggedIn(true);
        $this->updateSessionId(true);
        $this->saveToSession();
        $this->setSuccess(true);

        return true;
    }

    /**
     * Sets loggedIn to false and deletes the login from session.
     */
    public function setLoggedIn(bool $loggedIn): void
    {
        $this->loggedIn = $loggedIn;
    }

    /**
     * Returns true if the user is a local user, otherwise false.
     */
    public function isLocalUser(): bool
    {
        $query = sprintf(
            "SELECT auth_source FROM %sfaquser WHERE auth_source = 'local' AND user_id = %d",
            Database::getTablePrefix(),
            $this->getUserId(),
        );

        $result = $this->configuration->getDb()->query($query);

        return (bool) $this->configuration->getDb()->fetchRow($result);
    }

    public function isBlocked(): bool
    {
        $query = sprintf(
            'SELECT account_status FROM %sfaquser WHERE user_id = %d',
            Database::getTablePrefix(),
            $this->getUserId(),
        );

        $result = $this->configuration->getDb()->query($query);
        $row = $this->configuration->getDb()->fetchRow($result);

        return $row === 'blocked';
    }

    /**
     * Returns false if the CurrentUser object stored in the session is valid and not timed out.
     * There are two parameters for session timeouts: $this->sessionTimeout and $this->sessionIdTimeout.
     */
    public function sessionIsTimedOut(): bool
    {
        return $this->sessionTimeout <= $this->sessionAge();
    }

    /**
     * Returns false if the session-ID is not timed out.
     */
    public function sessionIdIsTimedOut(): bool
    {
        return $this->sessionIdTimeout <= $this->sessionAge();
    }

    /**
     * Returns the age of the current session-ID in minutes.
     */
    public function sessionAge(): float
    {
        if (!$this->sessionWrapper->has(SESSION_ID_TIMESTAMP)) {
            return 0;
        }

        $requestTime = Request::createFromGlobals()->server->get('REQUEST_TIME');
        $sessionTimestamp = $this->sessionWrapper->get(SESSION_ID_TIMESTAMP);
        return ($requestTime - $sessionTimestamp) / 60;
    }

    /**
     * Returns an associative array with session information stored
     * in the user table. The array has the following keys:
     * session_id, session_timestamp and ip.
     *
     * @return array<string>
     */
    public function getSessionInfo(): array
    {
        $select = sprintf('
            SELECT
                session_id,
                session_timestamp,
                ip,
                success
            FROM
                %sfaquser
            WHERE
                user_id = %d', Database::getTablePrefix(), $this->getUserId());

        $res = $this->configuration->getDb()->query($select);
        if (!$res || $this->configuration->getDb()->numRows($res) != 1) {
            return [];
        }

        return $this->configuration->getDb()->fetchArray($res);
    }

    /**
     * Updates the session-ID, does not care about time-outs.
     * Store session information in the user table: session_id,
     * session_timestamp and ip.
     * Optionally, it should update the 'last login' time.
     * Returns true to success, otherwise false.
     *
     * @param bool $updateLastLogin Update the last login time?
     */
    public function updateSessionId(bool $updateLastLogin = false): bool
    {
        // renew the session-ID
        $oldSessionId = session_id();
        if (session_regenerate_id(true)) {
            $sessionPath = session_save_path();
            if (str_contains($sessionPath, ';')) {
                $sessionPath = substr($sessionPath, strpos($sessionPath, ';') + 1);
            }

            $sessionFilename = $sessionPath . '/sess_' . $oldSessionId;
            if (@file_exists($sessionFilename)) {
                @unlink($sessionFilename);
            }
        }

        // store session-ID age
        $this->sessionWrapper->set(SESSION_ID_TIMESTAMP, Request::createFromGlobals()->server->get('REQUEST_TIME'));

        $requestTime = Request::createFromGlobals()->server->get('REQUEST_TIME');

        // save session information in the user table
        $update = sprintf(
            "
            UPDATE
                %sfaquser
            SET
                session_id = '%s',
                session_timestamp = %d,
                %s
                ip = '%s'
            WHERE
                user_id = %d",
            Database::getTablePrefix(),
            session_id(),
            $requestTime,
            $updateLastLogin ? "last_login = '" . date(format: 'YmdHis', timestamp: $requestTime) . "'," : '',
            Request::createFromGlobals()->getClientIp(),
            $this->getUserId(),
        );

        $res = $this->configuration->getDb()->query($update);
        if (!$res) {
            $this->errors[] = $this->configuration->getDb()->error();

            return false;
        }

        return true;
    }

    /**
     * Saves the CurrentUser into the session. This method
     * may be called after a successful login.
     */
    public function saveToSession(): void
    {
        $this->sessionWrapper->set(SESSION_CURRENT_USER, $this->getUserId());
    }

    /**
     * Deletes the CurrentUser from the session. The user
     * will be logged out. Return true to success, otherwise false.
     */
    public function deleteFromSession(bool $deleteCookie = false): bool
    {
        // delete CurrentUser object from session
        $this->sessionWrapper->remove(SESSION_CURRENT_USER);

        // log CurrentUser out
        $this->setLoggedIn(false);

        // delete session-ID
        $update = sprintf(
            '
            UPDATE
                %sfaquser
            SET
                session_id = NULL
                %s
            WHERE
                user_id = %d',
            Database::getTablePrefix(),
            $deleteCookie ? ', remember_me = NULL' : '',
            $this->getUserId(),
        );

        $res = $this->configuration->getDb()->query($update);

        if (!$res) {
            $this->errors[] = $this->configuration->getDb()->error();

            return false;
        }

        if ($deleteCookie) {
            $this->userSession->setCookie(UserSession::COOKIE_NAME_REMEMBER_ME, '');
        }

        session_destroy();
        session_start();

        return true;
    }

    /**
     * Returns the current user object from cookie or session
     *
     * @throws Exception
     */
    public static function getCurrentUser(Configuration $configuration): CurrentUser
    {
        $user = self::getFromCookie($configuration);

        if (!$user instanceof CurrentUser) {
            $user = self::getFromSession($configuration);
        }

        if ($user instanceof CurrentUser) {
            $user->setLoggedIn(true);
        } else {
            $user = new CurrentUser($configuration);
        }

        return $user;
    }

    /**
     * Returns the current user ID and group IDs as an array, default values are -1
     *
     * @return array{0: int, 1: int[]}
     */
    public static function getCurrentUserGroupId(?CurrentUser $user = null): array
    {
        if (!is_null($user)) {
            $currentUser = $user->getUserId();
            if ($user->perm instanceof MediumPermission) {
                $currentGroups = $user->perm->getUserGroups($currentUser);
            } else {
                $currentGroups = [-1];
            }

            if ($currentGroups === []) {
                $currentGroups = [-1];
            }
        } else {
            $currentUser = -1;
            $currentGroups = [-1];
        }

        return [$currentUser, $currentGroups];
    }

    /**
     * This static method returns a valid CurrentUser object if there is one
     * in the session that is not timed out. The session-ID is updated if
     * necessary. The CurrentUser will be removed from the session if it is
     * timed out. If there is no valid CurrentUser in the session or the
     * session is timed out, null will be returned. If the session data is
     * correct, but there is no user found in the user table, false will be
     * returned. On success, a valid CurrentUser object is returned.
     *
     * @static
     * @throws Exception
     */
    public static function getFromSession(Configuration $configuration): ?CurrentUser
    {
        $sessionWrapper = new SessionWrapper();
        // there is no valid user object in session
        if (!$sessionWrapper->has(SESSION_CURRENT_USER) || !$sessionWrapper->has(SESSION_ID_TIMESTAMP)) {
            return null;
        }

        // create a new CurrentUser object
        $user = new self($configuration);
        $user->getUserById($sessionWrapper->get(SESSION_CURRENT_USER));

        // user object is timed out
        if ($user->sessionIsTimedOut()) {
            $user->deleteFromSession();
            $user->errors[] = 'Session timed out.';

            return null;
        }

        // session-id not found in user table
        $sessionInfo = $user->getSessionInfo();
        $sessionId = $sessionInfo['session_id'] ?? '';
        if ($sessionId === '' || $sessionId !== session_id()) {
            return null;
        }

        // check ip
        if (
            $configuration->get('security.ipCheck')
            && $sessionInfo['ip'] != Request::createFromGlobals()->getClientIp()
        ) {
            return null;
        }

        // session-id needs to be updated
        if ($user->sessionIdIsTimedOut()) {
            $user->updateSessionId();
        }

        // user is now logged in
        $user->loggedIn = true;
        // save current user to session and return the instance
        $user->saveToSession();

        return $user;
    }

    /**
     * This static method returns a valid CurrentUser object if there is one
     * in the cookie that is not timed out. The session-ID is updated then.
     * The CurrentUser will be removed from the session if it is
     * timed out. If there is no valid CurrentUser in the cookie or the
     * cookie is timed out, null will be returned. If the cookie is correct,
     * but there is no user found in the user table, false will be returned.
     * On success, a valid CurrentUser object is returned.
     *
     * @static
     * @throws Exception
     */
    public static function getFromCookie(Configuration $configuration): ?CurrentUser
    {
        $request = Request::createFromGlobals();
        if ($request->cookies->get(UserSession::COOKIE_NAME_REMEMBER_ME) === null) {
            return null;
        }

        // create a new CurrentUser object
        $user = new self($configuration);
        $user->getUserByCookie($request->cookies->get(UserSession::COOKIE_NAME_REMEMBER_ME));

        if (-1 === $user->getUserId()) {
            return null;
        }

        // sessionId needs to be updated
        $user->updateSessionId(true);
        // user is now logged in
        $user->loggedIn = true;
        // save current user to session and return the instance
        $user->saveToSession();

        return $user;
    }

    /**
     * Sets the number of minutes when the current user stored in
     * the session gets invalid.
     *
     * @param int $timeout Timeout
     */
    public function setSessionTimeout(int $timeout): void
    {
        $this->sessionTimeout = abs($timeout);
    }

    /**
     * Enables to "remember me" decision.
     */
    public function enableRememberMe(): void
    {
        $this->rememberMe = true;
    }

    /**
     * Sets the auth container
     */
    #[\Override]
    public function setAuthSource(string $authSource): bool
    {
        $update = sprintf(
            "UPDATE %sfaquser SET auth_source = '%s' WHERE user_id = %d",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($authSource),
            $this->getUserId(),
        );

        return (bool) $this->configuration->getDb()->query($update);
    }

    /**
     * Issues the remember-me cookie and stores its token in the database.
     *
     * This must only be called once authentication is fully complete. For accounts with
     * two-factor authentication that means after the second factor has been verified: the
     * remember-me token is a password-equivalent credential that grants a cookie-based login
     * via getFromCookie(), so issuing it before 2FA is completed would let an attacker who
     * only holds the password replay the cookie and bypass 2FA entirely.
     */
    public function issueRememberMeCookie(): void
    {
        $rememberMe = sha1(session_id());
        $this->setRememberMe($rememberMe);
        $this->userSession->setCookie(
            UserSession::COOKIE_NAME_REMEMBER_ME,
            $rememberMe,
            time() + self::PMF_REMEMBER_ME_EXPIRED_TIME,
        );
    }

    /**
     * Saves remember me token in the database.
     */
    public function setRememberMe(string $rememberMe): bool
    {
        $update = sprintf(
            "UPDATE %sfaquser SET remember_me = '%s' WHERE user_id = %d",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($rememberMe),
            $this->getUserId(),
        );

        return (bool) $this->configuration->getDb()->query($update);
    }

    /**
     * Sets login success/failure.
     */
    public function setSuccess(bool $success): bool
    {
        $loginState = (int) $success;
        $this->loginAttempts = 0;

        $update = sprintf(
            '
            UPDATE
                %sfaquser
            SET
                success = %d,
                login_attempts = %d
            WHERE
                user_id = %d',
            Database::getTablePrefix(),
            $loginState,
            $this->loginAttempts,
            $this->getUserId(),
        );

        return (bool) $this->configuration->getDb()->query($update);
    }

    /**
     * @param array<string> $token
     * @throws \JsonException
     */
    public function setTokenData(#[\SensitiveParameter] array $token): bool
    {
        $db = $this->configuration->getDb();
        $update = sprintf(
            "
            UPDATE
                %sfaquser
            SET
                refresh_token = '%s',
                access_token = '%s',
                code_verifier = '%s',
                jwt = '%s'
            WHERE
                user_id = %d",
            Database::getTablePrefix(),
            $db->escape($token['refresh_token']),
            $db->escape($token['access_token']),
            $db->escape($token['code_verifier']),
            $db->escape(json_encode($token['jwt'], JSON_THROW_ON_ERROR)),
            $this->getUserId(),
        );

        return (bool) $db->query($update);
    }

    /**
     * Sets IP and session timestamp plus lockout time, a success flag to
     * false.
     */
    protected function setLoginAttempt(): mixed
    {
        ++$this->loginAttempts;

        $update = sprintf(
            "
            UPDATE
                %sfaquser
            SET
                session_timestamp ='%s',
                ip = '%s',
                success = 0,
                login_attempts = login_attempts + 1
            WHERE
                user_id = %d",
            Database::getTablePrefix(),
            Request::createFromGlobals()->server->get('REQUEST_TIME'),
            Request::createFromGlobals()->getClientIp(),
            $this->getUserId(),
        );

        return $this->configuration->getDb()->query($update);
    }

    /**
     * Checks if the last login attempt from the current user failed.
     */
    protected function isFailedLastLoginAttempt(): bool
    {
        // Cast rather than pass through: an unavailable client IP has always been
        // compared as an empty string here, and must not be confused with the null
        // that means "count attempts from any IP".
        return $this->hasExceededLoginAttempts((string) Request::createFromGlobals()->getClientIp());
    }

    /**
     * Checks whether the account has burned through its failed-attempt budget
     * within the lockout window.
     *
     * @param string|null $clientIp Only count attempts from this IP, or from any IP when null.
     */
    private function hasExceededLoginAttempts(?string $clientIp): bool
    {
        $select = sprintf(
            "
            SELECT
                session_timestamp,
                ip,
                success,
                login_attempts
            FROM
                %sfaquser
            WHERE
                user_id = %d
            AND
                ('%d' - session_timestamp) <= %d
            %s
            AND
                success = 0
            AND
                login_attempts > %d",
            Database::getTablePrefix(),
            $this->getUserId(),
            Request::createFromGlobals()->server->get('REQUEST_TIME'),
            $this->lockoutTime,
            $clientIp === null ? '' : sprintf("AND ip = '%s'", $clientIp),
            self::MAX_LOGIN_ATTEMPTS,
        );

        $result = $this->configuration->getDb()->query($select);
        return $this->configuration->getDb()->numRows($result) !== 0;
    }

    /**
     * Sorts the auth container array.
     * @param AuthDriverInterface[] $authContainer
     * @return AuthDriverInterface[]
     */
    protected function sortAuthContainer(array $authContainer): array
    {
        uksort($authContainer, static function ($first, $second): int {
            if ($first === 'local') {
                return 1;
            }

            if ($second === 'local') {
                return -1;
            }

            return 0;
        });

        return $authContainer;
    }
}
