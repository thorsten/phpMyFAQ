<?php

/**
 * The Change Password Controller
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
 * @since     2024-11-23
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Auth;
use phpMyFAQ\Auth\AuthException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use phpMyFAQ\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

final class PasswordChangeController extends AbstractAdministrationController
{
    public function __construct(
        private readonly Auth $auth,
    ) {
        parent::__construct();
    }

    /**
     * @throws LoaderError
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/password/change', name: 'admin.password.change', methods: ['GET'])]
    #[IsGranted(PermissionType::PASSWORD_CHANGE)]
    public function index(Request $request): Response
    {
        return $this->render('@admin/user/password.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
        ]);
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: '/password/update', name: 'admin.password.update', methods: ['POST'])]
    #[IsGranted(PermissionType::PASSWORD_CHANGE)]
    public function update(Request $request): Response
    {
        $csrfToken = Filter::filterVar($request->request->get('pmf-csrf-token'), FILTER_SANITIZE_SPECIAL_CHARS);

        // The token is consumed on every attempt, successful or not, and every response
        // renders a fresh one. Without that a single token would authorise an unlimited
        // number of concurrent guesses, which would let an attacker burn through the
        // failure budget in parallel before the lockout below takes effect.
        if (!Token::getInstance($this->session)->verifyToken('password', $csrfToken, removeToken: true)) {
            throw new Exception('Invalid CSRF token');
        }

        // Re-entering the current password is a step-up check and shares the account's
        // login failure budget, so a hijacked session cannot guess the password without
        // limit (CWE-307). The admin context has no request rate limiter, so the
        // per-account lockout is the only throttle on this form.
        if ($this->currentUser->isStepUpLockedOut()) {
            return $this->renderPasswordForm(
                $request,
                errorMessage: Translation::getString('msgStepUpLockedOut'),
                response: new Response(status: Response::HTTP_TOO_MANY_REQUESTS),
            );
        }

        $auth = $this->auth;
        $authSource = $auth->selectAuth(User::LOCAL_AUTH_DRIVER);
        $authSource->getEncryptionContainer((string) $this->currentUser->getAuthData('encType'));

        $authSource->disableReadOnly();
        if ($this->currentUser->getAuthData(key: 'readOnly')) {
            $authSource->enableReadOnly();
        }

        $oldPassword = Filter::filterVar($request->request->get('faqpassword_old'), FILTER_SANITIZE_SPECIAL_CHARS);
        $newPassword = Filter::filterVar($request->request->get('faqpassword'), FILTER_SANITIZE_SPECIAL_CHARS, '');
        $retypedPassword = Filter::filterVar(
            $request->request->get('faqpassword_confirm'),
            FILTER_SANITIZE_SPECIAL_CHARS,
        );

        $newPasswordIsValid =
            strlen($newPassword) > 7
            && strlen((string) $retypedPassword) > 7
            && hash_equals($newPassword, (string) $retypedPassword);

        // checkCredentials() throws on an incorrect password instead of returning
        // false, so treat any failure as "the current password is wrong". It must
        // be verified exactly once, and never after the password has been changed.
        $currentPasswordIsValid = false;
        try {
            $currentPasswordIsValid = $authSource->checkCredentials(
                $this->currentUser->getLogin(),
                (string) $oldPassword,
            );
        } catch (AuthException) {
            $currentPasswordIsValid = false;
        }

        // Record the outcome of the step-up check: a wrong password consumes the
        // failure budget (and locks the login once it is exhausted), a correct one
        // clears it.
        if (!$currentPasswordIsValid) {
            $this->currentUser->stepUpFailure();

            return $this->renderPasswordForm($request, errorMessage: Translation::getString('ad_passwd_fail'));
        }

        $this->currentUser->stepUpSuccess();

        $passwordChanged = $newPasswordIsValid && $this->currentUser->changePassword($newPassword);

        if ($passwordChanged) {
            return $this->renderPasswordForm($request, successMessage: Translation::getString('ad_passwdsuc'));
        }

        return $this->renderPasswordForm($request, errorMessage: Translation::getString('ad_passwd_fail'));
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    private function renderPasswordForm(
        Request $request,
        string $successMessage = '',
        string $errorMessage = '',
        ?Response $response = null,
    ): Response {
        return $this->render(
            '@admin/user/password.twig',
            [
                ...$this->getHeader($request),
                ...$this->getFooter(),
                ...$this->getBaseTemplateVars(),
                'successMessage' => $successMessage,
                'errorMessage' => $errorMessage,
            ],
            $response,
        );
    }

    /**
     * @throws \Exception
     * @return array<string, mixed>
     */
    private function getBaseTemplateVars(): array
    {
        return [
            'adminHeaderPasswordChange' => Translation::get(key: 'ad_passwd_cop'),
            'csrfToken' => Token::getInstance($this->session)->getTokenString('password'),
            'adminMsgOldPassword' => Translation::get(key: 'ad_passwd_old'),
            'adminMsgNewPassword' => Translation::get(key: 'ad_passwd_new'),
            'adminMsgNewPasswordConfirm' => Translation::get(key: 'ad_passwd_con'),
            'adminMsgButtonNewPassword' => Translation::get(key: 'ad_passwd_change'),
        ];
    }
}
