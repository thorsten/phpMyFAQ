<?php

/**
 * Migration allowlist of routed controller methods without an access declaration
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-11
 */

declare(strict_types=1);

namespace phpMyFAQ\Security;

/**
 * The routed controller methods that existed before access declarations became mandatory and
 * are not migrated yet. Temporary: removed together with its list once the list is empty.
 */
final class UndeclaredRoutes
{
    /**
     * Entries are only ever removed; a new route declares its access requirement with an
     * attribute from phpMyFAQ\Security\Attribute.
     *
     * @var list<string>
     */
    private const array CONTROLLER_METHODS = [
        'phpMyFAQ\Controller\Frontend\AccessibilityController::index',
        'phpMyFAQ\Controller\Frontend\AttachmentController::index',
        'phpMyFAQ\Controller\Frontend\AuthenticationController::authenticate',
        'phpMyFAQ\Controller\Frontend\AuthenticationController::check',
        'phpMyFAQ\Controller\Frontend\AuthenticationController::forgotPassword',
        'phpMyFAQ\Controller\Frontend\AuthenticationController::login',
        'phpMyFAQ\Controller\Frontend\AuthenticationController::logout',
        'phpMyFAQ\Controller\Frontend\AuthenticationController::token',
        'phpMyFAQ\Controller\Frontend\AzureAuthenticationController::authorize',
        'phpMyFAQ\Controller\Frontend\AzureAuthenticationController::callback',
        'phpMyFAQ\Controller\Frontend\AzureAuthenticationController::logout',
        'phpMyFAQ\Controller\Frontend\CategoryController::index',
        'phpMyFAQ\Controller\Frontend\CategoryController::show',
        'phpMyFAQ\Controller\Frontend\ChatController::index',
        'phpMyFAQ\Controller\Frontend\ContactController::index',
        'phpMyFAQ\Controller\Frontend\CookiePolicyController::index',
        'phpMyFAQ\Controller\Frontend\CustomPageController::show',
        'phpMyFAQ\Controller\Frontend\FaqController::add',
        'phpMyFAQ\Controller\Frontend\FaqController::contentRedirect',
        'phpMyFAQ\Controller\Frontend\FaqController::show',
        'phpMyFAQ\Controller\Frontend\FaqController::solution',
        'phpMyFAQ\Controller\Frontend\GlossaryController::index',
        'phpMyFAQ\Controller\Frontend\ImprintController::index',
        'phpMyFAQ\Controller\Frontend\KeycloakAuthenticationController::authorize',
        'phpMyFAQ\Controller\Frontend\KeycloakAuthenticationController::callback',
        'phpMyFAQ\Controller\Frontend\KeycloakAuthenticationController::logout',
        'phpMyFAQ\Controller\Frontend\NewsController::index',
        'phpMyFAQ\Controller\Frontend\OAuthDiscoveryController::index',
        'phpMyFAQ\Controller\Frontend\OidcAuthenticationController::authorize',
        'phpMyFAQ\Controller\Frontend\OidcAuthenticationController::callback',
        'phpMyFAQ\Controller\Frontend\OidcAuthenticationController::logout',
        'phpMyFAQ\Controller\Frontend\OverviewController::index',
        'phpMyFAQ\Controller\Frontend\PageNotFoundController::index',
        'phpMyFAQ\Controller\Frontend\PdfController::index',
        'phpMyFAQ\Controller\Frontend\PrivacyController::index',
        'phpMyFAQ\Controller\Frontend\QuestionsController::ask',
        'phpMyFAQ\Controller\Frontend\QuestionsController::index',
        'phpMyFAQ\Controller\Frontend\SearchController::index',
        'phpMyFAQ\Controller\Frontend\SearchController::tags',
        'phpMyFAQ\Controller\Frontend\SearchController::tagsPaginated',
        'phpMyFAQ\Controller\Frontend\SetupController::index',
        'phpMyFAQ\Controller\Frontend\SetupController::install',
        'phpMyFAQ\Controller\Frontend\SetupController::update',
        'phpMyFAQ\Controller\Frontend\SitemapController::index',
        'phpMyFAQ\Controller\Frontend\StartpageController::index',
        'phpMyFAQ\Controller\Frontend\TermsController::index',
        'phpMyFAQ\Controller\Frontend\UserController::bookmarks',
        'phpMyFAQ\Controller\Frontend\UserController::register',
        'phpMyFAQ\Controller\Frontend\UserController::requestRemoval',
        'phpMyFAQ\Controller\Frontend\UserController::resetPassword',
        'phpMyFAQ\Controller\Frontend\UserController::ucp',
        'phpMyFAQ\Controller\LlmsController::index',
        'phpMyFAQ\Controller\RobotsController::index',
        'phpMyFAQ\Controller\SitemapController::index',
        'phpMyFAQ\Controller\SitemapController::sitemapGz',
        'phpMyFAQ\Controller\SitemapController::sitemapXmlGz',
    ];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return self::CONTROLLER_METHODS;
    }

    public static function contains(string $controllerMethod): bool
    {
        return in_array($controllerMethod, self::all(), strict: true);
    }
}
