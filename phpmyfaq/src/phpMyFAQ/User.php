<?php

/**
 * The main User class.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Lars Tiedemann <php@larstiedemann.de>
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @author    Sarah Hermann <sayh@gmx.de>
 * @copyright 2005-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2005-09-17
 */

declare(strict_types=1);

namespace phpMyFAQ;

use Exception;
use phpMyFAQ\Auth\AuthDriverInterface;
use phpMyFAQ\Enums\AuthenticationSourceType;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Tenant\TenantQuotaEnforcer;
use phpMyFAQ\User\UserData;
use phpMyFAQ\User\UserEvents;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Class User
 *
 * @package phpMyFAQ
 */
/* @mago-expect lint:too-many-methods - legacy user aggregate; split into services is in progress */
/* @mago-expect lint:kan-defect - legacy user aggregate; split into services is in progress */
class User
{
    final public const string DEFAULT_ENCRYPTION_TYPE = 'hash';

    /** Name of the driver (see Auth::selectAuth()) that owns the local faquserlogin passwords. */
    final public const string LOCAL_AUTH_DRIVER = 'database';

    final public const string ERROR_USER_ADD = 'Account could not be created. ';

    final public const string ERROR_USER_CANNOT_CREATE_USER = 'User account could not be created. ';

    final public const string ERROR_USER_CANNOT_CREATE_USERDATA = 'Entry for user data could not be created. ';

    final public const string ERROR_USER_CANNOT_DELETE_USER = 'User account could not be deleted. ';

    final public const string ERROR_USER_CANNOT_DELETE_USERDATA = 'Entry for user data could not be deleted. ';

    final public const string ERROR_USER_CHANGE = 'Account could not be updated. ';

    final public const string ERROR_USER_DELETE = 'Account could not be deleted. ';

    final public const string ERROR_USER_INCORRECT_LOGIN = 'The login name could not be found. ';

    /* @mago-expect lint:no-literal-password - user-facing error message, not a credential */
    final public const string ERROR_USER_INCORRECT_PASSWORD = 'The password is not correct.';

    final public const string ERROR_USER_INVALID_STATUS = 'Undefined user status.';

    final public const string ERROR_USER_LOGINNAME_TOO_SHORT = 'The chosen login name is too short.';

    final public const string ERROR_USER_LOGIN_NOT_UNIQUE = 'The Login name already exists.';

    final public const string ERROR_USER_EMAIL_NOT_UNIQUE = 'The email address already exists.';

    final public const string ERROR_USER_LOGIN_INVALID =
        'The chosen login is invalid. A valid login has at least '
            . 'four characters. Only letters, numbers and underscore _ are allowed. The first letter must be a letter. ';

    final public const string ERROR_USER_NO_USERID = 'No user-ID found. ';

    final public const string ERROR_USER_NO_USERLOGINDATA = 'No user login data found. ';

    final public const string ERROR_USER_NOT_FOUND = 'User account could not be found. ';

    final public const string ERROR_USER_NO_AUTH_WRITABLE = 'No authentication object is writable.';

    final public const string ERROR_USER_TOO_MANY_FAILED_LOGINS = 'You exceeded the maximum amounts of login attempts and are temporarily blocked. Please try again later.';

    final public const string STATUS_USER_PROTECTED = 'User account is protected. ';

    final public const string STATUS_USER_BLOCKED = 'User account is blocked. ';

    final public const string STATUS_USER_ACTIVE = 'User account is active. ';

    public PermissionInterface $perm;

    public ?UserData $userdata = null;

    /**
     * Returns the user-data container, creating it on first use.
     */
    public function userData(): UserData
    {
        if (!$this->userdata instanceof UserData) {
            $this->userdata = new UserData($this->configuration);
        }

        return $this->userdata;
    }

    /**
     * Public array that contains error messages.
     * @var array<string>
     */
    public array $errors = [];

    /**
     * authentication container.
     * @var array<string, Auth&AuthDriverInterface>
     */
    protected array $authContainer = [];

    /**
     * Default properties of the local authentication driver.
     *
     * @var array<string, string|false>
     */
    private array $authData = [
        'encType' => self::DEFAULT_ENCRYPTION_TYPE,
        'readOnly' => false,
    ];

    private string $login = '';

    private int $loginMinLength = 2;

    /**
     * regular expression to find invalid login strings
     * (default: /^[a-z0-9][\w\.\-@]+/is ).
     */
    private string $validUsername = '/^[a-z0-9][\w.\-@]+$/iD';

    private int $userId = -1;

    private string $status = '';

    /** Is the user a super admin? */
    private bool $isSuperAdmin = false;

    /** @var string $authSource Authentication, e.g. local, ldap, azure, sso, ... */
    private string $authSource = 'local';
    private ?TenantQuotaEnforcer $tenantQuotaEnforcer = null;

