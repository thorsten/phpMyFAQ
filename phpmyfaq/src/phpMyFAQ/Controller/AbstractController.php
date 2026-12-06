<?php

/**
 * Abstract Controller for phpMyFAQ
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
 * @since     2023-10-24
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller;

use JsonException;
use LogicException;
use OpenApi\Spec as OA;
use phpMyFAQ\Attachment\AttachmentFactory;
use phpMyFAQ\Auth\AuthException;
use phpMyFAQ\Captcha\Captcha;
use phpMyFAQ\Configuration;
use phpMyFAQ\Container\ContainerRegistry;
use phpMyFAQ\Controller\Administration\SkipsAuthenticationCheck;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Core\Json;
use phpMyFAQ\Enums\AdminLogType;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Form\FormsServiceProvider;
use phpMyFAQ\Http\RateLimiter;
use phpMyFAQ\Http\SecurityEventLogger;
use phpMyFAQ\Kernel;
use phpMyFAQ\Language;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use phpMyFAQ\Twig\TwigWrapper;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Twig\Error\LoaderError;
use Twig\Extension\ExtensionInterface;
use Twig\TwigFilter;

#[OA\Info(
    version: '4.0',
    description: 'phpMyFAQ includes a REST API and offers APIs for various services like fetching the phpMyFAQ '
    . 'version or doing a search against the phpMyFAQ installation.',
    title: 'REST API for phpMyFAQ 4.3',
    contact: new OA\Contact(name: 'phpMyFAQ Team', email: 'support@phpmyfaq.de'),
)]
#[OA\Server(url: 'https://localhost', description: 'Local dockerized server')]
/* @mago-expect lint:too-many-methods - permission guard methods grow with each enforced right; a dedicated guard trait is planned */
#[OA\License(name: 'Mozilla Public Licence 2.0', url: 'https://www.mozilla.org/MPL/2.0/')]
abstract class AbstractController
{
    protected ContainerInterface $container;

    protected Configuration $configuration;

    protected CurrentUser $currentUser;

    protected FlashBagAwareSessionInterface $session;

    /** @var ExtensionInterface[] */
    private array $twigExtensions = [];

    /** @var TwigFilter[] */
    private array $twigFilters = [];

    /**
     * Reuses the Kernel's shared DI container when one is registered; only when no
     * Kernel booted (CLI scripts, tests) a private fallback container is built.
     * Parsing services.php into a fallback per controller instantiation used to
     * happen unconditionally, even though the Kernel overwrote it right away.
     *
     * @throws \Exception
     */
    public function __construct()
    {
        $this->container = ContainerRegistry::get() ?? $this->createFallbackContainer();
        $this->initializeFromContainer();
    }

    /**
     * Sets the shared DI container from the Kernel.
     * Called by ControllerContainerListener on "kernel.controller" event.
     */
    public function setContainer(ContainerInterface $container): void
    {
        $this->container = $container;
        $this->initializeFromContainer();
    }

    /**
     * Initializes configuration, user, and session from the container.
     *
     * @throws \Exception
     */
    protected function initializeFromContainer(): void
    {
        $configuration = $this->container->get(id: 'phpmyfaq.configuration');
        if (!$configuration instanceof Configuration) {
            throw new LogicException('Configuration service not found in container.');
        }

        $this->configuration = $configuration;

        $currentUser = $this->container->get(id: 'phpmyfaq.user.current_user');
        if (!$currentUser instanceof CurrentUser) {
            throw new LogicException('CurrentUser service not found in container.');
        }

        $this->currentUser = $currentUser;

        $session = $this->container->get(id: 'session');
        if (!$session instanceof FlashBagAwareSessionInterface) {
            throw new LogicException('Session service not found in container.');
        }

        $this->session = $session;

        AttachmentFactory::init(
            (string) $this->configuration->get(item: 'records.defaultAttachmentEncKey'),
            (bool) $this->configuration->get(item: 'records.enableAttachmentEncryption'),
            (int) $this->configuration->get(item: 'records.attachmentsStorageType'),
        );

        TwigWrapper::setTemplateSetName($this->configuration->getTemplateSet());
        $this->isSecured();
    }

