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

use phpMyFAQ\Auth;
use phpMyFAQ\Auth\AuthDriverInterface;
use phpMyFAQ\Auth\AuthException;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Enums\AuthenticationSourceType;
use phpMyFAQ\Filter;
use phpMyFAQ\Session\SessionWrapper;
use phpMyFAQ\User;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Request;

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
/* @mago-expect lint:too-many-methods - session, lockout and remember-me handling still live together; account-state split is in progress */
class CurrentUser extends User
{
    use CurrentUserAccountStateTrait;

    #[\Override]
    protected function accountStateConfiguration(): Configuration
    {
        return $this->configuration;
    }

    use CurrentUserSessionLookupTrait;

    public const string SESSION_CURRENT_USER = 'CURRENT_USER';
    public const string SESSION_ID_TIMESTAMP = 'SESSION_TIMESTAMP';

    private const int PMF_REMEMBER_ME_EXPIRED_TIME = 1_209_600; // 2 weeks

    /**
     * Seconds a replaced remember-me token still logs in. Requests sent at the same time
     * (several tabs restoring at once) all carry the token the first of them replaces.
     */
    private const int PMF_REMEMBER_ME_ROTATION_GRACE_TIME = 60;

    /**
     * A remember-me token is 64 hexadecimal characters. The first ones name its series: they
     * are kept when the token is replaced, so every token of one login is recognised as such
     * however often it was replaced since.
     */
    private const int PMF_REMEMBER_ME_SERIES_LENGTH = 16;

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
     * Failed attempts above this number lock the account for the lockout time.
     */
    private const int MAX_FAILED_LOGIN_ATTEMPTS = 5;

