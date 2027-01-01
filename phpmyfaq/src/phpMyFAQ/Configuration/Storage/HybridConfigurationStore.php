<?php

/**
 * Hybrid configuration storage (database + optional Redis cache)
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
 * @since     2026-02-23
 */

declare(strict_types=1);

namespace phpMyFAQ\Configuration\Storage;

use Psr\Log\LoggerInterface;
use RuntimeException;

readonly class HybridConfigurationStore implements ConfigurationStoreInterface
{
    public function __construct(
        private DatabaseConfigurationStore $databaseConfigurationStore,
        private ConfigurationStorageSettingsResolver $settingsResolver,
        private LoggerInterface $logger,
        private ?FilesystemConfigurationCache $filesystemConfigurationCache = null,
    ) {
    }

    public function updateConfigValue(string $key, string $value): bool
    {
        $result = $this->databaseConfigurationStore->updateConfigValue($key, $value);
        if (!$result) {
            return false;
        }

        $redisStore = $this->resolveRedisStore();
        if ($redisStore !== null) {
            try {
                $redisStore->updateConfigValue($key, $value);
            } catch (RuntimeException $exception) {
                $this->logger->warning('Failed to update configuration key in Redis storage.', [
                    'key' => $key,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $this->filesystemConfigurationCache?->clear();

        return true;
    }

    /**
     * @return array<int, \stdClass>
     */
    public function fetchAll(): array
    {
        $cachedRows = $this->filesystemConfigurationCache?->read();
        if ($cachedRows !== null) {
            return $cachedRows;
        }

        $redisStore = $this->resolveRedisStore();
        if ($redisStore !== null) {
            try {
                $rows = $redisStore->fetchAll();
                if ($rows !== []) {
                    $this->filesystemConfigurationCache?->warm($rows);
                    return $rows;
                }
            } catch (RuntimeException $exception) {
                $this->logger->warning('Failed to fetch configuration from Redis storage.', [
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $rows = $this->databaseConfigurationStore->fetchAll();

        if ($redisStore !== null && $rows !== []) {
            try {
                $redisStore->warmFromRows($rows);
            } catch (RuntimeException $exception) {
                $this->logger->warning('Failed to warm Redis configuration storage from database.', [
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $this->filesystemConfigurationCache?->warm($rows);

        return $rows;
    }

    public function insert(string $name, string $value): bool
    {
        $result = $this->databaseConfigurationStore->insert($name, $value);
        if (!$result) {
            return false;
        }

        $redisStore = $this->resolveRedisStore();
        if ($redisStore !== null) {
            try {
                $redisStore->insert($name, $value);
            } catch (RuntimeException $exception) {
                $this->logger->warning('Failed to insert configuration key into Redis storage.', [
                    'key' => $name,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $this->filesystemConfigurationCache?->clear();

        return true;
    }

    public function delete(string $name): bool
    {
        $result = $this->databaseConfigurationStore->delete($name);
        if (!$result) {
            return false;
        }

        $redisStore = $this->resolveRedisStore();
        if ($redisStore !== null) {
            try {
                $redisStore->delete($name);
            } catch (RuntimeException $exception) {
                $this->logger->warning('Failed to delete configuration key from Redis storage.', [
                    'key' => $name,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $this->filesystemConfigurationCache?->clear();

        return true;
    }

    public function renameKey(string $currentKey, string $newKey): bool
    {
        $result = $this->databaseConfigurationStore->renameKey($currentKey, $newKey);
        if (!$result) {
            return false;
        }

        $redisStore = $this->resolveRedisStore();
        if ($redisStore !== null) {
            try {
                $redisStore->renameKey($currentKey, $newKey);
            } catch (RuntimeException $exception) {
                $this->logger->warning('Failed to rename configuration key in Redis storage.', [
                    'currentKey' => $currentKey,
                    'newKey' => $newKey,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $this->filesystemConfigurationCache?->clear();

        return true;
    }

    /**
     * For rows that were changed behind the store, for example by a restored backup: clears the
     * filesystem cache and replaces the Redis hash with the rows of the database.
     */
    public function refreshCaches(): void
    {
        $this->filesystemConfigurationCache?->clear();

        $redisStore = $this->resolveRedisStore();
        if ($redisStore === null) {
            return;
        }

        try {
            if (!$redisStore->warmFromRows($this->databaseConfigurationStore->fetchAll())) {
                throw new RuntimeException('Redis did not replace the configuration hash.');
            }
        } catch (RuntimeException $exception) {
            $this->logger->warning('Failed to refresh Redis configuration storage from database.', [
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function resolveRedisStore(): ?RedisConfigurationStore
    {
        $settings = $this->settingsResolver->resolve();
        if (!$settings->enabled) {
            return null;
        }

        return new RedisConfigurationStore($settings);
    }
}
