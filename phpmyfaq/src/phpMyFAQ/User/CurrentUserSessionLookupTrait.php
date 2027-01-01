<?php

/**
 * Trait for looking up the current user from session or cookie
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-02-24
 */

declare(strict_types=1);

namespace phpMyFAQ\User;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Session\SessionWrapper;
use Symfony\Component\HttpFoundation\Request;

trait CurrentUserSessionLookupTrait
{
    /**
     * Returns the current user object from the session, or from the remember-me cookie when
     * there is no valid session. The cookie must stay the fallback: a cookie login replaces
     * the remember-me token and the session ID, which a request with a valid session must
     * not do.
     *
     * @throws Exception
     */
    public static function getCurrentUser(Configuration $configuration): CurrentUser
    {
        $user = self::getFromSession($configuration);

        if (!$user instanceof CurrentUser) {
            $user = self::getFromCookie($configuration);
        }

        if (!$user instanceof CurrentUser) {
            return new CurrentUser($configuration);
        }

        $user->setLoggedIn(true);
        return $user;
    }

    /**
     * Returns the current user ID and group IDs as an array, default values are -1
     *
     * @return array{0: int, 1: int[]}
     */
    public static function getCurrentUserGroupId(?CurrentUser $user = null): array
    {
        if ($user === null) {
            return [-1, [-1]];
        }

        $currentUser = $user->getUserId();
        $currentGroups = [-1];
        if ($user->perm instanceof MediumPermission) {
            $currentGroups = $user->perm->getUserGroups($currentUser);
        }

        if ($currentGroups === []) {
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
     */
    public static function getFromSession(Configuration $configuration): ?CurrentUser
    {
        $sessionWrapper = new SessionWrapper();
        // there is no valid user object in the session
        if (
            !$sessionWrapper->has(CurrentUser::SESSION_CURRENT_USER)
            || !$sessionWrapper->has(CurrentUser::SESSION_ID_TIMESTAMP)
        ) {
            return null;
        }

        // create a new CurrentUser object
        $user = new CurrentUser($configuration);
        $user->getUserById((int) $sessionWrapper->get(CurrentUser::SESSION_CURRENT_USER));

        // never restore the anonymous user (or an unknown one) from the session
        if ($user->getUserId() <= 0) {
            return null;
        }

        // user object is timed out
        if ($user->sessionIsTimedOut()) {
            $user->deleteFromSession();
            $user->errors[] = 'Session timed out.';

            return null;
        }

        // session-id isn't found in the user table
        $sessionInfo = $user->getSessionInfo();
        $sessionId = $sessionInfo['session_id'] ?? '';
        if ($sessionId === '' || $sessionId !== session_id()) {
            return null;
        }

        // check ip
        if (
            (bool) $configuration->get('security.ipCheck')
            && $sessionInfo['ip'] !== Request::createFromGlobals()->getClientIp()
        ) {
            return null;
        }

        // session-id needs to be updated
        if ($user->sessionIdIsTimedOut()) {
            $user->updateSessionId();
        }

        // user is now logged in
        $user->loggedIn = true;
        // save the current user to the session and return the instance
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
     * A token that logs a user in is replaced by a new one. The token it replaced keeps
     * working for a short grace period, without being replaced again; after that the use of
     * any replaced token revokes the remember-me login and the session of the user.
     *
     * @throws Exception
     */
    public static function getFromCookie(Configuration $configuration): ?CurrentUser
    {
        $request = Request::createFromGlobals();
        if ($request->cookies->get(UserSession::COOKIE_NAME_REMEMBER_ME) === null) {
            return null;
        }

        $token = $request->cookies->get(UserSession::COOKIE_NAME_REMEMBER_ME, '');

        // create a new CurrentUser object
        $user = new CurrentUser($configuration);
        // A current token that cannot be replaced was replaced or revoked by another request
        // since the lookup. Only the grace period of a replaced token may still log in then.
        $hasReplacedToken = $user->getUserByCookie($token) && $user->rotateRememberMeToken($token);
        if (!$hasReplacedToken && !$user->getUserByReplacedRememberMeToken($token)) {
            return null;
        }

        // sessionId needs to be updated, unless the token chain was revoked in the meantime
        if (!$user->updateSessionIdForRememberMeToken($token)) {
            return null;
        }

        // user is now logged in
        $user->loggedIn = true;
        // save current user to session and return the instance
        $user->saveToSession();

        return $user;
    }
}