    /**
     * array of allowed values for status.
     *
     * @var array<string>
     */
    private array $allowedStatus = [
        'active' => self::STATUS_USER_ACTIVE,
        'blocked' => self::STATUS_USER_BLOCKED,
        'protected' => self::STATUS_USER_PROTECTED,
    ];

    /**
     * Constructor.
     *
     * @throws Core\Exception
     */
    public function __construct(
        protected Configuration $configuration,
    ) {
        $basicPermission = Permission::create(
            (string) $this->configuration->get(item: 'security.permLevel'),
            $this->configuration,
        );
        $this->addPerm($basicPermission);

        // Always create a 'local' authentication object (see: $authData)
        $this->authContainer = [];
        $auth = new Auth($this->configuration);

        $selectedAuth = $auth->selectAuth(self::LOCAL_AUTH_DRIVER);
        $selectedAuth->getEncryptionContainer(
            (string) ($this->getAuthData('encType') ?? self::DEFAULT_ENCRYPTION_TYPE),
        );
        $selectedAuth->disableReadOnly();
        if ($this->getAuthData(key: 'readOnly')) {
            $selectedAuth->enableReadOnly();
        }

        $this->addAuth($selectedAuth, AuthenticationSourceType::AUTH_LOCAL->value);

        // additionally, set given $auth objects
        foreach ($this->authContainer as $name => $authObject) {
            if ($this->addAuth($authObject, $name)) {
                continue;
            }

            break;
        }

        // user data object
        $this->userdata = new UserData($this->configuration);
    }

    /**
     * Adds a permission object to the user.
     *
     * @param PermissionInterface $permission Permission object
     */
    public function addPerm(PermissionInterface $permission): bool
    {
        $this->perm = $permission;
        return true;
    }

    public function getUserAuthSource(): string
    {
        return $this->authSource;
    }

    /**
     * Whether phpMyFAQ owns the loaded account's password. Accounts created before
     * auth_source existed carry an empty value and are local as well.
     */
    public function isLocallyAuthenticated(): bool
    {
        return $this->authSource === '' || $this->authSource === AuthenticationSourceType::AUTH_LOCAL->value;
    }

    /**
     * Whether the local database driver may authenticate the loaded account. An
     * account that an identity provider (OIDC, Keycloak, Entra ID, SSO, HTTP,
     * WebAuthn) provisioned only ever carries a random local hash; accepting a
     * local password for it would bypass the provider's MFA and deprovisioning.
     * LDAP accounts keep the local fallback for a directory that is unreachable.
     */
    public function mayAuthenticateWithLocalPassword(): bool
    {
        return $this->isLocallyAuthenticated() || $this->authSource === AuthenticationSourceType::AUTH_LDAP->value;
    }

    /**
     * Returns a specific entry from the auth data array.
     */
    public function getAuthData(string $key): mixed
    {
        return $this->authData[$key] ?? null;
    }

    /**
     * adds a new authentication object to the user object.
     *
     * @param Auth&AuthDriverInterface $authDriver Driver object
     * @param string              $name       Auth name
     */
    public function addAuth(Auth&AuthDriverInterface $authDriver, string $name): bool
    {
        $this->authContainer[$name] = $authDriver;
        return true;
    }

    /**
     * Loads basic user information from the database selecting the user with
     * specified cookie information.
     */
    public function getUserByCookie(string $cookie): bool
    {
        $select = sprintf(
            "
            SELECT
                user_id,
                login,
                account_status,
                remember_me_expires
            FROM
                %sfaquser
            WHERE
                remember_me = '%s' AND account_status != 'blocked'",
            Database::getTablePrefix(),
            // The cookie holds the raw token; only its SHA-256 hash is stored, so hash the
            // incoming value before comparing.
            $this->configuration->getDb()->escape(hash('sha256', $cookie)),
        );

        $res = $this->configuration->getDb()->query($select);
        if ($this->configuration->getDb()->numRows($res) !== 1) {
            $this->errors[] = self::ERROR_USER_INCORRECT_LOGIN;

            return false;
        }

        $user = $this->configuration->getDb()->fetchArray($res);
        if (!is_array($user)) {
            return false;
        }

        // Don't ever log in via an anonymous user
        if (-1 === (int) $user['user_id']) {
            return false;
        }

        // The cookie lifetime is only enforced by the browser; a token that was copied out
        // of the browser must stop working server-side once its lifetime is over. Tokens
        // issued before an expiry was recorded are treated as expired.
        $expires = (int) ($user['remember_me_expires'] ?? 0);
        if ($expires <= 0 || $expires < (int) Request::createFromGlobals()->server->get('REQUEST_TIME')) {
            $this->errors[] = self::ERROR_USER_INCORRECT_LOGIN;

            return false;
        }

        $this->userId = (int) $user['user_id'];
        $this->login = (string) $user['login'];
        $this->status = (string) $user['account_status'];

        // get user-data
        $this->userData()->load($this->getUserId());

        return true;
    }

