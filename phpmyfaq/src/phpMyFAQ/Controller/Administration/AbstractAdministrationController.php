<?php

/**
 * The abstract Administration controller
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
 * @since     2024-11-22
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use Exception;
use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Administration\AdminMenuBuilder;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Helper\LanguageHelper;
use phpMyFAQ\Kernel;
use phpMyFAQ\Plugin\NonThrowingLogger;
use phpMyFAQ\Plugin\PluginAdminNavigation;
use phpMyFAQ\Plugin\PluginRoutes;
use phpMyFAQ\Service\Gravatar;
use phpMyFAQ\Session\Token;
use phpMyFAQ\System;
use phpMyFAQ\Template\LayoutMode;
use phpMyFAQ\Translation;
use phpMyFAQ\Twig\TwigWrapper;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

abstract class AbstractAdministrationController extends AbstractController
{
    protected AdminLog $adminLog;

    #[\Override]
    protected function initializeFromContainer(): void
    {
        parent::initializeFromContainer();

        $adminLog = $this->container->get(id: 'phpmyfaq.admin.admin-log');
        if (!$adminLog instanceof AdminLog) {
            throw new \LogicException('AdminLog service not found in container.');
        }

        $this->adminLog = $adminLog;
    }

    /**
     * Renders an administration template and marks the response as non-cacheable.
     *
     * Admin pages embed per-session CSRF tokens; a browser-cached copy would replay
     * a stale token and the next form submission would fail with HTTP 401.
     *
     * @param array<array-key, mixed> $context
     * @throws Exception
     */
    #[\Override]
    public function render(string $file, array $context = [], ?Response $response = null): Response
    {
        $response = parent::render($file, $context, $response);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }

    /**
     * Renders the notice shown when an optional feature (e.g. Elasticsearch, LDAP) is switched off,
     * instead of bouncing a logged-in administrator to the login page.
     *
     * @throws Exception
     */
    protected function renderFeatureDisabled(Request $request, string $featureName): Response
    {
        return $this->render('@admin/configuration/feature-disabled.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'featureName' => $featureName,
        ]);
    }

    /**
     * @return array<string, mixed>
     * @throws Exception
     */
    protected function getHeader(Request $request): array
    {
        $adminHelper = $this->container->get(id: 'phpmyfaq.admin.helper');
        if (!$adminHelper instanceof AdminMenuBuilder) {
            throw new \LogicException('AdminMenuBuilder service not found in container.');
        }

        $adminHelper->setUser($this->currentUser);

        $secLevelEntries = $this->getSecondLevelEntries($adminHelper);
        $pageFlags = $this->getPageFlags($request);
        $gravatarImage = $this->getGravatarImage();

        return [
            'metaLanguage' => Translation::get(key: 'metaLanguage'),
            'layoutMode' => 'light',
            ...LayoutMode::fromConfiguration($this->configuration)->toTemplateData(),
            'pageTitle' => $this->configuration->getTitle() . ' - ' . System::getPoweredByPlainString(),
            'baseHref' => $this->configuration->getDefaultUrl() . 'admin/',
            'version' => System::getVersion(),
            'currentYear' => date(format: 'Y'),
            'metaRobots' => $this->configuration->get(item: 'seo.metaTagsAdmin'),
            'templateSetName' => TwigWrapper::getTemplateSetName(),
            'pageDirection' => Translation::get(key: 'direction'),
            'userHasAccessPermission' => $adminHelper->canAccessContent($this->currentUser),
            'msgSessionExpiration' => Translation::get(key: 'ad_session_expiration'),
            'renderedLanguageSelection' => LanguageHelper::renderSelectLanguage(
                $this->configuration->getLanguage()->getLanguage(),
                true,
                [],
                'lang',
            ),
            'userName' => $this->currentUser->getUserData('display_name'),
            'hasGravatarSupport' => $this->configuration->get(item: 'main.enableGravatarSupport'),
            'gravatarImage' => $gravatarImage,
            'msgChangePassword' => Translation::get(key: 'ad_menu_passwd'),
            'csrfTokenLogout' => Token::getInstance($this->session)->getTokenString('admin-logout'),
            'msgLogout' => Translation::get(key: 'admin_mainmenu_logout'),
            'secondLevelEntries' => $secLevelEntries,
            'menuUsers' => Translation::get(key: 'admin_mainmenu_users'),
            'menuContent' => Translation::get(key: 'admin_mainmenu_content'),
            'menuStatistics' => Translation::get(key: 'admin_mainmenu_statistics'),
            'menuImportsExports' => Translation::get(key: 'admin_mainmenu_imports_exports'),
            'menuBackup' => Translation::get(key: 'admin_mainmenu_backup'),
            'menuConfiguration' => Translation::get(key: 'admin_mainmenu_configuration'),
            'menuPlugins' => Translation::get(key: 'msgPlugins'),
            'isSessionTimeoutCounterEnabled' => $this->configuration->get(
                item: 'security.enableAdminSessionTimeoutCounter',
            ),
            'pluginStylesheets' => $this->configuration->getPluginManager()->getAllPluginStylesheets(),
            'pluginScripts' => $this->configuration->getPluginManager()->getAllPluginScripts(),
        ] + $pageFlags;
    }

    /**
     * @return array<string, mixed>
     */
    private function getSecondLevelEntries(AdminMenuBuilder $adminHelper): array
    {
        $secLevelEntries = [];

        $secLevelEntries['user'] = $adminHelper->addMenuEntry(
            'add_user+edit_user+delete_user',
            'ad_menu_user_administration',
            'user',
        );
        if ($this->configuration->get(item: 'security.permLevel') !== 'basic') {
            $secLevelEntries['user'] .= $adminHelper->addMenuEntry(
                'addgroup+editgroup+delgroup',
                'ad_menu_group_administration',
                'group',
            );
        }

        $secLevelEntries['user'] .= $adminHelper->addMenuEntry(
            PermissionType::PASSWORD_CHANGE->value,
            'ad_menu_passwd',
            'password/change',
        );
        $secLevelEntries['user'] .= $adminHelper->addMenuEntry(
            restrictions: PermissionType::USER_EDIT->value,
            caption: 'ad_menu_api_keys',
            route: 'user/api-keys',
        );

        $secLevelEntries['content'] = $adminHelper->addMenuEntry(
            'addcateg+editcateg+delcateg',
            'msgHeaderCategoryOverview',
            'category',
        );
        $secLevelEntries['content'] .= $adminHelper->addMenuEntry(
            PermissionType::FAQ_ADD->value,
            'msgAddFAQ',
            'faq/add',
        );
        $secLevelEntries['content'] .= $adminHelper->addMenuEntry(
            PermissionType::FAQ_EDIT->value,
            'msgHeaderFAQOverview',
            'faqs',
        );
        $secLevelEntries['content'] .= $adminHelper->addMenuEntry(
            PermissionType::FAQ_EDIT->value,
            'stickyRecordsHeader',
            'sticky-faqs',
        );
        $secLevelEntries['content'] .= $adminHelper->addMenuEntry(
            PermissionType::FAQ_EDIT->value,
            'msgOrphanedFAQs',
            'orphaned-faqs',
        );
        $secLevelEntries['content'] .= $adminHelper->addMenuEntry(
            PermissionType::QUESTION_DELETE->value,
            'ad_menu_open',
            'questions',
        );
        $secLevelEntries['content'] .= $adminHelper->addMenuEntry(
            PermissionType::COMMENT_DELETE->value,
            'ad_menu_comments',
            'comments',
        );
        $secLevelEntries['content'] .= $adminHelper->addMenuEntry(
            'addattachment+editattachment+delattachment',
            'msgAttachments',
            'attachments',
        );
        $secLevelEntries['content'] .= $adminHelper->addMenuEntry(PermissionType::FAQ_EDIT->value, 'msgTags', 'tags');
        $secLevelEntries['content'] .= $adminHelper->addMenuEntry(
            'add_faq_template+edit_faq_template+delete_faq_template',
            'msgFaqTemplates',
            'faq-templates',
        );
        $secLevelEntries['content'] .= $adminHelper->addMenuEntry(
            'addglossary+editglossary+delglossary',
            'ad_menu_glossary',
            'glossary',
        );
        $secLevelEntries['content'] .= $adminHelper->addMenuEntry('addpage+editpage+delpage', 'ad_menu_pages', 'pages');

        $secLevelEntries['statistics'] = $adminHelper->addMenuEntry(
            PermissionType::STATISTICS_VIEWLOGS->value,
            'ad_menu_stat',
            'statistics/ratings',
        );
        $secLevelEntries['statistics'] .= $adminHelper->addMenuEntry(
            PermissionType::STATISTICS_ADMINLOG->value,
            'ad_menu_adminlog',
            'statistics/admin-log',
        );
        $secLevelEntries['statistics'] .= $adminHelper->addMenuEntry(
            PermissionType::STATISTICS_VIEWLOGS->value,
            'msgAdminElasticsearchStats',
            'statistics/search',
        );
        $secLevelEntries['statistics'] .= $adminHelper->addMenuEntry(
            PermissionType::STATISTICS_VIEWLOGS->value,
            'msgContentGaps',
            'statistics/content-gaps',
        );
        $secLevelEntries['statistics'] .= $adminHelper->addMenuEntry(
            PermissionType::REPORTS->value,
            'ad_menu_reports',
            'statistics/report',
        );

        $secLevelEntries['imports_exports'] = $adminHelper->addMenuEntry(
            PermissionType::FAQ_ADD->value,
            'msgImportRecords',
            'import',
        );
        $secLevelEntries['imports_exports'] .= $adminHelper->addMenuEntry(
            PermissionType::EXPORT->value,
            'ad_menu_export',
            'export',
        );

        $secLevelEntries['backup'] = $adminHelper->addMenuEntry(
            PermissionType::BACKUP->value,
            'ad_menu_backup',
            'backup',
        );

        $secLevelEntries['config'] = $adminHelper->addMenuEntry(
            PermissionType::CONFIGURATION_EDIT->value,
            'ad_menu_editconfig',
            'configuration',
        );
        $secLevelEntries['config'] .= $adminHelper->addMenuEntry(
            PermissionType::CONFIGURATION_EDIT->value,
            'msgJobs',
            'jobs',
        );
        $secLevelEntries['config'] .= $adminHelper->addMenuEntry('forms_edit', 'msgEditForms', 'forms');
        $secLevelEntries['config'] .= $adminHelper->addMenuEntry(
            'editinstances+addinstances+delinstances',
            'ad_menu_instances',
            'instances',
        );
        $secLevelEntries['config'] .= $adminHelper->addMenuEntry(
            PermissionType::CONFIGURATION_EDIT->value,
            'ad_menu_stopwordsconfig',
            'stopwords',
        );
        // Only the master instance updates the code all instances of a multisite installation share.
        $system = $this->container->get(id: 'phpmyfaq.system');
        if (
            $this->configuration->get(item: 'upgrade.onlineUpdateEnabled')
            && $system instanceof System
            && $system->isMasterInstance()
        ) {
            $secLevelEntries['config'] .= $adminHelper->addMenuEntry(
                PermissionType::CONFIGURATION_EDIT->value,
                'msgAdminHeaderUpdate',
                'update',
            );
        }

        // Any of the plugin rights opens the plugin page; it offers what the user holds the right for.
        $secLevelEntries['config'] .= $adminHelper->addMenuEntry(
            implode('+', [
                PermissionType::PLUGIN_INSTALL->value,
                PermissionType::PLUGIN_ACTIVATE->value,
                PermissionType::PLUGIN_UNINSTALL->value,
                PermissionType::PLUGIN_SETTINGS->value,
            ]),
            'msgPlugins',
            'plugins',
        );
        if ($this->configuration->get(item: 'search.enableElasticsearch')) {
            $secLevelEntries['config'] .= $adminHelper->addMenuEntry(
                PermissionType::CONFIGURATION_EDIT->value,
                'msgAdminHeaderElasticsearch',
                'elasticsearch',
            );
        }

        if ($this->configuration->isLdapActive()) {
            $secLevelEntries['config'] .= $adminHelper->addMenuEntry(
                PermissionType::CONFIGURATION_EDIT->value,
                'msgAdminHeaderLdap',
                'ldap',
            );
        }

        if ($this->configuration->get(item: 'search.enableOpenSearch')) {
            $secLevelEntries['config'] .= $adminHelper->addMenuEntry(
                PermissionType::CONFIGURATION_EDIT->value,
                'msgAdminHeaderOpenSearch',
                'opensearch',
            );
        }

        if ($this->configuration->get(item: 'oauth2.enable')) {
            $secLevelEntries['config'] .= $adminHelper->addMenuEntry(
                restrictions: PermissionType::CONFIGURATION_EDIT->value,
                caption: 'ad_menu_oauth2',
                route: 'oauth2',
            );
        }

        $secLevelEntries['config'] .= $adminHelper->addMenuEntry(
            PermissionType::CONFIGURATION_EDIT->value,
            'ad_system_info',
            'system',
        );

        $secLevelEntries['plugins'] = $this->getPluginMenuEntries($adminHelper);

        return $secLevelEntries;
    }

    /**
     * The menu entries active plugins registered, each shown only to a user who holds its right.
     * The routes come from the Kernel that is handling this request. A broken plugin, an unreadable
     * plugin registry or a missing Kernel leaves the section empty; it never breaks the page.
     */
    private function getPluginMenuEntries(AdminMenuBuilder $adminHelper): string
    {
        try {
            $kernel = $this->container->has(id: 'kernel')
                ? $this->container->get(id: 'kernel', invalidBehavior: ContainerInterface::NULL_ON_INVALID_REFERENCE)
                : null;
            if (!$kernel instanceof Kernel || $this->configuration->getPluginManager()->isLoading()) {
                return '';
            }

            $registrations = PluginRoutes::registrationsOf($this->configuration);
            if ($registrations === []) {
                return '';
            }

            return PluginAdminNavigation::menu(
                $registrations,
                $kernel->getRoutes(),
                new NonThrowingLogger($this->configuration->getLogger()),
                $adminHelper,
            );
        } catch (\Throwable $throwable) {
            error_log('phpMyFAQ: the plugin entries of the admin menu were not built: ' . $throwable->getMessage());

            return '';
        }
    }

    /**
     * @return array<string, bool>
     */
    private function getPageFlags(Request $request): array
    {
        $userPage = false;
        $contentPage = false;
        $statisticsPage = false;
        $exportsPage = false;
        $backupPage = false;
        $configurationPage = false;

        switch ($request->attributes->get('_route')) {
            case 'admin.user.api-keys':
            case 'admin.group':
            case 'admin.group.add':
            case 'admin.group.create':
            case 'admin.password.change':
            case 'admin.password.update':
            case 'admin.user':
            case 'admin.user.list':
            case 'admin.user.edit':
                $userPage = true;
                break;
            case 'admin.attachments':
            case 'admin.category':
            case 'admin.category.add':
            case 'admin.category.add.child':
            case 'admin.category.create':
            case 'admin.category.edit':
            case 'admin.category.hierarchy':
            case 'admin.category.translate':
            case 'admin.category.update':
            case 'admin.content.orphaned-faqs':
            case 'admin.content.sticky-faqs':
            case 'admin.comments':
            case 'admin.faq.add':
            case 'admin.faq.answer':
            case 'admin.faq.copy':
            case 'admin.faq.edit':
            case 'admin.faq.translate':
            case 'admin.faqs':
            case 'admin.faq-templates':
            case 'admin.faq-template.add':
            case 'admin.faq-template.edit':
            case 'admin.glossary':
            case 'admin.pages':
            case 'admin.page.add':
            case 'admin.page.edit':
            case 'admin.page.translate':
            case 'admin.questions':
            case 'admin.tags':
                $contentPage = true;
                break;
            case 'admin.statistics.admin-log':
            case 'admin.statistics.ratings':
            case 'admin.statistics.report':
            case 'admin.statistics.search':
            case 'admin.statistics.content-gaps':
                $statisticsPage = true;
                break;
            case 'admin.export':
            case 'admin.import':
                $exportsPage = true;
                break;
            case 'admin.backup':
            case 'admin.backup.export':
            case 'admin.backup.download':
            case 'admin.backup.restore':
                $backupPage = true;
                break;
            case 'admin.configuration':
            case 'admin.jobs':
            case 'admin.elasticsearch':
            case 'admin.ldap':
            case 'admin.oauth2':
            case 'admin.opensearch':
            case 'admin.forms':
            case 'admin.instance.edit':
            case 'admin.instance.update':
            case 'admin.instances':
            case 'admin.stopwords':
            case 'admin.system':
            case 'admin.configuration.plugins':
            case 'admin.configuration.plugins.settings':
            case 'admin.update':
                $configurationPage = true;
                break;
        }

        return [
            'userPage' => $userPage,
            'contentPage' => $contentPage,
            'statisticsPage' => $statisticsPage,
            'exportsPage' => $exportsPage,
            'backupPage' => $backupPage,
            'configurationPage' => $configurationPage,
            'pluginPage' => str_starts_with((string) $request->attributes->get('_route'), 'plugin.'),
        ];
    }

    private function getGravatarImage(): string
    {
        if ($this->currentUser->isLoggedIn() && (bool) $this->configuration->get(item: 'main.enableGravatarSupport')) {
            $email = $this->currentUser->getUserData('email');
            $gravatar = new Gravatar();
            return $gravatar->getImage(is_string($email) ? $email : '', [
                'size' => '24',
                'class' => 'img-profile rounded-circle',
            ]);
        }

        return '';
    }

    /**
     * @throws ForbiddenException
     * @throws \Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException
     */
    protected function userHasPermission(PermissionType $permissionType): void
    {
        // Administration pages require authentication first: a logged-out user
        // must be redirected to the login page (UnauthorizedHttpException),
        // whereas ForbiddenException (403) is reserved for authenticated users
        // who lack the required permission.
        $this->userIsAuthenticated();
        parent::userHasPermission($permissionType);
    }

    /**
     * @return array<string, string|bool>
     */
    protected function getFooter(): array
    {
        return [
            'msgModalSessionWarning' => sprintf(
                Translation::getString('ad_session_expiring'),
                PMF_AUTH_TIMEOUT_WARNING,
            ),
            'msgPoweredBy' => System::getPoweredByPlainString(),
            'documentationUrl' => System::getDocumentationUrl(),
            'phpMyFaqUrl' => System::PHPMYFAQ_URL,
            'isUserLoggedIn' => $this->currentUser->isLoggedIn(),
            'currentLanguage' => $this->configuration->getLanguage()->getLanguage(),
            'currentYear' => date(format: 'Y'),
        ];
    }
}
