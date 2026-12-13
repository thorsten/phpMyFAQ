<?php

/**
 * The User Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-03-02
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Filter;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use phpMyFAQ\User\TwoFactor;
use RobThree\Auth\TwoFactorAuthException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use ZipArchive;

final class UserController extends AbstractController
{
    /**
     * @throws \Exception
     */
    #[Route(path: 'api/user/data/update', name: 'api.private.user.update', methods: ['PUT'])]
    public function updateData(Request $request): JsonResponse
    {
        $this->userIsAuthenticated();

        $data = json_decode($request->getContent());

        $csrfToken = Filter::filterVar($data->{'pmf-csrf-token'}, FILTER_SANITIZE_SPECIAL_CHARS);

        if (!Token::getInstance($this->container->get(id: 'session'))->verifyToken('ucp', $csrfToken)) {
            return $this->json(['error' => Translation::get(key: 'ad_msg_noauth')], Response::HTTP_UNAUTHORIZED);
        }

        $userId = Filter::filterVar($data->userid, FILTER_VALIDATE_INT);
        $userName = trim(strip_tags((string) $data->name));
        $email = Filter::filterVar($data->email, FILTER_VALIDATE_EMAIL);
        $isVisible = Filter::filterVar($data->{'is_visible'}, FILTER_SANITIZE_SPECIAL_CHARS);
        $currentPassword = trim((string) Filter::filterVar(
            $data->faqpassword_current ?? '',
            FILTER_SANITIZE_SPECIAL_CHARS,
        ));
        $password = trim((string) Filter::filterVar($data->faqpassword ?? '', FILTER_SANITIZE_SPECIAL_CHARS));
        $confirm = trim((string) Filter::filterVar($data->faqpassword_confirm ?? '', FILTER_SANITIZE_SPECIAL_CHARS));
        $twoFactorEnabled = Filter::filterVar($data->twofactor_enabled ?? 'off', FILTER_SANITIZE_SPECIAL_CHARS);
        $secret = Filter::filterVar($data->secret ?? '', FILTER_SANITIZE_SPECIAL_CHARS);

        $isAzureAdUser = $this->currentUser->getUserAuthSource() === 'azure';
        $isWebAuthnUser = $this->currentUser->getUserAuthSource() === 'webauthn';

        if ($userId !== $this->currentUser->getUserId()) {
            return $this->json(['error' => 'User ID mismatch!'], Response::HTTP_BAD_REQUEST);
        }

        if ($isAzureAdUser) {
            $success = $this->currentUser->setUserData([
                'is_visible' => $isVisible === 'on' ? 1 : 0,
                'twofactor_enabled' => $twoFactorEnabled === 'on' ? 1 : 0,
                'secret' => $secret,
            ]);
        } elseif ($isWebAuthnUser) {
            // Passkey users have no password to rotate here; only profile fields apply.
            $success = $this->currentUser->setUserData([
                'display_name' => $userName,
                'is_visible' => $isVisible === 'on' ? 1 : 0,
            ]);
        } else {
            $twoFactorStepUp = $this->requireTwoFactorStepUp(
                (int) $this->currentUser->getUserData('twofactor_enabled') === 1,
                $twoFactorEnabled === 'on',
                $currentPassword,
            );
            if ($twoFactorStepUp instanceof JsonResponse) {
                return $twoFactorStepUp;
            }

            $emailStepUp = $this->requireEmailChangeStepUp((string) $email, $currentPassword);
            if ($emailStepUp instanceof JsonResponse) {
                return $emailStepUp;
            }

            $success = $this->currentUser->setUserData([
                'display_name' => $userName,
                'email' => $email,
                'is_visible' => $isVisible === 'on' ? 1 : 0,
                'twofactor_enabled' => $twoFactorEnabled === 'on' ? 1 : 0,
            ]);

            $passwordResult = $this->changePassword($currentPassword, $password, $confirm);
            if ($passwordResult instanceof JsonResponse) {
                return $passwordResult;
            }

            $success = $success || $passwordResult;
        }

        if ($success) {
            return $this->json(['success' => Translation::get(key: 'ad_entry_savedsuc')], Response::HTTP_OK);
        }

        return $this->json(['error' => Translation::get(key: 'ad_entry_savedfail')], Response::HTTP_BAD_REQUEST);
    }

    /**
     * Applies a password change for the current (local) user.
     *
     * A change is attempted only when a new password was supplied, so routine
     * profile edits no longer force a password rotation. Before the new password is
     * written the current one is required and verified: a valid session plus CSRF
     * token must not be enough to silently take over the account (CWE-620).
     *
     * Returns a JsonResponse to short-circuit the request on validation failure,
     * true when the password was changed, or false when no change was requested.
     */
    private function changePassword(
        #[\SensitiveParameter]
        string $currentPassword,
        #[\SensitiveParameter]
        string $password,
        #[\SensitiveParameter]
        string $confirm,
    ): JsonResponse|bool {
        if ($password === '' && $confirm === '') {
            return false;
        }

        if ($password !== $confirm) {
            return $this->json([
                'error' => Translation::get('ad_user_error_passwordsDontMatch'),
            ], Response::HTTP_CONFLICT);
        }

        if (strlen($password) <= 7) {
            return $this->json(['error' => Translation::get(key: 'ad_passwd_fail')], Response::HTTP_CONFLICT);
        }

        $stepUp = $this->verifyCurrentPassword($currentPassword);
        if ($stepUp instanceof JsonResponse) {
            return $stepUp;
        }

        $changed = false;
        foreach ($this->currentUser->getAuthContainer() as $authDriver) {
            if ($authDriver->disableReadOnly()) {
                continue;
            }

            if (!$authDriver->update($this->currentUser->getLogin(), $password)) {
                return $this->json(['error' => $authDriver->getErrors()], Response::HTTP_BAD_REQUEST);
            }

            $changed = true;
        }

        if ($changed) {
            // Revoke the remember-me token and every session established under the old
            // password (see User::changePassword()), then keep the session that changed it alive.
            $this->currentUser->revokePersistentLogins();
            $this->currentUser->updateSessionId();
        }

        return $changed;
    }

    /**
     * Requires a verified step-up before two-factor authentication is turned off.
     *
     * Disabling 2FA is a security downgrade, so a valid session plus CSRF token must
     * not be enough on their own (CWE-308): the current password is required and
     * verified first. The guard applies only when 2FA is actually being switched off
     * for a user who currently has it enabled — enabling it, or leaving the setting
     * unchanged, needs no step-up.
     *
     * Returns a JsonResponse to short-circuit the request when the step-up fails, or
     * null when the change may proceed.
     */
    private function requireTwoFactorStepUp(
        bool $isCurrentlyEnabled,
        bool $willBeEnabled,
        #[\SensitiveParameter]
        string $currentPassword,
    ): ?JsonResponse {
        if (!$isCurrentlyEnabled || $willBeEnabled) {
            return null;
        }

        return $this->verifyCurrentPassword($currentPassword);
    }

    /**
     * Requires a verified step-up before the account e-mail address is changed.
     *
     * The e-mail address is the trust anchor of the anonymous password-reset
     * flow: whoever controls it can have a signed reset link delivered and use
     * it to set a new password. A valid session plus CSRF token must therefore
     * not be enough to repoint it (CWE-620), otherwise a hijacked session could
     * swap the address and then reset the password through the public flow,
     * sidestepping the current-password step-up that guards password changes
     * directly. The current password is required and verified first, the same
     * step-up applied to password changes and to disabling 2FA. The guard fires
     * only when the address actually changes; unrelated profile saves, and an
     * empty or unchanged address, need no step-up.
     *
     * Returns a JsonResponse to short-circuit the request when the step-up
     * fails, or null when the change may proceed.
     */
    private function requireEmailChangeStepUp(
        string $newEmail,
        #[\SensitiveParameter]
        string $currentPassword,
    ): ?JsonResponse {
        if ($newEmail === '' || $newEmail === (string) $this->currentUser->getUserData('email')) {
            return null;
        }

        return $this->verifyCurrentPassword($currentPassword);
    }

    /**
     * Verifies the current user's password as a step-up check.
     *
     * Used before security-sensitive changes that a session cookie plus CSRF token
     * must not be enough to make on their own. Failed attempts consume the account's
     * login failure budget and lock the step-up (and the login) once it is exhausted,
     * so a hijacked session cannot guess the password without limit (CWE-307).
     *
     * Returns a 429 JsonResponse while the account is locked out, a 403 JsonResponse
     * when the password is missing or wrong (an empty password never verifies), or
     * null when it verifies and the caller may proceed.
     */
    private function verifyCurrentPassword(#[\SensitiveParameter] string $currentPassword): ?JsonResponse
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
     * Export userdata of the currently logged-in user as a ZIP file.
     *
     * @throws \Exception
     */
    #[Route(path: 'api/user/data/export', name: 'api.private.user.data.export', methods: ['POST'])]
    public function exportUserData(Request $request): Response
    {
        $this->userIsAuthenticated();

        $data = $request->getPayload();

        $csrfToken = Filter::filterVar($data->get('pmf-csrf-token'), FILTER_SANITIZE_SPECIAL_CHARS);
        $userIdInput = Filter::filterVar($data->get('userid') ?? null, FILTER_VALIDATE_INT);

        if (!Token::getInstance($this->container->get(id: 'session'))->verifyToken('export-userdata', $csrfToken)) {
            return $this->json(['error' => Translation::get(key: 'ad_msg_noauth')], Response::HTTP_UNAUTHORIZED);
        }

        if (null !== $userIdInput && $userIdInput !== $this->currentUser->getUserId()) {
            return $this->json(['error' => 'User ID mismatch!'], Response::HTTP_BAD_REQUEST);
        }

        if (!class_exists(ZipArchive::class)) {
            return $this->json(['error' => 'ZIP extension not available.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $userData = $this->buildUserDataExport();

        $json = json_encode($userData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return $this->json(['error' => 'Failed to encode userdata.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        // Create a temporary ZIP file
        $tmpFile = tempnam(sys_get_temp_dir(), 'pmf_userdata_');
        if ($tmpFile === false) {
            return $this->json(['error' => 'Failed to create temp file.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpFile, ZipArchive::OVERWRITE) !== true) {
            return $this->json(['error' => 'Failed to create ZIP archive.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $zip->addFromString('userdata.json', $json);
        $zip->close();

        $fileName = sprintf('phpmyfaq-userdata-%d-%s.zip', $this->currentUser->getUserId(), date(format: 'YmdHis'));

        $response = new BinaryFileResponse($tmpFile);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $fileName);
        $response->headers->set('Content-Type', 'application/zip');
        $response->deleteFileAfterSend();

        return $response;
    }

    /**
     * Builds the self-service data export payload for the current user.
     *
     * Only non-credential profile fields are exported. Credential material such as
     * the TOTP shared secret ("secret") and WebAuthn keys ("webauthnkeys") must never
     * leave the server in a user-facing download: the archive lands in browsers,
     * download folders, mailboxes and backups, where an exported 2FA seed would let
     * anyone holding the file defeat the account's second factor (CWE-200). The set
     * below is an explicit allowlist — new faquserdata columns are excluded by default
     * and must be added here deliberately after confirming they are not sensitive.
     *
     * @return array<string, int|string>
     */
    private function buildUserDataExport(): array
    {
        return [
            'user_id' => $this->currentUser->getUserId(),
            'last_modified' => (string) ($this->currentUser->getUserData('last_modified') ?? ''),
            'display_name' => (string) ($this->currentUser->getUserData('display_name') ?? ''),
            'email' => (string) ($this->currentUser->getUserData('email') ?? ''),
            'is_visible' => (int) ($this->currentUser->getUserData('is_visible') ?? 0),
            'twofactor_enabled' => (int) ($this->currentUser->getUserData('twofactor_enabled') ?? 0),
        ];
    }

    /**
     * Checks that the submitted identity matches the session user.
     *
     * The check must never load the submitted user id into $this->currentUser:
     * User::getUserById() replaces the object's id, login and user data with the
     * looked-up row, so a comparison afterwards would only confirm that the
     * attacker-supplied triple is self-consistent, not that it belongs to the
     * logged-in user (GHSA-6648-6g96-mg35, incomplete fix).
     */
    private function isRemovalRequestForCurrentUser(int|false|null $userId, string $loginName, string $email): bool
    {
        if (!$this->currentUser->isLoggedIn()) {
            return false;
        }

        return (
            $userId === $this->currentUser->getUserId()
            && $loginName === $this->currentUser->getLogin()
            && $email !== ''
            && $email === (string) $this->currentUser->getUserData('email')
        );
    }

    /**
     * @throws Exception|\Exception
     */
    #[Route(path: 'api/user/request-removal', methods: ['POST'])]
    public function requestUserRemoval(Request $request): JsonResponse
    {
        $this->userIsAuthenticated();

        $data = json_decode($request->getContent());

        $csrfToken = Filter::filterVar($data->{'pmf-csrf-token'}, FILTER_SANITIZE_SPECIAL_CHARS);
        if (!Token::getInstance($this->container->get(id: 'session'))->verifyToken('request-removal', $csrfToken)) {
            return $this->json(['error' => Translation::get(key: 'ad_msg_noauth')], Response::HTTP_UNAUTHORIZED);
        }

        $userId = Filter::filterVar($data->userId, FILTER_VALIDATE_INT);
        $author = trim((string) Filter::filterVar($data->name, FILTER_SANITIZE_SPECIAL_CHARS));
        $loginName = trim((string) Filter::filterVar($data->loginname, FILTER_SANITIZE_SPECIAL_CHARS));
        $email = trim((string) Filter::filterVar($data->email, FILTER_VALIDATE_EMAIL));
        $question = trim((string) Filter::filterVar($data->question, FILTER_SANITIZE_SPECIAL_CHARS));

        // Validate User ID, Username and email against the logged-in user
        if (!$this->isRemovalRequestForCurrentUser($userId, $loginName, $email)) {
            return $this->json([
                'error' => Translation::get(key: 'ad_user_error_loginInvalid'),
            ], Response::HTTP_BAD_REQUEST);
        }

        $stopWords = $this->container->get(id: 'phpmyfaq.stop-words');
        if (
            $author !== ''
            && $author !== '0'
            && $email !== ''
            && $email !== '0'
            && $question !== ''
            && $question !== '0'
            && $stopWords->checkBannedWord($question)
        ) {
            $question = sprintf(
                '%s %s<br>%s %s<br>%s %s<br><br>%s',
                Translation::get(key: 'msgUsername'),
                $loginName,
                Translation::get(key: 'msgNewContentName'),
                $author,
                Translation::get(key: 'msgNewContentMail'),
                $email,
                $question,
            );

            $mailer = $this->container->get(id: 'phpmyfaq.mail');
            try {
                $mailer->setReplyTo($email, $author);
                $mailer->addTo($this->configuration->getAdminEmail());
                $mailer->setReplyTo($this->configuration->getNoReplyEmail());
                $mailer->subject = $this->configuration->getTitle() . ': Remove User Request';
                $mailer->message = $question;
                $mailer->send();
                unset($mailer);

                return $this->json(['success' => Translation::get(key: 'msgMailContact')], Response::HTTP_OK);
            } catch (Exception|TransportExceptionInterface $exception) {
                return $this->json(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
            }
        }

        return $this->json(['error' => Translation::get(key: 'err_sendMail')], Response::HTTP_BAD_REQUEST);
    }

    /**
     * @throws \Exception|Exception|TwoFactorAuthException
     */
    #[Route(path: 'api/user/remove-twofactor', methods: ['POST'])]
    public function removeTwofactorConfig(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent());
        $twoFactor = new TwoFactor($this->configuration, $this->currentUser);

        $csrfToken = Filter::filterVar($data->csrfToken, FILTER_SANITIZE_SPECIAL_CHARS);
        if (!Token::getInstance($this->container->get(id: 'session'))->verifyToken('remove-twofactor', $csrfToken)) {
            return $this->json(['error' => Translation::get(key: 'ad_msg_noauth')], Response::HTTP_UNAUTHORIZED);
        }

        if (!$this->currentUser->isLoggedIn()) {
            throw new Exception('The user is not logged in.');
        }

        // Disabling 2FA is a security downgrade; require and verify the current
        // password so a session cookie plus CSRF token alone cannot strip the
        // second factor (CWE-308).
        $currentPassword = trim((string) Filter::filterVar(
            $data->currentPassword ?? '',
            FILTER_SANITIZE_SPECIAL_CHARS,
        ));

        $stepUp = $this->verifyCurrentPassword($currentPassword);
        if ($stepUp instanceof JsonResponse) {
            return $stepUp;
        }

        $newSecret = $twoFactor->generateSecret();

        if ($this->currentUser->setUserData(['secret' => $newSecret, 'twofactor_enabled' => 0])) {
            return $this->json([
                'success' => Translation::get('msgRemoveTwofactorConfigSuccessful'),
            ], Response::HTTP_OK);
        }

        return $this->json(['error' => Translation::get(key: 'msgErrorOccurred')], Response::HTTP_BAD_REQUEST);
    }
}
