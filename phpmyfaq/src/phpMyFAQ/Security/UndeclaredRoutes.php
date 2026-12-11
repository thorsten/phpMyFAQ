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
        'phpMyFAQ\Controller\Administration\ImportController::index',
        'phpMyFAQ\Controller\Administration\InstanceController::edit',
        'phpMyFAQ\Controller\Administration\InstanceController::index',
        'phpMyFAQ\Controller\Administration\InstanceController::update',
        'phpMyFAQ\Controller\Administration\JobsController::index',
        'phpMyFAQ\Controller\Administration\LdapController::index',
        'phpMyFAQ\Controller\Administration\NewsController::add',
        'phpMyFAQ\Controller\Administration\NewsController::edit',
        'phpMyFAQ\Controller\Administration\NewsController::index',
        'phpMyFAQ\Controller\Administration\OAuth2Controller::index',
        'phpMyFAQ\Controller\Administration\OpenQuestionsController::history',
        'phpMyFAQ\Controller\Administration\OpenQuestionsController::index',
        'phpMyFAQ\Controller\Administration\OpenSearchController::index',
        'phpMyFAQ\Controller\Administration\OrphanedFaqsController::index',
        'phpMyFAQ\Controller\Administration\PageController::add',
        'phpMyFAQ\Controller\Administration\PageController::edit',
        'phpMyFAQ\Controller\Administration\PageController::index',
        'phpMyFAQ\Controller\Administration\PageController::translate',
        'phpMyFAQ\Controller\Administration\PasswordChangeController::index',
        'phpMyFAQ\Controller\Administration\PasswordChangeController::update',
        'phpMyFAQ\Controller\Administration\PluginController::index',
        'phpMyFAQ\Controller\Administration\RatingController::index',
        'phpMyFAQ\Controller\Administration\ReportController::index',
        'phpMyFAQ\Controller\Administration\SessionKeepAliveController::index',
        'phpMyFAQ\Controller\Administration\StatisticsSearchController::index',
        'phpMyFAQ\Controller\Administration\StickyFaqsController::index',
        'phpMyFAQ\Controller\Administration\StopWordsController::index',
        'phpMyFAQ\Controller\Administration\SystemInformationController::index',
        'phpMyFAQ\Controller\Administration\TagController::index',
        'phpMyFAQ\Controller\Administration\UpdateController::index',
        'phpMyFAQ\Controller\Administration\UserController::edit',
        'phpMyFAQ\Controller\Administration\UserController::index',
        'phpMyFAQ\Controller\Administration\UserController::list',
        'phpMyFAQ\Controller\Api\AttachmentController::list',
        'phpMyFAQ\Controller\Api\BackupController::download',
        'phpMyFAQ\Controller\Api\CategoryController::create',
        'phpMyFAQ\Controller\Api\CategoryController::list',
        'phpMyFAQ\Controller\Api\CommentController::list',
        'phpMyFAQ\Controller\Api\ContentGapController::ratings',
        'phpMyFAQ\Controller\Api\ContentGapController::searches',
        'phpMyFAQ\Controller\Api\CronController::run',
        'phpMyFAQ\Controller\Api\FaqController::create',
        'phpMyFAQ\Controller\Api\FaqController::getByCategoryId',
        'phpMyFAQ\Controller\Api\FaqController::getById',
        'phpMyFAQ\Controller\Api\FaqController::getByTagId',
        'phpMyFAQ\Controller\Api\FaqController::getLatest',
        'phpMyFAQ\Controller\Api\FaqController::getPopular',
        'phpMyFAQ\Controller\Api\FaqController::getSticky',
        'phpMyFAQ\Controller\Api\FaqController::getTrending',
        'phpMyFAQ\Controller\Api\FaqController::list',
        'phpMyFAQ\Controller\Api\FaqController::update',
        'phpMyFAQ\Controller\Api\GlossaryController::list',
        'phpMyFAQ\Controller\Api\GroupController::list',
        'phpMyFAQ\Controller\Api\HealthController::index',
        'phpMyFAQ\Controller\Api\LanguageController::index',
        'phpMyFAQ\Controller\Api\LoginController::login',
        'phpMyFAQ\Controller\Api\MetaController::index',
        'phpMyFAQ\Controller\Api\NewsController::list',
        'phpMyFAQ\Controller\Api\OAuth2Controller::authorize',
        'phpMyFAQ\Controller\Api\OAuth2Controller::token',
        'phpMyFAQ\Controller\Api\OpenQuestionController::list',
        'phpMyFAQ\Controller\Api\PdfController::getById',
        'phpMyFAQ\Controller\Api\QuestionController::create',
        'phpMyFAQ\Controller\Api\RegistrationController::create',
        'phpMyFAQ\Controller\Api\SearchController::popular',
        'phpMyFAQ\Controller\Api\SearchController::search',
        'phpMyFAQ\Controller\Api\TagController::list',
        'phpMyFAQ\Controller\Api\TitleController::index',
        'phpMyFAQ\Controller\Api\VersionController::index',
        'phpMyFAQ\Controller\Frontend\AccessibilityController::index',
        'phpMyFAQ\Controller\Frontend\Api\AutoCompleteController::search',
        'phpMyFAQ\Controller\Frontend\Api\BookmarkController::create',
        'phpMyFAQ\Controller\Frontend\Api\BookmarkController::delete',
        'phpMyFAQ\Controller\Frontend\Api\BookmarkController::deleteAll',
        'phpMyFAQ\Controller\Frontend\Api\CaptchaController::renderImage',
        'phpMyFAQ\Controller\Frontend\Api\ChatController::getConversations',
        'phpMyFAQ\Controller\Frontend\Api\ChatController::getMessages',
        'phpMyFAQ\Controller\Frontend\Api\ChatController::getUnreadCount',
        'phpMyFAQ\Controller\Frontend\Api\ChatController::markAsRead',
        'phpMyFAQ\Controller\Frontend\Api\ChatController::searchUsers',
        'phpMyFAQ\Controller\Frontend\Api\ChatController::send',
        'phpMyFAQ\Controller\Frontend\Api\ChatSseController::stream',
        'phpMyFAQ\Controller\Frontend\Api\CommentController::create',
        'phpMyFAQ\Controller\Frontend\Api\ContactController::create',
        'phpMyFAQ\Controller\Frontend\Api\FaqController::create',
        'phpMyFAQ\Controller\Frontend\Api\PopularSearchesController::popular',
        'phpMyFAQ\Controller\Frontend\Api\PushController::getVapidPublicKey',
        'phpMyFAQ\Controller\Frontend\Api\PushController::status',
        'phpMyFAQ\Controller\Frontend\Api\PushController::subscribe',
        'phpMyFAQ\Controller\Frontend\Api\PushController::unsubscribe',
        'phpMyFAQ\Controller\Frontend\Api\QuestionController::create',
        'phpMyFAQ\Controller\Frontend\Api\RegistrationController::create',
        'phpMyFAQ\Controller\Frontend\Api\SetupController::backup',
        'phpMyFAQ\Controller\Frontend\Api\SetupController::check',
        'phpMyFAQ\Controller\Frontend\Api\SetupController::updateDatabase',
        'phpMyFAQ\Controller\Frontend\Api\TranslationController::translations',
        'phpMyFAQ\Controller\Frontend\Api\UnauthorizedUserController::requestReset',
        'phpMyFAQ\Controller\Frontend\Api\UnauthorizedUserController::reset',
        'phpMyFAQ\Controller\Frontend\Api\UserController::exportUserData',
        'phpMyFAQ\Controller\Frontend\Api\UserController::removeTwofactorConfig',
        'phpMyFAQ\Controller\Frontend\Api\UserController::requestUserRemoval',
        'phpMyFAQ\Controller\Frontend\Api\UserController::updateData',
        'phpMyFAQ\Controller\Frontend\Api\VotingController::create',
        'phpMyFAQ\Controller\Frontend\Api\VotingController::feedback',
        'phpMyFAQ\Controller\Frontend\Api\WebAuthnController::login',
        'phpMyFAQ\Controller\Frontend\Api\WebAuthnController::prepare',
        'phpMyFAQ\Controller\Frontend\Api\WebAuthnController::prepareLogin',
        'phpMyFAQ\Controller\Frontend\Api\WebAuthnController::register',
        'phpMyFAQ\Controller\Frontend\Api\WebAuthnController::revoke',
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