    /**
     * Returns a Twig-rendered template as a response.
     *
     * @param array<array-key, mixed> $context
     * @throws Exception|LoaderError
     */
    public function render(string $file, array $context = [], ?Response $response = null): Response
    {
        $response ??= new Response();
        $twigWrapper = $this->getTwigWrapper();
        $templateWrapper = $twigWrapper->loadTemplate($file);

        $response->setContent($templateWrapper->render($context));

        return $response;
    }

    /**
     * Returns a Twig-rendered template as a string.
     *
     * @param array<string, array<int<0, max>, array<string, mixed>>> $templateVars
     * @throws Exception|LoaderError
     */
    public function renderView(string $pathToTwigFile, array $templateVars = []): string
    {
        $twigWrapper = $this->getTwigWrapper();
        $templateWrapper = $twigWrapper->loadTemplate($pathToTwigFile);

        return $templateWrapper->render($templateVars);
    }

    /**
     * Returns a JsonResponse that uses json_encode().
     *
     * @param string[] $headers
     */
    public function json(mixed $data, int $status = 200, array $headers = []): JsonResponse
    {
        return new JsonResponse($data, $status, $headers);
    }

    /**
     * Decodes the JSON request body into an object.
     *
     * Guarantees the body is a JSON object (not a scalar, array, or malformed
     * input), so callers can read properties without `mixed` leaking out of
     * `json_decode()`. Leaf property values are still `mixed` and must be
     * validated or cast at the point of use.
     *
     * @throws JsonException if the body is missing or is not a JSON object
     */
    protected function getJsonObject(Request $request): \stdClass
    {
        return (
            $this->decodeJsonObject($request, JSON_THROW_ON_ERROR) ?? throw new JsonException(
                'The request body must be a JSON object.',
            )
        );
    }

    /**
     * Decodes the JSON request body into an object, or null when the body is
     * not a JSON object. Malformed JSON throws only with JSON_THROW_ON_ERROR;
     * otherwise it yields null and json_last_error() reports the failure.
     *
     * @throws JsonException
     */
    protected function decodeJsonObject(Request $request, int $flags = 0): ?\stdClass
    {
        return Json::decodeObject($request->getContent(), $flags);
    }

    /**
     * Decodes the JSON request body into an associative array, or null when
     * the body is not a JSON object or array.
     *
     * @return array<array-key, mixed>|null
     * @throws JsonException
     */
    protected function decodeJsonArray(Request $request, int $flags = 0): ?array
    {
        return Json::decodeAssoc($request->getContent(), $flags);
    }

    /**
     * @throws LoaderError
     */
    public function getTwigWrapper(): TwigWrapper
    {
        $twigWrapper = new TwigWrapper(
            (string) PMF_ROOT_DIR . '/assets/templates',
            false,
            $this->configuration->getTemplateSet(),
        );

        foreach ($this->twigExtensions as $twigExtension) {
            $twigWrapper->addExtension($twigExtension);
        }

        foreach ($this->twigFilters as $twigFilter) {
            $twigWrapper->addFilter($twigFilter);
        }

        return $twigWrapper;
    }

    /**
     * @throws UnauthorizedHttpException|\Exception
     */
    protected function hasValidToken(): void
    {
        $configuredToken = $this->configuration->get(item: 'api.apiClientToken');
        if (!is_string($configuredToken) || $configuredToken === '') {
            throw new UnauthorizedHttpException(challenge: '"x-pmf-token" is not valid.');
        }

        $request = Request::createFromGlobals();
        $requestToken = $request->headers->get(key: 'x-pmf-token');
        if (!is_string($requestToken) || !hash_equals($configuredToken, $requestToken)) {
            throw new UnauthorizedHttpException(challenge: '"x-pmf-token" is not valid.');
        }
    }