    /**
     * Returns the User ID of the user.
     */
    public function getUserId(): int
    {
        if ($this->userId !== 0) {
            return $this->userId;
        }

        $this->userId = -1;
        $this->errors[] = self::ERROR_USER_NO_USERID;

        return -1;
    }

    /**
     * Checks if the display name is already used. Returns true, if already in use.
     */
    public function checkDisplayName(string $name): bool
    {
        return $name === $this->userData()->fetch('display_name', $name);
    }

    /**
     * Checks if the email address is already used. Returns true, if already in use.
     */
    public function checkMailAddress(string $name): bool
    {
        return $name === $this->userData()->fetch('email', $name);
    }

    /**
     * Search users by login.
     *
     * @param string $search Login name
     * @return array<string[]>
     */
    public function searchUsers(string $search, bool $excludePrivileged = false): array
    {
        // Escape LIKE metacharacters (%, _) so the filter cannot widen into a wildcard search
        $escapedSearch = str_replace(['|', '%', '_'], ['||', '|%', '|_'], $search);
        $select = sprintf(
            "SELECT login, user_id, account_status FROM %sfaquser WHERE login LIKE '%s' ESCAPE '|' %s",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($escapedSearch . '%'),
            $excludePrivileged ? 'AND ' . self::getNonPrivilegedCondition() : '',
        );

        $res = $this->configuration->getDb()->query($select);
        if (!$res) {
            return [];
        }

        $result = [];
        while (($row = $this->fetchRowArray($res)) !== []) {
            $result[] = array_map(static fn(mixed $value): string => (string) $value, $row);
        }

        return $result;
    }

    /**
     * Creates a new user and stores basic data in the database.
     *
     * @throws Core\Exception
     * @throws Exception
     */
    public function createUser(string $login, string $pass = '', string $domain = '', int $userId = 0): bool
    {
        // is $login valid?
        if (!$this->isValidLogin($login)) {
            throw new Exception(self::ERROR_USER_LOGINNAME_TOO_SHORT);
        }

        // does $login already exist?
        if ($this->getUserByLogin($login, false)) {
            throw new Exception(self::ERROR_USER_LOGIN_NOT_UNIQUE);
        }

        // If $login is an email address, check if it already exists in the userdata table
        if ($this->isEmailAddress($login)) {
            if ($this->userData()->emailExists($login)) {
                throw new Exception(self::ERROR_USER_EMAIL_NOT_UNIQUE);
            }
        }

        $this->getTenantQuotaEnforcer()->assertCanCreateUser();

        // set user-ID
        $this->userId = $userId;
        if (0 === $userId) {
            $this->userId = $this->configuration->getDb()->nextId(Database::getTablePrefix() . 'faquser', 'user_id');
        }

        // User ids are reused, so credentials left behind by a former account with this id
        // must not pass to the new one.
        $this->revokeApiCredentials();

        // create a user entry
        $insert = sprintf(
            "INSERT INTO %sfaquser (user_id, login, session_timestamp, member_since) VALUES (%d, '%s', %d, '%s')",
            Database::getTablePrefix(),
            $this->getUserId(),
            $this->configuration->getDb()->escape($login),
            (int) Request::createFromGlobals()->server->get('REQUEST_TIME'),
            date(format: 'YmdHis', timestamp: (int) Request::createFromGlobals()->server->get('REQUEST_TIME')),
        );

        $this->configuration->getDb()->query($insert);
        $data = $this->userData()->add($this->getUserId());
        if (!$data) {
            throw new Exception(self::ERROR_USER_CANNOT_CREATE_USERDATA);
        }

        // create authentication entry
        if ($pass === '') {
            $pass = $this->createPassword();
        }

        $success = false;
        foreach ($this->authContainer as $name => $auth) {
            if ($auth->disableReadOnly()) {
                continue;
            }

            if (!$auth->create($login, $pass, $domain)) {
                throw new Exception(self::ERROR_USER_CANNOT_CREATE_USER . 'in Auth ' . $name);
            }

            $success = true;
        }

        if (!$success) {
            return false;
        }

        if ($this->perm instanceof MediumPermission) {
            $this->perm->autoJoin($this->userId);
        }

        $this->grantDefaultReadRight();

        // Reading the account back is the last step: only an account that can be loaded exists.
        $created = $this->getUserByLogin($login, false);
        new UserEvents($this->configuration)->registered($created, $this->getUserId(), $login);

        return $created;
    }

