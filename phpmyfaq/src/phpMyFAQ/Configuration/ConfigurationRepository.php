<?php

/**
 * The configuration repository class
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2025-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2025-11-03
 */

declare(strict_types=1);

namespace phpMyFAQ\Configuration;

use phpMyFAQ\Configuration as CoreConfiguration;
use phpMyFAQ\Configuration\Storage\ConfigurationStorageSettingsResolver;
use phpMyFAQ\Configuration\Storage\DatabaseConfigurationStore;
use phpMyFAQ\Configuration\Storage\FilesystemConfigurationCache;
use phpMyFAQ\Configuration\Storage\HybridConfigurationStore;
use phpMyFAQ\Database;
use phpMyFAQ\Environment;
use phpMyFAQ\System;

class ConfigurationRepository
{
    private DatabaseConfigurationStore $databaseConfigurationStore;

    private HybridConfigurationStore $hybridConfigurationStore;

    public function __construct(
        private CoreConfiguration $coreConfiguration,
        string $tableName = 'faqconfig',
    ) {
        $this->databaseConfigurationStore = new DatabaseConfigurationStore(
            $this->coreConfiguration->getDb(),
            $tableName,
        );
        $instanceIdentity = ConfigurationStorageSettingsResolver::instanceIdentity($tableName);
        $settingsResolver = new ConfigurationStorageSettingsResolver(
            $this->databaseConfigurationStore,
            $instanceIdentity,
        );
        $this->hybridConfigurationStore = new HybridConfigurationStore(
            $this->databaseConfigurationStore,
            $settingsResolver,
            $this->coreConfiguration->getLogger(),
            FilesystemConfigurationCache::createIfEnabled(
                debug: Environment::isDebugMode() || System::isDevelopmentVersion(),
                enabled: Environment::get('CONFIG_CACHE_ENABLED'),
                cacheDir: PMF_CONTENT_DIR . '/core/cache',
                identity: $instanceIdentity,
            ),
        );
    }

    public function updateConfigValue(string $key, string $value): bool
    {
        return $this->hybridConfigurationStore->updateConfigValue($key, $value);
    }

    /**
     * @return array<int, \stdClass>
     */
    public function fetchAll(): array
    {
        return $this->hybridConfigurationStore->fetchAll();
    }

    public function insert(string $name, string $value): bool
    {
        return $this->hybridConfigurationStore->insert($name, $value);
    }

    public function delete(string $name): bool
    {
        return $this->hybridConfigurationStore->delete($name);
    }

    public function renameKey(string $currentKey, string $newKey): bool
    {
        return $this->hybridConfigurationStore->renameKey($currentKey, $newKey);
    }

    public function refreshCaches(): void
    {
        $this->hybridConfigurationStore->refreshCaches();
    }

    /**
     * @return array<int, \stdClass>
     */
    public function getFaqDataContents(): array
    {
        $sql = <<<'SQL'
                SELECT id, lang, content FROM %sfaqdata
            SQL;
        $query = sprintf($sql, Database::getTablePrefix());
        $response = $this->coreConfiguration->getDb()->query($query);
        $rows = $this->coreConfiguration->getDb()->fetchAll($response);
        return is_array($rows) ? $rows : [];
    }

    public function updateFaqDataContentById(int $faqId, string $lang, string $newContent): bool
    {
        $sql = <<<'SQL'
                UPDATE %sfaqdata SET content='%s' WHERE id=%d AND lang='%s'
            SQL;
        $query = sprintf(
            $sql,
            Database::getTablePrefix(),
            $this->coreConfiguration->getDb()->escape($newContent),
            $faqId,
            $this->coreConfiguration->getDb()->escape($lang),
        );
        return (bool) $this->coreConfiguration->getDb()->query($query);
    }
}