    /**
     * @throws \Exception
     */
    protected function isSecured(): void
    {
        // Login and authentication endpoints must stay reachable even in "login only"
        // mode, otherwise the login page redirects to itself in an infinite loop.
        // Controllers opt out explicitly via the marker interface; the path allowlist
        // below additionally covers endpoints that cannot carry it.
        if ($this instanceof SkipsAuthenticationCheck) {
            return;
        }

        if ($this->currentUser->isLoggedIn()) {
            return;
        }

        if (!$this->configuration->get(item: 'security.enableLoginOnly')) {
            return;
        }

        $request = Request::createFromGlobals();
        $pathInfo = rtrim($request->getPathInfo(), characters: '/');
        $pathInfo = $pathInfo === '' ? '/' : $pathInfo;

        if ($this->isPublicAuthenticationPath($pathInfo)) {
            return;
        }

        if ($this->isRegistrationPath($pathInfo) && $this->configuration->get(item: 'security.enableRegistration')) {
            return;
        }

        throw new UnauthorizedHttpException(challenge: 'You are not allowed to view this content.');
    }

    /**
     * The path is relative to the front controller that handles the request: the REST API
     * is served by api/index.php, so its paths carry no "/api" prefix here. Which list
     * applies is therefore decided by the Kernel's routing context, not by the path.
     *
     * An API endpoint is listed exactly when the flow it belongs to is: the OAuth2 endpoints
     * are how a client authenticates in the first place, the captcha image is part of the
     * forms a guest may use, and the contact endpoint is what the contact page submits to.
     */
    private function isPublicAuthenticationPath(string $pathInfo): bool
    {
        $publicAuthenticationPaths = match ($this->routingContext()) {
            'public' => [
                '/login',
                '/authenticate',
                '/forgot-password',
                '/user/reset-password',
                '/token',
                '/check',
                '/contact.html',
                '/imprint.html',
                '/privacy.html',
                '/terms.html',
                '/accessibility.html',
                '/auth/azure/authorize',
                '/auth/azure/callback',
                '/auth/azure/callback.php',
                '/auth/azure/logout',
                '/auth/keycloak/authorize',
                '/auth/keycloak/callback',
                '/auth/keycloak/logout',
                '/auth/oidc/authorize',
                '/auth/oidc/callback',
                '/auth/oidc/logout',
                '/services/azure/callback',
                '/services/azure/callback.php',
                '/services/azure/logout',
                '/.well-known/oauth-authorization-server',
            ],
            'api' => [
                '/webauthn/prepare-login',
                '/webauthn/login',
                '/v4.0/login',
                '/oauth/token',
                '/oauth/authorize',
                '/captcha',
                '/contact',
                '/cron/run',
            ],
            default => [],
        };

        return in_array($pathInfo, $publicAuthenticationPaths, strict: true);
    }

    /**
     * The registration page and the endpoints it submits to, including the passkey sign-up.
     * They are open to guests in "login only" mode only while registration is enabled: an
     * instance that lets people register has to let them reach the form before they can log in.
     */
    private function isRegistrationPath(string $pathInfo): bool
    {
        $registrationPaths = [
            'public' => ['/user/register'],
            'api' => ['/register', '/v4.0/register', '/webauthn/prepare', '/webauthn/register'],
        ];

        return in_array($pathInfo, $registrationPaths[$this->routingContext()] ?? [], strict: true);
    }

    /**
     * Without a booted Kernel (CLI scripts, tests) the request is treated as a frontend request.
     */
    private function routingContext(): string
    {
        /* @mago-expect lint:no-isset - typed property may be uninitialized */
        if (!isset($this->container) || !$this->container->has(id: 'kernel')) {
            return 'public';
        }

        $kernel = $this->container->get(id: 'kernel', invalidBehavior: ContainerInterface::NULL_ON_INVALID_REFERENCE);

        return $kernel instanceof Kernel ? $kernel->getRoutingContext() : 'public';
    }

    /**
     * @throws UnauthorizedHttpException
     */
    public function userIsAuthenticated(): void
    {
        if (!$this->currentUser->isLoggedIn()) {
            throw new UnauthorizedHttpException(challenge: 'User is not authenticated.');
        }
    }

