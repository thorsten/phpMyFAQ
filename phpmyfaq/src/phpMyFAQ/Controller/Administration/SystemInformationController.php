<?php

/**
 * The Administration System Information Controller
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

use Elastic\Elasticsearch\Exception\ClientResponseException;
use Elastic\Elasticsearch\Exception\ServerResponseException;
use Elastic\Elasticsearch\Response\Elasticsearch;
use phpMyFAQ\Administration\TranslationStatistics;
use phpMyFAQ\Configuration\Storage\ConfigurationStorageSettingsResolver;
use phpMyFAQ\Configuration\Storage\DatabaseConfigurationStore;
use phpMyFAQ\Configuration\Storage\RedisConfigurationStore;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\System;
use phpMyFAQ\Translation;
use phpMyFAQ\Twig\Extensions\LanguageCodeTwigExtension;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Extension\AttributeExtension;

final class SystemInformationController extends AbstractAdministrationController
{
    public function __construct(
        private readonly System $system,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/system', name: 'admin.system', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function index(Request $request): Response
    {
        $faqSystem = $this->system;

        $esInformation = 'n/a';
        if ((bool) $this->configuration->get(item: 'search.enableElasticsearch')) {
            try {
                $esFullInformation = $this->configuration->getElasticsearch()->info();
                $esVersion = $esFullInformation instanceof Elasticsearch ? $esFullInformation['version'] : null;
                $esInformation = is_array($esVersion) ? (string) ($esVersion['number'] ?? 'n/a') : 'n/a';
            } catch (ClientResponseException|ServerResponseException $e) {
                $this->configuration->getLogger()->error('Error while fetching Elasticsearch information', [$e->getMessage()]);
            }
        }

        $openSearchInformation = 'n/a';
        if ((bool) $this->configuration->get(item: 'search.enableOpenSearch')) {
            try {
                $openSearchFullInformation = $this->configuration->getOpenSearch()->info();
                $openSearchVersion = $openSearchFullInformation['version'] ?? null;
                $openSearchInformation = is_array($openSearchVersion)
                    ? (string) ($openSearchVersion['number'] ?? 'n/a')
                    : 'n/a';
            } catch (\Throwable $throwable) {
                $this->configuration->getLogger()->error('Error while fetching OpenSearch information', [$throwable->getMessage()]);
            }
        }

        $redisInformation = 'n/a';
        if (extension_loaded('redis')) {
            try {
                $databaseStore = new DatabaseConfigurationStore($this->configuration->getDb());
                $settingsResolver = new ConfigurationStorageSettingsResolver(
                    $databaseStore,
                    ConfigurationStorageSettingsResolver::instanceIdentity('faqconfig'),
                );
                $settings = $settingsResolver->resolve();

                if ($settings->enabled) {
                    $redisStore = new RedisConfigurationStore($settings);
                    $redisInformation = $redisStore->getInstalledRedisVersion();
                }
            } catch (\Throwable $throwable) {
                $redisInformation = 'n/a (' . $throwable->getMessage() . ')';
            }
        }

        $translationInformation = new TranslationStatistics();
        $translationStatistics = $translationInformation->getStatistics();

        $this->addExtension(new AttributeExtension(LanguageCodeTwigExtension::class));
        return $this->render('@admin/configuration/system.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'adminHeaderSystemInfo' => Translation::get(key: 'ad_system_info'),
            'systemInformation' => [
                'phpMyFAQ Version' => $faqSystem->getVersion(),
                'phpMyFAQ API Version' => $faqSystem->getApiVersion(),
                'phpMyFAQ Plugin API Version' => $faqSystem->getPluginVersion(),
                'phpMyFAQ MCP Server Version' => $faqSystem->getMcpServerVersion(),
                'phpMyFAQ Installation Path' => dirname((string) $request->server->get('SCRIPT_FILENAME'), levels: 2),
                'Web server software' => $request->server->get('SERVER_SOFTWARE'),
                'Web server document root' => $request->server->get('DOCUMENT_ROOT'),
                'Web server Interface' => strtoupper(PHP_SAPI),
                'PHP Version' => PHP_VERSION,
                'PHP Extensions' => implode(', ', get_loaded_extensions()),
                'Database Driver' => Database::getType(),
                'Database Server Version' => $this->configuration->getDb()->serverVersion(),
                'Database Client Version' => $this->configuration->getDb()->clientVersion(),
                'Elasticsearch Version' => $esInformation,
                'OpenSearch Version' => $openSearchInformation,
                'Redis Version' => $redisInformation,
            ],
            'translationInformation' => $translationStatistics,
        ]);
    }
}
