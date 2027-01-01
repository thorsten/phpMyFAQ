<?php

/**
 * Configuration methods for the Configuration class
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-02-24
 */

declare(strict_types=1);

namespace phpMyFAQ;

use Elastic\Elasticsearch\Client;
use Monolog\Handler\BrowserConsoleHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use phpMyFAQ\Configuration\ConfigurationRepository;
use phpMyFAQ\Configuration\ElasticsearchConfiguration;
use phpMyFAQ\Configuration\LayoutSettings;
use phpMyFAQ\Configuration\LdapConfiguration;
use phpMyFAQ\Configuration\LdapSettings;
use phpMyFAQ\Configuration\MailSettings;
use phpMyFAQ\Configuration\OpenSearchConfiguration;
use phpMyFAQ\Configuration\SearchSettings;
use phpMyFAQ\Configuration\SecuritySettings;
use phpMyFAQ\Configuration\UrlSettings;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Event\DispatchesDomainEvents;
use phpMyFAQ\Event\DomainEventDispatcher;
use phpMyFAQ\Event\QueuedEvents;
use phpMyFAQ\Plugin\NonThrowingLogger;
use phpMyFAQ\Plugin\PluginConfigurationInterface;
use phpMyFAQ\Plugin\PluginException;
use phpMyFAQ\Plugin\PluginManager;
use phpMyFAQ\Plugin\PluginPresenceCheck;
use phpMyFAQ\Plugin\PluginSubscriberWiring;
use phpMyFAQ\Queue\DatabaseMessageBus;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Translation\TranslationProviderFactory;
use phpMyFAQ\Translation\TranslationProviderInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/* @mago-expect lint:too-many-methods - legacy configuration facade; split into settings services is in progress */
trait ConfigurationMethodsTrait
{
    /**
     * Configuration store: string values from the faqconfig table plus the
     * runtime objects registered under `core.*` keys.
     *
     * @var array<string, object|string|null>
     */
    private array $config = [];

    private Logger $logger;

    private PluginManager $pluginManager;

    private bool $buildingDomainEventDispatcher = false;

    private ConfigurationRepository $configurationRepository;

    private LdapSettings $ldapSettings;

    /** @var array<string, mixed> LDAP runtime configuration built from ldap.php */
    private array $ldapConfig = [];

    /** @var array<int, array<string, mixed>> LDAP server definitions built from ldap.php */
    private array $ldapServer = [];

    private MailSettings $mailSettings;

    private SearchSettings $searchSettings;

    private SecuritySettings $securitySettings;

    private LayoutSettings $layoutSettings;

    private UrlSettings $urlSettings;

    /**
     * Returns the runtime object registered under the given `core.*` key,
     * checked against the expected class, or fails loudly when it was never
     * registered.
     *
     * @template T of object
     * @param class-string<T> $expectedClass
     * @return T
     */
    private function runtimeObject(string $key, string $expectedClass): object
    {
        $object = $this->config[$key] ?? null;
        if (!$object instanceof $expectedClass) {
            throw new \LogicException(sprintf('No %s registered under "%s".', $expectedClass, $key));
        }

        return $object;
    }

    public function setDatabase(DatabaseDriver $databaseDriver): void
    {
        $this->config['core.database'] = $databaseDriver;
    }

    /**
     * Sets the Monolog logger instance, logs into a normal logfile
     */
    public function setLogger(): void
    {
        $this->logger = new Logger(name: 'phpmyfaq');
        $this->logger->pushHandler(
            new StreamHandler(PMF_LOG_DIR, Environment::isDebugMode() ? Level::Debug : Level::Warning),
        );

        // The browser console handler writes log records into the HTML response, so it is
        // a debugging aid only: in production it would disclose them to every visitor.
        if (Environment::isDebugMode()) {
            $this->logger->pushHandler(new BrowserConsoleHandler());
        }
    }

    public function getLogger(): Logger
    {
        return $this->logger;
    }

    /**
     * Sets one single configuration item.
     */
    public function set(string $key, mixed $value): bool
    {
        $result = $this->configurationRepository->updateConfigValue($key, (string) $value);
        if ($result) {
            $this->config[$key] = (string) $value;
        }

        return $result;
    }

    /**
     * Returns the DatabaseDriver object.
     */
    public function getDb(): DatabaseDriver
    {
        return $this->runtimeObject('core.database', DatabaseDriver::class);
    }

    /**
     * Sets the Instance object.
     */
    public function setInstance(Instance $instance): void
    {
        $this->config['core.instance'] = $instance;
    }