    /**
     * Grants the FAQ read right to a freshly created account.
     *
     * Reading FAQs is gated on PermissionType::FAQS_VIEW for authenticated users, and new
     * accounts start out with no rights at all. Without this grant a user created after the
     * 4.2.0-alpha.2 upgrade would see an empty FAQ while an anonymous visitor sees everything.
     * Hiding FAQs from a user therefore stays an explicit revoke instead of being an accident
     * of account creation.
     *
     * @throws Exception when the grant cannot be persisted — reporting the account as created
     *                   anyway would hand out a user that sees an empty FAQ
     */
    private function grantDefaultReadRight(): void
    {
        // The anonymous account is never gated on the right, so granting it would only add a
        // row that nothing reads — and it would let an unresolvable user id inherit read access
        // through the anonymous fallback in hasPermission().
        if ($this->userId <= 0) {
            return;
        }

        $rightId = $this->perm->getRightId(PermissionType::FAQS_VIEW->value);
        if ($rightId <= 0) {
            return;
        }

        if (!$this->perm->grantUserRight($this->userId, $rightId)) {
            throw new Exception(sprintf(
                '%sThe default "%s" right could not be granted to user %d.',
                self::ERROR_USER_CANNOT_CREATE_USER,
                PermissionType::FAQS_VIEW->value,
                $this->userId,
            ));
        }
    }

    private function getTenantQuotaEnforcer(): TenantQuotaEnforcer
    {
        return $this->tenantQuotaEnforcer ??= TenantQuotaEnforcer::createFromDatabaseDriver(
            $this->configuration->getDb(),
        );
    }

    /**
     * Returns true if login is a valid login string.
     * $this->loginMinLength defines the minimum length of the login string.
     * If login has more characters than allowed, false is returned.
     * $this->login_invalidRegExp is a regular expression.
     * If login matches this false is returned.
     *
     * @param string $login Login name
     */
    public function isValidLogin(string $login): bool
    {
        if (strlen($login) < $this->loginMinLength || !preg_match($this->validUsername, $login)) {
            $this->errors[] = self::ERROR_USER_LOGIN_INVALID;

            return false;
        }

        return true;
    }

    /**
     * loads basic user information from the database selecting the user with
     * specified login.
     *
     * @param string $login Login name
     * @param bool   $raiseError Raise error?
     * @throws Exception
     */
    public function getUserByLogin(string $login, bool $raiseError = true): bool
    {
        $select = sprintf(
            'SELECT user_id, login, account_status, is_superadmin, auth_source FROM %sfaquser WHERE login = ?',
            Database::getTablePrefix(),
        );

        $result = $this->configuration->getDb()->queryPrepared($select, [$login]);
        if ($this->configuration->getDb()->numRows($result) !== 1) {
            if ($raiseError) {
                $this->errors[] = self::ERROR_USER_INCORRECT_LOGIN;
            }

            return false;
        }

        $this->extractUserFromResult($result);

        $this->userData()->load($this->getUserId());

        return true;
    }

    /**
     * Returns a new password.
     *
     * @throws Exception
     */
    public function createPassword(int $minimumLength = 8, bool $allowUnderscore = true): string
    {
        // To make passwords harder to get wrong, a few letters & numbers have been omitted.
        // This will ensure safety with browsers using fonts with confusable letters.
        // Removed: o,O,0,1,l,L
        $consonants = ['b', 'c', 'd', 'f', 'g', 'h', 'j', 'k', 'm', 'n', 'p', 'r', 's', 't', 'v', 'w', 'x', 'y', 'z'];
        $vowels = ['a', 'e', 'i', 'u'];
        $newPassword = '';
        $nextChar = '';
        $skipped = false;

        while (strlen($newPassword) < $minimumLength) {
            $caseFunc = random_int(min: 0, max: 1) !== 0 ? 'strtoupper' : 'strtolower';

            $randomMax = 4;
            if ($skipped) {
                $randomMax = 3;
            }

            if (!$skipped && $allowUnderscore) {
                $randomMax = 5;
            }

            $roll = random_int(min: 0, max: $randomMax);
            if ($roll === 5) {
                /* @mago-expect lint:no-literal-password - appends a literal underscore in the password generator */
                $newPassword .= '_';
                continue;
            }

            $nextChar = match (true) {
                $roll <= 1 => $caseFunc($consonants[random_int(min: 0, max: 18)]),
                $roll <= 3 => $caseFunc($vowels[random_int(min: 0, max: 3)]),
                default => (string) random_int(min: 2, max: 9),
            };

            $skipped = false;

            // Ensure letters and numbers only occur once.
            if (!str_contains($newPassword, $nextChar)) {
                $newPassword .= $nextChar;
                continue;
            }

            $skipped = true;
        }

        return $newPassword;
    }

