<?php

/**
 * phpMyFAQ service container configuration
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
 * @since     2024-10-07
 */

declare(strict_types=1);

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Administration\AdminMenuBuilder;
use phpMyFAQ\Administration\Backup;
use phpMyFAQ\Administration\Category;
use phpMyFAQ\Administration\Changelog;
use phpMyFAQ\Administration\Faq as AdminFaq;
use phpMyFAQ\Administration\RatingStatistics;
use phpMyFAQ\Administration\RecentUsers;
use phpMyFAQ\Administration\RemoteApiClient;
use phpMyFAQ\Administration\Session as AdminSession;
use phpMyFAQ\Api\MetaService;
use phpMyFAQ\Api\OAuthDiscoveryService;
use phpMyFAQ\Attachment\AttachmentCollection;
use phpMyFAQ\Auth as LegacyAuth;
use phpMyFAQ\Auth\ApiKeyAuthenticator;
use phpMyFAQ\Auth\AuthChain;
use phpMyFAQ\Auth\Keycloak\KeycloakProviderConfigFactory;
use phpMyFAQ\Auth\OAuth2\AuthorizationServer as OAuth2AuthorizationServer;
use phpMyFAQ\Auth\OAuth2\Repository\AccessTokenRepository;
use phpMyFAQ\Auth\OAuth2\Repository\AuthCodeRepository;
use phpMyFAQ\Auth\OAuth2\Repository\ClientRepository;
use phpMyFAQ\Auth\OAuth2\Repository\RefreshTokenRepository;
use phpMyFAQ\Auth\OAuth2\Repository\ScopeRepository;
use phpMyFAQ\Auth\OAuth2\Repository\UserRepository;
use phpMyFAQ\Auth\OAuth2\ResourceServer as OAuth2ResourceServer;
use phpMyFAQ\Auth\Oidc\GenericOidcProviderConfigFactory;
use phpMyFAQ\Auth\Oidc\OidcClient;
use phpMyFAQ\Auth\Oidc\OidcDiscoveryService;
use phpMyFAQ\Auth\Oidc\OidcIdTokenValidator;
use phpMyFAQ\Auth\Oidc\OidcPkceGenerator;
use phpMyFAQ\Auth\Oidc\OidcProviderConfig;
use phpMyFAQ\Auth\Oidc\OidcSession;
use phpMyFAQ\Bookmark;
use phpMyFAQ\Cache\CacheFactory;
use phpMyFAQ\Captcha\Captcha;
use phpMyFAQ\Captcha\Helper\CaptchaHelper;
use phpMyFAQ\Backup\BackupService;
use phpMyFAQ\Backup\DatabaseDumper;
use phpMyFAQ\Backup\DatabaseFamily;
use phpMyFAQ\Backup\DatabaseRestorer;
use phpMyFAQ\Backup\FilesArchiver;
use phpMyFAQ\Backup\ManifestSigner;
use phpMyFAQ\Backup\SigningKey;
use phpMyFAQ\Backup\StorageBackupStorage;
use phpMyFAQ\Backup\TableKeys;
use phpMyFAQ\Category\Image;
use phpMyFAQ\Category\Order;
use phpMyFAQ\Category\Permission;
use phpMyFAQ\Chat;
use phpMyFAQ\Command\CreateHashesCommand;
use phpMyFAQ\Command\SeedTestDataCommand;
use phpMyFAQ\Comment\CommentsRepository;
use phpMyFAQ\Comments;
use phpMyFAQ\Configuration;
use phpMyFAQ\ContentGap\ContentGapRepository;
use phpMyFAQ\ContentGap\ContentGapService;
use phpMyFAQ\Controller\Administration\Api\CategoryController as AdminApiCategoryController;
use phpMyFAQ\Controller\Administration\Api\CommentController as AdminApiCommentController;
use phpMyFAQ\Controller\Administration\Api\ConfigurationController as AdminApiConfigurationController;
use phpMyFAQ\Controller\Administration\Api\ConfigurationTabController as AdminApiConfigurationTabController;
use phpMyFAQ\Controller\Administration\Api\DashboardController as AdminApiDashboardController;
use phpMyFAQ\Controller\Administration\Api\ElasticsearchController as AdminApiElasticsearchController;
use phpMyFAQ\Controller\Administration\Api\ExportController as AdminApiExportController;
use phpMyFAQ\Controller\Administration\Api\FaqController as AdminApiFaqController;
use phpMyFAQ\Controller\Administration\Api\FaqTemplateController as AdminApiFaqTemplateController;
use phpMyFAQ\Controller\Administration\Api\GlossaryController as AdminApiGlossaryController;
use phpMyFAQ\Controller\Administration\Api\InstanceController as AdminApiInstanceController;
use phpMyFAQ\Controller\Administration\Api\JobsController as AdminApiJobsController;
use phpMyFAQ\Controller\Administration\Api\LdapController as AdminApiLdapController;
use phpMyFAQ\Controller\Administration\Api\OpenSearchController as AdminApiOpenSearchController;
use phpMyFAQ\Controller\Administration\Api\PageController as AdminApiPageController;
use phpMyFAQ\Controller\Administration\Api\PluginController as AdminApiPluginController;
use phpMyFAQ\Controller\Administration\Api\QuestionController as AdminApiQuestionController;
use phpMyFAQ\Controller\Administration\Api\ContentGapController as AdminApiContentGapController;
use phpMyFAQ\Controller\Administration\Api\StatisticsController as AdminApiStatisticsController;
use phpMyFAQ\Controller\Administration\Api\TagController as AdminApiTagController;
use phpMyFAQ\Controller\Administration\Api\TranslationController as AdminApiTranslationController;
use phpMyFAQ\Controller\Administration\Api\UpdateController as AdminApiUpdateController;
use phpMyFAQ\Controller\Administration\Api\UserController as AdminApiUserController;
use phpMyFAQ\Controller\Administration\AttachmentsController as AdminAttachmentsController;
use phpMyFAQ\Controller\Administration\AuthenticationController as AdminAuthenticationController;
use phpMyFAQ\Controller\Administration\BackupController as AdminBackupController;
use phpMyFAQ\Controller\Administration\JobsController as AdminJobsController;
use phpMyFAQ\Controller\Administration\CategoryController as AdminCategoryController;
use phpMyFAQ\Controller\Administration\CommentsController as AdminCommentsController;
use phpMyFAQ\Controller\Administration\DashboardController as AdminDashboardController;
use phpMyFAQ\Controller\Administration\ExportController as AdminExportController;
use phpMyFAQ\Controller\Administration\FaqController as AdminFaqController;
use phpMyFAQ\Controller\Administration\FaqTemplateController as AdminFaqTemplateController;
use phpMyFAQ\Controller\Administration\FormsController as AdminFormsController;
use phpMyFAQ\Controller\Administration\GlossaryController as AdminGlossaryController;
use phpMyFAQ\Controller\Administration\GroupController as AdminGroupController;
use phpMyFAQ\Controller\Administration\InstanceController as AdminInstanceController;
use phpMyFAQ\Controller\Administration\OpenQuestionsController as AdminOpenQuestionsController;
use phpMyFAQ\Controller\Administration\OrphanedFaqsController as AdminOrphanedFaqsController;
use phpMyFAQ\Controller\Administration\PageController as AdminPageController;
use phpMyFAQ\Controller\Administration\PasswordChangeController as AdminPasswordChangeController;
use phpMyFAQ\Controller\Administration\PluginController as AdminPluginController;
use phpMyFAQ\Controller\Administration\RatingController as AdminRatingController;
use phpMyFAQ\Controller\Administration\ContentGapsController as AdminContentGapsController;
use phpMyFAQ\Controller\Administration\StatisticsSearchController as AdminStatisticsSearchController;
use phpMyFAQ\Controller\Administration\StickyFaqsController as AdminStickyFaqsController;
use phpMyFAQ\Controller\Administration\SystemInformationController as AdminSystemInformationController;
use phpMyFAQ\Controller\Administration\TagController as AdminTagController;
use phpMyFAQ\Controller\Administration\UpdateController as AdminUpdateController;
use phpMyFAQ\Controller\Administration\UserController as AdminUserController;
use phpMyFAQ\Controller\Api\CategoryController as ApiCategoryController;
use phpMyFAQ\Controller\Api\CommentController as ApiCommentController;
use phpMyFAQ\Controller\Api\ContentGapController as ApiContentGapController;
use phpMyFAQ\Controller\Api\CronController as ApiCronController;
use phpMyFAQ\Controller\Api\FaqController as ApiFaqController;
use phpMyFAQ\Controller\Api\GlossaryController as ApiGlossaryController;
use phpMyFAQ\Controller\Api\MetaController as ApiMetaController;
use phpMyFAQ\Controller\Api\OAuth2Controller;
use phpMyFAQ\Controller\Api\OpenQuestionController as ApiOpenQuestionController;
use phpMyFAQ\Controller\Api\QuestionController as ApiQuestionController;
use phpMyFAQ\Controller\Api\SearchController as ApiSearchController;
use phpMyFAQ\Controller\Api\TagController as ApiTagController;
use phpMyFAQ\Controller\Frontend\Api\AutoCompleteController as FrontendApiAutoCompleteController;
use phpMyFAQ\Controller\Frontend\Api\WidgetController as FrontendApiWidgetController;
use phpMyFAQ\Controller\Frontend\Api\CaptchaController as FrontendApiCaptchaController;
use phpMyFAQ\Controller\Frontend\Api\CommentController as FrontendApiCommentController;
use phpMyFAQ\Controller\Frontend\Api\ContactController as FrontendApiContactController;
use phpMyFAQ\Controller\Frontend\Api\FaqController as FrontendApiFaqController;
use phpMyFAQ\Controller\Frontend\Api\PopularSearchesController as FrontendApiPopularSearchesController;
use phpMyFAQ\Controller\Frontend\Api\PushController as FrontendApiPushController;
use phpMyFAQ\Controller\Frontend\Api\QuestionController as FrontendApiQuestionController;
use phpMyFAQ\Controller\Frontend\Api\UnauthorizedUserController as FrontendApiUnauthorizedUserController;
use phpMyFAQ\Controller\Frontend\Api\UserController as FrontendApiUserController;
use phpMyFAQ\Controller\Frontend\Api\VotingController as FrontendApiVotingController;
use phpMyFAQ\Controller\Frontend\AttachmentController;
use phpMyFAQ\Controller\Frontend\PluginAssetController as FrontendPluginAssetController;
use phpMyFAQ\Controller\Frontend\AuthenticationController as FrontendAuthenticationController;
use phpMyFAQ\Controller\Frontend\AzureAuthenticationController as FrontendAzureAuthenticationController;
use phpMyFAQ\Controller\Frontend\CategoryController as FrontendCategoryController;
use phpMyFAQ\Controller\Frontend\ChatController as FrontendChatController;
use phpMyFAQ\Controller\Frontend\ContactController as FrontendContactController;
use phpMyFAQ\Controller\Frontend\CustomPageController as FrontendCustomPageController;
use phpMyFAQ\Controller\Frontend\FaqController as FrontendFaqController;
use phpMyFAQ\Controller\Frontend\GlossaryController as FrontendGlossaryController;
use phpMyFAQ\Controller\Frontend\KeycloakAuthenticationController as FrontendKeycloakAuthenticationController;
use phpMyFAQ\Controller\Frontend\NewsArchiveController as FrontendNewsArchiveController;
use phpMyFAQ\Controller\Frontend\NewsRedirectController as FrontendNewsRedirectController;
use phpMyFAQ\Controller\Frontend\OAuthDiscoveryController as FrontendOAuthDiscoveryController;
use phpMyFAQ\Controller\Frontend\OidcAuthenticationController as FrontendOidcAuthenticationController;
use phpMyFAQ\Controller\Frontend\OverviewController as FrontendOverviewController;
use phpMyFAQ\Controller\Frontend\PageNotFoundController;
use phpMyFAQ\Controller\Frontend\PdfController;
use phpMyFAQ\Controller\Frontend\QuestionsController as FrontendQuestionsController;
use phpMyFAQ\Controller\Frontend\SearchController as FrontendSearchController;
use phpMyFAQ\Controller\Frontend\SitemapController as FrontendSitemapController;
use phpMyFAQ\Controller\Frontend\StartpageController;
use phpMyFAQ\Controller\Frontend\UserController as FrontendUserController;
use phpMyFAQ\Controller\SitemapController as RootSitemapController;
use phpMyFAQ\CustomPage;
use phpMyFAQ\CustomPage\CustomPageRepository;
use phpMyFAQ\CustomPage\NewsList;
use phpMyFAQ\Database\DatabaseHelper;
use phpMyFAQ\Date;
use phpMyFAQ\Event\DomainEventDispatcher;
use phpMyFAQ\EventListener\InRequestRunnerListener;
use phpMyFAQ\EventListener\VisitCounterListener;
use phpMyFAQ\Faq;
use phpMyFAQ\Faq\MetaData;
use phpMyFAQ\Faq\Statistics;
use phpMyFAQ\FaqTemplate\FaqTemplateRepository;
use phpMyFAQ\Forms;
use phpMyFAQ\Glossary;
use phpMyFAQ\Helper\CategoryHelper;
use phpMyFAQ\Helper\FaqHelper;
use phpMyFAQ\Helper\QuestionHelper;
use phpMyFAQ\Helper\SearchHelper;
use phpMyFAQ\Helper\UserHelper;
use phpMyFAQ\Http\RateLimiter;
use phpMyFAQ\Instance;
use phpMyFAQ\Instance\Search\Elasticsearch;
use phpMyFAQ\Instance\Search\OpenSearch;
use phpMyFAQ\Language;
use phpMyFAQ\Language\Plurals;
use phpMyFAQ\Ldap;
use phpMyFAQ\Mail;
use phpMyFAQ\Notification;
use phpMyFAQ\Plugin\AdminLoggedPluginLifecycle;
use phpMyFAQ\Plugin\PluginCatalogue;
use phpMyFAQ\Plugin\PluginDiscovery;
use phpMyFAQ\Plugin\PluginIntegrity;
use phpMyFAQ\Plugin\PluginLifecycleManager;
use phpMyFAQ\Plugin\PluginManager;
use phpMyFAQ\Plugin\PluginRepository;
use phpMyFAQ\Plugin\PluginRootPath;
use phpMyFAQ\Plugin\PluginServices;
use phpMyFAQ\Plugin\PluginSettings;
use phpMyFAQ\Push\PushSubscriptionRepository;
use phpMyFAQ\Push\WebPushService;
use phpMyFAQ\Question;
use phpMyFAQ\Question\QuestionHistoryRepository;
use phpMyFAQ\Queue\DatabaseMessageBus;
use phpMyFAQ\Queue\Handler\BackupHandler;
use phpMyFAQ\Queue\Handler\DomainEventHandler;
use phpMyFAQ\Queue\Handler\ExportHandler;
use phpMyFAQ\Queue\Handler\IndexFaqHandler;
use phpMyFAQ\Queue\Handler\SendMailHandler;
use phpMyFAQ\Queue\JobDriver;
use phpMyFAQ\Queue\Message\BackupMessage;
use phpMyFAQ\Queue\Message\DomainEventMessage;
use phpMyFAQ\Queue\Message\ExportMessage;
use phpMyFAQ\Queue\Message\IndexFaqMessage;
use phpMyFAQ\Queue\Message\SendMailMessage;
use phpMyFAQ\Queue\MessageBusFactory;
use phpMyFAQ\Queue\QueueStatus;
use phpMyFAQ\Queue\Runner\PostResponseCapability;
use phpMyFAQ\Queue\Runner\QueueRunner;
use phpMyFAQ\Queue\Runner\RunLock;
use phpMyFAQ\Queue\Runner\RunState;
use phpMyFAQ\Queue\Runner\RunThrottle;
use phpMyFAQ\Queue\Runner\SymfonyRunLock;
use phpMyFAQ\Queue\Runner\WebCronToken;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Queue\Worker;
use phpMyFAQ\Queue\WorkerFactory;
use phpMyFAQ\Rating;
use phpMyFAQ\Scheduler\Task\BackupTask;
use phpMyFAQ\Scheduler\Task\ContentGapCleanupTask;
use phpMyFAQ\Scheduler\Task\FailedJobCleanupTask;
use phpMyFAQ\Scheduler\Task\SearchOptimizationTask;
use phpMyFAQ\Scheduler\Task\StatisticsAggregationTask;
use phpMyFAQ\Scheduler\TaskRegistry;
use phpMyFAQ\Scheduler\TaskRunRepository;
use phpMyFAQ\Scheduler\TaskScheduler;
use phpMyFAQ\Search;
use phpMyFAQ\Seo;
use phpMyFAQ\Seo\SeoRepository;
use phpMyFAQ\Seo\SitemapXmlService;
use phpMyFAQ\Service\Gravatar;
use phpMyFAQ\Service\McpServer\FaqSearchTool;
use phpMyFAQ\Service\McpServer\McpSdkRuntime;
use phpMyFAQ\Service\McpServer\McpServerRuntimeInterface;
use phpMyFAQ\Service\McpServer\PhpMyFaqMcpServer;
use phpMyFAQ\Session\RecoveringSessionStorage;
use phpMyFAQ\Session\SessionWrapper;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Setup\EnvironmentConfigurator;
use phpMyFAQ\Setup\Update;
use phpMyFAQ\Setup\Upgrade;
use phpMyFAQ\Sitemap;
use phpMyFAQ\StopWords;
use phpMyFAQ\Storage\StorageFactory;
use phpMyFAQ\Storage\StorageInterface;
use phpMyFAQ\System;
use phpMyFAQ\Tags;
use phpMyFAQ\Template\ThemeManager;
use phpMyFAQ\Tenant\TenantContext;
use phpMyFAQ\Tenant\TenantContextResolver;
use phpMyFAQ\Tenant\TenantEventDispatcher;
use phpMyFAQ\Translation\ContentTranslationService;
use phpMyFAQ\Translation\TranslationProviderFactory;
use phpMyFAQ\Translation\TranslationProviderInterface;
use phpMyFAQ\User;
use phpMyFAQ\User\CurrentUser;
use phpMyFAQ\User\TwoFactor;
use phpMyFAQ\Visits;
use phpMyFAQ\Visits\DailyVisits;
use phpMyFAQ\Visits\DailyVisitsRepository;
use phpMyFAQ\Widget\WidgetContent;
use phpMyFAQ\Widget\WidgetFaqRepository;
use Psr\Cache\CacheItemPoolInterface;
use Monolog\Logger;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

