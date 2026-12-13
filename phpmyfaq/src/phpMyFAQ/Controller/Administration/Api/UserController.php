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
use phpMyFAQ\Auth\WebAuthn\StoredPasskeys;
use phpMyFAQ\Category;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\AdminLogType;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Helper\MailHelper;
use phpMyFAQ\Language;
use phpMyFAQ\Permission;
use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Permission\RightGrant;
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
use Symfony\Component\Routing\Attribute\Route;

/* @mago-expect lint:cyclomatic-complexity - each endpoint validates its full payload inline; split planned with the admin API rework */
/* @mago-expect lint:kan-defect - permission-level guards on every endpoint raise the score; split planned with the admin API rework */
final class UserController extends AbstractAdministrationApiController
{
    public function __construct(
        private readonly CurrentUser $currentUserService,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'user/users', name: 'admin.api.user.users', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $this->userHasUserPermission();

        // Capture the acting user's privilege level before any user object is rebound
        // to a target below. A non-SuperAdmin must not enumerate SuperAdmin or protected
        // accounts, mirroring the 403 guard in userData() (see #4782).
        $actingIsSuperAdmin = $this->currentUser->isSuperAdmin();

        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $filtered = Filter::filterVar($request->query->get(key: 'filter'), FILTER_SANITIZE_SPECIAL_CHARS, '');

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
                $displayName = $currentUser->getUserData(field: 'display_name');
                $user->displayName = Report::sanitize(is_string($displayName) ? $displayName : '');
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
    #[Route(path: 'user/users.csv', name: 'admin.api.user.users.csv', methods: ['GET'])]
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
                    Report::sanitize(
                        is_string($displayName = $currentUser->getUserData(field: 'display_name')) ? $displayName : '',
                    ),
                    Report::sanitize($currentUser->getLogin()),
                    $currentUser->getUserData(field: 'email'),
                    $currentUser->getUserAuthSource(),
                ],
                separator: ',',
                enclosure: '"',
                eol: PHP_EOL,
            );
        }

        rewind($handle);

        $content = (string) stream_get_contents($handle);

        fclose($handle);

        $this->adminLog->log($this->currentUser, AdminLogType::DATA_EXPORT_USERS->value);

        $response = new Response($content);
        $response->headers->set(key: 'Content-Type', values: 'text/csv');
        $response->headers->set(key: 'Content-Disposition', values: 'attachment; filename="users.csv"');

        return $response;
    }

    /**
     * @throws Exception|\Exception
     */
    #[Route(path: 'user/data/{userId}', name: 'admin.api.user.data', methods: ['GET'])]
    public function userData(Request $request): JsonResponse
    {
        $this->userHasUserPermission();

        // Capture the acting user's privilege level before the shared current-user
        // service is rebound to the requested target below. $this->currentUser and the
        // injected service are the same shared instance, so getUserById() below would
        // otherwise overwrite the acting user's identity with the target's.
        $actingIsSuperAdmin = $this->currentUser->isSuperAdmin();

        $this->currentUserService->getUserById((int) $request->attributes->get(key: 'userId'), allowBlockedUsers: true);

        // A non-SuperAdmin must never be able to read a SuperAdmin or protected account.
        if (
            !$actingIsSuperAdmin
            && ($this->currentUserService->isSuperAdmin() || $this->currentUserService->getStatus() === 'protected')
        ) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        $userData = [];

        $data = $this->currentUserService->userData()->get(field: '*');
        if (is_array($data)) {
            // Never expose secret material in the admin read API: the live TOTP seed
            // (secret) and the identity-provider links (keycloak_sub, oidc_sub, oidc_iss) must not leave the server.
            unset($data['secret'], $data['keycloak_sub'], $data['oidc_sub'], $data['oidc_iss']);

            $userData = $data;
            $userData['userId'] = $this->currentUserService->getUserId();
            $userData['status'] = $this->currentUserService->getStatus();
            $userData['login'] = $this->currentUserService->getLogin();
            $userData['displayName'] = $userData['display_name'];
            $userData['isSuperadmin'] = $this->currentUserService->isSuperAdmin();
            $userData['authSource'] = $this->currentUserService->getUserAuthSource();
            $userData['isVisible'] = $userData['is_visible'];
            $userData['twoFactorEnabled'] = $userData['twofactor_enabled'];
            $userData['hasPasskeys'] =
                StoredPasskeys::fromJson($this->currentUserService->getWebAuthnKeys())->count() > 0;
            $userData['lastModified'] = $userData['last_modified'];
        }

        return $this->json($userData, Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'user/permissions/{userId}', name: 'admin.api.user.permissions', methods: ['GET'])]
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
    #[Route(path: 'user/activate', name: 'admin.api.user.activate', methods: ['PUT'])]
    public function activate(Request $request): JsonResponse
    {
        $this->userHasUserPermission();

        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $data = $this->getJsonObject($request);
        if (!Token::getInstance($this->session)->verifyToken(
            page: 'activate-user',
            requestToken: (string) ($data->csrfToken ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $userId = (int) Filter::filterVar($data->userId ?? null, FILTER_VALIDATE_INT);

        if (!$currentUser->getUserById($userId, allowBlockedUsers: true)) {
            return $this->json(['error' => Translation::get(key: 'ad_user_error_noId')], Response::HTTP_BAD_REQUEST);
        }

        // A non-SuperAdmin must never be able to alter a SuperAdmin or protected account.
        if (
            !$this->currentUser->isSuperAdmin()
            && ($currentUser->isSuperAdmin() || $currentUser->getStatus() === 'protected')
        ) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        // Activating a blocked account rotates its password and puts every right it holds back
        // into circulation, so the "only rights you hold" rule applies here as it does to editing
        // and deleting: a non-SuperAdmin must not reactivate a more privileged account, nor one
        // holding a right in a wider category or language scope.
        if (!$this->currentUser->isSuperAdmin() && !$this->actingUserHoldsAllRightsInScopeOf($currentUser)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        try {
            if ($currentUser->activateUser()) {
                $this->adminLog->log($this->currentUser, AdminLogType::USER_EDIT->value . ' (activated):' . $userId);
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
    #[Route(path: 'user/overwrite-password', name: 'admin.api.user.overwrite-password', methods: ['PUT'])]
    public function overwritePassword(Request $request): JsonResponse
    {
        $this->userHasUserPermission();

        $data = $this->getJsonObject($request);

        $userId = (int) Filter::filterVar($data->userId ?? null, FILTER_VALIDATE_INT);
        $csrfToken = Filter::filterVar($data->csrf ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        // The login form verifies the sanitised form of the typed password, so the passwords
        // have to be stored and checked in that same form here.
        $newPassword = Filter::filterVar(
            is_string($data->newPassword ?? null) ? $data->newPassword : '',
            FILTER_SANITIZE_SPECIAL_CHARS,
            default: '',
        );
        $retypedPassword = Filter::filterVar(
            is_string($data->passwordRepeat ?? null) ? $data->passwordRepeat : '',
            FILTER_SANITIZE_SPECIAL_CHARS,
            default: '',
        );
        $currentPassword = Filter::filterVar(
            is_string($data->currentPassword ?? null) ? $data->currentPassword : '',
            FILTER_SANITIZE_SPECIAL_CHARS,
            default: '',
        );

        if (!Token::getInstance($this->session)->verifyToken(page: 'overwrite-password', requestToken: $csrfToken)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        if ($userId <= 0) {
            return $this->json(['error' => Translation::get(key: 'ad_user_error_noId')], Response::HTTP_BAD_REQUEST);
        }

        if (strlen($newPassword) <= 7 || strlen($retypedPassword) <= 7) {
            return $this->json(['error' => Translation::get(key: 'msgPasswordTooShort')], Response::HTTP_BAD_REQUEST);
        }

        // Validate the new password before the step-up check below, so a typo in the
        // new password never consumes the account's login failure budget.
        if (!hash_equals($newPassword, $retypedPassword)) {
            return $this->json([
                'error' => Translation::get(key: 'msgPasswordsMustBeEqual'),
            ], Response::HTTP_BAD_REQUEST);
        }

        $isSelf = $this->currentUser->getUserId() === (int) $userId;
        $actingIsSuperAdmin = $this->currentUser->isSuperAdmin();

        // Only SuperAdmins may change other users' passwords. Self-service is always allowed.
        if (!$isSelf && !$actingIsSuperAdmin) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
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

        // Changing your own password must prove knowledge of the current one, so a
        // session or CSRF-token foothold alone cannot take the account over (CWE-620).
        // Runs after the permission guards above so an unauthorised caller never gets
        // a password oracle, and after them only for the caller's own account.
        if ($isSelf) {
            $stepUpFailure = $this->verifyCurrentPassword($currentPassword);

            if ($stepUpFailure instanceof JsonResponse) {
                return $stepUpFailure;
            }
        }

        $auth = new Auth($this->configuration);
        $authSource = $auth->selectAuth(User::LOCAL_AUTH_DRIVER);
        $authSource->getEncryptionContainer((string) ($targetUser->getAuthData(key: 'encType') ?? ''));

        if (!$targetUser->changePassword($newPassword)) {
            return $this->json(['error' => Translation::get(key: 'ad_passwd_fail')], Response::HTTP_BAD_REQUEST);
        }

        // changePassword() revoked every stored session; keep the one that changed it alive.
        if ($isSelf) {
            $this->currentUser->updateSessionId();
        }

        // An administrator resetting somebody else's password is recovering the account:
        // passkeys planted by whoever held it before must not survive the recovery.
        if (!$isSelf) {
            $targetUser->revokePasskeys();
        }

        $this->adminLog->log($this->currentUser, AdminLogType::USER_CHANGE_PASSWORD->value . ':' . $userId);

        return $this->json(['success' => Translation::get(key: 'ad_passwdsuc')], Response::HTTP_OK);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: 'user/delete', name: 'admin.api.user.delete', methods: ['DELETE'])]
    public function deleteUser(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::USER_DELETE);

        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $data = $this->getJsonObject($request);

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'delete-user',
            requestToken: (string) ($data->csrfToken ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $userId = Filter::filterVar($data->userId ?? null, FILTER_VALIDATE_INT);

        if (!is_int($userId)) {
            return $this->json(['error' => Translation::get(key: 'ad_user_error_noId')], Response::HTTP_BAD_REQUEST);
        }

        $currentUser->getUserById($userId, allowBlockedUsers: true);
        $superAdminIds = User::getSuperAdminIds($this->configuration);
        if ($currentUser->getStatus() === 'protected' || in_array($userId, $superAdminIds, strict: true)) {
            return $this->json([
                'error' => Translation::get(key: 'ad_user_error_protectedAccount'),
            ], Response::HTTP_BAD_REQUEST);
        }

        // Deleting an account destroys every right it holds, so the "only rights you hold" rule
        // applies here as well: a non-SuperAdmin holding the delegable USER_DELETE right must not
        // be able to remove a more privileged administrator. Blocking SuperAdmin and protected
        // targets alone leaves every other, more privileged account reachable.
        //
        // The scope counts too: a right the acting user holds only for some categories or
        // languages does not cover an account holding it in a wider scope.
        if (!$this->currentUser->isSuperAdmin() && !$this->actingUserHoldsAllRightsInScopeOf($currentUser)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        if (!$currentUser->deleteUser()) {
            return $this->json(['error' => Translation::get(key: 'ad_user_error_delete')], Response::HTTP_BAD_REQUEST);
        }

        $category = new Category($this->configuration, [], withPermission: false);
        $category->moveOwnership((int) $userId, newOwner: 1);

        // Remove the user from groups
        if ('basic' !== $this->configuration->get(item: 'security.permLevel')) {
            $permissions = new MediumPermission($this->configuration);
            $permissions->removeFromAllGroups($userId);
        }

        $this->adminLog->log($this->currentUser, AdminLogType::USER_DELETE->value . ':' . $userId);

        return $this->json(['success' => Translation::get(key: 'ad_user_deleted')], Response::HTTP_OK);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: 'user/add', name: 'admin.api.user.add', methods: ['POST'])]
    public function addUser(Request $request): JsonResponse
    {
        $this->userHasUserPermission();

        $data = $this->getJsonObject($request);

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'add-user',
            requestToken: (string) ($data->csrf ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $errorMessage = [];

        $userName = Filter::filterVar($data->userName ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $userRealName = trim(strip_tags((string) ($data->realName ?? '')));
        $userEmail = Filter::filterEmail($data->email ?? '', default: '');
        $automaticPassword = (bool) Filter::filterVar($data->automaticPassword ?? false, FILTER_VALIDATE_BOOLEAN);
        $userPassword = Filter::filterVar($data->password ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $userPasswordConfirm = Filter::filterVar($data->passwordConfirm ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $userIsSuperAdmin = (bool) Filter::filterVar($data->isSuperAdmin ?? false, FILTER_VALIDATE_BOOLEAN);

        // Only SuperAdmins may grant the SuperAdmin flag. Reject the request when a
        // non-SuperAdmin attempts to set it, to prevent privilege escalation through
        // mass-assignment of is_superadmin on user creation.
        if (!$this->currentUser->isSuperAdmin() && $userIsSuperAdmin) {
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

        if ($userEmail === '') {
            $errorMessage[] = Translation::get(key: 'ad_user_error_noEmail');
        }

        if (!$automaticPassword && (strlen($userPassword) <= 7 || strlen($userPasswordConfirm) <= 7)) {
            $errorMessage[] = Translation::get(key: 'ad_passwd_fail');
        }

        if (!$automaticPassword && !hash_equals($userPassword, $userPasswordConfirm)) {
            $errorMessage[] = Translation::get(key: 'msgPasswordsMustBeEqual');
        }

        if ($automaticPassword) {
            $userPassword = $newUser->createPassword(minimumLength: 8, allowUnderscore: false);
        }

        if ($errorMessage === []) {
            if (!$newUser->createUser($userName, $userPassword)) {
                $errorMessage[] = $newUser->error();
                return $this->json($errorMessage, Response::HTTP_BAD_REQUEST);
            }

            $newUser->userData()->set(['display_name', 'email', 'is_visible'], [$userRealName, $userEmail, 0]);
            $newUser->setStatus(status: 'active');
            $newUser->setSuperAdmin($userIsSuperAdmin);

            $mailHelper = new MailHelper($this->configuration);
            try {
                $mailHelper->sendMailToNewUser($newUser, $userPassword);
            } catch (Exception|TransportExceptionInterface $exception) {
                $this->configuration->getLogger()->warning('Failed to send new user mail.', [$exception->getMessage()]);
            }

            $this->adminLog->log($this->currentUser, AdminLogType::USER_ADD->value . ':' . $newUser->getUserId());

            return $this->json(['success' => Translation::get(key: 'ad_adus_suc')], Response::HTTP_OK);
        }

        return $this->json($errorMessage, Response::HTTP_BAD_REQUEST);
    }

    /**
     * @throws Exception|\Exception|TransportExceptionInterface
     */
    #[Route(path: 'user/edit', name: 'admin.api.user.edit', methods: ['PUT'])]
    public function editUser(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::USER_EDIT);

        $data = $this->getJsonObject($request);

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'update-user-data',
            requestToken: (string) ($data->csrfToken ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $userId = (int) Filter::filterVar($data->userId ?? null, FILTER_VALIDATE_INT, default: 0);
        if ($userId === 0) {
            return $this->json(['error' => Translation::get(key: 'ad_user_error_noId')], Response::HTTP_BAD_REQUEST);
        }

        $userData = [];
        $userData['display_name'] = trim(strip_tags((string) ($data->display_name ?? '')));
        $userData['email'] = Filter::filterEmail($data->email ?? '', default: '');
        $userData['last_modified'] = Filter::filterVar($data->last_modified ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $userStatus = Filter::filterVar(
            $data->user_status ?? 'active',
            FILTER_SANITIZE_SPECIAL_CHARS,
            default: 'active',
        );
        $isSuperAdmin = Filter::filterVar($data->is_superadmin ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $deleteTwoFactor = (bool) Filter::filterVar($data->overwrite_twofactor ?? false, FILTER_VALIDATE_BOOLEAN);
        $revokePasskeys = (bool) Filter::filterVar($data->revoke_passkeys ?? false, FILTER_VALIDATE_BOOLEAN);

        $actingIsSuperAdmin = $this->currentUser->isSuperAdmin();

        // Only SuperAdmins may grant or revoke the SuperAdmin flag. Reject the request when a
        // non-SuperAdmin attempts to set it, to prevent privilege escalation through
        // mass-assignment of is_superadmin.
        if (!$actingIsSuperAdmin && (bool) $isSuperAdmin) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        $user = new User($this->configuration);
        if (!$user->getUserById($userId, allowBlockedUsers: true)) {
            return $this->json(['error' => Translation::get(key: 'ad_user_error_noId')], Response::HTTP_BAD_REQUEST);
        }

        // Defense in depth: a non-SuperAdmin must never be able to alter a SuperAdmin or
        // protected account.
        if (!$actingIsSuperAdmin && ($user->isSuperAdmin() || $user->getStatus() === 'protected')) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        // A non-SuperAdmin may only edit users whose rights they hold themselves. Overwriting the
        // e-mail address or resetting two-factor authentication of a more privileged administrator
        // would otherwise let a USER_EDIT holder take over that account (privilege escalation).
        //
        // Holding a right is not enough: the takeover hands over the target's rights in the
        // target's scope, so a right the acting user holds only for some categories or languages
        // does not cover a target holding it in a wider scope.
        if (!$actingIsSuperAdmin && !$this->actingUserHoldsAllRightsInScopeOf($user)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        $stats = $user->getStatus();
        $wasSuperAdmin = $user->isSuperAdmin();

        // reset two-factor authentication if required
        if ($deleteTwoFactor) {
            $user->setUserData(['secret' => '', 'twofactor_enabled' => 0]);
            $this->adminLog->log($this->currentUser, AdminLogType::AUTH_2FA_RESET->value . ':' . $userId);
        }

        // Removes every passkey of the account, e.g. one planted during a session compromise.
        if ($revokePasskeys) {
            $user->revokePasskeys();
            $this->adminLog->log($this->currentUser, AdminLogType::AUTH_WEBAUTHN_REMOVED->value . ':' . $userId);
        }

        // set a new password and sent email if a user is switched to active
        if ($stats === 'blocked' && $userStatus === 'active' && !$user->activateUser()) {
            $userStatus = 'invalid_status';
        }

        // Only SuperAdmins may change the super-admin flag.
        if ($actingIsSuperAdmin) {
            $user->setSuperAdmin((bool) $isSuperAdmin);
        }

        // Log status change
        if ($stats !== $userStatus) {
            $this->adminLog->log(
                $this->currentUser,
                AdminLogType::USER_STATUS_CHANGED->value . ':' . $userId . ' (' . $stats . ' -> ' . $userStatus . ')',
            );
        }

        // Log super-admin flag changes
        if (!$wasSuperAdmin && (bool) $isSuperAdmin) {
            $this->adminLog->log($this->currentUser, AdminLogType::USER_SUPERADMIN_GRANTED->value . ':' . $userId);
        }

        if ($wasSuperAdmin && !(bool) $isSuperAdmin) {
            $this->adminLog->log($this->currentUser, AdminLogType::USER_SUPERADMIN_REVOKED->value . ':' . $userId);
        }

        if (!$user->userData()->set(array_keys($userData), array_values($userData)) || !$user->setStatus($userStatus)) {
            return $this->json(['error' => 'ad_msg_mysqlerr'], Response::HTTP_BAD_REQUEST);
        }

        $this->adminLog->log($this->currentUser, AdminLogType::USER_EDIT->value . ':' . $userId);

        $success =
            Translation::getString(key: 'ad_msg_savedsuc_1')
            . ' "'
            . Strings::htmlentities($user->getLogin(), ENT_QUOTES)
            . '" '
            . Translation::getString(key: 'ad_msg_savedsuc_2');
        return $this->json(['success' => $success], Response::HTTP_OK);
    }

    /**
     * Whether the acting user holds every right the target user holds, directly or via
     * their groups. Mirrors the "only rights you hold" rule of updateUserRights().
     *
     * @throws Exception
     */
    private function actingUserHoldsAllRightsOf(User $user): bool
    {
        $actingUserId = $this->currentUser->getUserId();

        return array_all(
            $user->perm->getAllUserRights($user->getUserId()),
            fn(mixed $rightId): bool => $this->currentUser->perm->hasPermission($actingUserId, (int) $rightId),
        );
    }

    /**
     * Whether the acting user holds every right the target user holds, in at least the language
     * and category scope the target holds it in. Taking over or deleting an account acts on its
     * rights in their full scope, so a right held only for some categories or languages does not
     * cover a target holding it unrestricted, or in a category or language the acting user lacks.
     *
     * @throws Exception
     */
    private function actingUserHoldsAllRightsInScopeOf(User $user): bool
    {
        $actingUserId = $this->currentUser->getUserId();
        $actingPermission = $this->currentUser->perm;
        $userId = $user->getUserId();

        return array_all(
            $user->perm->getAllUserRights($userId),
            static fn(mixed $rightId): bool => (
                $actingPermission->hasPermission($actingUserId, (int) $rightId)
                && $actingPermission
                    ->getScopeForRight($actingUserId, (int) $rightId)
                    ->coversScope($user->perm->getScopeForRight($userId, (int) $rightId))
            ),
        );
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: 'user/update-rights', name: 'admin.api.user.update-rights', methods: ['PUT'])]
    public function updateUserRights(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::USER_EDIT);

        $data = $this->getJsonObject($request);

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'update-user-rights',
            requestToken: (string) ($data->csrfToken ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $userId = (int) Filter::filterVar($data->userId ?? null, FILTER_VALIDATE_INT, default: 0);

        if (0 === (int) $userId) {
            return $this->json(['error' => Translation::get(key: 'ad_user_error_noId')], Response::HTTP_BAD_REQUEST);
        }

        // userRights arrives as a JSON array of permission ids. Validate each element as a
        // positive integer and drop anything malformed, so only real right ids can reach the
        // escalation guard and grantUserRight() (a bad value must never become right id 0).
        $submittedRights = is_array($data->userRights ?? null) ? $data->userRights : [];
        $userRights = [];
        foreach ($submittedRights as $submittedRight) {
            $rightId = Filter::filterVar($submittedRight, FILTER_VALIDATE_INT, default: 0);
            if ($rightId > 0) {
                $userRights[] = $rightId;
            }
        }

        $actingIsSuperAdmin = $this->currentUser->isSuperAdmin();

        // A non-SuperAdmin may only assign rights they hold themselves. This prevents an
        // administrator with the delegable USER_EDIT right from granting privileges they do not
        // possess (privilege escalation).
        //
        // Holding a right is not enough: a right held only for some languages must not be
        // re-granted in a wider scope, or the acting user could widen their own scope by
        // re-saving the rights they already hold. The acting user's scope per right is captured
        // here, before any write, because it may itself derive from the user being edited.
        $ownScopes = [];
        if (!$actingIsSuperAdmin) {
            $actingUserId = $this->currentUser->getUserId();
            foreach ($userRights as $userRight) {
                if (!$this->currentUser->perm->hasPermission($actingUserId, (int) $userRight)) {
                    return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
                }

                // A direct user right is never category-restricted, so it may only be re-granted
                // for the languages the acting user holds it in across every category. A right
                // held only for some categories (through a category-restricted group) does not
                // count, or it would become global. null means unrestricted; an empty list
                // means the right is not held globally in any language and cannot be handed
                // out, which is decided below, once the target's current rights are known.
                $ownScopes[(int) $userRight] = $this->currentUser
                    ->perm
                    ->getScopeForRight($actingUserId, (int) $userRight)
                    ->languagesInEveryCategory();
            }
        }

        // A blocked account has to load as well: left unloaded, the guards below would judge
        // an empty user and pass, while the writes further down hit the real account.
        $user = new User($this->configuration);
        if (!$user->getUserById($userId, allowBlockedUsers: true)) {
            return $this->json(['error' => Translation::get(key: 'ad_user_error_noId')], Response::HTTP_BAD_REQUEST);
        }

        // Defense in depth: a non-SuperAdmin must never be able to alter a SuperAdmin or
        // protected account.
        if (!$actingIsSuperAdmin && ($user->isSuperAdmin() || $user->getStatus() === 'protected')) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        // The "only rights you hold" rule above covers the rights being granted. This endpoint also
        // revokes every right the target currently holds, so it must apply in the removal direction
        // too: otherwise a USER_EDIT holder could strip the rights of a more privileged
        // administrator - with an empty list, the grant check never runs at all.
        if (!$actingIsSuperAdmin && !$this->actingUserHoldsAllRightsOf($user)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        // refuseAllUserRights() drops the per-right language restriction rows along with the
        // rights, and a missing restriction row means "all languages". Capture the target's
        // restrictions first so a right that survives the save keeps its scope.
        $existingScopes = $user->perm instanceof BasicPermission
            ? $user->perm->getAllUserLanguageRestrictions($userId)
            : [];
        $heldRights = $user->perm->getUserRights($userId);

        // The acting user may only grant and revoke within their own scope. A right the target
        // already holds is left exactly as it is, so only the rights this save adds or takes
        // away are judged: a new right needs a scope it can be handed out in, and a right is
        // only taken away from a target holding it in no wider scope than the acting user.
        if (!$actingIsSuperAdmin) {
            foreach (array_diff($userRights, $heldRights) as $grantedRight) {
                if ($ownScopes[(int) $grantedRight] === []) {
                    return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
                }
            }

            foreach (array_diff($heldRights, $userRights) as $revokedRight) {
                $heldLanguages = $existingScopes[(int) $revokedRight] ?? [];
                if (!$this->mayAssignScope((int) $revokedRight, [], $heldLanguages)) {
                    return $this->json([
                        'error' => Translation::get(key: 'ad_permission_scope_exceeded'),
                    ], Response::HTTP_FORBIDDEN);
                }
            }
        }

        if (!$user->perm->refuseAllUserRights($userId)) {
            return $this->json(['error' => Translation::get(key: 'ad_msg_mysqlerr')], Response::HTTP_BAD_REQUEST);
        }

        foreach ($userRights as $userRight) {
            // A right the target keeps stays in the scope it is held in, even where that
            // exceeds the acting user's own scope: nothing about it was changed.
            $languages = in_array((int) $userRight, $heldRights, strict: true)
                ? $existingScopes[(int) $userRight] ?? []
                : $this->languageScopeForRegrant(
                    $existingScopes[(int) $userRight] ?? [],
                    $ownScopes[(int) $userRight] ?? null,
                );

            // Restrict first, grant second: if restricting fails, the right stays ungranted (fail closed).
            if (
                $languages !== []
                && $user->perm instanceof BasicPermission
                && !$user->perm->setUserLanguageRestrictions($userId, (int) $userRight, $languages)
            ) {
                return $this->json(['error' => Translation::get(key: 'ad_msg_mysqlerr')], Response::HTTP_BAD_REQUEST);
            }

            $user->perm->grantUserRight($userId, (int) $userRight);
        }

        $this->adminLog->log($this->currentUser, AdminLogType::USER_CHANGE_PERMISSIONS->value . ':' . $userId);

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
            Translation::getString(key: 'ad_msg_savedsuc_1')
            . ' "'
            . Strings::htmlentities($user->getLogin(), ENT_QUOTES)
            . '" '
            . Translation::getString(key: 'ad_msg_savedsuc_2');

        return $this->json(['success' => $success], Response::HTTP_OK);
    }

    /**
     * Returns the languages a newly granted right must be restricted to, an empty array meaning
     * unrestricted. Restriction rows stored ahead of the grant are kept. A non-SuperAdmin whose
     * own grant is restricted (a non-null scope) can only hand the right out within that scope:
     * the stored restriction is narrowed to the languages they hold, and an unrestricted or
     * disjoint restriction becomes exactly their own scope, which they could assign explicitly
     * anyway. A right the target already holds never passes through here.
     *
     * @param array<string> $existingLanguages
     * @param array<string>|null $ownLanguages
     * @return array<string>
     */
    private function languageScopeForRegrant(array $existingLanguages, ?array $ownLanguages): array
    {
        if ($ownLanguages === null) {
            return $existingLanguages;
        }

        $languages = array_values(array_intersect($existingLanguages, $ownLanguages));

        return $languages === [] ? $ownLanguages : $languages;
    }

    /**
     * @throws Exception
     */
    #[Route(
        path: 'user/language-restrictions/{userId}',
        name: 'admin.api.user.language-restrictions',
        methods: ['GET'],
    )]
    public function listUserLanguageRestrictions(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::USER_EDIT);

        $userId = (int) Filter::filterVar($request->attributes->get('userId'), FILTER_VALIDATE_INT);

        $currentUser = CurrentUser::getCurrentUser($this->configuration);
        $currentUser->getUserById($userId, allowBlockedUsers: true);

        if (!$currentUser->perm instanceof BasicPermission) {
            return $this->json(new stdClass(), Response::HTTP_OK);
        }

        $restrictions = $currentUser->perm->getAllUserLanguageRestrictions($userId);

        return $this->json($restrictions === [] ? new stdClass() : $restrictions, Response::HTTP_OK);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: 'user/language-restrictions', name: 'admin.api.user.language-restrictions.save', methods: ['PUT'])]
    public function saveUserLanguageRestrictions(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::USER_EDIT);

        $data = $this->getJsonObject($request);

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'update-user-language-restrictions',
            requestToken: (string) ($data->csrfToken ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $userId = (int) Filter::filterVar($data->userId ?? null, FILTER_VALIDATE_INT, default: 0);
        $rightId = (int) Filter::filterVar($data->rightId ?? null, FILTER_VALIDATE_INT, default: 0);

        if (0 === $userId || 0 === $rightId) {
            return $this->json(['error' => Translation::get(key: 'ad_user_error_noId')], Response::HTTP_BAD_REQUEST);
        }

        $rawLanguages = is_array($data->languages ?? null) ? $data->languages : [];
        $languages = array_values(array_filter(
            array_map(static fn(mixed $language): string => (string) $language, $rawLanguages),
            Language::isASupportedLanguage(...),
        ));

        // An empty set means "unrestricted". Dropping every unsupported code would
        // silently turn a narrowing request into a grant, so refuse it instead.
        if ($rawLanguages !== [] && $languages === []) {
            return $this->json([
                'error' => Translation::get(key: 'ad_language_restrictions_no_language'),
            ], Response::HTTP_BAD_REQUEST);
        }

        // A non-SuperAdmin may only restrict a user's language grant to a non-empty subset
        // of the languages they hold themselves for this right. This prevents an administrator
        // with the delegable USER_EDIT right from granting language access they do not possess
        // (privilege escalation), including via an empty "unrestricted" list.
        //
        // A user who already holds the right is judged by what the save changes instead: the
        // languages added and removed must lie within the acting user's scope, and the rest of
        // the target's restriction, which may exceed that scope, is submitted back unchanged.
        $user = new User($this->configuration);
        $targetExists = $user->getUserById($userId);
        $targetHoldsRight = $targetExists && $user->perm->checkUserRight($userId, $rightId);

        $storedLanguages = $targetExists && $user->perm instanceof BasicPermission
            ? $user->perm->getUserLanguageRestrictions($userId, $rightId)
            : [];
        $clearsStoredRestrictions = $languages === [] && $storedLanguages !== [];

        if (!$targetHoldsRight && !$this->mayAssignScope($rightId, [], $languages)) {
            return (
                $clearsStoredRestrictions
                    ? $this->storedRestrictionsStay(
                        'ad_language_restrictions_kept',
                        $user->perm,
                        $rightId,
                        $this->languageNames($storedLanguages),
                    )
                    : $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN)
            );
        }

        if (!$targetExists) {
            return $this->json(['error' => Translation::get(key: 'ad_user_error_noId')], Response::HTTP_BAD_REQUEST);
        }

        // Defense in depth: a non-SuperAdmin must never be able to alter a SuperAdmin or
        // protected account.
        if (!$this->currentUser->isSuperAdmin() && ($user->isSuperAdmin() || $user->getStatus() === 'protected')) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        if (!$user->perm instanceof BasicPermission) {
            return $this->json(['error' => 'Language restrictions are not enabled.'], Response::HTTP_BAD_REQUEST);
        }

        if ($targetHoldsRight && !$this->mayChangeLanguageScope($rightId, $storedLanguages, $languages)) {
            return (
                $clearsStoredRestrictions
                    ? $this->storedRestrictionsStay(
                        'ad_language_restrictions_kept',
                        $user->perm,
                        $rightId,
                        $this->languageNames($storedLanguages),
                    )
                    : $this->json([
                        'error' => Translation::get(key: 'ad_permission_scope_exceeded'),
                    ], Response::HTTP_FORBIDDEN)
            );
        }

        if (!$user->perm->setUserLanguageRestrictions($userId, $rightId, $languages)) {
            return $this->json(['error' => Translation::get(key: 'ad_msg_mysqlerr')], Response::HTTP_BAD_REQUEST);
        }

        $this->adminLog->log(
            $this->currentUser,
            AdminLogType::USER_CHANGE_PERMISSIONS->value . ' (languages):' . $userId . ':' . $rightId,
        );

        return $this->json(['success' => true], Response::HTTP_OK);
    }

    /**
     * Whether the acting user may change a direct user right's language restriction from one
     * list to the other, an empty list meaning every language. A direct right is never
     * category-restricted, so the languages added and removed must be held in every category.
     *
     * @param array<string> $heldLanguages
     * @param array<string> $languages
     * @throws Exception
     */
    private function mayChangeLanguageScope(int $rightId, array $heldLanguages, array $languages): bool
    {
        if ($this->currentUser->isSuperAdmin()) {
            return true;
        }

        return $this->currentUser
            ->perm
            ->getScopeForRight($this->currentUser->getUserId(), $rightId)
            ->coversChange(
                RightGrant::fromRestrictions([], $heldLanguages),
                RightGrant::fromRestrictions([], $languages),
            );
    }
}
