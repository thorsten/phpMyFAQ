<?php

/**
 * The Administration Authentication Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-12-28
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\AdminLogType;
use phpMyFAQ\Filter;
use phpMyFAQ\Security\Attribute\Authenticated;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use phpMyFAQ\User\TwoFactor;
use phpMyFAQ\User\UserAuthentication;
use phpMyFAQ\User\UserException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AuthenticationController extends AbstractAdministrationController implements SkipsAuthenticationCheck
{
    public function __construct(
        private readonly CurrentUser $currentUserService,
        private readonly TwoFactor $twoFactor,
    ) {
        parent::__construct();
    }

    #[Route(path: '/authenticate', name: 'admin.auth.authenticate', methods: ['POST'])]
    #[PublicAccess]
    public function authenticate(Request $request): RedirectResponse
    {
        if ($this->currentUser->isLoggedIn()) {
            return new RedirectResponse(url: './');
        }

        $username = Filter::filterVar($request->request->get(key: 'faqusername'), FILTER_SANITIZE_SPECIAL_CHARS, '');
        $password = Filter::filterVar(
            $request->request->get(key: 'faqpassword'),
            FILTER_SANITIZE_SPECIAL_CHARS,
            default: '',
        );
        $rememberMe = Filter::filterVar($request->request->get(key: 'faqrememberme'), FILTER_VALIDATE_BOOLEAN);

        // Set username via SSO
        if (
            (bool) $this->configuration->get(item: 'security.ssoSupport')
            && $request->server->get(key: 'REMOTE_USER') !== null
        ) {
            $username = trim((string) $request->server->get(key: 'REMOTE_USER'));
            $password = '';
        }

        // Login via local DB or LDAP or SSO
        if ($username !== '' && ($password !== '' || (bool) $this->configuration->get(item: 'security.ssoSupport'))) {
            $userAuthentication = new UserAuthentication(
                $this->configuration,
                $this->currentUser,
                $this->getRateLimiter(),
            );
            $userAuthentication->setRememberMe($rememberMe ?? false);
            try {
                $this->currentUser = $userAuthentication->authenticate($username, (string) $password);
                if ($userAuthentication->hasTwoFactorAuthentication()) {
                    $userId = $this->currentUser->getUserId();

                    // The failure count is deliberately not reset here: a correct
                    // password must not buy a fresh budget of token guesses.
                    if ($this->currentUser->isTwoFactorLockedOut()) {
                        return new RedirectResponse(url: './login');
                    }

                    $session = $this->session;
                    $session->set('2fa_pending_user_id', $userId);
                    // The remember-me cookie must not be issued until the second factor has
                    // been verified. Carry the request through the token step so check() can
                    // issue the cookie only after a successful 2FA challenge.
                    $session->set('2fa_pending_remember_me', $userAuthentication->isRememberMe());
                    $this->adminLog->log(
                        $this->currentUser,
                        AdminLogType::AUTH_LOGIN_SUCCESS->value . ' (2FA required):' . $username,
                    );
                    return new RedirectResponse(url: './token?user-id=' . $userId);
                }

                $this->adminLog->log($this->currentUser, AdminLogType::AUTH_LOGIN_SUCCESS->value . ':' . $username);
                return new RedirectResponse(url: './');
            } catch (Exception) {
                $this->adminLog->log(
                    $this->currentUser,
                    AdminLogType::AUTH_LOGIN_FAILED->value . ':' . $username . ' - '
                        . implode(separator: ', ', array: $this->currentUser?->errors),
                );
                $this->session->getFlashBag()->add('error', Translation::get('ad_auth_fail'));
                return new RedirectResponse(url: './login');
            }
        }

        $this->session->getFlashBag()->add('error', Translation::get('ad_auth_fail'));
        return new RedirectResponse(url: './login');
    }

    /**
     * @throws UserException
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/login', name: 'admin.auth.login', methods: ['GET'])]
    #[PublicAccess]
    public function login(Request $request): Response
    {
        // Redirect to authenticate if SSO is enabled and the user is already authenticated
        if (
            (bool) $this->configuration->get(item: 'security.ssoSupport')
            && $request->server->get(key: 'REMOTE_USER') !== null
        ) {
            return new RedirectResponse(url: './authenticate');
        }
        $errorMessages = $this->session->getFlashBag()->get('error');
        $errorMessage = count($errorMessages) > 0 ? $errorMessages[0] : null;

        return $this->render(file: '@admin/login.twig', context: [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'isSecure' => $request->isSecure() || !$this->configuration->get(item: 'security.useSslForLogins'),
            'isError' => $errorMessage !== null,
            'errorMessage' => $errorMessage,
            'loginMessage' => Translation::get(key: 'ad_auth_insert'),
            'isLogout' => $request->query->get(key: 'action') === 'logout',
            'logoutMessage' => Translation::get(key: 'ad_logout'),
            'loginUrl' => $this->configuration->getDefaultUrl() . 'admin/authenticate',
            'msgUsername' => Translation::get(key: 'ad_auth_user'),
            'msgPassword' => Translation::get(key: 'ad_auth_passwd'),
            'msgRememberMe' => Translation::get(key: 'rememberMe'),
            'msgLostPassword' => Translation::get(key: 'lostPassword'),
            'msgLoginUser' => Translation::get(key: 'msgLoginUser'),
            'hasRegistrationEnabled' => $this->configuration->get(item: 'security.enableRegistration'),
            'msgRegistration' => Translation::get(key: 'msgRegistration'),
            'hasSignInWithMicrosoftActive' => $this->configuration->isSignInWithMicrosoftActive(),
            'hasSignInWithKeycloakActive' => $this->configuration->isSignInWithKeycloakActive(),
            'msgSignInWithMicrosoft' => Translation::get(key: 'msgSignInWithMicrosoft'),
            'msgSignInWithKeycloak' => Translation::get(key: 'msgSignInWithKeycloak'),
            'hasSignInWithOidcActive' => $this->configuration->isSignInWithOidcActive(),
            'msgSignInWithOidc' => $this->buildOidcSignInLabel(),
            'secureUrl' => preg_replace(pattern: '/^http:/', replacement: 'https:', subject: $request->getUri()),
            'msgNotSecure' => Translation::get(key: 'msgSecureSwitch'),
            'isWebAuthnEnabled' => $this->configuration->get(item: 'security.enableWebAuthnSupport'),
        ]);
    }

    /**
     * @throws \Exception
     */
    #[Route(path: '/logout', name: 'admin.auth.logout', methods: ['POST'])]
    #[Authenticated]
    public function logout(Request $request): RedirectResponse
    {
        $redirectResponse = new RedirectResponse(url: $this->configuration->getDefaultUrl() . 'admin/login');

        $csrfToken = Filter::filterVar($request->request->get(key: 'csrf'), FILTER_SANITIZE_SPECIAL_CHARS);

        if (!Token::getInstance($this->session)->verifyToken(page: 'admin-logout', requestToken: $csrfToken)) {
            // @todo add an error message
            return $redirectResponse->send();
        }

        $this->adminLog->log(
            $this->currentUser,
            AdminLogType::AUTH_LOGOUT->value . ':' . $this->currentUser->getLogin(),
        );

        $this->currentUser->deleteFromSession(deleteCookie: true);
        $ssoLogout = (string) ($this->configuration->get(item: 'security.ssoLogoutRedirect') ?? '');
        if ((bool) $this->configuration->get(item: 'security.ssoSupport') && $ssoLogout !== '') {
            $redirectResponse->setTargetUrl($ssoLogout);
            return $redirectResponse->send();
        }

        if (
            $this->configuration->isSignInWithKeycloakActive()
            && $this->currentUser->getUserAuthSource() === 'keycloak'
        ) {
            return new RedirectResponse($this->configuration->getDefaultUrl() . 'auth/keycloak/logout');
        }

        if ($this->configuration->isSignInWithOidcActive() && $this->currentUser->getUserAuthSource() === 'oidc') {
            return new RedirectResponse($this->configuration->getDefaultUrl() . 'auth/oidc/logout');
        }

        return $redirectResponse->send();
    }

    /**
     * @throws \Exception
     */
    #[Route(path: '/token', name: 'admin.auth.token', methods: ['GET'])]
    #[PublicAccess]
    public function token(Request $request): Response
    {
        if ($this->currentUser->isLoggedIn()) {
            return new RedirectResponse(url: './');
        }

        // The token page is reached by a GET redirect ("./token?user-id=N"), so the pending
        // user-id arrives in the query string; reading it from the request body left the
        // form's hidden field at 0 and check() then rejected every token.
        $userId = (int) Filter::filterVar($request->query->get(key: 'user-id'), FILTER_VALIDATE_INT);

        return $this->render(file: '@admin/user/twofactor.twig', context: [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'msgTwofactorEnabled' => Translation::get(key: 'msgTwofactorEnabled'),
            'msgTwofactorCheck' => Translation::get(key: 'msgTwofactorCheck'),
            'msgEnterTwofactorToken' => Translation::get(key: 'msgEnterTwofactorToken'),
            'requestIsSecure' => $request->isSecure(),
            'security.useSslForLogins' => $this->configuration->get(item: 'security.useSslForLogins'),
            'requestHost' => $request->getHost(),
            'requestUri' => $request->getRequestUri(),
            'userId' => $userId,
            'msgSecureSwitch' => Translation::get(key: 'msgSecureSwitch'),
            'systemUri' => $this->configuration->getDefaultUrl(),
        ]);
    }

    /**
     * @throws \Exception
     */
    #[Route(path: '/check', name: 'admin.auth.check', methods: ['POST'])]
    #[PublicAccess]
    public function check(Request $request): RedirectResponse
    {
        if ($this->currentUser->isLoggedIn()) {
            return new RedirectResponse(url: './');
        }

        $token = Filter::filterVar($request->request->get(key: 'token'), FILTER_SANITIZE_SPECIAL_CHARS, '');
        $userId = (int) Filter::filterVar($request->request->get(key: 'user-id'), FILTER_VALIDATE_INT);

        $session = $this->session;
        $pendingUserId = $session->get('2fa_pending_user_id');

        if ($pendingUserId === null || (int) $pendingUserId !== $userId) {
            return new RedirectResponse(url: './login');
        }

        $user = $this->currentUserService;
        $user->getUserById($userId);

        // The failure count lives on the account, not in the session, so that neither
        // a fresh session nor another password authentication can clear it.
        if ($user->isTwoFactorLockedOut()) {
            $session->remove('2fa_pending_user_id');
            $session->remove('2fa_pending_remember_me');
            return new RedirectResponse(url: './login');
        }

        if (strlen($token) === 6) {
            $tfa = $this->twoFactor;
            $result = $tfa->validateToken($token, $userId);

            if ($result) {
                $session->remove('2fa_pending_user_id');
                $rememberMe = true === $session->get('2fa_pending_remember_me');
                $session->remove('2fa_pending_remember_me');
                // twoFactorSuccess() clears the counter via setSuccess().
                $user->twoFactorSuccess();
                // The second factor is now verified, so the remember-me cookie can safely
                // be issued for the fully authenticated session.
                if ($rememberMe) {
                    $user->issueRememberMeCookie();
                }

                $this->adminLog->log($user, AdminLogType::AUTH_2FA_SUCCESS->value . ':' . $user->getLogin());
                return new RedirectResponse(url: './');
            }

            $this->adminLog->log($user, AdminLogType::AUTH_2FA_FAILED->value . ':' . $user->getLogin());
        }

        $user->twoFactorFailure();

        return new RedirectResponse('./token?user-id=' . $userId);
    }

    private function buildOidcSignInLabel(): string
    {
        $providerName = trim((string) $this->configuration->get('oidc.providerName'));
        if ($providerName === '') {
            $providerName = 'OpenID Connect';
        }

        return sprintf(Translation::getString(key: 'msgSignInWithOidc'), $providerName);
    }
}