return static function (ContainerConfigurator $container): void {
    // Parameters
    $container->parameters()->set('phpmyfaq.backup_directory', PMF_CONTENT_DIR . '/core/data/backups');

    // Services builder
    $services = $container->services();

    // Apply defaults to reduce args boilerplate
    $services->defaults()->autowire()->autoconfigure();

    // ========== Core Symfony framework services ==========
    $services->set('filesystem', Filesystem::class);
    $services->set('phpmyfaq.event_dispatcher', EventDispatcher::class);
    $services->alias(EventDispatcherInterface::class, 'phpmyfaq.event_dispatcher');
    // Owned by the Configuration, which exists before and without a container (installer, CLI,
    // tests); this is the instance Configuration::getDomainEventDispatcher() returns. Public: the
    // queue worker fetches it from a compiled container.
    $services
        ->set('phpmyfaq.event.domain-event-dispatcher', DomainEventDispatcher::class)
        ->public()
        ->factory([service('phpmyfaq.configuration'), 'getDomainEventDispatcher']);
    $services->set('phpmyfaq.session.storage', RecoveringSessionStorage::class);
    $services->set('session', Session::class)->args([service('phpmyfaq.session.storage')]);
    $services->alias(SessionInterface::class, 'session');

    // ========== phpMyFAQ services ==========
    $services->set('phpmyfaq.admin.api', RemoteApiClient::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.system'),
    ]);

    $services->set('phpmyfaq.api.meta', MetaService::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.api.oauth-discovery'),
    ]);

    $services->set('phpmyfaq.api.oauth-discovery', OAuthDiscoveryService::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.admin.admin-log', AdminLog::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.admin.backup', Backup::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.database.helper'),
    ]);

    $services->set('phpmyfaq.admin.category', Category::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.admin.changelog', Changelog::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.admin.helper', AdminMenuBuilder::class);

    $services->set('phpmyfaq.admin.faq', AdminFaq::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.admin.recent-users', RecentUsers::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.admin.rating-statistics', RatingStatistics::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.admin.session', AdminSession::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.attachment-collection', AttachmentCollection::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.auth', LegacyAuth::class)->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.auth.api-key-authenticator', ApiKeyAuthenticator::class)->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.auth.oidc.client', OidcClient::class)->args([
        service('phpmyfaq.http-client'),
    ]);
    $services->set('phpmyfaq.auth.oidc.discovery-service', OidcDiscoveryService::class)->args([
        service('phpmyfaq.http-client'),
    ]);
    $services->set('phpmyfaq.auth.oidc.id-token-validator', OidcIdTokenValidator::class)->args([
        service('phpmyfaq.http-client'),
    ]);
    $services->set('phpmyfaq.auth.oidc.pkce-generator', OidcPkceGenerator::class);
    $services->set('phpmyfaq.auth.oidc.session.keycloak', OidcSession::class)->args([
        service('session'),
        'keycloak',
    ]);
    $services->set('phpmyfaq.auth.oidc.session.generic', OidcSession::class)->args([
        service('session'),
        'oidc',
    ]);
    $services->set('phpmyfaq.auth.keycloak.provider-config-factory', KeycloakProviderConfigFactory::class)->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.auth.keycloak.provider-config', OidcProviderConfig::class)->factory([
        service('phpmyfaq.auth.keycloak.provider-config-factory'),
        'create',
    ]);
    $services->set(
        'phpmyfaq.auth.oidc.generic.provider-config-factory',
        GenericOidcProviderConfigFactory::class,
    )->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.auth.chain', AuthChain::class)->args([
        service('phpmyfaq.user.current_user'),
        service('phpmyfaq.auth.api-key-authenticator'),
    ])->call('setOAuth2Authenticator', [[service('phpmyfaq.auth.oauth2.resource-server'), 'authenticate']]);
    $services->set('phpmyfaq.auth.oauth2.authorization-server', OAuth2AuthorizationServer::class)->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.auth.oauth2.resource-server', OAuth2ResourceServer::class)->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.auth.oauth2.repository.client', ClientRepository::class)->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.auth.oauth2.repository.scope', ScopeRepository::class)->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.auth.oauth2.repository.access-token', AccessTokenRepository::class)->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.auth.oauth2.repository.refresh-token', RefreshTokenRepository::class)->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.auth.oauth2.repository.auth-code', AuthCodeRepository::class)->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.auth.oauth2.repository.user', UserRepository::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.backup', Backup::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.database.helper'),
    ]);

    $services->set('phpmyfaq.bookmark', Bookmark::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.user.current_user'),
    ]);

    $services
        ->set('phpmyfaq.captcha', Captcha::class)
        ->factory([Captcha::class, 'getInstance'])
        ->args([
            service('phpmyfaq.configuration'),
        ]);

    $services
        ->set('phpmyfaq.captcha.helper.captcha_helper', CaptchaHelper::class)
        ->factory([CaptchaHelper::class, 'getInstance'])
        ->args([
            service('phpmyfaq.configuration'),
        ]);

    $services->set('phpmyfaq.category.image', Image::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.chat', Chat::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.category.order', Order::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.category.permission', Permission::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.category', \phpMyFAQ\Category::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.comment.comments-repository', CommentsRepository::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.comments', Comments::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.comment.comments-repository'),
    ]);

    $services->set('phpmyfaq.storage.factory', StorageFactory::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.tenant.context'),
    ]);
    $services->set('phpmyfaq.storage', StorageInterface::class)->factory([
        service('phpmyfaq.storage.factory'),
        'create',
    ]);
    $services->set('phpmyfaq.storage.backups', StorageInterface::class)->factory([
        service('phpmyfaq.storage.factory'),
        'createForBackups',
    ]);

    $services->set('phpmyfaq.backup.storage', StorageBackupStorage::class)->args([
        service('phpmyfaq.storage.backups'),
    ]);
    $services->set('phpmyfaq.backup.signing-key', SigningKey::class)->args([PMF_CONFIG_DIR . '/backup.key']);
    $services->set('phpmyfaq.backup.signer', ManifestSigner::class)->args([
        service('phpmyfaq.backup.signing-key'),
    ]);
    $services->set('phpmyfaq.backup.table-keys', TableKeys::class)->factory([
        TableKeys::class,
        'fromInstallationSchema',
    ]);
    $services->set('phpmyfaq.backup.database-family', DatabaseFamily::class)->factory([
        DatabaseFamily::class,
        'current',
    ]);
    $services->set('phpmyfaq.backup.dumper', DatabaseDumper::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.database.helper'),
        service('phpmyfaq.backup.table-keys'),
        service('phpmyfaq.backup.database-family'),
    ]);
    $services->set('phpmyfaq.backup.restorer', DatabaseRestorer::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.backup.database-family'),
        service('phpmyfaq.backup.table-keys'),
    ]);
    $services->set('phpmyfaq.backup.files-archiver', FilesArchiver::class)->factory([
        FilesArchiver::class,
        'forInstallation',
    ])->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.storage'),
    ]);
    $services->set('phpmyfaq.backup.service', BackupService::class)->args([
        service('phpmyfaq.backup.storage'),
        service('phpmyfaq.backup.signer'),
        service('phpmyfaq.backup.dumper'),
        service('phpmyfaq.backup.restorer'),
        service_closure('phpmyfaq.backup.files-archiver'),
        service('phpmyfaq.configuration'),
        service('phpmyfaq.backup.database-family'),
    ]);

    $services->set('phpmyfaq.tenant.context-resolver', TenantContextResolver::class);
    $services->set('phpmyfaq.tenant.context', TenantContext::class)->factory([
        service('phpmyfaq.tenant.context-resolver'),
        'resolve',
    ]);
    $services->set('phpmyfaq.tenant.event-dispatcher', TenantEventDispatcher::class)->args([
        service('phpmyfaq.event_dispatcher'),
    ]);

    $services->set('phpmyfaq.configuration', Configuration::class)->factory([
        Configuration::class,
        'getConfigurationInstance',
    ]);

    $services->set('phpmyfaq.date', Date::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.faq', Faq::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.faq.metadata', MetaData::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.faq.permission', Faq\Permission::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.faq.statistics', Statistics::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.database.helper', DatabaseHelper::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.forms', Forms::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.glossary', Glossary::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.faq-template.repository', FaqTemplateRepository::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.cache.factory', CacheFactory::class)->args([
        service('phpmyfaq.configuration'),
        PMF_CONTENT_DIR . '/core/cache',
    ]);
    $services->set('phpmyfaq.cache', CacheItemPoolInterface::class)->factory([
        service('phpmyfaq.cache.factory'),
        'create',
    ]);

    $services->set('phpmyfaq.http.rate-limiter', RateLimiter::class)->args([
        service('phpmyfaq.cache'),
    ]);

    $services->set('phpmyfaq.queue.transport.database', DatabaseTransport::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.queue.message-bus-factory', MessageBusFactory::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.queue.transport.database'),
    ]);

    $services->set('phpmyfaq.queue.message-bus', DatabaseMessageBus::class)->factory([
        service('phpmyfaq.queue.message-bus-factory'),
        'create',
    ]);

    $services->set('phpmyfaq.queue.handler.send-mail', SendMailHandler::class)->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.queue.handler.index-faq', IndexFaqHandler::class)->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.queue.handler.export', ExportHandler::class)->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.queue.handler.backup', BackupHandler::class)->args([
        service('phpmyfaq.admin.backup'),
        param('phpmyfaq.backup_directory'),
        null,
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.queue.handler.domain-event', DomainEventHandler::class)->args([
        service('phpmyfaq.event.domain-event-dispatcher'),
    ]);

    // Public: bin/worker.php fetches it from a compiled container, which removes private services
    $services
        ->set('phpmyfaq.queue.worker', Worker::class)
        ->public()
        // The factory reads the reservation timeout when the worker is built, not at compile time
        ->factory([WorkerFactory::class, 'create'])
        ->args([
            service('phpmyfaq.queue.transport.database'),
            service('phpmyfaq.configuration'),
        ])
        ->call('registerHandler', [
            SendMailMessage::class,
            service('phpmyfaq.queue.handler.send-mail'),
        ])
        ->call('registerHandler', [
            IndexFaqMessage::class,
            service('phpmyfaq.queue.handler.index-faq'),
        ])
        ->call('registerHandler', [
            ExportMessage::class,
            service('phpmyfaq.queue.handler.export'),
        ])
        ->call('registerHandler', [
            BackupMessage::class,
            service('phpmyfaq.queue.handler.backup'),
        ])
        ->call('registerHandler', [
            DomainEventMessage::class,
            service('phpmyfaq.queue.handler.domain-event'),
        ]);

    $services->set('phpmyfaq.scheduler.task.search-optimization', SearchOptimizationTask::class)->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.scheduler.task.statistics-aggregation', StatisticsAggregationTask::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.visits.daily'),
        // Lazy: Statistics needs the translations when it is constructed
        service_closure('phpmyfaq.faq.statistics'),
    ]);
    $services->set('phpmyfaq.scheduler.task.backup', BackupTask::class)->args([
        service('phpmyfaq.queue.message-bus'),
        service('phpmyfaq.queue.transport.database'),
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.scheduler.task.failed-job-cleanup', FailedJobCleanupTask::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.queue.transport.database'),
    ]);

    $services->set('phpmyfaq.scheduler.task.content-gap-cleanup', ContentGapCleanupTask::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.content-gap.service'),
    ]);

    $services
        ->set('phpmyfaq.scheduler.task-registry', TaskRegistry::class)
        ->args([service('phpmyfaq.configuration')])
        ->call('register', [service('phpmyfaq.scheduler.task.search-optimization')])
        ->call('register', [service('phpmyfaq.scheduler.task.statistics-aggregation')])
        ->call('register', [service('phpmyfaq.scheduler.task.backup')])
        ->call('register', [service('phpmyfaq.scheduler.task.failed-job-cleanup')])
        ->call('register', [service('phpmyfaq.scheduler.task.content-gap-cleanup')]);

    $services->set('phpmyfaq.scheduler.task-run-repository', TaskRunRepository::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    // Public: bin/scheduler.php fetches it from a compiled container, which removes private services
    $services
        ->set('phpmyfaq.scheduler.task-scheduler', TaskScheduler::class)
        ->public()
        ->args([
            service('phpmyfaq.scheduler.task-registry'),
            service('phpmyfaq.scheduler.task-run-repository'),
            service('phpmyfaq.configuration'),
        ]);

    $services->set('phpmyfaq.logger', Logger::class)->factory([service('phpmyfaq.configuration'), 'getLogger']);

    $services->set('phpmyfaq.queue.runner.lock', SymfonyRunLock::class)->args([
        PMF_CONTENT_DIR . '/core/locks',
        service('phpmyfaq.logger'),
    ]);
    $services->alias(RunLock::class, 'phpmyfaq.queue.runner.lock');

    $services->set('phpmyfaq.queue.runner.state', RunState::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    // Public: bin/worker.php fetches it from a compiled container, which removes private services
    $services
        ->set('phpmyfaq.queue.runner', QueueRunner::class)
        ->public()
        ->args([
            service('phpmyfaq.queue.worker'),
            service('phpmyfaq.scheduler.task-scheduler'),
            service('phpmyfaq.queue.runner.lock'),
            service('phpmyfaq.queue.runner.state'),
        ]);

    $services->set('phpmyfaq.queue.runner.post-response-capability', PostResponseCapability::class);

    // Public: the health controller fetches it from the container
    $services
        ->set('phpmyfaq.queue.status', QueueStatus::class)
        ->public()
        ->args([
            service('phpmyfaq.configuration'),
            service('phpmyfaq.queue.transport.database'),
            service('phpmyfaq.queue.runner.state'),
            service('phpmyfaq.queue.runner.post-response-capability'),
        ]);
    $services->set('phpmyfaq.queue.runner.throttle', RunThrottle::class)->args([
        PMF_CONTENT_DIR . '/core/locks/in-request.touch',
        60,
        null,
        service('phpmyfaq.logger'),
    ]);
    // Public: the Kernel fetches it from the compiled container
    $services
        ->set('phpmyfaq.queue.in-request-listener', InRequestRunnerListener::class)
        ->public()
        ->args([
            service('phpmyfaq.configuration'),
            // Lazy: building the runner builds the scheduler tasks, which is not free on every request
            service_closure('phpmyfaq.queue.runner'),
            service('phpmyfaq.queue.runner.state'),
            service('phpmyfaq.queue.runner.post-response-capability'),
            service('phpmyfaq.queue.runner.throttle'),
        ]);

    $services->set('phpmyfaq.queue.runner.web-cron-token', WebCronToken::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.helper.category-helper', CategoryHelper::class);

    $services->set('phpmyfaq.helper.faq', FaqHelper::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.helper.question', QuestionHelper::class)->call('setConfiguration', [
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.helper.search', SearchHelper::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.helper.user-helper', UserHelper::class)->args([
        service('phpmyfaq.user.current_user'),
    ]);

    $services->set('phpmyfaq.instance', Instance::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.instance.client', Instance\Client::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.instance.elasticsearch', Elasticsearch::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.instance.opensearch', OpenSearch::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.ldap', Ldap::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.language', Language::class)->args([
        service('phpmyfaq.configuration'),
        service('session'),
    ]);

    $services->set('phpmyfaq.language.plurals', Plurals::class);

    $services->set('phpmyfaq.mail', Mail::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.custom-page-repository', CustomPageRepository::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.custom-page', CustomPage::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.custom-page-repository'),
    ]);

    $services->set('phpmyfaq.custom-page.news-list', NewsList::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.custom-page'),
    ]);

    $services->set('phpmyfaq.push.subscription-repository', PushSubscriptionRepository::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.push.web-push-service', WebPushService::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.push.subscription-repository'),
    ]);

    $services->set('phpmyfaq.notification', Notification::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.push.web-push-service'),
    ]);

    // The instance Configuration owns: a second manager would load the plugins a second time.
    $services->set('phpmyfaq.plugin.plugin-manager', PluginManager::class)->factory([
        service('phpmyfaq.configuration'),
        'getPluginManager',
    ]);
    // Held by the container, which the worker state drops after every request.
    $services
        ->set('phpmyfaq.plugin.services', PluginServices::class)
        ->factory([PluginServices::class, 'fromConfiguration'])
        ->args([service('phpmyfaq.configuration'), service('service_container')]);
    $services->set('phpmyfaq.plugin.settings', PluginSettings::class)->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.plugin.repository', PluginRepository::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.logger'),
    ]);
    $services->set('phpmyfaq.plugin.discovery', PluginDiscovery::class)->args([
        PMF_CONTENT_DIR . '/plugins',
    ]);
    $services->set('phpmyfaq.plugin.catalogue', PluginCatalogue::class)->args([
        service('phpmyfaq.plugin.discovery'),
        service('phpmyfaq.plugin.repository'),
    ]);
    // The full walk of a plugin directory against the "files" block of its plugin.json, for
    // install, activate and update; a request checks only presence (PluginPresenceCheck).
    $services->set('phpmyfaq.plugin.integrity-check', PluginIntegrity::class);
    $services->set('phpmyfaq.plugin.root-path', PluginRootPath::class)->args([
        PMF_CONTENT_DIR . '/plugins',
    ]);
    // Logs through the logger of the configuration, which forConfiguration() takes itself.
    $services->set('phpmyfaq.plugin.lifecycle-manager', PluginLifecycleManager::class)
        ->factory([PluginLifecycleManager::class, 'forConfiguration'])
        ->args([
            service('phpmyfaq.configuration'),
            service('phpmyfaq.plugin.integrity-check'),
            PMF_CONTENT_DIR . '/plugins',
        ]);

    $services->set('phpmyfaq.question', Question::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.question.history', QuestionHistoryRepository::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.rating', Rating::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.content-gap.repository', ContentGapRepository::class)->args([
        service('phpmyfaq.configuration'),
    ]);
    $services->set('phpmyfaq.content-gap.service', ContentGapService::class)->args([
        service('phpmyfaq.content-gap.repository'),
    ]);

    $services->set('phpmyfaq.search', Search::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.seo', Seo::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.seo-repository', SeoRepository::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.seo.sitemap-xml', SitemapXmlService::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.faq.statistics'),
        service('phpmyfaq.custom-page'),
    ]);

    $services
        ->set('phpmyfaq.session.token', Token::class)
        ->factory([Token::class, 'getInstance'])
        ->args([
            service('session'),
        ]);

    $services->set('phpmyfaq.session.wrapper', SessionWrapper::class)->args([
        service('session'),
    ]);

    $services->set('phpmyfaq.sitemap', Sitemap::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.services.gravatar', Gravatar::class);

    $services->set('phpmyfaq.setup.environment_configurator', EnvironmentConfigurator::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.setup.update', Update::class)->args([
        service('phpmyfaq.system'),
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.setup.upgrade', Upgrade::class)->args([
        service('phpmyfaq.system'),
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.stop-words', StopWords::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.system', System::class);

    $services->set('phpmyfaq.tags', Tags::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.template.theme-manager', ThemeManager::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.storage'),
    ]);

    // HTTP Client for Translation APIs
    $services
        ->set('phpmyfaq.http-client', HttpClientInterface::class)
        ->factory([HttpClient::class, 'create'])
        ->args([[
            'max_redirects' => 2,
            'timeout' => 30,
        ]]);

    // Translation Provider (factory-created)
    $services
        ->set('phpmyfaq.translation.provider', TranslationProviderInterface::class)
        ->factory([TranslationProviderFactory::class, 'create'])
        ->args([
            service('phpmyfaq.configuration'),
            service('phpmyfaq.http-client'),
        ]);

    // Content Translation Service
    $services->set('phpmyfaq.translation.content-translation-service', ContentTranslationService::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.user', User::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services
        ->set('phpmyfaq.user.current_user', CurrentUser::class)
        ->factory([CurrentUser::class, 'getCurrentUser'])
        ->args([
            service('phpmyfaq.configuration'),
        ]);

    $services->set('phpmyfaq.user.two-factor', TwoFactor::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.user.current_user'),
    ]);

    $services->set('phpmyfaq.visits', Visits::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.widget.faq-repository', WidgetFaqRepository::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.widget.content', WidgetContent::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.search'),
        service('phpmyfaq.tags'),
        service('phpmyfaq.widget.faq-repository'),
    ]);

    $services->set('phpmyfaq.visits.daily-repository', DailyVisitsRepository::class)->args([
        service('phpmyfaq.configuration'),
    ]);

    $services->set('phpmyfaq.visits.daily', DailyVisits::class)->args([
        service('phpmyfaq.visits.daily-repository'),
    ]);

    $services
        ->set('phpmyfaq.visits.counter-listener', VisitCounterListener::class)
        ->public()
        ->args([
            service('phpmyfaq.configuration'),
            service('phpmyfaq.visits.daily'),
            service('session'),
        ]);

    $services->set('phpmyfaq.service.mcp-server.faq-search-tool', FaqSearchTool::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.search'),
        service('phpmyfaq.faq'),
    ]);

    $services->set('phpmyfaq.service.mcp-server.runtime', McpSdkRuntime::class)->args([
        service('phpmyfaq.service.mcp-server.faq-search-tool'),
        [
            'name' => 'phpMyFAQ MCP Server',
            'version' => System::getMcpServerVersion(),
            'description' => 'Model Context Protocol server for phpMyFAQ installations',
            'capabilities' => ['tools' => true],
            'tools' => [
                [
                    'name' => 'faq_search',
                    'description' => 'Search through phpMyFAQ installations',
                ],
            ],
        ],
    ]);

    $services->alias(McpServerRuntimeInterface::class, 'phpmyfaq.service.mcp-server');

    $services->set('phpmyfaq.service.mcp-server', PhpMyFaqMcpServer::class)->args([
        service('phpmyfaq.configuration'),
        service('phpmyfaq.language'),
        service('phpmyfaq.search'),
        service('phpmyfaq.faq'),
        service('phpmyfaq.service.mcp-server.runtime'),
    ]);

    $services->set(CreateHashesCommand::class, CreateHashesCommand::class)->args([
        service('phpmyfaq.system'),
        service('filesystem'),
    ]);

    $services->set(SeedTestDataCommand::class, SeedTestDataCommand::class);

    // ========== Controller services (constructor injection) ==========

    // Batch 1: Controller/Api/
    $services->set(ApiCategoryController::class, ApiCategoryController::class)->args([
        service('phpmyfaq.language'),
    ]);
    $services->set(ApiCommentController::class, ApiCommentController::class)->args([
        service('phpmyfaq.comments'),
    ]);
    $services->set(ApiCronController::class, ApiCronController::class)->args([
        service('phpmyfaq.queue.runner'),
        service('phpmyfaq.queue.runner.web-cron-token'),
        service('phpmyfaq.http.rate-limiter'),
    ]);
    $services->set(ApiFaqController::class, ApiFaqController::class)->args([
        service('phpmyfaq.faq'),
        service('phpmyfaq.tags'),
        service('phpmyfaq.faq.statistics'),
        service('phpmyfaq.faq.metadata'),
        service('phpmyfaq.language'),
    ]);
    $services->set(ApiGlossaryController::class, ApiGlossaryController::class)->args([
        service('phpmyfaq.glossary'),
        service('phpmyfaq.language'),
    ]);
    $services->set(ApiMetaController::class, ApiMetaController::class)->args([
        service('phpmyfaq.api.meta'),
    ]);
    $services->set(ApiOpenQuestionController::class, ApiOpenQuestionController::class)->args([
        service('phpmyfaq.question'),
    ]);
    $services->set(ApiSearchController::class, ApiSearchController::class)->args([
        service('phpmyfaq.search'),
    ]);
    $services->set(ApiContentGapController::class, ApiContentGapController::class)->args([
        service('phpmyfaq.content-gap.service'),
    ]);
    $services->set(ApiTagController::class, ApiTagController::class)->args([
        service('phpmyfaq.tags'),
    ]);
    $services->set(ApiQuestionController::class, ApiQuestionController::class)->args([
        service('phpmyfaq.notification'),
        service('phpmyfaq.question.history'),
    ]);

    // Batch 2: Controller/Frontend/Api/
    $services->set(FrontendApiAutoCompleteController::class, FrontendApiAutoCompleteController::class)->args([
        service('phpmyfaq.faq.permission'),
        service('phpmyfaq.search'),
        service('phpmyfaq.helper.search'),
        service('phpmyfaq.language.plurals'),
    ]);
    $services->set(FrontendApiWidgetController::class, FrontendApiWidgetController::class)->args([
        service('phpmyfaq.widget.content'),
        service('phpmyfaq.visits'),
        service('phpmyfaq.search'),
    ]);
    $services->set(FrontendApiPopularSearchesController::class, FrontendApiPopularSearchesController::class)->args([
        service('phpmyfaq.search'),
    ]);
    $services->set(FrontendApiCaptchaController::class, FrontendApiCaptchaController::class)->args([
        service('phpmyfaq.captcha'),
    ]);
    $services->set(FrontendApiCommentController::class, FrontendApiCommentController::class)->args([
        service('phpmyfaq.faq'),
        service('phpmyfaq.comments'),
        service('phpmyfaq.stop-words'),
        service('phpmyfaq.language'),
        service('phpmyfaq.user'),
        service('phpmyfaq.notification'),
        service('phpmyfaq.services.gravatar'),
        service('phpmyfaq.custom-page'),
    ]);
    $services->set(FrontendApiContactController::class, FrontendApiContactController::class)->args([
        service('phpmyfaq.stop-words'),
        service('phpmyfaq.mail'),
    ]);
    $services->set(FrontendApiFaqController::class, FrontendApiFaqController::class)->args([
        service('phpmyfaq.faq'),
        service('phpmyfaq.helper.faq'),
        service('phpmyfaq.question'),
        service('phpmyfaq.stop-words'),
        service('phpmyfaq.language'),
        service('phpmyfaq.helper.category-helper'),
        service('phpmyfaq.notification'),
        service('phpmyfaq.question.history'),
    ]);
    $services->set(FrontendApiPushController::class, FrontendApiPushController::class)->args([
        service('phpmyfaq.push.web-push-service'),
        service('phpmyfaq.push.subscription-repository'),
    ]);
    $services->set(FrontendApiQuestionController::class, FrontendApiQuestionController::class)->args([
        service('phpmyfaq.stop-words'),
        service('phpmyfaq.helper.question'),
        service('phpmyfaq.search'),
        service('phpmyfaq.question'),
        service('phpmyfaq.notification'),
        service('phpmyfaq.question.history'),
        service('phpmyfaq.http.rate-limiter'),
    ]);
    $services->set(FrontendApiUnauthorizedUserController::class, FrontendApiUnauthorizedUserController::class)->args([
        null,
        null,
        null,
        service('phpmyfaq.http.rate-limiter'),
        service('phpmyfaq.configuration'),
    ]);
    $services->set(FrontendApiUserController::class, FrontendApiUserController::class)->args([
        service('phpmyfaq.stop-words'),
        service('phpmyfaq.mail'),
    ]);
    $services->set(FrontendApiVotingController::class, FrontendApiVotingController::class)->args([
        service('phpmyfaq.rating'),
        service('phpmyfaq.content-gap.service'),
    ]);

    // Batch 3: Controller/Administration/Api/
    $services->set(AdminApiCategoryController::class, AdminApiCategoryController::class)->args([
        service('phpmyfaq.category.image'),
        service('phpmyfaq.category.order'),
        service('phpmyfaq.category.permission'),
    ]);
    $services->set(AdminApiElasticsearchController::class, AdminApiElasticsearchController::class)->args([
        service('phpmyfaq.instance.elasticsearch'),
        service('phpmyfaq.faq'),
        service('phpmyfaq.custom-page'),
    ]);
    $services->set(AdminApiCommentController::class, AdminApiCommentController::class)->args([
        service('phpmyfaq.comments'),
    ]);
    $services->set(AdminApiConfigurationController::class, AdminApiConfigurationController::class)->args([
        service('phpmyfaq.mail'),
    ]);
    $services->set(AdminApiConfigurationTabController::class, AdminApiConfigurationTabController::class)->args([
        service('phpmyfaq.language'),
        service('phpmyfaq.system'),
        service('phpmyfaq.template.theme-manager'),
        service('phpmyfaq.queue.status'),
    ]);
    $services->set(AdminApiDashboardController::class, AdminApiDashboardController::class)->args([
        service('phpmyfaq.visits.daily'),
        service('phpmyfaq.cache'),
        service('phpmyfaq.admin.api'),
    ]);
    $services->set(AdminApiExportController::class, AdminApiExportController::class)->args([
        service('phpmyfaq.faq'),
    ]);
    $services->set(AdminApiFaqController::class, AdminApiFaqController::class)->args([
        service('phpmyfaq.faq'),
        service('phpmyfaq.admin.faq'),
        service('phpmyfaq.tags'),
        service('phpmyfaq.notification'),
        service('phpmyfaq.admin.changelog'),
        service('phpmyfaq.visits'),
        service('phpmyfaq.seo'),
        service('phpmyfaq.question'),
        service('phpmyfaq.admin.admin-log'),
        service('phpmyfaq.push.web-push-service'),
        service('phpmyfaq.question.history'),
    ]);
    $services->set(AdminApiFaqTemplateController::class, AdminApiFaqTemplateController::class)->args([
        service('phpmyfaq.faq-template.repository'),
    ]);
    $services->set(AdminApiGlossaryController::class, AdminApiGlossaryController::class)->args([
        service('phpmyfaq.glossary'),
    ]);
    $services->set(AdminApiInstanceController::class, AdminApiInstanceController::class)->args([
        service('phpmyfaq.instance'),
        service('phpmyfaq.system'),
    ]);
    $services->set('phpmyfaq.queue.job-driver', JobDriver::class)->args([
        service('phpmyfaq.queue.transport.database'),
        service('phpmyfaq.queue.worker'),
    ]);
    $services->set(AdminApiJobsController::class, AdminApiJobsController::class)->args([
        service('phpmyfaq.queue.job-driver'),
        service('phpmyfaq.queue.transport.database'),
        service('phpmyfaq.queue.runner.web-cron-token'),
        service('phpmyfaq.queue.message-bus'),
    ]);
    $services->set(AdminApiLdapController::class, AdminApiLdapController::class);
    $services->set(AdminApiOpenSearchController::class, AdminApiOpenSearchController::class)->args([
        service('phpmyfaq.instance.opensearch'),
        service('phpmyfaq.faq'),
        service('phpmyfaq.custom-page'),
    ]);
    $services->set(AdminApiPageController::class, AdminApiPageController::class)->args([
        service('phpmyfaq.instance.elasticsearch'),
        service('phpmyfaq.instance.opensearch'),
    ]);
    // The lifecycle operations the administration calls: every transition lands in the admin log.
    // The console keeps phpmyfaq.plugin.lifecycle-manager, because a shell has no acting user.
    $services->set('phpmyfaq.plugin.lifecycle-actions', AdminLoggedPluginLifecycle::class)->args([
        service('phpmyfaq.plugin.lifecycle-manager'),
        service('phpmyfaq.plugin.repository'),
        service('phpmyfaq.admin.admin-log'),
        service('phpmyfaq.user.current_user'),
        service('phpmyfaq.logger'),
    ]);
    $services->set(AdminApiPluginController::class, AdminApiPluginController::class)->args([
        service('phpmyfaq.plugin.lifecycle-actions'),
        service('phpmyfaq.plugin.plugin-manager'),
        service('phpmyfaq.plugin.settings'),
        service('phpmyfaq.plugin.repository'),
        service('phpmyfaq.plugin.root-path'),
    ]);
    $services->set(AdminApiQuestionController::class, AdminApiQuestionController::class)->args([
        service('phpmyfaq.question'),
        service('phpmyfaq.question.history'),
    ]);
    $services->set(AdminApiContentGapController::class, AdminApiContentGapController::class)->args([
        service('phpmyfaq.content-gap.service'),
    ]);
    $services->set(AdminApiStatisticsController::class, AdminApiStatisticsController::class)->args([
        service('phpmyfaq.search'),
        service('phpmyfaq.rating'),
    ]);
    $services->set(AdminApiTagController::class, AdminApiTagController::class)->args([
        service('phpmyfaq.tags'),
    ]);
    $services->set(AdminApiTranslationController::class, AdminApiTranslationController::class)->args([
        service('phpmyfaq.translation.content-translation-service'),
    ]);
    $services->set(AdminApiUpdateController::class, AdminApiUpdateController::class)->args([
        service('phpmyfaq.setup.upgrade'),
        service('phpmyfaq.admin.api'),
        service('phpmyfaq.setup.update'),
        service('phpmyfaq.setup.environment_configurator'),
        service('phpmyfaq.system'),
    ]);
    $services->set(AdminApiUserController::class, AdminApiUserController::class)->args([
        service('phpmyfaq.user.current_user'),
    ]);

    // Batch 4: Controller/Frontend/
    $services->set(FrontendPluginAssetController::class, FrontendPluginAssetController::class)->args([
        service('phpmyfaq.plugin.repository'),
        PMF_CONTENT_DIR . '/plugins',
    ]);
    $services->set(AttachmentController::class, AttachmentController::class)->args([
        service('phpmyfaq.faq.permission'),
        service('phpmyfaq.faq'),
    ]);
    $services->set(FrontendAuthenticationController::class, FrontendAuthenticationController::class)->args([
        service('phpmyfaq.user.current_user'),
        service('phpmyfaq.user.two-factor'),
    ]);
    $services->set(FrontendAzureAuthenticationController::class, FrontendAzureAuthenticationController::class);
    $services->set(
        FrontendKeycloakAuthenticationController::class,
        FrontendKeycloakAuthenticationController::class,
    )->args([
        service('phpmyfaq.auth.keycloak.provider-config-factory'),
        service('phpmyfaq.auth.oidc.discovery-service'),
        service('phpmyfaq.auth.oidc.pkce-generator'),
        service('phpmyfaq.auth.oidc.session.keycloak'),
        service('phpmyfaq.auth.oidc.client'),
        service('phpmyfaq.auth.oidc.id-token-validator'),
    ]);
    $services->set(
        FrontendOidcAuthenticationController::class,
        FrontendOidcAuthenticationController::class,
    )->args([
        service('phpmyfaq.auth.oidc.generic.provider-config-factory'),
        service('phpmyfaq.auth.oidc.discovery-service'),
        service('phpmyfaq.auth.oidc.pkce-generator'),
        service('phpmyfaq.auth.oidc.session.generic'),
        service('phpmyfaq.auth.oidc.client'),
        service('phpmyfaq.auth.oidc.id-token-validator'),
    ]);
    $services->set(FrontendCategoryController::class, FrontendCategoryController::class)->args([
        service('phpmyfaq.category'),
        service('phpmyfaq.faq'),
    ]);
    $services->set(FrontendChatController::class, FrontendChatController::class);
    $services->set(FrontendContactController::class, FrontendContactController::class)->args([
        service('phpmyfaq.captcha'),
        service('phpmyfaq.captcha.helper.captcha_helper'),
    ]);
    $services->set(FrontendCustomPageController::class, FrontendCustomPageController::class)->args([
        service('phpmyfaq.custom-page'),
        service('phpmyfaq.helper.faq'),
        service('phpmyfaq.captcha'),
        service('phpmyfaq.date'),
        service('phpmyfaq.mail'),
        service('phpmyfaq.services.gravatar'),
    ]);
    $services->set(FrontendFaqController::class, FrontendFaqController::class)->args([
        service('phpmyfaq.captcha'),
        service('phpmyfaq.captcha.helper.captcha_helper'),
        service('phpmyfaq.faq'),
        service('phpmyfaq.category'),
        service('phpmyfaq.bookmark'),
        service('phpmyfaq.date'),
        service('phpmyfaq.mail'),
        service('phpmyfaq.services.gravatar'),
    ]);
    $services->set(FrontendGlossaryController::class, FrontendGlossaryController::class)->args([
        service('phpmyfaq.glossary'),
    ]);
    $services->set(FrontendNewsArchiveController::class, FrontendNewsArchiveController::class)->args([
        service('phpmyfaq.custom-page.news-list'),
    ]);
    $services->set(FrontendNewsRedirectController::class, FrontendNewsRedirectController::class)->args([
        service('phpmyfaq.custom-page'),
    ]);
    $services->set(FrontendOverviewController::class, FrontendOverviewController::class)->args([
        service('phpmyfaq.helper.faq'),
        service('phpmyfaq.faq'),
    ]);
    $services->set(PageNotFoundController::class, PageNotFoundController::class);
    $services->set(PdfController::class, PdfController::class)->args([
        service('phpmyfaq.faq'),
        service('phpmyfaq.tags'),
    ]);
    $services->set(FrontendQuestionsController::class, FrontendQuestionsController::class)->args([
        service('phpmyfaq.captcha'),
        service('phpmyfaq.captcha.helper.captcha_helper'),
    ]);
    $services->set(FrontendSearchController::class, FrontendSearchController::class)->args([
        service('phpmyfaq.language.plurals'),
    ]);
    $services->set(FrontendSitemapController::class, FrontendSitemapController::class)->args([
        service('phpmyfaq.sitemap'),
    ]);
    $services->set(StartpageController::class, StartpageController::class)->args([
        service('phpmyfaq.language.plurals'),
        service('phpmyfaq.faq'),
        service('phpmyfaq.tags'),
        service('phpmyfaq.custom-page.news-list'),
    ]);
    $services->set(FrontendUserController::class, FrontendUserController::class)->args([
        service('phpmyfaq.captcha'),
        service('phpmyfaq.captcha.helper.captcha_helper'),
        service('phpmyfaq.services.gravatar'),
    ]);

    // Batch 5: Controller/Administration/
    $services->set(AdminAttachmentsController::class, AdminAttachmentsController::class)->args([
        service('phpmyfaq.attachment-collection'),
    ]);
    $services->set(AdminAuthenticationController::class, AdminAuthenticationController::class)->args([
        service('phpmyfaq.user.current_user'),
        service('phpmyfaq.user.two-factor'),
    ]);
    $services->set(AdminBackupController::class, AdminBackupController::class)->args([
        service('phpmyfaq.backup'),
        param('phpmyfaq.backup_directory'),
    ]);
    $services->set(AdminJobsController::class, AdminJobsController::class)->args([
        service('phpmyfaq.queue.status'),
        service('phpmyfaq.queue.runner.state'),
        service('phpmyfaq.queue.transport.database'),
        service('phpmyfaq.queue.runner.web-cron-token'),
        service('phpmyfaq.scheduler.task-registry'),
        service('phpmyfaq.scheduler.task-run-repository'),
        service('phpmyfaq.queue.runner.lock'),
    ]);
    $services->set(AdminCategoryController::class, AdminCategoryController::class)->args([
        service('phpmyfaq.admin.category'),
        service('phpmyfaq.category.order'),
        service('phpmyfaq.category.permission'),
        service('phpmyfaq.category.image'),
        service('phpmyfaq.seo'),
        service('phpmyfaq.helper.user-helper'),
    ]);
    $services->set(AdminCommentsController::class, AdminCommentsController::class)->args([
        service('phpmyfaq.comments'),
        service('phpmyfaq.custom-page'),
    ]);
    $services->set(AdminDashboardController::class, AdminDashboardController::class)->args([
        service('phpmyfaq.admin.session'),
        service('phpmyfaq.visits.daily'),
        service('phpmyfaq.admin.faq'),
        service('phpmyfaq.admin.backup'),
        service('phpmyfaq.admin.recent-users'),
        service('phpmyfaq.queue.status'),
    ]);
    $services->set(AdminExportController::class, AdminExportController::class)->args([
        service('phpmyfaq.helper.category-helper'),
    ]);
    $services->set(AdminFaqController::class, AdminFaqController::class)->args([
        service('phpmyfaq.comments'),
        service('phpmyfaq.faq'),
        service('phpmyfaq.tags'),
        service('phpmyfaq.seo'),
        service('phpmyfaq.helper.category-helper'),
        service('phpmyfaq.helper.user-helper'),
        service('phpmyfaq.faq.permission'),
        service('phpmyfaq.admin.changelog'),
        service('phpmyfaq.question'),
        service('phpmyfaq.faq-template.repository'),
    ]);
    $services->set(AdminFaqTemplateController::class, AdminFaqTemplateController::class)->args([
        service('phpmyfaq.faq-template.repository'),
    ]);
    $services->set(AdminFormsController::class, AdminFormsController::class)->args([
        service('phpmyfaq.forms'),
    ]);
    $services->set(AdminGlossaryController::class, AdminGlossaryController::class)->args([
        service('phpmyfaq.glossary'),
    ]);
    $services->set(AdminGroupController::class, AdminGroupController::class)->args([
        service('phpmyfaq.user'),
    ]);
    $services->set(AdminInstanceController::class, AdminInstanceController::class)->args([
        service('phpmyfaq.instance'),
        service('phpmyfaq.instance.client'),
        service('phpmyfaq.system'),
    ]);
    $services->set(AdminOpenQuestionsController::class, AdminOpenQuestionsController::class)->args([
        service('phpmyfaq.question'),
        service('phpmyfaq.question.history'),
    ]);
    $services->set(AdminOrphanedFaqsController::class, AdminOrphanedFaqsController::class)->args([
        service('phpmyfaq.admin.faq'),
    ]);
    $services->set(AdminPageController::class, AdminPageController::class)->args([
        service('phpmyfaq.custom-page'),
    ]);
    $services->set(AdminPasswordChangeController::class, AdminPasswordChangeController::class)->args([
        service('phpmyfaq.auth'),
    ]);
    $services->set(AdminPluginController::class, AdminPluginController::class)->args([
        service('phpmyfaq.plugin.catalogue'),
        service('phpmyfaq.plugin.plugin-manager'),
        service('phpmyfaq.plugin.settings'),
        service('phpmyfaq.plugin.integrity-check'),
        service('phpmyfaq.plugin.root-path'),
    ]);
    $services->set(AdminRatingController::class, AdminRatingController::class)->args([
        service('phpmyfaq.admin.rating-statistics'),
    ]);
    $services->set(AdminContentGapsController::class, AdminContentGapsController::class)->args([
        service('phpmyfaq.content-gap.service'),
    ]);
    $services->set(AdminStatisticsSearchController::class, AdminStatisticsSearchController::class)->args([
        service('phpmyfaq.search'),
    ]);
    $services->set(AdminStickyFaqsController::class, AdminStickyFaqsController::class)->args([
        service('phpmyfaq.faq'),
    ]);
    $services->set(AdminSystemInformationController::class, AdminSystemInformationController::class)->args([
        service('phpmyfaq.system'),
    ]);
    $services->set(AdminTagController::class, AdminTagController::class)->args([
        service('phpmyfaq.tags'),
    ]);
    $services->set(AdminUpdateController::class, AdminUpdateController::class)->args([
        service('phpmyfaq.system'),
    ]);
    $services->set(AdminUserController::class, AdminUserController::class)->args([
        service('phpmyfaq.user'),
    ]);

    // Api/OAuth2Controller
    $services->set(OAuth2Controller::class, OAuth2Controller::class)->args([
        service('phpmyfaq.auth.oauth2.authorization-server'),
    ]);

    // Batch 6: Root controllers
    $services->set(RootSitemapController::class, RootSitemapController::class)->args([
        service('phpmyfaq.seo.sitemap-xml'),
    ]);
    $services->set(FrontendOAuthDiscoveryController::class, FrontendOAuthDiscoveryController::class)->args([
        service('phpmyfaq.api.oauth-discovery'),
    ]);
};
