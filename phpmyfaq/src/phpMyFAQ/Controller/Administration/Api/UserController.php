<?php

/**
 * The Admin User Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2023-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2023-10-27
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Administration\Report;
use phpMyFAQ\Auth;
use phpMyFAQ\Category;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Helper\MailHelper;
use phpMyFAQ\Permission;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User;
use phpMyFAQ\User\CurrentUser;
use stdClass;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Annotation\Route;

final class UserController extends AbstractController
{
    /**
     * @throws Exception
     */
    #[Route(path: 'admin/api/user/users')]
    public function list(Request $request): JsonResponse
    {
        $this->userHasUserPermission();

        // Capture the acting user's privilege level before any user object is rebound
        // to a target below. A non-SuperAdmin must not enumerate SuperAdmin or protected
        // accounts, mirroring the 403 guard in userData() (see #4782).
        $actingIsSuperAdmin = $this->currentUser->isSuperAdmin();

        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $filtered = Filter::filterVar($request->query->get(key: 'filter'), FILTER_SANITIZE_SPECIAL_CHARS);

        if ('' === $filtered) {
            $allUsers = $currentUser->getAllUsers(withoutAnonymous: false, excludePrivileged: !$actingIsSuperAdmin);
            $userData = [];
            foreach ($allUsers as $allUser) {
                $currentUser->getUserById($allUser, allowBlockedUsers: true);
                $user = new stdClass();
                $user->id = $currentUser->getUserId();
                $user->status = $currentUser->getStatus();
                $user->isSuperAdmin = $currentUser->isSuperAdmin();
                $user->isVisible = $currentUser->getUserData(field: 'is_visible');
                $user->displayName = Report::sanitize($currentUser->getUserData(field: 'display_name'));
                $user->userName = Report::sanitize($currentUser->getLogin());
                $user->email = $currentUser->getUserData(field: 'email');
                $user->authSource = $currentUser->getUserAuthSource();
                $userData[] = $user;
            }

            return $this->json($userData, Response::HTTP_OK);
        }

        $allUsers = [];
        foreach ($currentUser->searchUsers($filtered, excludePrivileged: !$actingIsSuperAdmin) as $singleUser) {
            $users = new stdClass();
            $users->label = $singleUser['login'];
            $users->value = (int) $singleUser['user_id'];
            $allUsers[] = $users;
        }

        return $this->json($allUsers, Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'admin/api/user/users/csv')]
    public function csvExport(): Response
    {
        $this->userHasUserPermission();

        // A non-SuperAdmin must not export SuperAdmin or protected accounts (see #4782).
        $actingIsSuperAdmin = $this->currentUser->isSuperAdmin();

        $currentUser = CurrentUser::getCurrentUser($this->configuration);
        $allUsers = $currentUser->getAllUsers(withoutAnonymous: false, excludePrivileged: !$actingIsSuperAdmin);

        $handle = fopen(filename: 'php://temp', mode: 'r+');
        fputcsv(
            $handle,
            ['ID', 'Status', 'Super Admin', 'Visible', 'Display Name', 'Username', 'Email', 'Auth Source'],
            separator: ',',
            enclosure: '"',
            escape: '\\',
            eol: PHP_EOL,
        );

        foreach ($allUsers as $allUser) {
            $currentUser->getUserById($allUser, allowBlockedUsers: true);
            fputcsv(
                $handle,
                [
                    $currentUser->getUserId(),
                    $currentUser->getStatus(),
                    $currentUser->isSuperAdmin() ? 'true' : 'false',
                    $currentUser->getUserData(field: 'is_visible') ? 'true' : 'false',
                    Report::sanitize($currentUser->getUserData(field: 'display_name')),
                    Report::sanitize($currentUser->getLogin()),
                    $currentUser->getUserData(field: 'email'),
                    $currentUser->getUserAuthSource(),
                ],
                separator: ',',
                enclosure: '"',
                escape: '\\',
                eol: PHP_EOL,
            );
        }

        rewind($handle);

        $content = stream_get_contents($handle);

        fclose($handle);

        $response = new Response($content);
        $response->headers->set(key: 'Content-Type', values: 'text/csv');
        $response->headers->set(key: 'Content-Disposition', values: 'attachment; filename="users.csv"');

        return $response;
    }

    /**
     * @throws Exception|\Exception
     */
    #[Route(path: 'admin/api/user/data/:userId')]
    public function userData(Request $request): JsonResponse
    {
        $this->userHasUserPermission();

        // Capture the acting user's privilege level before the shared current-user
        // service is rebound to the requested target below. $this->currentUser and the
        // service fetched into $user are the same shared instance, so getUserById()
        // below would otherwise overwrite the acting user's identity with the target's.
        $actingIsSuperAdmin = $this->currentUser->isSuperAdmin();

        $user = $this->container->get(id: 'phpmyfaq.user.current_user');

        $user->getUserById((int) $request->attributes->get(key: 'userId'), allowBlockedUsers: true);

        // A non-SuperAdmin must never be able to read a SuperAdmin or protected account.
        if (!$actingIsSuperAdmin && ($user->isSuperAdmin() || $user->getStatus() === 'protected')) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        $userData = [];

        $data = $user->userdata->get(field: '*');
        if (is_array($data)) {
            // Never expose secret material in the admin read API: the live TOTP seed
            // (secret) and the OIDC subject (keycloak_sub) must not leave the server.
            unset($data['secret'], $data['keycloak_sub']);

            $userData = $data;
            $userData['userId'] = $user->getUserId();
            $userData['status'] = $user->getStatus();
            $userData['login'] = $user->getLogin();
            $userData['displayName'] = $userData['display_name'];
            $userData['isSuperadmin'] = $user->isSuperAdmin();
            $userData['authSource'] = $user->getUserAuthSource();
            $userData['isVisible'] = $userData['is_visible'];
            $userData['twoFactorEnabled'] = $userData['twofactor_enabled'];
            $userData['lastModified'] = $userData['last_modified'];
        }

        return $this->json($userData, Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'admin/api/user/permissions/:userId')]
    public function userPermissions(Request $request): JsonResponse
    {
        $this->userHasUserPermission();

        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $userId = $request->attributes->get(key: 'userId');
        $currentUser->getUserById((int) $userId, allowBlockedUsers: true);

        // A non-SuperAdmin must never be able to read a SuperAdmin or protected account's rights.
        if (
            !$this->currentUser->isSuperAdmin()
            && ($currentUser->isSuperAdmin() || $currentUser->getStatus() === 'protected')
        ) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        return $this->json($currentUser->perm->getUserRights((int) $userId), Response::HTTP_OK);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: 'admin/api/user/activate')]
    public function activate(Request $request): JsonResponse
    {
        $this->userHasUserPermission();

        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $data = json_decode($request->getContent());
        if (!Token::getInstance($this->container->get(id: 'session'))->verifyToken(
            page: 'activate-user',
            requestToken: $data->csrfToken,
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $userId = Filter::filterVar($data->userId, FILTER_VALIDATE_INT);

        $currentUser->getUserById((int) $userId, allowBlockedUsers: true);

        // A non-SuperAdmin must never be able to alter a SuperAdmin or protected account.
        if (
            !$this->currentUser->isSuperAdmin()
            && ($currentUser->isSuperAdmin() || $currentUser->getStatus() === 'protected')
        ) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        // Activating a blocked account reverses a block decision and rotates its password, so the
        // acting user must hold every right the target has, as for editing and deleting.
        if (!$this->actingUserHoldsAllRightsOf($currentUser)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        try {
            if ($currentUser->activateUser()) {
                return $this->json(['success' => $currentUser->getStatus()], Response::HTTP_OK);
            }

            return $this->json(['error' => $currentUser->getStatus()], Response::HTTP_BAD_REQUEST);
        } catch (TransportExceptionInterface|\Exception $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: 'admin/api/user/overwrite-password')]
    public function overwritePassword(Request $request): JsonResponse
    {
        $this->userHasUserPermission();

        $data = json_decode($request->getContent());

        $userId = Filter::filterVar($data->userId ?? null, FILTER_VALIDATE_INT);
        $csrfToken = Filter::filterVar($data->csrf ?? null, FILTER_SANITIZE_SPECIAL_CHARS);
        $newPassword = is_string($data->newPassword ?? null) ? $data->newPassword : '';
        $retypedPassword = is_string($data->passwordRepeat ?? null) ? $data->passwordRepeat : '';
        $currentPassword = is_string($data->currentPassword ?? null) ? $data->currentPassword : '';

        if (!Token::getInstance($this->container->get(id: 'session'))->verifyToken(
            page: 'overwrite-password',
            requestToken: $csrfToken,
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        if ($userId === false || (int) $userId <= 0) {
            return $this->json(['error' => Translation::get(key: 'ad_user_error_noId')], Response::HTTP_BAD_REQUEST);
        }

        if (strlen($newPassword) <= 7 || strlen($retypedPassword) <= 7) {
            return $this->json(['error' => Translation::get(key: 'msgPasswordTooShort')], Response::HTTP_BAD_REQUEST);
        }

        $isSelf = $this->currentUser->getUserId() === (int) $userId;
        $actingIsSuperAdmin = $this->currentUser->isSuperAdmin();

        // Only SuperAdmins may change other users' passwords. Self-service is always allowed.
        if (!$isSelf && !$actingIsSuperAdmin) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        // Self-service skips the "old password" form of the password-change page, so the step-up
        // has to happen here: a hijacked session must not be able to take the account over, and
        // the attempts must consume the account's failure budget (CWE-307, CWE-620).
        if ($isSelf) {
            $stepUpResponse = $this->verifyCurrentPasswordStepUp($currentPassword);

            if ($stepUpResponse instanceof JsonResponse) {
                return $stepUpResponse;
            }
        }

        $targetUser = new User($this->configuration);
        $targetUser->getUserById((int) $userId, allowBlockedUsers: true);

        if ($targetUser->getUserId() <= 0) {
            return $this->json(['error' => Translation::get(key: 'ad_user_error_noId')], Response::HTTP_BAD_REQUEST);
        }

        // Defense in depth: a non-SuperAdmin must never be able to alter a SuperAdmin or protected account,
        // even when isSelf would short-circuit the check above.
        if (!$actingIsSuperAdmin && ($targetUser->isSuperAdmin() || $targetUser->getStatus() === 'protected')) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        $auth = new Auth($this->configuration);
        $authSource = $auth->selectAuth($targetUser->getAuthSource(key: 'name'));
        $authSource->getEncryptionContainer($targetUser->getAuthData(key: 'encType'));

        if (hash_equals($newPassword, $retypedPassword)) {
            if (!$targetUser->changePassword($newPassword)) {
                return $this->json(['error' => Translation::get(key: 'ad_passwd_fail')], Response::HTTP_BAD_REQUEST);
            }

            // An administrator overwriting another account's password is resetting its
            // credentials; passkeys are credentials too and must not survive that reset.
            if (!$isSelf) {
                $targetUser->revokeWebAuthnKeys();
            }

            // changePassword() revoked every stored session; keep the one that changed it alive.
            if ($isSelf) {
                $this->currentUser->updateSessionId();
            }

            return $this->json(['success' => Translation::get(key: 'ad_passwdsuc')], Response::HTTP_OK);
        }

        return $this->json(['error' => Translation::get(key: 'msgPasswordsMustBeEqual')], Response::HTTP_BAD_REQUEST);
    }

    /**
     * Verifies the acting user's current password as a step-up check.
     *
     * Failed attempts consume the account's login failure budget and lock the step-up
     * (and the login) once it is exhausted, so a hijacked session cannot guess the
     * password without limit (CWE-307). Mirrors the step-up of the frontend user API
     * and of the administration password-change form.
     *
     * Returns a JsonResponse that the caller must return as is, or null when the
     * password verifies and the caller may proceed.
     *
     * @throws \Exception
     */
    private function verifyCurrentPasswordStepUp(#[\SensitiveParameter] string $currentPassword): ?JsonResponse
    {
        if ($this->currentUser->isStepUpLockedOut()) {
            return $this->json([
                'error' => Translation::get(key: 'msgStepUpLockedOut'),
            ], Response::HTTP_TOO_MANY_REQUESTS);
        }

        if (!$this->currentUser->verifyPassword($currentPassword)) {
            $this->currentUser->stepUpFailure();

            return $this->json([
                'error' => Translation::get(key: 'ad_user_error_currentPasswordInvalid'),
            ], Response::HTTP_FORBIDDEN);
        }

        $this->currentUser->stepUpSuccess();

        return null;
    }

    /**
     * @throws Exception
     * *@throws \Exception
     *
     */
    #[Route(path: 'admin/api/user/delete')]
    public function deleteUser(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::USER_DELETE);

        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $data = json_decode($request->getContent());

        if (!Token::getInstance($this->container->get(id: 'session'))->verifyToken(
            page: 'delete-user',
            requestToken: $data->csrfToken,
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $userId = Filter::filterVar($data->userId, FILTER_VALIDATE_INT);

        $currentUser->getUserById($userId, allowBlockedUsers: true);
        if ($currentUser->getStatus() === 'protected' || $userId === 1) {
            return $this->json([
                'error' => Translation::get(key: 'ad_user_error_protectedAccount'),
            ], Response::HTTP_BAD_REQUEST);
        }

        // A non-SuperAdmin must never be able to delete a SuperAdmin account.
        if (!$this->currentUser->isSuperAdmin() && $currentUser->isSuperAdmin()) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        // Deleting a user destroys all of their rights, so the acting user must hold every right
        // the target has. Otherwise an administrator with the delegable USER_DELETE right could
        // remove a higher-privileged, non-SuperAdmin administrator.
        if (!$this->actingUserHoldsAllRightsOf($currentUser)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        if (!$currentUser->deleteUser()) {
            return $this->json(['error' => Translation::get(key: 'ad_user_error_delete')], Response::HTTP_BAD_REQUEST);
        }

        $category = new Category($this->configuration, [], withPermission: false);
        $category->moveOwnership((int) $userId, newOwner: 1);

        // Remove the user from groups
        if ('basic' !== $this->configuration->get(item: 'security.permLevel')) {
            $permissions = Permission::create(permLevel: 'medium', configuration: $this->configuration);
            $permissions->removeFromAllGroups($userId);
        }

        return $this->json(['success' => Translation::get(key: 'ad_user_deleted')], Response::HTTP_OK);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: 'admin/api/user/add')]
    public function addUser(Request $request): JsonResponse
    {
        $this->userHasUserPermission();

        $data = json_decode($request->getContent());

        if (!Token::getInstance($this->container->get(id: 'session'))->verifyToken(
            page: 'add-user',
            requestToken: $data->csrf,
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $errorMessage = [];

        $userName = Filter::filterVar($data->userName, FILTER_SANITIZE_SPECIAL_CHARS);
        $userRealName = trim(strip_tags((string) $data->realName));
        $userEmail = Filter::filterVar($data->email, FILTER_VALIDATE_EMAIL);
        $automaticPassword = Filter::filterVar($data->automaticPassword, FILTER_VALIDATE_BOOLEAN);
        $userPassword = Filter::filterVar($data->password, FILTER_SANITIZE_SPECIAL_CHARS);
        $userPasswordConfirm = Filter::filterVar($data->passwordConfirm, FILTER_SANITIZE_SPECIAL_CHARS);
        $userIsSuperAdmin = Filter::filterVar($data->isSuperAdmin, FILTER_VALIDATE_BOOLEAN);

        // Only SuperAdmins may grant the SuperAdmin flag. Reject the request when a
        // non-SuperAdmin attempts to set it, to prevent privilege escalation through
        // mass-assignment of is_superadmin on user creation.
        if (!$this->currentUser->isSuperAdmin() && (bool) $userIsSuperAdmin) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        $newUser = new User($this->configuration);

        if (!$newUser->isValidLogin($userName)) {
            $errorMessage[] = Translation::get(key: 'ad_user_error_loginInvalid');
        }

        if ($newUser->getUserByLogin($userName, raiseError: false)) {
            $errorMessage[] = Translation::get(key: 'ad_adus_exerr');
        }

        if ($userRealName === '') {
            $errorMessage[] = Translation::get(key: 'ad_user_error_noRealName');
        }

        if (is_null($userEmail)) {
            $errorMessage[] = Translation::get(key: 'ad_user_error_noEmail');
        }

        if (
            !$automaticPassword
            && (strlen((string) $userPassword) <= 7 || strlen((string) $userPasswordConfirm) <= 7)
        ) {
            $errorMessage[] = Translation::get(key: 'ad_passwd_fail');
        }

        if ($automaticPassword) {
            $userPassword = $newUser->createPassword(minimumLength: 8, allowUnderscore: false);
        }

        if ($errorMessage === []) {
            if (!$newUser->createUser($userName, $userPassword)) {
                $errorMessage[] = $newUser->error();
                return $this->json($errorMessage, Response::HTTP_BAD_REQUEST);
            }

            $newUser->userdata->set(['display_name', 'email', 'is_visible'], [$userRealName, $userEmail, 0]);
            $newUser->setStatus(status: 'active');
            $newUser->setSuperAdmin((bool) $userIsSuperAdmin);

            $mailHelper = new MailHelper($this->configuration);
            try {
                $mailHelper->sendMailToNewUser($newUser, $userPassword);
            } catch (Exception|TransportExceptionInterface) {
                /* @mago-expect lint:no-empty-catch-clause */
            }

            return $this->json(['success' => Translation::get(key: 'ad_adus_suc')], Response::HTTP_OK);
        }

        return $this->json($errorMessage, Response::HTTP_BAD_REQUEST);
    }

    /**
     * @throws Exception|\Exception|TransportExceptionInterface
     */
    #[Route(path: 'admin/api/user/edit')]
    public function editUser(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::USER_EDIT);

        $data = json_decode($request->getContent());

        if (!Token::getInstance($this->container->get(id: 'session'))->verifyToken(
            page: 'update-user-data',
            requestToken: $data->csrfToken,
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $userId = Filter::filterVar($data->userId, FILTER_VALIDATE_INT, default: 0);
        if ($userId === 0) {
            return $this->json(['error' => Translation::get(key: 'ad_user_error_noId')], Response::HTTP_BAD_REQUEST);
        }

        $userData = [];
        $userData['display_name'] = trim(strip_tags((string) $data->display_name));
        $userData['email'] = Filter::filterVar($data->email, FILTER_VALIDATE_EMAIL);
        $userData['last_modified'] = Filter::filterVar($data->last_modified, FILTER_SANITIZE_SPECIAL_CHARS);
        $userStatus = Filter::filterVar($data->user_status, FILTER_SANITIZE_SPECIAL_CHARS, default: 'active');
        $isSuperAdmin = Filter::filterVar($data->is_superadmin, FILTER_SANITIZE_SPECIAL_CHARS);
        $deleteTwoFactor = Filter::filterVar($data->overwrite_twofactor, FILTER_SANITIZE_SPECIAL_CHARS);
        $deleteTwoFactor = $deleteTwoFactor === 'on';

        $actingIsSuperAdmin = $this->currentUser->isSuperAdmin();

        // Only SuperAdmins may grant or revoke the SuperAdmin flag. Reject the request when a
        // non-SuperAdmin attempts to set it, to prevent privilege escalation through
        // mass-assignment of is_superadmin.
        if (!$actingIsSuperAdmin && (bool) $isSuperAdmin) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        $user = new User($this->configuration);
        $user->getUserById($userId, allowBlockedUsers: true);

        // Defense in depth: a non-SuperAdmin must never be able to alter a SuperAdmin or
        // protected account.
        if (!$actingIsSuperAdmin && ($user->isSuperAdmin() || $user->getStatus() === 'protected')) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        // Editing an account changes its recovery email and may wipe its TOTP secret, which hands
        // the password-reset flow of that account to the editor. The "only rights you hold" rule
        // therefore applies here as well: a non-SuperAdmin may not edit an account holding rights
        // they do not hold themselves, otherwise USER_EDIT alone would allow taking over any more
        // privileged non-SuperAdmin account.
        if (!$this->actingUserHoldsAllRightsOf($user)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        $stats = $user->getStatus();

        // reset two-factor authentication if required
        if ($deleteTwoFactor) {
            $user->setUserData(['secret' => '', 'twofactor_enabled' => 0]);
        }

        // set a new password and sent email if a user is switched to active
        if ($stats === 'blocked' && $userStatus === 'active' && !$user->activateUser()) {
            $userStatus = 'invalid_status';
        }

        // Only SuperAdmins may change the super-admin flag.
        if ($actingIsSuperAdmin) {
            $user->setSuperAdmin((bool) $isSuperAdmin);
        }

        if (!$user->userdata->set(array_keys($userData), array_values($userData)) || !$user->setStatus($userStatus)) {
            return $this->json(['error' => 'ad_msg_mysqlerr'], Response::HTTP_BAD_REQUEST);
        }

        $success =
            Translation::get(key: 'ad_msg_savedsuc_1')
            . ' "'
            . Strings::htmlentities($user->getLogin(), ENT_QUOTES)
            . '" '
            . Translation::get(key: 'ad_msg_savedsuc_2');
        return $this->json(['success' => $success], Response::HTTP_OK);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: 'admin/api/user/update-rights')]
    public function updateUserRights(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::USER_EDIT);

        $data = json_decode($request->getContent());

        if (!Token::getInstance($this->container->get(id: 'session'))->verifyToken(
            page: 'update-user-rights',
            requestToken: $data->csrfToken,
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $userId = Filter::filterVar($data->userId, FILTER_VALIDATE_INT, default: 0);

        if (0 === (int) $userId) {
            return $this->json(['error' => Translation::get(key: 'ad_user_error_noId')], Response::HTTP_BAD_REQUEST);
        }

        $userRights = Filter::filterVar($data->userRights, FILTER_SANITIZE_SPECIAL_CHARS, []);
        if (!is_array($userRights)) {
            $userRights = [];
        }

        $actingIsSuperAdmin = $this->currentUser->isSuperAdmin();

        // A non-SuperAdmin may only assign rights they hold themselves. This prevents an
        // administrator with the delegable USER_EDIT right from granting privileges they do not
        // possess (privilege escalation).
        if (!$actingIsSuperAdmin) {
            $actingUserId = $this->currentUser->getUserId();
            foreach ($userRights as $userRight) {
                if (!$this->currentUser->perm->hasPermission($actingUserId, (int) $userRight)) {
                    return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
                }
            }
        }

        $user = new User($this->configuration);
        $user->getUserById($userId);

        // Defense in depth: a non-SuperAdmin must never be able to alter a SuperAdmin or
        // protected account.
        if (!$actingIsSuperAdmin && ($user->isSuperAdmin() || $user->getStatus() === 'protected')) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        // The rights of the target user are wiped before the submitted ones are granted again, so
        // the acting user must hold every right the target currently has. Without this check an
        // administrator with the delegable USER_EDIT right could submit an empty rights list and
        // destroy privileges they could never grant.
        if (!$this->actingUserHoldsAllRightsOf($user)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        if (!$user->perm->refuseAllUserRights($userId)) {
            return $this->json(['error' => Translation::get(key: 'ad_msg_mysqlerr')], Response::HTTP_BAD_REQUEST);
        }

        foreach ($userRights as $userRight) {
            $user->perm->grantUserRight($userId, (int) $userRight);
        }

        // Rights are re-read from the database on every request, so the acting admin's
        // own session must stay alive - terminating it would log them out immediately.
        if ($user->getUserId() !== $this->currentUser->getUserId()) {
            try {
                $user->terminateSessionId();
            } catch (\Throwable $throwable) {
                // The rights are already saved; a failed session invalidation must not
                // turn the response into a raw exception page.
                $this->configuration
                    ->getLogger()
                    ->error(sprintf('Terminating session of user %d failed: %s', $userId, $throwable->getMessage()));
            }
        }

        $success =
            Translation::get(key: 'ad_msg_savedsuc_1')
            . ' "'
            . Strings::htmlentities($user->getLogin(), ENT_QUOTES)
            . '" '
            . Translation::get(key: 'ad_msg_savedsuc_2');

        return $this->json(['success' => $success], Response::HTTP_OK);
    }

    /**
     * A non-SuperAdmin may only remove or replace rights they hold themselves. This mirrors the
     * "only rights you hold" rule that updateUserRights() applies to rights being granted, and
     * applies it to rights being taken away as well.
     *
     * Whether the acting user holds every right the target user holds, directly or via their
     * groups. Group rights must be counted: with permLevel "medium" administrators usually get
     * their rights through groups, and they would otherwise look like accounts without rights.
     *
     * @throws \Exception
     */
    private function actingUserHoldsAllRightsOf(User $user): bool
    {
        if ($this->currentUser->isSuperAdmin()) {
            return true;
        }

        $actingUserId = $this->currentUser->getUserId();
        foreach ($user->perm->getAllUserRights($user->getUserId()) as $userRight) {
            if (!$this->currentUser->perm->hasPermission($actingUserId, (int) $userRight)) {
                return false;
            }
        }

        return true;
    }
}