    /**
     * deletes the user from the database.
     */
    public function deleteUser(): bool
    {
        if ($this->userId === 0) {
            $this->errors[] = self::ERROR_USER_NO_USERID;

            return false;
        }

        if ($this->login === '') {
            $this->errors[] = self::ERROR_USER_LOGIN_INVALID;

            return false;
        }

        if (
            array_key_exists($this->status, $this->allowedStatus)
            && $this->allowedStatus[$this->status] === self::STATUS_USER_PROTECTED
        ) {
            $this->errors[] = self::ERROR_USER_CANNOT_DELETE_USER . self::STATUS_USER_PROTECTED;

            return false;
        }

        $this->perm->refuseAllUserRights($this->userId);

        $delete = sprintf('DELETE FROM %sfaquser WHERE user_id = %d', Database::getTablePrefix(), $this->userId);

        $res = $this->configuration->getDb()->query($delete);
        if (!$res) {
            $this->errors[] = self::ERROR_USER_CANNOT_DELETE_USER . 'error: ' . $this->configuration->getDb()->error();

            return false;
        }

        $this->revokeApiCredentials();

        $data = $this->userData()->delete($this->getUserId());
        if (!$data) {
            $this->errors[] = self::ERROR_USER_CANNOT_DELETE_USERDATA;

            return false;
        }

        $readOnly = 0;
        $authCount = 0;
        $delete = [];
        foreach ($this->authContainer as $auth) {
            ++$authCount;
            if ($auth->disableReadOnly()) {
                ++$readOnly;
                continue;
            }

            $delete[] = $auth->delete($this->login);
        }

        if ($readOnly === $authCount) {
            $this->errors[] = self::ERROR_USER_NO_AUTH_WRITABLE;
        }

        $deleted = in_array(true, $delete, strict: true);
        new UserEvents($this->configuration)->deleted($deleted, $this->userId, $this->login);

        return $deleted;
    }

    /**
     * Removes the personal API keys, OAuth2 access and refresh tokens, and OAuth2 authorization
     * codes of this account. A credential names its owner by user id only, and user ids are
     * reused: one that survives its account would authenticate as the next account with that id.
     */
    private function revokeApiCredentials(): void
    {
        $db = $this->configuration->getDb();
        $prefix = Database::getTablePrefix();

        $db->query(sprintf('DELETE FROM %sfaqapi_keys WHERE user_id = %d', $prefix, $this->userId));
        $db->query(sprintf(
            "DELETE FROM %sfaqoauth_refresh_tokens WHERE access_token_identifier IN
                (SELECT identifier FROM %sfaqoauth_access_tokens WHERE user_id = '%d')",
            $prefix,
            $prefix,
            $this->userId,
        ));
        $db->query(sprintf("DELETE FROM %sfaqoauth_access_tokens WHERE user_id = '%d'", $prefix, $this->userId));
        $db->query(sprintf("DELETE FROM %sfaqoauth_auth_codes WHERE user_id = '%d'", $prefix, $this->userId));
    }

    /**
     * Returns a string with error messages.
     * The string returned by error() contains messages for all errors that during object processing.
     * New lines separate messages.
     * Error messages are stored in the public array errors.
     */
    public function error(): string
    {
        $message = '';

        foreach ($this->errors as $error) {
            $message .= $error . "<br>\n";
        }

        $this->errors = [];

        return $message;
    }

    /**
     * Returns the data aof the auth container.
     *
     * @return array<string, Auth&AuthDriverInterface>
     */
    public function getAuthContainer(): array
    {
        return $this->authContainer;
    }

    /**
     * SQL condition matching only accounts a non-SuperAdmin admin may see: neither
     * SuperAdmin nor protected. Mirrors the 403 guard on the single-user admin endpoints,
     * so enumeration paths cannot leak accounts the detail endpoints refuse (see #4782).
     * The status is also compared in lower case, as DelegationRule::mayTouchAccount() does, so an
     * account stored as "Protected" is hidden as well.
     */
    public static function getNonPrivilegedCondition(): string
    {
        return (
            "COALESCE(is_superadmin, 0) = 0 AND COALESCE(account_status, '') <> 'protected'"
            . " AND LOWER(COALESCE(account_status, '')) <> 'protected'"
        );
    }

    /**
     * Returns an array with the user-IDs of all users found in
     * the database. By default, the Anonymous User will not be returned.
     *
     * @param bool $withoutAnonymous Without anonymous?
     * @param bool $allowBlockedUsers Allow blocked users as well, e.g. in admin
     * @param bool $excludePrivileged Skip SuperAdmin and protected accounts (for non-SuperAdmin callers)
     * @return array<int>
     */
    public function getAllUsers(
        bool $withoutAnonymous = true,
        bool $allowBlockedUsers = true,
        bool $excludePrivileged = false,
    ): array {
        $query = sprintf(
            'SELECT user_id FROM %sfaquser WHERE 1 = 1 %s %s %s ORDER BY user_id ASC',
            Database::getTablePrefix(),
            $withoutAnonymous ? 'AND user_id <> -1' : '',
            $allowBlockedUsers ? '' : "AND account_status != 'blocked'",
            $excludePrivileged ? 'AND ' . self::getNonPrivilegedCondition() : '',
        );

        $result = $this->configuration->getDb()->query($query);
        if (!$result) {
            return [];
        }

        $users = [];
        if ($this->configuration->getDb()->numRows($result) === 0) {
            return [];
        }

        while (($row = $this->fetchRowArray($result)) !== []) {
            $users[] = (int) $row['user_id'];
        }

        return $users;
    }