    /**
     * @throws UnauthorizedHttpException
     */
    protected function userIsSuperAdmin(): void
    {
        if (!$this->currentUser->isSuperAdmin()) {
            throw new UnauthorizedHttpException(challenge: 'User is not super admin.');
        }
    }

    /**
     * @throws UnauthorizedHttpException|ForbiddenException
     */
    protected function userHasGroupPermission(): void
    {
        if (!$this->currentUser->isLoggedIn()) {
            throw new UnauthorizedHttpException(challenge: 'User is not authenticated.');
        }

        $currentUser = $this->currentUser;
        if (
            !$currentUser->perm->hasPermission($currentUser->getUserId(), PermissionType::USER_ADD->value)
            || !$currentUser->perm->hasPermission($currentUser->getUserId(), PermissionType::USER_EDIT->value)
            || !$currentUser->perm->hasPermission($currentUser->getUserId(), PermissionType::USER_DELETE->value)
            || !$currentUser->perm->hasPermission($currentUser->getUserId(), PermissionType::GROUP_EDIT->value)
        ) {
            throw new ForbiddenException(message: 'User has no group permission.');
        }
    }

    /**
     * @throws UnauthorizedHttpException|ForbiddenException
     */
    protected function userHasUserPermission(): void
    {
        if (!$this->currentUser->isLoggedIn()) {
            throw new UnauthorizedHttpException(challenge: 'User is not authenticated.');
        }

        $currentUser = $this->currentUser;
        if (
            !$currentUser->perm->hasPermission($currentUser->getUserId(), PermissionType::USER_ADD->value)
            || !$currentUser->perm->hasPermission($currentUser->getUserId(), PermissionType::USER_EDIT->value)
            || !$currentUser->perm->hasPermission($currentUser->getUserId(), PermissionType::USER_DELETE->value)
        ) {
            throw new ForbiddenException(message: 'User has no user permission.');
        }
    }

    /**
     * @throws UnauthorizedHttpException|ForbiddenException
     */
    protected function userHasPermission(PermissionType $permissionType): void
    {
        if (!$this->currentUser->isLoggedIn()) {
            throw new UnauthorizedHttpException(challenge: 'User is not authenticated.');
        }

        $currentUser = $this->currentUser;
        if (!$currentUser->perm->hasPermission($currentUser->getUserId(), $permissionType->value)) {
            throw new ForbiddenException(message: sprintf('User has no "%s" permission.', $permissionType->name));
        }
    }

    /**
     * Ensures the user owns the permission in every given category, in at least one language.
     * Use this only where no language is involved; with a language, call
     * userHasPermissionForCategoriesInLanguage() instead. Direct user-rights remain global; in
     * basic permission mode this is identical to userHasPermission().
     *
     * Empty-list policy: when $categoryIds resolves to an empty list after
     * filtering (e.g. an orphaned FAQ with no category relations), only users
     * holding a grant without category restriction
     * may proceed. A category-restricted user is denied with a ForbiddenException,
     * because there is no category membership to verify against and allowing
     * unrestricted access would defeat the restriction.
     *
     * @param int[] $categoryIds
     * @throws UnauthorizedHttpException|ForbiddenException
     */
    protected function userHasPermissionForCategories(PermissionType $permissionType, array $categoryIds): void
    {
        if (!$this->currentUser->isLoggedIn()) {
            throw new UnauthorizedHttpException(challenge: 'User is not authenticated.');
        }

        $scope = $this->currentUser->perm->getScopeForRight($this->currentUser->getUserId(), $permissionType->value);
        $categoryIds = array_filter(array_unique($categoryIds), static fn(int $id): bool => $id > 0);

        if ($categoryIds === [] && $scope->categoryIdsInAnyLanguage() !== null) {
            throw new ForbiddenException(message: sprintf(
                'User has no "%s" permission for uncategorized content.',
                $permissionType->name,
            ));
        }

        foreach ($categoryIds as $categoryId) {
            if (!$scope->allowsCategoryInAnyLanguage($categoryId)) {
                throw new ForbiddenException(message: sprintf(
                    'User has no "%s" permission for category %d.',
                    $permissionType->name,
                    $categoryId,
                ));
            }
        }
    }

