<?php

/**
 * The WebAuthn Controller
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
 * @since     2024-09-11
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend\Api;

use phpMyFAQ\Auth\AuthWebAuthn;
use phpMyFAQ\Auth\WebAuthn\StoredPasskeys;
use phpMyFAQ\Auth\WebAuthn\WebAuthnUser;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\AdminLogType;
use phpMyFAQ\Enums\AuthenticationSourceType;
use phpMyFAQ\Filter;
use phpMyFAQ\Helper\RegistrationHelper;
use phpMyFAQ\Http\RateLimiter;
use phpMyFAQ\Mail;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use phpMyFAQ\User;
use phpMyFAQ\User\CurrentUser;
use phpMyFAQ\Utils;
use Random\RandomException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class WebAuthnController extends AbstractController
{
    private const int PREPARE_LOGIN_LIMIT_PER_IP = 20;

    private const int PREPARE_LOGIN_LIMIT_PER_LOGIN = 10;

    private const int PREPARE_LOGIN_LIMIT_INTERVAL = 900;

    private const int PREPARE_LIMIT_PER_IP = 20;

    private const int PREPARE_LIMIT_INTERVAL = 900;

    private readonly AuthWebAuthn $authWebAuthn;

    private readonly User $user;

    private readonly RateLimiter $rateLimiter;

    public function __construct(
        ?AuthWebAuthn $authWebAuthn = null,
        ?User $user = null,
        /**
         * Optional CurrentUser used by login(); when null a fresh instance is created per request.
         * Injectable so the two-factor deferral in login() can be verified without a database.
         */
        private readonly ?CurrentUser $loginCurrentUser = null,
        ?RateLimiter $rateLimiter = null,
    ) {
        parent::__construct();

        $this->authWebAuthn = $authWebAuthn ?? new AuthWebAuthn($this->configuration);
        $this->user = $user ?? new User($this->configuration);
        $this->rateLimiter = $rateLimiter ?? $this->getRateLimiter() ?? new RateLimiter();
    }

    /**
     * @throws RandomException|\JsonException
     * @throws \Exception
     */
    #[Route(path: 'webauthn/prepare', name: 'api.private.webauthn.prepare', methods: ['POST'])]
    #[PublicAccess]
    public function prepare(Request $request): JsonResponse
    {
        if (!$this->configuration->get('security.enableWebAuthnSupport')) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        $data = $this->decodeJsonObject($request, JSON_THROW_ON_ERROR);

        if ($data === null || !property_exists($data, 'username')) {
            throw new Exception('Missing username');
        }

        $username = Filter::filterVar($data->username, FILTER_SANITIZE_SPECIAL_CHARS, '');

        // Like prepare-login, this endpoint is reachable anonymously and exempt from the global API
        // limiter (api.private.*), so it throttles itself per IP against account enumeration.
        if (!$this->rateLimiter->check(
            'webauthn:prepare:ip:' . ($request->getClientIp() ?? 'anonymous'),
            self::PREPARE_LIMIT_PER_IP,
            self::PREPARE_LIMIT_INTERVAL,
        )) {
            $this->logSecurityEvent(AdminLogType::SECURITY_RATE_LIMIT_EXCEEDED, 'webauthn prepare requests');
            return $this->json(['error' => 'Too many requests. Please retry later.'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $isLoggedIn = $this->currentUser->isLoggedIn();
        $registrationEnabled = (bool) $this->configuration->get('security.enableRegistration');

        // An anonymous caller can only sign up, which needs open registration, the CSRF token and
        // the captcha. All three are checked before the login is looked up, so none of these
        // answers reveals whether an account with that login exists.
        if (!$isLoggedIn && !$registrationEnabled) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        $csrfToken = Filter::filterVar($data->{'pmf-csrf-token'} ?? '', FILTER_SANITIZE_SPECIAL_CHARS);

        if (!Token::getInstance($this->session)->verifyToken('webauthn', $csrfToken)) {
            return $this->json(['error' => Translation::get(key: 'msgSessionExpired')], Response::HTTP_UNAUTHORIZED);
        }

        if (!$isLoggedIn && !$this->captchaCodeIsValid($request)) {
            return $this->json(['error' => Translation::get(key: 'msgCaptcha')], Response::HTTP_BAD_REQUEST);
        }

        $userExists = $this->user->getUserByLogin($username, raiseError: false);

        // The account already exists: only its authenticated owner may (re-)register a passkey.
        // This prevents an unauthenticated attacker from overwriting an existing user's passkeys.
        if ($userExists && !$isLoggedIn) {
            return $this->json(['error' => Translation::get(key: 'ad_msg_noauth')], Response::HTTP_UNAUTHORIZED);
        }

        // A logged-in caller gets one and the same answer for somebody else's account and for an
        // unknown login that cannot be registered, so the two cannot be told apart either.
        $isOwner = $userExists && $this->currentUser->getUserId() === $this->user->getUserId();
        if ($userExists ? !$isOwner : !$registrationEnabled) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        // The owner's session alone is not proof enough either: a stolen session cookie or a
        // same-origin script would otherwise plant a passkey that outlives the session, the
        // remember-me token and a password change (CWE-620), the same way a password or e-mail
        // change must not be possible with just session plus CSRF token. The owner proves
        // control of the account first: a password account with its current password, a
        // passkey account with one of the passkeys it already holds.
        if ($userExists) {
            $stepUp = $this->verifyAccountOwnership($data);
            if ($stepUp instanceof JsonResponse) {
                return $stepUp;
            }
        }

        if (!$userExists) {
            // A passwordless sign-up is a registration and must follow the same policy as
            // /api/register: the username doubles as the e-mail address, so the domain whitelist
            // applies to it, and the account starts blocked unless the administrator has turned
            // manual activation off.
            $registrationHelper = new RegistrationHelper($this->configuration);
            if (!$registrationHelper->isDomainAllowed($username)) {
                return $this->json(['error' => 'The domain is not allowed.'], Response::HTTP_BAD_REQUEST);
            }

            try {
                $this->user->createUser($username);
                $this->user->setStatus(status: 'blocked');
                $this->user->setAuthSource(AuthenticationSourceType::AUTH_WEB_AUTHN->value);
                $this->user->setUserData([
                    'display_name' => $username,
                    'email' => $username,
                ]);

                $isNowActive =
                    !$this->configuration->get(item: 'spam.manualActivation')
                    && $this->user->setStatus(status: 'active');
            } catch (\Exception $e) {
                return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
            }

            $this->notifyAdminAboutNewAccount($username, $isNowActive);
        }

        $challengeData = $this->authWebAuthn->prepareChallengeForRegistration(
            $username,
            (string) $this->user->getUserId(),
        );
        $b64Challenge = $challengeData['b64challenge'] ?? '';

        // The ceremony starts from the passkeys the account already holds, so register() adds
        // the new key to them instead of replacing them: the owner's other devices keep working.
        $webAuthnUser = new WebAuthnUser();
        $webAuthnUser
            ->setName($username)
            ->setId((string) $this->user->getUserId())
            ->setWebAuthnKeys($userExists ? $this->user->getWebAuthnKeys() : '')
            ->setChallenge(is_string($b64Challenge) ? $b64Challenge : '')
            ->setAppId($this->authWebAuthn->getAppId());

        $this->authWebAuthn->storeUserInSession($webAuthnUser);

        return $this->json([
            'challenge' => $challengeData,
        ], Response::HTTP_OK);
    }

    /**
     * Step-up for adding a passkey to an existing account. Returns null when the caller proved
     * control of the account, otherwise the error response to send. Password accounts (local,
     * LDAP, ...) present their current password; passkey accounts present an assertion from
     * one of their existing passkeys, obtained through prepare-login. Failures consume the
     * account's login-attempt budget like every other step-up.
     */
    private function verifyAccountOwnership(\stdClass $data): ?JsonResponse
    {
        if ($this->user->getUserAuthSource() !== AuthenticationSourceType::AUTH_WEB_AUTHN->value) {
            // Sanitised the same way the login form sanitises a password, and not trimmed, so
            // the comparison sees the same bytes a login sees.
            $currentPassword = (string) Filter::filterVar(
                $data->{'current-password'} ?? null,
                FILTER_SANITIZE_SPECIAL_CHARS,
            );

            return $this->verifyCurrentPassword($currentPassword);
        }

        $storedKeys = $this->user->getWebAuthnKeys();

        // A passwordless account without any passkey has nothing it could prove itself with.
        if (in_array($storedKeys, ['', '0', '[]'], strict: true)) {
            return null;
        }

        if ($this->currentUser->isStepUpLockedOut()) {
            return $this->json([
                'error' => Translation::get(key: 'msgStepUpLockedOut'),
            ], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $verified = false;
        if (property_exists($data, 'assertion') && $data->assertion instanceof \stdClass) {
            try {
                $verified = $this->authWebAuthn->authenticate($data->assertion, $storedKeys);
            } catch (Exception) {
                $verified = false;
            }

            // authenticate() blanks the challenge it consumed; persist that so the same
            // assertion cannot be presented a second time.
            $this->user->setWebAuthnKeys($storedKeys);
        }

        if (!$verified) {
            $this->currentUser->stepUpFailure();

            return $this->json(['error' => Translation::get(key: 'ad_auth_fail')], Response::HTTP_FORBIDDEN);
        }

        $this->currentUser->stepUpSuccess();

        return null;
    }

    /**
     * Tells the administrator about a passwordless sign-up, like RegistrationHelper::createUser()
     * does for password registrations. A failing mail must not break the sign-up itself.
     */
    private function notifyAdminAboutNewAccount(string $username, bool $isNowActive): void
    {
        $adminMessage = $isNowActive
            ? 'This user has been automatically activated, you can still'
            . ' modify the users permissions or decline membership by visiting the admin section'
            : 'To activate this user please use';

        try {
            $mail = new Mail($this->configuration);
            $mail->addTo($this->configuration->getAdminEmail());
            $emailRegSubject = Translation::get(key: 'emailRegSubject');
            $mail->subject = Utils::resolveMarkers(
                is_string($emailRegSubject) ? $emailRegSubject : '',
                $this->configuration,
            );
            $mail->message = sprintf(
                'A new user has been registered via passkey:<br><br>Login name: %s<br><br>%s the administration at %s.',
                $username,
                $adminMessage,
                $this->configuration->getDefaultUrl() . '/admin/',
            );
            $mail->contentType = 'text/html';
            $mail->send();
        } catch (\Throwable $throwable) {
            $this->configuration
                ->getLogger()
                ->warning(
                    message: 'Could not notify the administrator about a new passkey account: '
                        . $throwable->getMessage(),
                );
        }
    }

    /**
     * @throws Exception
     * @throws \JsonException
     */
    #[Route(path: 'webauthn/register', name: 'api.private.webauthn.register', methods: ['POST'])]
    #[PublicAccess]
    public function register(Request $request): JsonResponse
    {
        if (!$this->configuration->get('security.enableWebAuthnSupport')) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        $data = $this->decodeJsonObject($request, JSON_THROW_ON_ERROR);

        if ($data === null || !property_exists($data, 'register')) {
            throw new Exception('Missing register data');
        }

        $csrfToken = Filter::filterVar($data->{'pmf-csrf-token'} ?? '', FILTER_SANITIZE_SPECIAL_CHARS);
        if (!Token::getInstance($this->session)->verifyToken('webauthn', $csrfToken)) {
            return $this->json(['error' => Translation::get(key: 'msgSessionExpired')], Response::HTTP_UNAUTHORIZED);
        }

        $register = Filter::filterVar($data->register, FILTER_SANITIZE_SPECIAL_CHARS, '');

        $webAuthnUser = $this->authWebAuthn->getUserFromSession();

        if (!$webAuthnUser) {
            throw new Exception('User not found in session');
        }

        // Multisite instances share one PHP session store, so the state prepare() stored may have
        // been issued by another instance where the ownership check passed for a different
        // account with the same login. Only accept state issued by this instance; an empty appId
        // (state from before this check) is rejected as well.
        if (
            $webAuthnUser->getAppId() === ''
            || !hash_equals($this->authWebAuthn->getAppId(), $webAuthnUser->getAppId())
        ) {
            return $this->json(['error' => Translation::get(key: 'err_NotAuth')], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $this->user->getUserByLogin($webAuthnUser->getName());
        } catch (Exception) {
            return $this->json(['error' => Translation::get(key: 'ad_auth_fail')], Response::HTTP_BAD_REQUEST);
        }

        // The account the login resolves to here must be the one prepare() staged. The check is
        // enforced again, independently of prepare(), so a stale or foreign session cannot write
        // keys into a different account.
        if ($this->user->getUserId() !== (int) $webAuthnUser->getId()) {
            return $this->json(['error' => Translation::get(key: 'err_NotAuth')], Response::HTTP_UNAUTHORIZED);
        }

        // Either the authenticated owner is adding a passkey, or this is the passwordless sign-up
        // that prepare() just created: a WebAuthn-sourced account that has no passkey yet. Any
        // other account (e.g. a password-based admin) must not get its passkeys replaced.
        $isOwner = $this->currentUser->isLoggedIn() && $this->currentUser->getUserId() === $this->user->getUserId();
        $isFreshSignUp =
            $this->user->getUserAuthSource() === AuthenticationSourceType::AUTH_WEB_AUTHN->value
            && in_array($this->user->getWebAuthnKeys(), ['', '0', '[]'], strict: true);
        if (!$isOwner && !$isFreshSignUp) {
            return $this->json(['error' => Translation::get(key: 'err_NotAuth')], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $webAuthnKeys = $this->authWebAuthn->register(
                $register,
                $webAuthnUser->getWebAuthnKeys(),
                $webAuthnUser->getChallenge(),
            );
        } catch (Exception $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $webAuthnUser->setWebAuthnKeys($webAuthnKeys);

        // Burn the registration challenge so the ceremony cannot be replayed against this session.
        $webAuthnUser->setChallenge('');
        $this->authWebAuthn->storeUserInSession($webAuthnUser);

        if ($this->user->setWebAuthnKeys($webAuthnUser->getWebAuthnKeys())) {
            // The sign-up has just told the administrator; an existing account tells its owner,
            // so a passkey added by someone else holding the session does not go unnoticed.
            if ($isOwner) {
                $this->notifyOwnerAboutNewPasskey();
            }

            return $this->json([
                'success' => 'ok',
                'message' => Translation::get(key: 'msgPasskeyRegistrationSuccess'),
            ], Response::HTTP_OK);
        }

        return $this->json(['error' => 'Cannot set WebAuthn keys'], Response::HTTP_BAD_REQUEST);
    }

    /**
     * A failing mail must not undo the registration that already happened.
     */
    private function notifyOwnerAboutNewPasskey(): void
    {
        try {
            $subject = Translation::get(key: 'msgPasskeyAddedMailSubject');
            $body = Translation::get(key: 'msgPasskeyAddedMailBody');
            $this->user->mailUser(
                Utils::resolveMarkers(is_string($subject) ? $subject : '', $this->configuration),
                sprintf(is_string($body) ? $body : '%s', $this->configuration->getDefaultUrl() . 'user/ucp'),
            );
        } catch (\Throwable $throwable) {
            $this->configuration
                ->getLogger()
                ->warning(message: 'Could not notify the user about a new passkey: ' . $throwable->getMessage());
        }
    }

    /**
     * Removes one of the logged-in user's passkeys. The last passkey of a passwordless account
     * stays, since removing it would lock the account out.
     *
     * @throws \JsonException
     */
    #[Route(path: 'webauthn/revoke', name: 'api.private.webauthn.revoke', methods: ['POST'])]
    #[PublicAccess]
    public function revoke(Request $request): JsonResponse
    {
        if (!$this->configuration->get('security.enableWebAuthnSupport')) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        $data = $this->decodeJsonObject($request, JSON_THROW_ON_ERROR) ?? new \stdClass();

        $csrfToken = Filter::filterVar($data->{'pmf-csrf-token'} ?? '', FILTER_SANITIZE_SPECIAL_CHARS);
        if (!Token::getInstance($this->session)->verifyToken('webauthn', $csrfToken)) {
            return $this->json(['error' => Translation::get(key: 'msgSessionExpired')], Response::HTTP_UNAUTHORIZED);
        }

        if (!$this->currentUser->isLoggedIn()) {
            return $this->json(['error' => Translation::get(key: 'ad_msg_noauth')], Response::HTTP_UNAUTHORIZED);
        }

        $credentialId = Filter::filterVar($data->id ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        if ($credentialId === '') {
            return $this->json(['error' => Translation::get(key: 'msgPasskeyUnknown')], Response::HTTP_BAD_REQUEST);
        }

        if (!$this->user->getUserById($this->currentUser->getUserId())) {
            return $this->json(['error' => Translation::get(key: 'ad_msg_noauth')], Response::HTTP_UNAUTHORIZED);
        }

        $passkeys = StoredPasskeys::fromJson($this->user->getWebAuthnKeys());
        if (!$passkeys->has($credentialId)) {
            return $this->json(['error' => Translation::get(key: 'msgPasskeyUnknown')], Response::HTTP_NOT_FOUND);
        }

        $isPasswordless = $this->user->getUserAuthSource() === AuthenticationSourceType::AUTH_WEB_AUTHN->value;
        if ($isPasswordless && $passkeys->count() === 1) {
            return $this->json([
                'error' => Translation::get(key: 'msgPasskeyCannotRevokeLast'),
            ], Response::HTTP_CONFLICT);
        }

        if (!$this->user->setWebAuthnKeys($passkeys->without($credentialId)->toJson())) {
            return $this->json(['error' => 'Cannot set WebAuthn keys'], Response::HTTP_BAD_REQUEST);
        }

        $this->logSecurityEvent(AdminLogType::AUTH_WEBAUTHN_REMOVED, 'passkey removed by its owner');

        return $this->json([
            'success' => Translation::get(key: 'msgPasskeyRevoked'),
            'remaining' => $passkeys->count() - 1,
        ], Response::HTTP_OK);
    }

    /**
     * @throws \JsonException
     * @throws RandomException
     */
    #[Route(path: 'webauthn/prepare-login', name: 'api.private.webauthn.prepare-login', methods: ['POST'])]
    #[PublicAccess]
    public function prepareLogin(Request $request): JsonResponse
    {
        if (!$this->configuration->get('security.enableWebAuthnSupport')) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        $data = $this->decodeJsonObject($request, JSON_THROW_ON_ERROR);

        if ($data === null || !property_exists($data, 'username')) {
            throw new Exception('Missing username');
        }

        $login = Filter::filterVar($data->username, FILTER_SANITIZE_SPECIAL_CHARS, '');

        // This endpoint is unauthenticated and exempt from the global API limiter (api.private.*),
        // so it throttles itself: per IP against account enumeration, per login so a flood of
        // requests cannot keep overwriting the pending challenge of a targeted account.
        if (!$this->rateLimiter->check(
            'webauthn:prepare-login:ip:' . ($request->getClientIp() ?? 'anonymous'),
            self::PREPARE_LOGIN_LIMIT_PER_IP,
            self::PREPARE_LOGIN_LIMIT_INTERVAL,
        )) {
            $this->logSecurityEvent(AdminLogType::SECURITY_RATE_LIMIT_EXCEEDED, 'webauthn prepare-login requests');
            return $this->json(['error' => 'Too many requests. Please retry later.'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $userExists = $this->user->getUserByLogin($login, raiseError: false);
        $loginAllowed = $this->rateLimiter->check(
            'webauthn:prepare-login:user:' . hash('sha256', $login),
            self::PREPARE_LOGIN_LIMIT_PER_LOGIN,
            self::PREPARE_LOGIN_LIMIT_INTERVAL,
        );

        // Unknown or throttled logins get the same decoy an account without a passkey gets, and
        // nothing is written, so the response does not reveal whether the account exists.
        if (!$userExists || !$loginAllowed) {
            $noKeys = '';

            return $this->json($this->authWebAuthn->prepareForLogin($noKeys, $login), Response::HTTP_OK);
        }

        $webAuthnKeys = $this->user->getWebAuthnKeys();
        $publicKey = $this->authWebAuthn->prepareForLogin($webAuthnKeys, $login);

        // prepareForLogin() stamps the pending challenge onto the keys; it has to be stored so the
        // login can check the assertion against it and reject replays.
        $this->user->setWebAuthnKeys($webAuthnKeys);

        return $this->json($publicKey, Response::HTTP_OK);
    }

    /**
     * @throws Exception
     * @throws \JsonException
     * @throws \Exception
     */
    #[Route(path: 'webauthn/login', name: 'api.private.webauthn.login', methods: ['POST'])]
    #[PublicAccess]
    public function login(Request $request): JsonResponse
    {
        if (!$this->configuration->get('security.enableWebAuthnSupport')) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        $data = $this->decodeJsonObject($request, JSON_THROW_ON_ERROR);

        if ($data === null || !property_exists($data, 'username')) {
            throw new Exception('Missing username');
        }

        if (!property_exists($data, 'login')) {
            throw new Exception('Missing login data');
        }

        $login = Filter::filterVar($data->username, FILTER_SANITIZE_SPECIAL_CHARS, '');
        if (!$data->login instanceof \stdClass) {
            throw new Exception('Missing login data');
        }

        $loginData = $data->login;

        $this->user->getUserByLogin($login);

        $webAuthnKeys = $this->user->getWebAuthnKeys();
        $isAuthenticated = $this->authWebAuthn->authenticate($loginData, $webAuthnKeys);

        // authenticate() blanks the challenge it just consumed. Store that, so the same assertion
        // cannot be presented a second time.
        $this->user->setWebAuthnKeys($webAuthnKeys);

        if ($isAuthenticated) {
            $currentUser = $this->loginCurrentUser ?? new CurrentUser($this->configuration);
            $currentUser->getUserByLogin($login);

            if ($currentUser->isBlocked()) {
                return $this->json(['error' => Translation::get(key: 'ad_auth_fail')], Response::HTTP_UNAUTHORIZED);
            }

            // A passkey is sufficient as the sole factor only for passwordless accounts. If the
            // account has TOTP two-factor enabled, the passkey counts as the first factor only:
            // defer to the token step instead of granting the session, mirroring the password
            // login flow, so a passkey cannot bypass two-factor authentication.
            if ((int) $currentUser->getUserData('twofactor_enabled') === 1) {
                if ($currentUser->isTwoFactorLockedOut()) {
                    return $this->json(['error' => Translation::get(key: 'ad_auth_fail')], Response::HTTP_UNAUTHORIZED);
                }

                $this->session->set('2fa_pending_user_id', $currentUser->getUserId());
                // The WebAuthn login form has no remember-me option; the token step decides
                // cookie issuance, so carry an explicit "false" through it.
                $this->session->set('2fa_pending_remember_me', false);

                return $this->json([
                    'success' => 'ok',
                    'redirect' => $this->configuration->getDefaultUrl() . 'token?user-id=' . $currentUser->getUserId(),
                ], Response::HTTP_OK);
            }

            $currentUser->setLoggedIn(loggedIn: true);
            $currentUser->setSuccess(success: true);
            $currentUser->updateSessionId(updateLastLogin: true);
            $currentUser->saveToSession();
            return $this->json([
                'success' => 'ok',
                'redirect' => $this->configuration->getDefaultUrl(),
            ], Response::HTTP_OK);
        }

        return $this->json(['error' => Translation::get(key: 'ad_auth_fail')], Response::HTTP_UNAUTHORIZED);
    }
}