    /**
     * Loads basic user information from the database selecting the user with
     * specified user-ID.
     *
     * @param int  $userId User ID
     * @param bool $allowBlockedUsers Allow blocked users as well, e.g. in admin
     */
    public function getUserById(int $userId, bool $allowBlockedUsers = false): bool
    {
        $select = sprintf(
            '
            SELECT
                user_id, login, account_status, is_superadmin, auth_source
            FROM
                %sfaquser
            WHERE
                user_id = %d %s',
            Database::getTablePrefix(),
            $userId,
            $allowBlockedUsers ? '' : "AND account_status != 'blocked'",
        );

        $result = $this->configuration->getDb()->query($select);
        if ($this->configuration->getDb()->numRows($result) !== 1) {
            $this->errors[] = self::ERROR_USER_NO_USERID . 'error(): ' . $this->configuration->getDb()->error();

            return false;
        }

        $this->extractUserFromResult($result);

        // get user-data
        $this->userData()->load($this->getUserId());

        return true;
    }

    /**
     * Returns the data of the current user.
     *
     * @param string $field Field
     * @return ($field is '*' ? array<string, mixed> : string|int|null)
     */
    public function getUserData(string $field = '*'): mixed
    {
        /* @mago-expect analysis:mixed-return-statement - user data fields are heterogeneous by design */
        return $this->userData()->get($field);
    }

    /**
     * Adds user data.
     *
     * @param array<string, int|string> $data Array with user data
     */
    public function setUserData(array $data): bool
    {
        $userData = $this->userData();
        $userData->load($this->getUserId());

        return $userData->set(array_keys($data), array_values($data));
    }

    /**
     * returns the user's login.
     */
    public function getLogin(): string
    {
        return $this->login;
    }

    /**
     * Returns the user ID from the given email address
     */
    public function getUserIdByEmail(string $email): int
    {
        $userData = $this->userData()->fetchAll('email', $email);

        return (int) ($userData['user_id'] ?? 0);
    }

    /**
     * Returns the user ID from the given Keycloak subject.
     */
    public function getUserIdByKeycloakSub(string $keycloakSub): int
    {
        $userData = $this->userData()->fetchAll('keycloak_sub', $keycloakSub);

        if (!array_key_exists('user_id', $userData)) {
            return 0;
        }

        return (int) $userData['user_id'];
    }

    /**
     * Returns the user ID linked to the given OpenID Connect identity. A subject is only
     * unique per issuer, so the stored issuer must match as well; 0 means "not linked".
     */
    public function getUserIdByOidcIdentity(string $issuer, string $subject): int
    {
        if (in_array('', [$issuer, $subject], strict: true)) {
            return 0;
        }

        // The lookup already matches both columns; the comparison guards against a
        // case-insensitive collation treating two different issuers as equal.
        $userData = $this->userData()->fetchByOidcIdentity($issuer, $subject) + ['user_id' => 0, 'oidc_iss' => ''];
        if (!hash_equals((string) $userData['oidc_iss'], $issuer)) {
            return 0;
        }

        return (int) $userData['user_id'];
    }

    /**
     * Returns the user ID linked to the given Microsoft Entra ID object identifier.
     */
    public function getUserIdByEntraOid(string $objectId): int
    {
        if ($objectId === '') {
            return 0;
        }

        $userData = $this->userData()->fetchAll('entra_oid', $objectId);

        if (!array_key_exists('user_id', $userData)) {
            return 0;
        }

        return (int) $userData['user_id'];
    }

    /**
     * Returns true or false for the visibility for the given email
     * address, if the user is not a registered user, the method
     * returns false for anonymous users
     */
    public function getUserVisibilityByEmail(string $email): bool
    {
        $userData = $this->userData()->fetchAll('email', $email);

        return !array_key_exists('is_visible', $userData) || (bool) $userData['is_visible'];
    }

    /**
     * Returns true on success.
     * This will change a users' status to active and send an email with a new password.
     *
     * @throws Exception|TransportExceptionInterface
     */
    public function activateUser(): bool
    {
        if ($this->getStatus() === 'blocked') {
            // Generate and change user password.
            $newPassword = $this->createPassword();
            $this->changePassword($newPassword);
            // Send activation email.
            $subject = '[%sitename%] Login name / activation';
            $displayName = $this->getUserData('display_name');
            $message = sprintf(
                "Name: %s\nLogin name: %s\nNew password: %s",
                is_string($displayName) ? $displayName : '',
                $this->getLogin(),
                $newPassword,
            );
            // Only set to active if the activation mail sent correctly.
            if ($this->mailUser($subject, $message) !== 0) {
                return $this->setStatus('active');
            }

            return true;
        }

        return false;
    }