    /**
     * Ensures the user owns the permission for the given language. Unlike
     * category restrictions, a direct user-right grant can itself be
     * language-restricted, so this is not a no-op in basic permission mode.
     *
     * @throws UnauthorizedHttpException|ForbiddenException
     */
    protected function userHasPermissionForLanguage(PermissionType $permissionType, string $language): void
    {
        if (!$this->currentUser->isLoggedIn()) {
            throw new UnauthorizedHttpException(challenge: 'User is not authenticated.');
        }

        if (!$this->userHoldsRightInLanguage($permissionType, $language)) {
            throw new ForbiddenException(message: sprintf(
                'User has no "%s" permission for language "%s".',
                $permissionType->name,
                $language,
            ));
        }
    }

    /**
     * Whether the user's right covers the language in at least one category. Language codes
     * that are not supported are covered for nobody but superadmins, so a made-up code cannot
     * pass as "unrestricted".
     *
     * This does not authorize an action in a category: check category and language together
     * with userHasPermissionForCategoriesInLanguage() for that.
     */
    protected function userHoldsRightInLanguage(PermissionType $permissionType, string $language): bool
    {
        $currentUser = $this->currentUser;

        if (!$currentUser->isSuperAdmin() && !Language::isASupportedLanguage($language)) {
            return false;
        }

        return $currentUser
            ->perm
            ->getScopeForRight($currentUser->getUserId(), $permissionType->value)
            ->allowsLanguageInAnyCategory($language);
    }

    /**
     * Ensures the user owns the permission in every given category for the given language.
     *
     * Use this instead of userHasPermissionForCategories() followed by
     * userHasPermissionForLanguage() whenever both are known: those two each look across all of
     * the user's grants, so together they would accept a category from one grant and a language
     * from another. Here a single grant has to cover both.
     *
     * Follows the empty-list policy of userHasPermissionForCategories(): content without a
     * category is covered only by a grant that is not category-restricted.
     *
     * @param int[] $categoryIds
     * @throws UnauthorizedHttpException|ForbiddenException
     */
    protected function userHasPermissionForCategoriesInLanguage(
        PermissionType $permissionType,
        array $categoryIds,
        string $language,
    ): void {
        if (!$this->currentUser->isLoggedIn()) {
            throw new UnauthorizedHttpException(challenge: 'User is not authenticated.');
        }

        // The language on its own first: it also rejects language codes that are not supported.
        $this->userHasPermissionForLanguage($permissionType, $language);

        $scope = $this->currentUser->perm->getScopeForRight($this->currentUser->getUserId(), $permissionType->value);

        $categoryIds = array_filter(array_unique($categoryIds), static fn(int $id): bool => $id > 0);

        if ($categoryIds === [] && !$scope->allowsUncategorized($language)) {
            throw new ForbiddenException(message: sprintf(
                'User has no "%s" permission for uncategorized content in language "%s".',
                $permissionType->name,
                $language,
            ));
        }

        foreach ($categoryIds as $categoryId) {
            if (!$scope->allowsCategory($categoryId, $language)) {
                throw new ForbiddenException(message: sprintf(
                    'User has no "%s" permission for category %d in language "%s".',
                    $permissionType->name,
                    $categoryId,
                    $language,
                ));
            }
        }
    }

    /**
     * Ensures the user may make FAQ content live in the given categories and language.
     *
     * Publishing is a right of its own: editing an FAQ and deciding that it goes public are
     * separate decisions, so this is asserted only on requests that actually change the
     * publication state, on top of the FAQ_ADD or FAQ_EDIT guard the endpoint already applies.
     *
     * @param int[] $categoryIds
     * @throws UnauthorizedHttpException|ForbiddenException
     */
    protected function userMayPublish(array $categoryIds, string $language): void
    {
        $this->userHasPermission(PermissionType::FAQ_PUBLISH);
        $this->userHasPermissionForCategoriesInLanguage(PermissionType::FAQ_PUBLISH, $categoryIds, $language);
    }