    /**
     * Number of failed login attempts
     */
    private int $loginAttempts = 0;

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
     * @throws UserException
     * @throws AuthException
     * @throws \Exception
     */
    public function login(string $login, #[SensitiveParameter] string $password): bool
    {
        $request = Request::createFromGlobals();

        // What the user typed decides the error message once the login has failed; $login
        // itself is replaced by the account's login name below.
        $enteredLogin = $login;

        // Check if the login is an email address and convert it to a username if needed
        if (
            true === $this->configuration->get(item: 'security.loginWithEmailAddress')
            && is_string(Filter::filterVar($login, FILTER_VALIDATE_EMAIL))
        ) {
            $userId = $this->getUserIdByEmail($login);
            $this->getUserById($userId);
            $login = $this->getLogin();
        }

        // Extract domain if LDAP is active and ldap_use_domain_prefix is true
        $optData = [];
        if (
            $this->configuration->isLdapActive()
            && true === $this->configuration->get(item: 'ldap.ldap_use_domain_prefix')
            && '' !== $password
            && ($pos = strpos($login, needle: '\\')) !== false
        ) {
            $optData['domain'] = $pos !== 0 ? substr($login, offset: 0, length: $pos) : '';
            $login = substr($login, $pos + 1);
        }

        // Handle SSO authentication
        if (
            true === $this->configuration->get(item: 'security.ssoSupport')
            && '' !== (string) $request->server->get('REMOTE_USER')
            && '' === $password
        ) {
            $ssoLogin = strtok($login, token: chr(64) . '\\');
            $login = $ssoLogin === false ? $login : $ssoLogin;
        }

        // Check for a brute force attack on the login the credentials are verified for, so
        // only once the domain prefix and the SSO realm are stripped: a lookup of the raw
        // "DOMAIN\login" finds no account and would skip the lockout for the real one.
        // An unknown login leaves the user-ID at its -1 default, which is the guest account,
        // so the lockout bookkeeping is skipped entirely rather than being applied to the
        // wrong row.
        $userExists = $this->getUserByLogin($login);
        if ($userExists && $this->isFailedLastLoginAttempt()) {
            throw new UserException(parent::ERROR_USER_TOO_MANY_FAILED_LOGINS);
        }

        // Attempt to authenticate a user by login and password
        $this->authContainer = $this->sortAuthContainer($this->authContainer);
        foreach ($this->authContainer as $authSource => $auth) {
            if ($auth->isValidLogin($login, $optData) === 0) {
                continue; // Login does not exist, try the next auth method
            }

            // The local driver must not authenticate an account owned by an identity
            // provider: its faquserlogin row holds a random hash from provisioning, or a
            // password set through a flaw, and the provider's controls would be skipped.
            if ($this->isLocalAuthSource($authSource) && !$this->accountAcceptsLocalPassword($login)) {
                continue;
            }

            try {
                $credentialsAreValid = $auth->checkCredentials($login, $password, $optData);
            } catch (AuthException) {
                // Drivers signal a wrong password by throwing; treat it as a failed
                // attempt so the fall-through failure handling counts it for lockout.
                $credentialsAreValid = false;
            }

            if (!$credentialsAreValid) {
                continue; // Incorrect password, try the next auth method
            }

            // Login successful, proceed with post-login actions. A driver may accept a
            // login that has no local account (e.g. SSO without provisioning); without a
            // loaded account the user-ID stays at the guest default, so refuse the login
            // instead of establishing a session for the anonymous user.
            if (!$this->getUserByLogin($login) || $this->getUserId() <= 0) {
                throw new UserException(parent::ERROR_USER_INCORRECT_LOGIN);
            }

            if ((int) $this->getUserData('twofactor_enabled') !== 1) {
                $this->setLoggedIn(true);
                $this->updateSessionId(true);
                $this->saveToSession();
            }

            if ($this->rememberMe) {
                // A remember-me cookie is a password-equivalent credential: it grants a full
                // session without a second factor. For a 2FA account it must therefore not be
                // issued until the token step has succeeded, otherwise an attacker who only
                // holds the password could obtain the cookie here and replay it to bypass 2FA.
                // The controllers re-issue it via issueRememberMeCookie() once the second
                // factor is verified.
                if ((int) $this->getUserData('twofactor_enabled') !== 1) {
                    $this->issueRememberMeCookie();
                }
            }

            // A local fallback login (LDAP directory unreachable) keeps the account's
            // external auth_source; only an external driver may claim the account.
            $keepsAuthSource = $this->isLocalAuthSource($authSource) && !$this->isLocallyAuthenticated();
            if (!$keepsAuthSource && !$this->setAuthSource($authSource)) {
                $this->setSuccess(false);
                return false;
            }

            if ((int) $this->getUserData('twofactor_enabled') !== 1) {
                $this->setSuccess(true);
            }

            return true; // Login successful
        }

        // No successful login: count the failed attempt so the account lockout engages.
        // Unknown logins are skipped — their user-ID is the guest account's.
        if ($userExists) {
            $this->recordFailedLogin(secondFactor: false);
        }

        if (
            true === $this->configuration->get(item: 'security.loginWithEmailAddress')
            && !is_string(Filter::filterVar($enteredLogin, FILTER_VALIDATE_EMAIL))
        ) {
            throw new UserException(parent::ERROR_USER_INCORRECT_LOGIN);
        }

        if (!$this->isFailedLastLoginAttempt()) {
            throw new UserException(parent::ERROR_USER_INCORRECT_PASSWORD);
        }

        throw new UserException(parent::ERROR_USER_TOO_MANY_FAILED_LOGINS);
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
        return $this->recordFailedLogin(secondFactor: true);
    }

    /**
     * Counts a failed login attempt and reports it once it is counted.
     */
    private function recordFailedLogin(bool $secondFactor): bool
    {
        $counted = $this->setLoginAttempt() !== false;
        new UserEvents($this->configuration)->loginFailed(
            $counted,
            $this->getUserId(),
            $this->getLogin(),
            $secondFactor,
        );

        return $counted;
    }

    /**
     * Returns true while the account is locked out of the second-factor step.
     *
     * Like the password lockout this deliberately ignores the client IP: reaching
     * this step means the password is already known, so allowing a different IP to
     * start from a clean budget would hand the attacker an unlimited number of
     * guesses for the price of a proxy.
     */
    public function isTwoFactorLockedOut(): bool
    {
        return $this->hasExceededLoginAttempts();
    }

    /**
     * Returns true while the account is locked out of step-up verification.
     *
     * Step-up checks (re-entering the current password before a security-sensitive
     * change such as changing the password) share the per-account failure budget
     * of the login. The client IP is ignored on purpose: the caller already holds
     * a session, so a new IP must not grant a fresh set of guesses.
     */
    public function isStepUpLockedOut(): bool
    {
        return $this->hasExceededLoginAttempts();
    }

    /**
     * Records a failed step-up verification against the account.
     *
     * The counter lives in the database, so it survives re-authentication and new
     * sessions, and it locks the login as well once the budget is exhausted.
     */
    public function stepUpFailure(): bool
    {
        return $this->setLoginAttempt() !== false;
    }

    /**
     * Clears the failure budget after a successful step-up verification.
     */
    public function stepUpSuccess(): bool
    {
        return $this->storeLoginState(true);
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
        if (!$this->sessionWrapper->has(self::SESSION_ID_TIMESTAMP)) {
            return 0;
        }

        $requestTime = (int) Request::createFromGlobals()->server->get('REQUEST_TIME');
        $sessionTimestamp = (int) $this->sessionWrapper->get(self::SESSION_ID_TIMESTAMP);
        return ($requestTime - $sessionTimestamp) / 60;
    }

    /**
     * Returns an associative array with session information stored
     * in the user table. The array has the following keys:
     * session_id, session_timestamp and ip.
     *
     * @return array<array-key, mixed>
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
        if (!$res || $this->configuration->getDb()->numRows($res) !== 1) {
            return [];
        }

        $sessionInfo = $this->configuration->getDb()->fetchArray($res);

        return is_array($sessionInfo) ? $sessionInfo : [];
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
        return $this->renewSessionId($updateLastLogin, condition: '');
    }

    /**
     * Updates the session-ID for a login from the given remember-me token, which the login
     * has replaced or found replaced. The session is only stored while that is still so:
     * a logout or a password change that revoked the token chain since it was looked up
     * must not be followed by a new session.
     */
    public function updateSessionIdForRememberMeToken(#[SensitiveParameter] string $token): bool
    {
        return $this->renewSessionId(updateLastLogin: true, condition: sprintf(
            " AND remember_me_previous = '%s'",
            $this->configuration->getDb()->escape(hash('sha256', $token)),
        ));
    }

    /**
     * @param string $condition SQL appended to the WHERE clause; when given, the session
     *                          information has to be stored in exactly one row
     */
    private function renewSessionId(bool $updateLastLogin, string $condition): bool
    {
        // renew the session-ID; API and CLI logins run without an active PHP session
        $oldSessionId = session_id();
        if (session_status() === PHP_SESSION_ACTIVE && session_regenerate_id(true)) {
            $sessionPath = (string) session_save_path();
            if (str_contains($sessionPath, ';')) {
                $sessionPath = substr($sessionPath, (int) strpos($sessionPath, needle: ';') + 1);
            }

            $sessionFilename = $sessionPath . '/sess_' . (string) $oldSessionId;
            if (file_exists($sessionFilename)) {
                unlink($sessionFilename);
            }
        }

        // store session-ID age
        $this->sessionWrapper->set(
            self::SESSION_ID_TIMESTAMP,
            Request::createFromGlobals()->server->get('REQUEST_TIME'),
        );

        $requestTime = (int) Request::createFromGlobals()->server->get('REQUEST_TIME');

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
                user_id = %d%s",
            Database::getTablePrefix(),
            session_id(),
            $requestTime,
            $updateLastLogin ? "last_login = '" . date(format: 'YmdHis', timestamp: $requestTime) . "'," : '',
            $this->configuration->getDb()->escape((string) Request::createFromGlobals()->getClientIp()),
            $this->getUserId(),
            $condition,
        );

        $res = $this->configuration->getDb()->query($update);
        if (!$res) {
            $this->errors[] = $this->configuration->getDb()->error();

            return false;
        }

        return $condition === '' || $this->configuration->getDb()->affectedRows() === 1;
    }

    /**
     * Saves the CurrentUser into the session. This method
     * may be called after a successful login.
     */
    public function saveToSession(): void
    {
        $this->sessionWrapper->set(self::SESSION_CURRENT_USER, $this->getUserId());
    }

    /**
     * Deletes the CurrentUser from the session. The user
     * will be logged out. Return true to success, otherwise false.
     */
    public function deleteFromSession(bool $deleteCookie = false): bool
    {
        // delete CurrentUser object from session
        $this->sessionWrapper->remove(self::SESSION_CURRENT_USER);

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
            $deleteCookie
                ? ', remember_me = NULL, remember_me_expires = NULL, remember_me_previous = NULL, '
                . 'remember_me_rotated = NULL, remember_me_series = NULL'
                : '',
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

        // @todo Check if session_destroy() is really needed here
        //session_destroy();

        new UserEvents($this->configuration)->loggedOut(true, $this->getUserId(), $this->getLogin());

        return true;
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
        // The remember-me cookie is a password-bypassing credential, so it must be an
        // unpredictable CSPRNG value (not derived from the session id) and stored hashed
        // at rest so a database read cannot yield a usable cookie.
        $series = $this->newRememberMeSeries();
        $rememberMeToken = $this->newRememberMeToken($series);
        $this->setRememberMe(hash('sha256', $rememberMeToken), hash('sha256', $series));
        // setCookie() takes a lifetime in seconds and adds the request time itself.
        $this->userSession->setCookie(
            UserSession::COOKIE_NAME_REMEMBER_ME,
            $rememberMeToken,
            self::PMF_REMEMBER_ME_EXPIRED_TIME,
        );
    }

    /**
     * Replaces the remember-me token that was just used for a login with a new one of the same
     * series and sends the new one as cookie, so a copied token stops working with the next
     * cookie login.
     *
     * The replacement is a compare-and-swap on the used token: of several requests that
     * present the same token only one replaces it. The others get false and no cookie; they
     * stay logged in through the grace period of the replaced token.
     */
    public function rotateRememberMeToken(#[SensitiveParameter] string $usedToken): bool
    {
        $requestTime = (int) Request::createFromGlobals()->server->get('REQUEST_TIME');
        $usedTokenHash = hash('sha256', $usedToken);
        // A token issued before tokens had a series starts one with its replacement.
        $series = $this->rememberMeSeriesOf($usedToken) ?? $this->newRememberMeSeries();
        $newToken = $this->newRememberMeToken($series);
        $db = $this->configuration->getDb();

        $update = sprintf(
            "UPDATE %sfaquser SET remember_me = '%s', remember_me_expires = %d, remember_me_previous = '%s', "
            . "remember_me_rotated = %d, remember_me_series = '%s' WHERE user_id = %d AND remember_me = '%s'",
            Database::getTablePrefix(),
            hash('sha256', $newToken),
            $requestTime + self::PMF_REMEMBER_ME_EXPIRED_TIME,
            $usedTokenHash,
            $requestTime,
            hash('sha256', $series),
            $this->getUserId(),
            $usedTokenHash,
        );

        if (!$db->query($update) || $db->affectedRows() !== 1) {
            return false;
        }

        $this->userSession->setCookie(
            UserSession::COOKIE_NAME_REMEMBER_ME,
            $newToken,
            self::PMF_REMEMBER_ME_EXPIRED_TIME,
        );

        return true;
    }

    /**
     * Loads the user for a remember-me token that is not the current one any more.
     *
     * The token replaced last still identifies its user within the grace period. Any other
     * replaced token of the series is refused. Once the grace period of the last replacement
     * is over, nobody but a second party holding a copy presents a replaced token: the
     * remember-me login and the session of the user are revoked, so the copy and the token
     * that replaced it both stop working.
     */
    public function getUserByReplacedRememberMeToken(#[SensitiveParameter] string $token): bool
    {
        $db = $this->configuration->getDb();
        $tokenHash = hash('sha256', $token);
        $series = $this->rememberMeSeriesOf($token);
        $seriesHash = $series === null ? null : hash('sha256', $series);

        $select = sprintf(
            'SELECT user_id, remember_me, remember_me_previous, remember_me_rotated FROM %sfaquser '
            . "WHERE %s AND account_status != 'blocked'",
            Database::getTablePrefix(),
            $this->rememberMeChainCondition($tokenHash, $seriesHash),
        );

        $res = $db->query($select);
        if ($db->numRows($res) !== 1) {
            return false;
        }

        $row = $db->fetchArray($res);
        // The current token of the series is not a replaced one, e.g. when it is expired.
        if (!is_array($row) || (int) $row['user_id'] <= 0 || $row['remember_me'] === $tokenHash) {
            return false;
        }

        $request = Request::createFromGlobals();
        $replacedFor = (int) $request->server->get('REQUEST_TIME') - (int) $row['remember_me_rotated'];
        if ($replacedFor <= self::PMF_REMEMBER_ME_ROTATION_GRACE_TIME) {
            return $row['remember_me_previous'] === $tokenHash && $this->getUserById((int) $row['user_id']);
        }

        if (!$this->revokeRememberMeChain((int) $row['user_id'], $tokenHash, $seriesHash)) {
            return false;
        }

        $this->userSession->setCookie(UserSession::COOKIE_NAME_REMEMBER_ME, '');
        $this->configuration->getLogger()->warning('A replaced remember-me token was reused; the persistent login of the user was revoked.', [
            'userId' => (int) $row['user_id'],
            'ip' => $request->getClientIp(),
            'secondsSinceRotation' => $replacedFor,
        ]);

        return false;
    }

    /**
     * Revokes the remember-me login and the session of the user, but only while the token
     * chain the reused token belongs to is still the stored one. A login that replaced the
     * chain since it was looked up is left alone.
     */
    private function revokeRememberMeChain(int $userId, string $tokenHash, ?string $seriesHash): bool
    {
        $db = $this->configuration->getDb();
        $update = sprintf(
            'UPDATE %sfaquser SET remember_me = NULL, remember_me_expires = NULL, remember_me_previous = NULL, '
            . 'remember_me_rotated = NULL, remember_me_series = NULL, session_id = NULL '
            . 'WHERE user_id = %d AND %s',
            Database::getTablePrefix(),
            $userId,
            $this->rememberMeChainCondition($tokenHash, $seriesHash),
        );

        return (bool) $db->query($update) && $db->affectedRows() === 1;
    }

    /**
     * SQL condition for the row whose token chain a replaced token belongs to: it is the token
     * replaced last, or it carries the series of the chain.
     */
    private function rememberMeChainCondition(string $tokenHash, ?string $seriesHash): string
    {
        $db = $this->configuration->getDb();
        $condition = sprintf("remember_me_previous = '%s'", $db->escape($tokenHash));
        if ($seriesHash === null) {
            return $condition;
        }

        return sprintf("(%s OR remember_me_series = '%s')", $condition, $db->escape($seriesHash));
    }

    private function newRememberMeSeries(): string
    {
        return bin2hex(random_bytes(self::PMF_REMEMBER_ME_SERIES_LENGTH / 2));
    }

    private function newRememberMeToken(string $series): string
    {
        return $series . bin2hex(random_bytes(32 - (self::PMF_REMEMBER_ME_SERIES_LENGTH / 2)));
    }

    /**
     * Returns the series of a well-formed remember-me token, null for anything else.
     */
    private function rememberMeSeriesOf(#[SensitiveParameter] string $token): ?string
    {
        if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return null;
        }

        return substr($token, offset: 0, length: self::PMF_REMEMBER_ME_SERIES_LENGTH);
    }

    /**
     * Saves the remember-me token in the database together with its server-side expiry,
     * which matches the lifetime of the cookie handed to the browser. This starts a new
     * token chain, so the token replaced by an earlier rotation is forgotten.
     *
     * @param string|null $seriesHash Hash of the series the token belongs to, if it has one
     */
    public function setRememberMe(string $rememberMe, ?string $seriesHash = null): bool
    {
        $expires = (int) Request::createFromGlobals()->server->get('REQUEST_TIME') + self::PMF_REMEMBER_ME_EXPIRED_TIME;
        $db = $this->configuration->getDb();

        $update = sprintf(
            "UPDATE %sfaquser SET remember_me = '%s', remember_me_expires = %d, remember_me_previous = NULL, "
            . 'remember_me_rotated = NULL, remember_me_series = %s WHERE user_id = %d',
            Database::getTablePrefix(),
            $db->escape($rememberMe),
            $expires,
            $seriesHash === null ? 'NULL' : "'" . $db->escape($seriesHash) . "'",
            $this->getUserId(),
        );

        return (bool) $db->query($update);
    }

    /**
     * Sets login success/failure. A stored success completes a login.
     */
    public function setSuccess(bool $success): bool
    {
        $stored = $this->storeLoginState($success);
        // A blocked account never gets a session: UserAuthentication refuses it right after this.
        $announce = $stored && $success && $this->getStatus() !== 'blocked';
        new UserEvents($this->configuration)->loggedIn($announce, $this->getUserId(), $this->getLogin());

        return $stored;
    }

    private function storeLoginState(bool $success): bool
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
     * @param array{refresh_token: string, access_token: string, code_verifier: string, jwt: mixed} $token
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
            (int) Request::createFromGlobals()->server->get('REQUEST_TIME'),
            $this->configuration->getDb()->escape((string) Request::createFromGlobals()->getClientIp()),
            $this->getUserId(),
        );

        return $this->configuration->getDb()->query($update);
    }

    /**
     * Checks whether the account is locked out after too many recent failed logins.
     * Deliberately independent of the client IP: an attacker rotating IPs must not
     * be able to keep guessing a single account's password.
     */
    protected function isFailedLastLoginAttempt(): bool
    {
        return $this->hasExceededLoginAttempts();
    }

    /**
     * Checks whether the account has burned through its failed-attempt budget
     * within the lockout window.
     */
    private function hasExceededLoginAttempts(): bool
    {
        $select = sprintf(
            "
            SELECT
                session_timestamp,
                success,
                login_attempts
            FROM
                %sfaquser
            WHERE
                user_id = %d
            AND
                ('%d' - session_timestamp) <= %d
            AND
                success = 0
            AND
                login_attempts > %d",
            Database::getTablePrefix(),
            $this->getUserId(),
            (int) Request::createFromGlobals()->server->get('REQUEST_TIME'),
            $this->lockoutTime,
            self::MAX_FAILED_LOGIN_ATTEMPTS,
        );

        /** @var mixed $result */
        $result = $this->configuration->getDb()->query($select);
        return $this->configuration->getDb()->numRows($result) !== 0;
    }

    /**
     * Sorts the auth container array.
     * @param array<string, Auth&AuthDriverInterface> $authContainer
     * @return array<string, Auth&AuthDriverInterface>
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

    private function isLocalAuthSource(string $authSource): bool
    {
        return $authSource === AuthenticationSourceType::AUTH_LOCAL->value;
    }

    /**
     * Loads the account behind $login and decides whether the local driver may
     * verify its password. An unknown login is left to the driver, which fails it.
     */
    private function accountAcceptsLocalPassword(string $login): bool
    {
        if (!$this->getUserByLogin($login, false)) {
            return true;
        }

        return $this->mayAuthenticateWithLocalPassword();
    }
}