    /**
     * returns the user's status.
     */
    public function getStatus(): string
    {
        if ($this->status === '') {
            return '';
        }

        if (strlen($this->status) <= 0) {
            return '';
        }

        return $this->status;
    }

    /**
     * Sets the user's status and updates the database entry.
     *
     * @param string $status Status
     */
    public function setStatus(string $status): bool
    {
        // is status allowed?
        $status = strtolower($status);
        if (!in_array($status, array_keys($this->allowedStatus), strict: true)) {
            $this->errors[] = self::ERROR_USER_INVALID_STATUS;

            return false;
        }

        $this->status = $status;
        $update = sprintf(
            "UPDATE %sfaquser SET account_status = '%s' WHERE user_id = %d",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($status),
            $this->userId,
        );

        $res = $this->configuration->getDb()->query($update);
        return (bool) $res;
    }

    /**
     * Sets the auth container
     */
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
     * Returns the encrypted password (hash) stored for the local "db" auth source.
     *
     * The password-reset flow uses it to tell a local account apart from an
     * externally provisioned one; it must never be used as a signing key, because
     * whoever reads the hash could then forge a reset link. Returns an empty
     * string when the loaded account's auth_source is an external identity
     * (LDAP, Keycloak, OIDC, Entra ID, SSO, HTTP, WebAuthn): phpMyFAQ does not
     * own that password, and the random local hash written at provisioning time
     * must never let a reset hand such an account a local password.
     */
    public function getEncryptedPassword(): string
    {
        if (!$this->isLocallyAuthenticated()) {
            return '';
        }

        $login = $this->getLogin();
        if ($login === '') {
            return '';
        }

        $select = sprintf(
            "SELECT pass FROM %sfaquserlogin WHERE login = '%s'",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($login),
        );

        $result = $this->configuration->getDb()->query($select);
        if (!$result) {
            return '';
        }

        $row = $this->configuration->getDb()->fetchArray($result);
        if (!is_array($row) || !array_key_exists('pass', $row) || !is_string($row['pass'])) {
            return '';
        }

        return $row['pass'];
    }

    /**
     * changes the user's password. If $pass is omitted, a new
     * password is generated using the createPassword() method.
     *
     * @param string $pass Password
     * @throws Exception
     */
    public function changePassword(string $pass = ''): bool
    {
        $login = $this->getLogin();
        if ($pass === '') {
            $pass = $this->createPassword();
        }

        $success = false;
        foreach ($this->authContainer as $auth) {
            if ($auth->disableReadOnly()) {
                continue;
            }

            if (!$auth->update($login, $pass)) {
                continue;
            }

            $success = true;
        }

        if ($success) {
            // A password change must invalidate every credential derived from the old
            // password: remember-me tokens and sessions established before the change.
            $this->revokePersistentLogins();
        }

        return $success;
    }

    /**
     * Revokes the remember-me token (and the one it replaced), the stored session and any
     * outstanding password-reset token of the user, so that every device that was logged in before has to authenticate
     * again and a reset link issued before the change cannot be replayed.
     */
    public function revokePersistentLogins(): bool
    {
        $update = sprintf(
            'UPDATE %sfaquser SET remember_me = NULL, remember_me_expires = NULL, '
            . 'remember_me_previous = NULL, remember_me_rotated = NULL, remember_me_series = NULL, session_id = NULL, '
            . 'password_reset_token = NULL, password_reset_expires = NULL WHERE user_id = %d',
            Database::getTablePrefix(),
            $this->userId,
        );

        return (bool) $this->configuration->getDb()->query($update);
    }

    /**
     * Stores the SHA-256 hash of a password-reset token and its expiry. Only the hash is
     * persisted: a copy of the database must not yield a usable reset link.
     */
    public function storePasswordResetToken(string $tokenHash, int $expires): bool
    {
        $update = sprintf(
            "UPDATE %sfaquser SET password_reset_token = '%s', password_reset_expires = %d WHERE user_id = %d",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($tokenHash),
            $expires,
            $this->userId,
        );

        return (bool) $this->configuration->getDb()->query($update);
    }

    /**
     * The hash and expiry of the outstanding password-reset token; an empty hash and 0
     * when none is outstanding.
     *
     * @return array{hash: string, expires: int}
     */
    public function getPasswordResetToken(): array
    {
        $select = sprintf(
            'SELECT password_reset_token, password_reset_expires FROM %sfaquser WHERE user_id = %d',
            Database::getTablePrefix(),
            $this->userId,
        );

        $db = $this->configuration->getDb();
        $row = $db->fetchArray($db->query($select));
        $row = is_array($row) ? $row : [];

        return [
            'hash' => (string) ($row['password_reset_token'] ?? ''),
            'expires' => (int) ($row['password_reset_expires'] ?? 0),
        ];
    }