    /**
     * Non-throwing companion to userMayPublish(), for the callers that need to decide between
     * two valid outcomes rather than reject the request — a user without the publish right may
     * still save an FAQ, their edit simply must not change its publication state.
     *
     * Mirrors the empty-list policy of userHasPermissionForCategories(): with no categories to
     * check against, only a user whose right is unrestricted qualifies.
     *
     * @param int[] $categoryIds
     * @throws \Exception
     */
    protected function userMayPublishIn(array $categoryIds, string $language): bool
    {
        $currentUser = $this->currentUser;
        if (!$currentUser->isLoggedIn()) {
            return false;
        }

        $userId = $currentUser->getUserId();
        $right = PermissionType::FAQ_PUBLISH->value;

        if (!$currentUser->perm->hasPermission($userId, $right)) {
            return false;
        }

        if (!$this->userHoldsRightInLanguage(PermissionType::FAQ_PUBLISH, $language)) {
            return false;
        }

        $categoryIds = array_filter(array_unique($categoryIds), static fn(int $id): bool => $id > 0);

        return $currentUser->perm->getScopeForRight($userId, $right)->allows($categoryIds, $language);
    }

    /**
     * Non-throwing companion to userHasPermission(), for pages that show or hide individual
     * parts depending on the user's rights instead of rejecting the whole request.
     */
    protected function userMay(PermissionType $permissionType): bool
    {
        $currentUser = $this->currentUser;
        if (!$currentUser->isLoggedIn()) {
            return false;
        }

        return $currentUser->perm->hasPermission($currentUser->getUserId(), $permissionType->value);
    }

    /**
     * Grants access when the user owns at least one of the given permissions.
     *
     * @throws UnauthorizedHttpException|ForbiddenException
     */
    protected function userHasAnyPermission(PermissionType ...$permissionTypes): void
    {
        if (!$this->currentUser->isLoggedIn()) {
            throw new UnauthorizedHttpException(challenge: 'User is not authenticated.');
        }

        $currentUser = $this->currentUser;
        foreach ($permissionTypes as $permissionType) {
            if ($currentUser->perm->hasPermission($currentUser->getUserId(), $permissionType->value)) {
                return;
            }
        }

        throw new ForbiddenException(message: sprintf('User has none of the required permissions: %s.', implode(', ', array_map(
            static fn(PermissionType $type): string => $type->name,
            $permissionTypes,
        ))));
    }