    /**
     * Returns the Instance object.
     */
    public function getInstance(): Instance
    {
        return $this->runtimeObject('core.instance', Instance::class);
    }

    /**
     * Sets the Language object.
     */
    public function setLanguage(Language $language): void
    {
        $this->config['core.language'] = $language;
    }

    /**
     * Returns the Language object.
     */
    public function getLanguage(): Language
    {
        return $this->runtimeObject('core.language', Language::class);
    }

    /**
     * Sets the Service Container.
     */
    public function setContainer(mixed $container): void
    {
        $this->config['core.container'] = $container instanceof \Psr\Container\ContainerInterface ? $container : null;
    }

    /**
     * Returns the registered service container, or null when none is set.
     */
    public function getServiceContainer(): ?\Psr\Container\ContainerInterface
    {
        $container = $this->config['core.container'] ?? null;

        return $container instanceof \Psr\Container\ContainerInterface ? $container : null;
    }

    /**
     * Returns the default language.
     */
    public function getDefaultLanguage(): string
    {
        $language = $this->storedString('main.language');
        if ($language === '') {
            return 'en';
        }

        return str_replace(['language_', '.php'], replace: '', subject: $language);
    }

    /**
     * Returns the stored string value of a configuration key, or an empty string.
     */
    private function storedString(string $key): string
    {
        $value = $this->config[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * Returns the current version
     */
    public function getVersion(): string
    {
        return $this->storedString('main.currentVersion');
    }

    /**
     * Returns the title of the FAQ installation
     */
    public function getTitle(): string
    {
        return $this->storedString('main.titleFAQ');
    }

    /**
     * Returns the email address of the main admin
     */
    public function getAdminEmail(): string
    {
        return $this->storedString('main.administrationMail');
    }

    public function getTemplateSet(): string
    {
        return $this->layoutSettings->getTemplateSet();
    }

    /**
     * Returns the email address of the no-reply sender
     */
    public function getNoReplyEmail(): string
    {
        return $this->mailSettings->getNoReplyEmail();
    }

    public function getMailProvider(): string
    {
        return $this->mailSettings->getProvider();
    }

    /**
     * Returns the default URL of the phpMyFAQ installation.
     */
    public function getDefaultUrl(): string
    {
        return $this->urlSettings->getDefaultUrl();
    }

    /**
     * Returns the privacy URL, or an empty string if none or no absolute http(s) URL is configured.
     */
    public function getPrivacyUrl(): string
    {
        return $this->urlSettings->getPrivacyUrl();
    }

    public function getRootPath(): string
    {
        return (string) PMF_ROOT_DIR;
    }

    /**
     * Returns a configuration item: `'true'`/`'false'` are returned as booleans,
     * other stored values as strings, runtime objects under `core.*` as-is.
     *
     * @param string $item Configuration item
     *
     * @return ($item is 'core.database'|'core.instance'|'core.language'|'core.container'|'core.elasticsearch'|'core.opensearch'|'core.elasticsearchConfig'|'core.openSearchConfig'|'core.translationProvider'|'core.pluginManager'|'core.eventDispatcher'|'core.domainEventDispatcher' ? object|null : string|bool|null)
     */
    public function get(string $item): mixed
    {
        if (!array_key_exists($item, $this->config) || $this->config[$item] === null) {
            $this->getAll();
        }

        if (array_key_exists($item, $this->config) && $this->config[$item] !== null) {
            return match ($this->config[$item]) {
                'true' => true,
                'false' => false,
                default => $this->config[$item],
            };
        }

        return null;
    }

    /**
     * Fetches and returns all configuration items into an array. The result
     * also carries the runtime objects registered under `core.*` keys.
     *
     * @return array<string, mixed>
     */
    public function getAll(): array
    {
        $rows = $this->configurationRepository->fetchAll();
        foreach ($rows as $row) {
            $this->config[(string) $row->config_name] = $row->config_value === null
                ? null
                : (string) $row->config_value;
        }

        return $this->config;
    }

    /**
     * Sets the LDAP configuration.
     */
    public function setLdapConfig(LdapConfiguration $ldapConfiguration): void
    {
        $this->ldapServer = $this->ldapSettings->buildServers($ldapConfiguration);
        $this->ldapConfig = $this->ldapSettings->buildConfig();
    }

    /**
     * Returns the LDAP mapping configuration.
     *
     * @return string[]
     */
    public function getLdapMapping(): array
    {
        return $this->ldapSettings->getLdapMapping();
    }

    /**
     * Returns the LDAP options configuration.
     *
     * @return array<string, mixed>
     */
    public function getLdapOptions(): array
    {
        return $this->ldapSettings->getLdapOptions();
    }

    /**
     * Returns the LDAP group configuration.
     *
     * @return array<string, mixed>
     */
    public function getLdapGroupConfig(): array
    {
        return $this->ldapSettings->getLdapGroupConfig();
    }

    /**
     * Returns the LDAP configuration.
     *
     * @return array<string, mixed>
     */
    public function getLdapConfig(): array
    {
        return $this->ldapConfig;
    }

    /**
     * Returns the LDAP server(s).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getLdapServer(): array
    {
        return $this->ldapServer;
    }

    public function isLdapActive(): bool
    {
        return $this->ldapSettings->isActive();
    }

    public function isElasticsearchActive(): bool
    {
        return $this->searchSettings->isElasticsearchActive();
    }

    public function isSignInWithMicrosoftActive(): bool
    {
        return $this->securitySettings->isSignInWithMicrosoftActive();
    }

    public function isSignInWithKeycloakActive(): bool
    {
        return $this->securitySettings->isSignInWithKeycloakActive();
    }

    public function isSignInWithOidcActive(): bool
    {
        return $this->securitySettings->isSignInWithOidcActive();
    }

    /**
     * Sets the Elasticsearch client instance.
     */
    public function setElasticsearch(Client $esClient): void
    {
        $this->config['core.elasticsearch'] = $esClient;
    }

    /**
     * Returns the Elasticsearch client instance.
     */
    public function getElasticsearch(): Client
    {
        return $this->runtimeObject('core.elasticsearch', Client::class);
    }

    /**
     * Returns true if an Elasticsearch client instance has been registered.
     */
    public function hasElasticsearch(): bool
    {
        return ($this->config['core.elasticsearch'] ?? null) instanceof Client;
    }

    public function setOpenSearch(\OpenSearch\Client $osClient): void
    {
        $this->config['core.opensearch'] = $osClient;
    }

    public function getOpenSearch(): \OpenSearch\Client
    {
        return $this->runtimeObject('core.opensearch', \OpenSearch\Client::class);
    }

    /**
     * Returns true if an OpenSearch client instance has been registered.
     */
    public function hasOpenSearch(): bool
    {
        return ($this->config['core.opensearch'] ?? null) instanceof \OpenSearch\Client;
    }

    /**
     * Sets the Elasticsearch configuration.
     */
    public function setElasticsearchConfig(ElasticsearchConfiguration $elasticsearchConfiguration): void
    {
        $this->config['core.elasticsearchConfig'] = $elasticsearchConfiguration;
    }

    /**
     * Returns the Elasticsearch configuration.
     */
    public function getElasticsearchConfig(): ElasticsearchConfiguration
    {
        return $this->runtimeObject('core.elasticsearchConfig', ElasticsearchConfiguration::class);
    }

    public function setOpenSearchConfig(OpenSearchConfiguration $openSearchConfiguration): void
    {
        $this->config['core.openSearchConfig'] = $openSearchConfiguration;
    }

    public function getOpenSearchConfig(): OpenSearchConfiguration
    {
        return $this->runtimeObject('core.openSearchConfig', OpenSearchConfiguration::class);
    }

    /**
     * Sets the Translation Provider instance.
     */
    public function setTranslationProvider(TranslationProviderInterface $provider): void
    {
        $this->config['core.translationProvider'] = $provider;
    }

    /**
     * Returns the Translation Provider instance.
     */
    public function getTranslationProvider(): ?TranslationProviderInterface
    {
        // Lazy initialization: If not set yet and configuration exists, try to initialize
        if (
            (
                !array_key_exists('core.translationProvider', $this->config)
                || $this->config['core.translationProvider'] === null
            )
            && $this->get('translation.provider') !== 'none'
        ) {
            $this->initializeTranslationProvider();
        }

        $provider = $this->config['core.translationProvider'] ?? null;

        return $provider instanceof TranslationProviderInterface ? $provider : null;
    }

    /**
     * Initialize the translation provider based on configuration.
     */
    private function initializeTranslationProvider(): void
    {
        try {
            // Get HTTP client from service container if available
            $container = $this->config['core.container'] ?? null;
            if ($container instanceof ContainerInterface && $container->has('phpmyfaq.http-client')) {
                $httpClient = $container->get('phpmyfaq.http-client');
                if (!$httpClient instanceof HttpClientInterface) {
                    return;
                }

                $provider = TranslationProviderFactory::create($this, $httpClient);
                if ($provider !== null) {
                    $this->config['core.translationProvider'] = $provider;
                }
            }
        } catch (\Exception $e) {
            $this->getLogger()->error('Failed to initialize translation provider: ' . $e->getMessage());
        }
    }

    /**
     * Adds a configuration item for the database.
     */
    public function add(string $name, mixed $value): bool
    {
        // get() loads the configuration from the store when it is not in memory yet,
        // so a key seeded by the installer is never inserted twice by a migration.
        if ($this->get($name) === null) {
            return $this->configurationRepository->insert($name, (string) $value);
        }

        return true;
    }

    /**
     * Deletes a configuration item for the database. The item is also forgotten in memory, so a
     * later get() or add() in the same request does not see the deleted value.
     */
    public function delete(string $name): bool
    {
        if (!$this->configurationRepository->delete($name)) {
            return false;
        }

        unset($this->config[$name]);

        return true;
    }

    /**
     * Brings the configuration caches in line with the database after the configuration table
     * was changed behind the store, for example by a restored backup.
     */
    public function refreshStorageCaches(): void
    {
        $this->configurationRepository->refreshCaches();
    }

    /**
     * Renames a configuration key for the database.
     */
    public function rename(string $currentKey, string $newKey): bool
    {
        return $this->configurationRepository->renameKey($currentKey, $newKey);
    }

    /**
     * Updates all configuration items.
     *
     * @param array<string, string|null> $newConfigs Array with new configuration values
     */
    public function update(array $newConfigs): bool
    {
        $runtimeConfigs = [
            'core.database',
            'core.instance',
            'core.language',
            'core.ldapServer',
            'core.ldapConfig',
            'core.elasticsearch',
            'core.opensearch',
            'core.elasticsearchConfig',
            'core.openSearchConfig',
            'core.translationProvider',
            'core.pluginManager',
            'core.container',
            'core.eventDispatcher',
            'core.domainEventDispatcher',
        ];

        // Internal updater state that must never be writable through the bulk
        // configuration API. The legitimate updater writes this via set() after
        // verifying the downloaded package; allowing it here would let an admin
        // point the updater at an arbitrary, unverified ZIP (RCE).
        $protectedConfigs = [
            'upgrade.lastDownloadedPackage',
        ];

        // Only configuration names that already exist are updated, compared
        // byte for byte. The UPDATE query matches config_name loosely (the key
        // is trimmed, and MySQL/MariaDB *_ci collations ignore case and
        // accents), so " upgrade.lastDownloadedPackage" or
        // "Upgrade.lastDownloadedPackage" would otherwise slip past the strict
        // checks below and still hit the protected row.
        $knownConfigs = [];
        foreach ($this->configurationRepository->fetchAll() as $row) {
            $knownConfigs[(string) $row->config_name] = true;
        }

        foreach ($newConfigs as $name => $value) {
            if (!array_key_exists($name, $knownConfigs)) {
                continue;
            }

            // Plugin settings are written by PluginSettings and the plugin's own context only: the
            // plugin settings route is for super admins and checks every value by its type.
            if (str_starts_with($name, 'plugin.')) {
                continue;
            }

            if (
                !(
                    !hash_equals($name, user_string: 'main.phpMyFAQToken')
                    && !in_array($name, $runtimeConfigs, strict: true)
                    && !in_array($name, $protectedConfigs, strict: true)
                )
            ) {
                continue;
            }

            $this->configurationRepository->updateConfigValue($name, $value ?? '');
            if (array_key_exists($name, $this->config) && $this->config[$name] !== null) {
                unset($this->config[$name]);
            }
        }

        return true;
    }

    /**
     * Updates main.referenceUrl in media objects in faqs.
     *
     * @param string $oldUrl Old main.referenceUrl
     * @param string $newUrl New main.referenceUrl
     * @return bool true|false
     */
    public function replaceMainReferenceUrl(string $oldUrl, string $newUrl): bool
    {
        $contentItems = $this->configurationRepository->getFaqDataContents();

        foreach ($contentItems as $contentItem) {
            $content = (string) $contentItem->content;
            if (!str_contains($content, $oldUrl)) {
                continue;
            }

            $this->configurationRepository->updateFaqDataContentById(
                (int) $contentItem->id,
                (string) $contentItem->lang,
                str_replace($oldUrl, $newUrl, $content),
            );
        }

        return true;
    }

    /**
     * Returns an array with allowed media hosts for records
     *
     * @return string[]
     */
    public function getAllowedMediaHosts(): array
    {
        return $this->urlSettings->getAllowedMediaHosts();
    }

    public function getCustomCss(): string
    {
        return $this->layoutSettings->getCustomCss();
    }

    /**
     * The Symfony dispatcher of this configuration. Domain events are dispatched on it.
     */
    public function getEventDispatcher(): EventDispatcherInterface
    {
        $eventDispatcher = $this->config['core.eventDispatcher'] ?? null;
        if (!$eventDispatcher instanceof EventDispatcherInterface) {
            $eventDispatcher = new EventDispatcher();
            $this->config['core.eventDispatcher'] = $eventDispatcher;
        }

        return $eventDispatcher;
    }

    public function setDomainEventDispatcher(DispatchesDomainEvents $dispatcher): void
    {
        $this->config['core.domainEventDispatcher'] = $dispatcher;
    }

    /**
     * Built on first use: most requests dispatch no domain event. The domain subscribers of the
     * active plugins are added here, so they exist before the first event is dispatched. This may
     * run in the middle of a login or a write, so nothing of it throws: whatever a plugin does
     * wrong is logged, and the dispatcher always comes back with the core subscribers and the
     * plugin subscribers added before the failure.
     *
     * While the plugins are being loaded, or while this dispatcher is being built, a plugin that
     * asks for the dispatcher gets a bare one that is not kept: the real one is built and kept once
     * the plugins are loaded, so it is never left without the subscribers of later plugins.
     */
    public function getDomainEventDispatcher(): DispatchesDomainEvents
    {
        $dispatcher = $this->config['core.domainEventDispatcher'] ?? null;
        if ($dispatcher instanceof DispatchesDomainEvents) {
            return $dispatcher;
        }

        $dispatcher = $this->createDomainEventDispatcher();
        if ($this->buildingDomainEventDispatcher) {
            return $dispatcher;
        }

        $this->buildingDomainEventDispatcher = true;
        try {
            $complete = $this->wirePluginSubscribers($dispatcher);
        } finally {
            $this->buildingDomainEventDispatcher = false;
        }

        if ($complete) {
            $this->config['core.domainEventDispatcher'] = $dispatcher;
        }

        return $dispatcher;
    }

    /**
     * Asynchronous listeners go through the database queue.
     */
    private function createDomainEventDispatcher(): DomainEventDispatcher
    {
        return new DomainEventDispatcher(
            $this->getEventDispatcher(),
            $this->getLogger(),
            new QueuedEvents(new DatabaseMessageBus(new DatabaseTransport($this))),
        );
    }

    /**
     * @return bool false when the plugins are being loaded right now: the dispatcher is not complete
     */
    private function wirePluginSubscribers(DomainEventDispatcher $dispatcher): bool
    {
        try {
            $logger = new NonThrowingLogger($this->getLogger());
            $pluginManager = $this->getPluginManager();
            if ($pluginManager->isLoading()) {
                return false;
            }

            new PluginSubscriberWiring($logger)->wireDomainSubscribers($pluginManager->registrations(), $dispatcher);
        } catch (Throwable $throwable) {
            $this->reportPluginWiringFailure($throwable);
        }

        return true;
    }

    private function reportPluginWiringFailure(Throwable $throwable): void
    {
        $message = 'The subscribers of the active plugins could not be wired: ' . $throwable->getMessage();

        try {
            new NonThrowingLogger($this->getLogger())->error($message, ['exception' => $throwable]);
        } catch (Throwable) {
            error_log('phpMyFAQ: ' . $message);
        }
    }

    /**
     * Only constructs the plugin manager. The active plugins are loaded on first use, so building
     * a Configuration never reads the plugin table.
     *
     * @throws PluginException
     */
    public function setPluginManager(): Configuration
    {
        $this->pluginManager = new PluginManager(
            $this,
            PMF_CONTENT_DIR . '/plugins',
            System::getVersion(),
            $this->getEventDispatcher(),
            new PluginPresenceCheck(),
        );

        $this->config['core.pluginManager'] = $this->pluginManager;
        return $this;
    }

    public function getPluginManager(): PluginManager
    {
        return $this->runtimeObject('core.pluginManager', PluginManager::class);
    }

    public function triggerEvent(string $eventName, mixed $data = null): void
    {
        $this->pluginManager->triggerEvent($eventName, $data);
    }

    /**
     * @deprecated since 4.3: plugins of API v2 declare settings with PluginRegistrar::addSetting()
     */
    public function getPluginConfig(string $pluginName): ?PluginConfigurationInterface
    {
        return $this->pluginManager->getPluginConfig($pluginName);
    }
}