    /**
     * Removes every passkey of the user. A passkey is a long-lived credential that neither a
     * logout nor revokePersistentLogins() touches, so whenever a password is set without
     * proof of the old credentials (the anonymous reset link, an administrator overwriting
     * the password) the passkeys have to go as well, or a key planted during an earlier
     * session compromise would outlive the recovery.
     */
    public function revokePasskeys(): bool
    {
        return $this->setWebAuthnKeys('');
    }

    /**
     * Sends mail to the current user.
     *
     * @throws Core\Exception|TransportExceptionInterface
     */
    public function mailUser(string $subject, string $message): int
    {
        $mail = new Mail($this->configuration);
        $email = $this->getUserData('email');
        $mail->addTo(is_string($email) ? $email : '');

        $mail->subject = $subject;
        $mail->message = $message;

        $result = $mail->send();
        unset($mail);

        return $result;
    }

    /**
     * Returns true, if a user is a super admin.
     */
    public function isSuperAdmin(): bool
    {
        return $this->isSuperAdmin;
    }

    /**
     * Sets the users "is_superadmin" flag and updates the database entry.
     */
    public function setSuperAdmin(bool $isSuperAdmin): bool
    {
        $this->isSuperAdmin = $isSuperAdmin;
        $update = sprintf(
            'UPDATE %sfaquser SET is_superadmin = %d WHERE user_id = %d',
            Database::getTablePrefix(),
            (int) $this->isSuperAdmin,
            $this->userId,
        );

        $res = $this->configuration->getDb()->query($update);
        return (bool) $res;
    }

    /**
     * Returns an array of user IDs that have the superadmin flag set.
     *
     * @return int[]
     */
    public static function getSuperAdminIds(Configuration $configuration): array
    {
        $query = sprintf('SELECT user_id FROM %sfaquser WHERE is_superadmin = 1', Database::getTablePrefix());

        $result = $configuration->getDb()->query($query);
        if ($result === false) {
            return [];
        }

        $superAdminIds = [];
        while (true) {
            $row = $configuration->getDb()->fetchObject($result);
            if ($row === false || $row === null) {
                break;
            }

            $superAdminIds[] = (int) $row->user_id;
        }

        return $superAdminIds;
    }

    /**
     * Terminates the session ID of user
     *
     * NULL is used instead of '' because installations upgraded from pre-3.x
     * still carry a legacy UNIQUE index on session_id (see #4764).
     */
    public function terminateSessionId(): bool
    {
        $update = sprintf(
            'UPDATE %sfaquser SET session_id = NULL WHERE user_id = %d',
            Database::getTablePrefix(),
            $this->userId,
        );

        return (bool) $this->configuration->getDb()->query($update);
    }

    public function extractUserFromResult(mixed $result): void
    {
        // The database row carries every column as a string, so cast each value explicitly.
        $user = $this->fetchRowArray($result);

        $this->userId = (int) self::column($user, 'user_id', 0);
        $this->login = (string) self::column($user, 'login', '');
        $this->status = (string) self::column($user, 'account_status', '');
        $this->isSuperAdmin = (int) self::column($user, 'is_superadmin', 0) !== 0;
        $this->authSource = (string) self::column($user, 'auth_source', '');
    }

    /**
     * Returns a raw column value of a fetched row, or the default when the column is missing.
     *
     * @param array<array-key, mixed> $row
     */
    private static function column(array $row, string $name, mixed $default): mixed
    {
        return array_key_exists($name, $row) ? $row[$name] : $default;
    }

    /**
     * Fetches the next result row as an associative array, or an empty array.
     *
     * @return array<array-key, mixed>
     */
    private function fetchRowArray(mixed $result): array
    {
        $row = $this->configuration->getDb()->fetchArray($result);

        return is_array($row) ? $row : [];
    }

    public function setWebAuthnKeys(string $webAuthnKeys): bool
    {
        $query = sprintf(
            "UPDATE %sfaquser SET webauthnkeys = '%s' WHERE user_id = %d",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($webAuthnKeys),
            $this->getUserId(),
        );

        return (bool) $this->configuration->getDb()->query($query);
    }

    public function getWebAuthnKeys(): string
    {
        $select = sprintf(
            'SELECT webauthnkeys FROM %sfaquser WHERE user_id = %d',
            Database::getTablePrefix(),
            $this->getUserId(),
        );

        $result = $this->configuration->getDb()->query($select);
        if ($this->configuration->getDb()->numRows($result) === 1) {
            $webAuthnKeys = $this->fetchRowArray($result)['webauthnkeys'] ?? '';

            return is_string($webAuthnKeys) ? $webAuthnKeys : '';
        }

        return '';
    }

    /**
     * Checks if a string is a valid email address.
     *
     * @param string $string String to check
     */
    private function isEmailAddress(string $string): bool
    {
        return filter_var($string, FILTER_VALIDATE_EMAIL) !== false;
    }
}
