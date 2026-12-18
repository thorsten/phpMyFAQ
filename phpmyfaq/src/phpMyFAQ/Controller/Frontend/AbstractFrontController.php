<?php

/**
 * The abstract Front Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2025 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-06-16
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use LogicException;
use phpMyFAQ\Configuration\UrlSettings;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Controller\Frontend\Api\PushController;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\CustomPage;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Environment;
use phpMyFAQ\Helper\LanguageHelper;
use phpMyFAQ\Seo;
use phpMyFAQ\Session\Token;
use phpMyFAQ\System;
use phpMyFAQ\Template\LayoutMode;
use phpMyFAQ\Translation;
use phpMyFAQ\Twig\TwigWrapper;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Error\LoaderError;

abstract class AbstractFrontController extends AbstractController
{
    protected System $faqSystem;

    protected Seo $seo;

    #[\Override]
    protected function initializeFromContainer(): void
    {
        parent::initializeFromContainer();

        /* @mago-expect lint:no-isset - typed property may be uninitialized */
        if (!isset($this->container)) {
            throw new LogicException('Container is not initialized.');
        }

        $faqSystem = $this->container->get(id: 'phpmyfaq.system');
        if (!$faqSystem instanceof System) {
            throw new LogicException('System service not found in container.');
        }

        $this->faqSystem = $faqSystem;

        $seo = $this->container->get(id: 'phpmyfaq.seo');
        if (!$seo instanceof Seo) {
            throw new LogicException('Seo service not found in container.');
        }

        $this->seo = $seo;
    }

    /**
     * @return array<string, mixed>
     * @throws \Exception
     */
    protected function getHeader(Request $request): array
    {
        $action = $request->query->get(key: 'action', default: 'index');

        $isUserHasAdminRights = $this->currentUser->perm->hasPermission(
            $this->currentUser->getUserId(),
            PermissionType::VIEW_ADMIN_LINK->value,
        );

        // Get flash messages
        $successMessages = $this->session->getFlashBag()->get('success');
        $errorMessages = $this->session->getFlashBag()->get('error');

        return [
            ...$this->getUserDropdown(),
            'successMessage' => count($successMessages) > 0 ? $successMessages[0] : null,
            'errorMessage' => count($errorMessages) > 0 ? $errorMessages[0] : null,
            'isMaintenanceMode' => $this->configuration->get('main.maintenanceMode'),
            'isCompletelySecured' => $this->configuration->get('security.enableLoginOnly'),
            'isDebugEnabled' => Environment::isDebugMode(),
            'richSnippetsEnabled' => $this->configuration->get('seo.enableRichSnippets'),
            'tplSetName' => TwigWrapper::getTemplateSetName(),
            'msgLoginUser' => $this->currentUser->isLoggedIn()
                ? $this->currentUser->getUserData('display_name')
                : Translation::get(key: 'msgLoginUser'),
            'isUserLoggedIn' => $this->currentUser->isLoggedIn(),
            'isUserHasAdminRights' => $isUserHasAdminRights || $this->currentUser->isSuperAdmin(),
            'baseHref' => $this->faqSystem->getSystemUri($this->configuration),
            'customCss' => $this->configuration->getCustomCss(),
            ...LayoutMode::fromConfiguration($this->configuration)->toTemplateData(),
            'version' => $this->configuration->getVersion(),
            'header' => str_replace(search: '"', replace: '', subject: $this->configuration->getTitle()),
            'metaDescription' => $this->configuration->get('seo.description'),
            'metaPublisher' => $this->configuration->get('main.metaPublisher'),
            'metaLanguage' => Translation::get(key: 'metaLanguage'),
            'metaRobots' => $this->seo->getMetaRobots($action),
            'phpmyfaqVersion' => $this->configuration->getVersion(),
            'stylesheet' => Translation::get(key: 'direction') === 'rtl' ? 'style.rtl' : 'style',
            'currentPageUrl' => $this->buildCurrentPageUrl($request),
            'action' => $action,
            'dir' => Translation::get(key: 'direction'),
            'formActionUrl' => './search',
            'searchBox' => Translation::get(key: 'msgSearch'),
            'languageBox' => Translation::get(key: 'msgLanguageSubmit'),
            'switchLanguages' => LanguageHelper::renderSelectLanguage(
                $this->configuration->getLanguage()->getLanguage(),
                true,
            ),
            'copyright' => System::getPoweredByString(),
            'isUserRegistrationEnabled' => $this->configuration->get('security.enableRegistration'),
            'pluginStylesheets' => $this->configuration->getPluginManager()->getAllPluginStylesheets(),
            'pluginScripts' => $this->configuration->getPluginManager()->getAllPluginScripts(),
            'msgFullName' => Translation::getString(key: 'ad_user_loggedin') . $this->currentUser->getLogin(),
            'msgLoginName' => $this->currentUser->getUserData('display_name'),
            'loginHeader' => Translation::get(key: 'msgLoginUser'),
            'msgAdvancedSearch' => Translation::get(key: 'msgAdvancedSearch'),
            'currentYear' => date(format: 'Y', timestamp: time()),
            'cookieConsentEnabled' => $this->configuration->get('layout.enableCookieConsent'),
            'faqHome' => $this->configuration->getDefaultUrl(),
            'topNavigation' => $this->getTopNavigation($request),
            'isAskQuestionsEnabled' => $this->configuration->get('main.enableAskQuestions'),
            'isOpenQuestionsEnabled' => $this->configuration->get('main.enableAskQuestions'),
            'footerNavigation' => $this->getFooterNavigation($request),
            'isPrivacyLinkEnabled' => $this->configuration->get('layout.enablePrivacyLink'),
            'msgPrivacyNote' => Translation::get(key: 'msgPrivacyNote'),
            'isTermsLinkEnabled' => (string) $this->configuration->get('main.termsURL') !== '',
            'msgTermsOfService' => Translation::get(key: 'msgTermsOfService'),
            'isImprintLinkEnabled' => (string) $this->configuration->get('main.imprintURL') !== '',
            'msgImprint' => Translation::get(key: 'msgImprint'),
            'isCookieConsentEnabled' => $this->configuration->get('layout.enableCookieConsent'),
            'cookiePreferences' => Translation::get(key: 'cookiePreferences'),
            'isAccessibilityStatementEnabled' =>
                (string) $this->configuration->get('main.accessibilityStatementURL') !== '',
            'msgAccessibilityStatement' => Translation::get(key: 'msgAccessibilityStatement'),
            'pushEnabled' =>
                (
                    $this->configuration->get('push.enableWebPush') === 'true'
                    || $this->configuration->get('push.enableWebPush') === true
                )
                    && (string) $this->configuration->get('push.vapidPublicKey') !== '',
        ];
    }

    private function getTopNavigation(Request $request): array
    {
        $action = $request->query->get(key: 'action', default: 'index');

        return [
            [
                'name' => Translation::get(key: 'msgShowAllCategories'),
                'link' => './show-categories.html',
                'active' => 'show' === $action ? 'active' : '',
            ],
            [
                'name' => Translation::get(key: 'msgAddContent'),
                'link' => './add-faq.html',
                'active' => 'add' === $action ? 'active' : '',
            ],
            [
                'name' => Translation::get(key: 'msgQuestion'),
                'link' => './add-question.html',
                'active' => 'ask' === $action ? 'active' : '',
                // Rendered as the one accent button of the navigation, but only while visitors can ask.
                'highlight' => $this->configuration->get('main.enableAskQuestions') === true,
            ],
            [
                'name' => Translation::get(key: 'msgOpenQuestions'),
                'link' => './open-questions.html',
                'active' => 'open-questions' === $action ? 'active' : '',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws \Exception
     */
    private function getUserDropdown(): array
    {
        $templateVars = [];
        if ($this->currentUser->isLoggedIn() && $this->currentUser->getUserId() > 0) {
            $csrfLogoutToken = Token::getInstance($this->session)->getTokenString('logout');

            if (
                $this->currentUser->perm->hasPermission(
                    $this->currentUser->getUserId(),
                    PermissionType::VIEW_ADMIN_LINK->value,
                )
                || $this->currentUser->isSuperAdmin()
            ) {
                $templateVars = [
                    ...$templateVars,
                    'msgAdmin' => Translation::get(key: 'adminSection'),
                ];
            }

            $templateVars = [
                ...$templateVars,
                'msgUserControlDropDown' => Translation::get(key: 'headerUserControlPanel'),
                'msgBookmarks' => Translation::get(key: 'msgBookmarks'),
                'msgUserRemoval' => Translation::get(key: 'ad_menu_RequestRemove'),
                'msgLogoutUser' => Translation::get(key: 'ad_menu_logout'),
                'csrfLogout' => $csrfLogoutToken,
                'csrfTokenPushSubscription' => Token::getInstance($this->session)->getTokenString(
                    PushController::CSRF_PAGE,
                ),
            ];
        }

        return $templateVars;
    }

    private function getFooterNavigation(Request $request): array
    {
        $action = $request->query->get(key: 'action', default: 'index');

        return [
            [
                'name' => Translation::get(key: 'faqOverview'),
                'link' => './overview.html',
                'active' => 'faq-overview' === $action ? 'active' : '',
            ],
            [
                'name' => Translation::get(key: 'msgSitemap'),
                'link' => './sitemap/A/' . $this->configuration->getLanguage()->getLanguage() . '.html',
                'active' => 'sitemap' === $action ? 'active' : '',
            ],
            [
                'name' => Translation::get(key: 'ad_menu_glossary'),
                'link' => './glossary.html',
                'active' => 'glossary' === $action ? 'active' : '',
            ],
            [
                'name' => Translation::get(key: 'msgContact'),
                'link' => './contact.html',
                'active' => 'contact' === $action ? 'active' : '',
            ],
        ];
    }

    /**
     * Returns the URL the privacy note links to, or an empty string if no privacy note is configured.
     * A custom page reference ("page:slug") is not a URL: it is resolved by the privacy route.
     */
    protected function getPrivacyLinkUrl(): string
    {
        if (str_starts_with((string) $this->configuration->get('main.privacyURL'), 'page:')) {
            return $this->configuration->getDefaultUrl() . 'privacy.html';
        }

        return $this->configuration->getPrivacyUrl();
    }

    /**
     * Handles static page redirects (cookie policy, imprint, terms, privacy).
     * Checks if the URL is a reference to a custom page or external URL.
     *
     * @param string $configKey Configuration key for the URL (e.g., 'main.cookiePolicyURL')
     * @param Request $request Current request, needed to render the full 404 page layout
     * @return Response RedirectResponse or 404 error page
     * @throws Exception|LoaderError|\Exception
     */
    protected function handleStaticPageRedirect(string $configKey, Request $request): Response
    {
        $configuredUrl = $this->configuration->get($configKey);
        $url = is_string($configuredUrl) ? $configuredUrl : '';

        // Check if this is a reference to a custom page (format: "page:slug")
        if (str_starts_with($url, 'page:')) {
            $slug = substr(string: $url, offset: 5);
            $customPage = new CustomPage($this->configuration);
            $page = $customPage->getBySlug($slug);

            if ($page && $page->isActive()) {
                // Redirect to the custom page URL
                $pageUrl = $this->configuration->getDefaultUrl() . 'page/' . $page->getSlug() . '.html';
                return new RedirectResponse($pageUrl);
            }

            // A missing or inactive page is no redirect target: "page:slug" is not a URL
            $url = '';
        }

        // Default behavior: redirect to external URL. Only absolute http(s) URLs are redirect
        // targets, a stored "javascript:" or "data:" URL must never be handed out.
        if (UrlSettings::isAllowedReferenceUrl($url)) {
            return new RedirectResponse($url);
        }

        // If no URL configured and no fallback, render the regular 404 page with the full layout
        $response = new Response();
        $response->setStatusCode(Response::HTTP_NOT_FOUND);

        return $this->render(
            '404.twig',
            [
                ...$this->getHeader($request),
                'title' => sprintf(
                    '%s - %s',
                    Translation::getString(key: 'msgError404'),
                    $this->configuration->getTitle(),
                ),
            ],
            $response,
        );
    }

    /**
     * Builds the canonical URL of the current page from the configured default URL instead of the
     * Host header, so a spoofed Host cannot poison canonical, share or Open Graph links.
     */
    private function buildCurrentPageUrl(Request $request): string
    {
        $queryString = $request->getQueryString();

        return (
            rtrim($this->configuration->getDefaultUrl(), characters: '/')
            . $request->getPathInfo()
            . ($queryString === null ? '' : '?' . $queryString)
        );
    }
}