    /**
     * Verifies CSRF token using session only (without cookie verification).
     * Use this for authenticated API endpoints where the full cookie-based CSRF
     * verification may fail due to domain/path mismatches.
     * @throws \Exception
     */
    protected function verifySessionCsrfToken(string $page, #[\SensitiveParameter] string $requestToken): bool
    {
        if ($requestToken === '') {
            return false;
        }

        $sessionKey = sprintf('pmf-csrf-token.%s', $page);
        $storedToken = $this->session->get($sessionKey);

        if (!$storedToken instanceof Token) {
            return false;
        }

        if (time() > $storedToken->getExpiry()) {
            $this->session->remove($sessionKey);
            return false;
        }

        if (!hash_equals($storedToken->getSessionToken(), $requestToken)) {
            $this->logSecurityEvent(AdminLogType::SECURITY_CSRF_VIOLATION, sprintf(
                'Invalid CSRF token for "%s"',
                $page,
            ));
            return false;
        }

        return true;
    }

    /**
     * Step-up verification of the logged-in user's current password. Shared by every
     * self-service endpoint that changes a credential of the account (password, e-mail
     * address, passkey): a valid session plus CSRF token must not be enough for that, or a
     * hijacked session takes the account over (CWE-620).
     *
     * Failed attempts consume the account's login failure budget and lock the step-up
     * (and the login) once it is exhausted, so a hijacked session cannot guess the
     * password without limit (CWE-307).
     *
     * Returns a 429 JsonResponse while the account is locked out, a 403 JsonResponse
     * when the password is missing or wrong (an empty password never verifies), or
     * null when it verifies and the caller may proceed.
     */
    protected function verifyCurrentPassword(#[\SensitiveParameter] string $currentPassword): ?JsonResponse
    {
        if ($this->currentUser->isStepUpLockedOut()) {
            return $this->json([
                'error' => Translation::get(key: 'msgStepUpLockedOut'),
            ], Response::HTTP_TOO_MANY_REQUESTS);
        }

        if (!$this->currentPasswordIsValid($currentPassword)) {
            $this->currentUser->stepUpFailure();

            return $this->json(['error' => Translation::get(key: 'ad_passwd_fail')], Response::HTTP_FORBIDDEN);
        }

        $this->currentUser->stepUpSuccess();

        return null;
    }

    /**
     * Verifies the supplied password against the currently logged-in user's stored credentials.
     */
    private function currentPasswordIsValid(#[\SensitiveParameter] string $currentPassword): bool
    {
        if ($currentPassword === '') {
            return false;
        }

        $login = $this->currentUser->getLogin();

        foreach ($this->currentUser->getAuthContainer() as $authDriver) {
            try {
                // checkCredentials() signals a wrong password by throwing rather than
                // returning false, so treat any failure as "not verified" and fall
                // through to the next configured auth driver.
                if ($authDriver->checkCredentials($login, $currentPassword)) {
                    return true;
                }
            } catch (AuthException) {
                continue;
            }
        }

        return false;
    }

    /**
     * Records a security event for the current request and user.
     */
    protected function logSecurityEvent(AdminLogType $type, string $detail): void
    {
        // Only the server variables: Request::createFromGlobals() would rebuild every uploaded
        // file from $_FILES and throw once an upload was moved out of its temporary location.
        new SecurityEventLogger($this->configuration->getLogger())->log(
            $type,
            new Request(server: $_SERVER),
            $detail,
            $this->currentUser->getUserId(),
        );
    }

    /**
     * @throws JsonException
     * @throws \Exception
     */
    protected function captchaCodeIsValid(Request $request): bool
    {
        $captcha = Captcha::getInstance($this->configuration);
        $captcha->setUserIsLoggedIn($this->currentUser->isLoggedIn());

        $data = $this->decodeJsonObject($request, JSON_THROW_ON_ERROR) ?? new \stdClass();

        $code = Filter::filterVar($data->captcha ?? '', FILTER_SANITIZE_SPECIAL_CHARS);
        if ($this->configuration->get(item: 'security.enableGoogleReCaptchaV2')) {
            $code = Filter::filterVar($data->{'g-recaptcha-response'} ?? '', FILTER_SANITIZE_SPECIAL_CHARS);
        }

        return $captcha->checkCaptchaCode((string) $code);
    }

    public function isApiEnabled(): bool
    {
        return filter_var($this->configuration->get(item: 'api.enableAccess'), FILTER_VALIDATE_BOOLEAN);
    }

    public function addExtension(ExtensionInterface $extension): void
    {
        $this->twigExtensions[] = $extension;
    }

    public function addFilter(TwigFilter $twigFilter): void
    {
        $this->twigFilters[] = $twigFilter;
    }

    protected function getRateLimiter(): ?RateLimiter
    {
        if (!$this->container->has('phpmyfaq.http.rate-limiter')) {
            return null;
        }

        $rateLimiter = $this->container->get('phpmyfaq.http.rate-limiter');

        return $rateLimiter instanceof RateLimiter ? $rateLimiter : null;
    }

    private function createFallbackContainer(): ContainerBuilder
    {
        $containerBuilder = new ContainerBuilder();
        $phpFileLoader = new PhpFileLoader($containerBuilder, new FileLocator(__DIR__));
        try {
            $phpFileLoader->load(resource: '../../services.php');
        } catch (\Exception $exception) {
            error_log($exception->getMessage());
        }

        // Register Forms services
        FormsServiceProvider::register($containerBuilder);

        return $containerBuilder;
    }
}
