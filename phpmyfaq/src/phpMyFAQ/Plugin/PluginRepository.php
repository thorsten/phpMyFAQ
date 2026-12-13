<?php

/**
 * The plugin repository: all SQL for the faqplugins table.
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
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final readonly class PluginRepository
{
    private const string COLUMNS = 'name, version, state, installed_at, updated_at, deactivation_reason, manifest_hash, load_failures';

    /** Length of the deactivation_reason column. */
    private const int REASON_MAX_LENGTH = 255;

    public function __construct(
        private Configuration $configuration,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @return list<InstalledPlugin>
     */
    public function all(): array
    {
        return $this->fetch(sprintf(
            'SELECT %s FROM %sfaqplugins ORDER BY name ASC',
            self::COLUMNS,
            Database::getTablePrefix(),
        ));
    }

    /**
     * @return list<InstalledPlugin>
     */
    public function active(): array
    {
        return $this->fetch(sprintf(
            "SELECT %s FROM %sfaqplugins WHERE state = '%s' ORDER BY name ASC",
            self::COLUMNS,
            Database::getTablePrefix(),
            PluginState::Active->value,
        ));
    }

    public function find(string $name): ?InstalledPlugin
    {
        $plugins = $this->fetch(sprintf(
            "SELECT %s FROM %sfaqplugins WHERE name = '%s'",
            self::COLUMNS,
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($name),
        ));

        return $plugins[0] ?? null;
    }

    /**
     * The slug is derived from the name and not stored, so the lookup compares the slug of every readable row.
     */
    public function findBySlug(string $slug): ?InstalledPlugin
    {
        foreach ($this->all() as $plugin) {
            if (PluginManifest::slugOf($plugin->name) === $slug) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * Records a plugin as installed (inactive). Refused when the name is stored already or when another stored
     * name has the same slug: the slug prefixes settings, rights, routes and the Twig namespace.
     */
    public function add(string $name, string $version, string $manifestHash): bool
    {
        $slug = PluginManifest::slugOf($name);
        foreach ($this->storedNames() as $storedName) {
            if ($storedName === $name || PluginManifest::slugOf($storedName) === $slug) {
                return false;
            }
        }

        $databaseDriver = $this->configuration->getDb();
        $now = date(DATE_ATOM);

        return (bool) $databaseDriver->query(sprintf(
            "INSERT INTO %sfaqplugins (%s) VALUES ('%s', '%s', '%s', '%s', '%s', '', '%s', 0)",
            Database::getTablePrefix(),
            self::COLUMNS,
            $databaseDriver->escape($name),
            $databaseDriver->escape($version),
            PluginState::Installed->value,
            $now,
            $now,
            $databaseDriver->escape($manifestHash),
        ));
    }

    public function changeState(string $name, PluginState $state, string $reason = ''): bool
    {
        $databaseDriver = $this->configuration->getDb();

        return (bool) $databaseDriver->query(sprintf(
            "UPDATE %sfaqplugins SET state = '%s', deactivation_reason = '%s', updated_at = '%s' WHERE name = '%s'",
            Database::getTablePrefix(),
            $state->value,
            $databaseDriver->escape(substr($reason, offset: 0, length: self::REASON_MAX_LENGTH)),
            date(DATE_ATOM),
            $databaseDriver->escape($name),
        ));
    }

    public function changeVersion(string $name, string $version, string $manifestHash): bool
    {
        $databaseDriver = $this->configuration->getDb();

        return (bool) $databaseDriver->query(sprintf(
            "UPDATE %sfaqplugins SET version = '%s', manifest_hash = '%s', updated_at = '%s' WHERE name = '%s'",
            Database::getTablePrefix(),
            $databaseDriver->escape($version),
            $databaseDriver->escape($manifestHash),
            date(DATE_ATOM),
            $databaseDriver->escape($name),
        ));
    }

    /**
     * @return int the number of consecutive failures now stored; 0 when the plugin is unknown
     */
    public function recordLoadFailure(string $name): int
    {
        $databaseDriver = $this->configuration->getDb();
        $databaseDriver->query(sprintf(
            "UPDATE %sfaqplugins SET load_failures = load_failures + 1 WHERE name = '%s'",
            Database::getTablePrefix(),
            $databaseDriver->escape($name),
        ));

        return $this->find($name)->loadFailures ?? 0;
    }

    public function resetLoadFailures(string $name): bool
    {
        $databaseDriver = $this->configuration->getDb();

        return (bool) $databaseDriver->query(sprintf(
            "UPDATE %sfaqplugins SET load_failures = 0 WHERE name = '%s'",
            Database::getTablePrefix(),
            $databaseDriver->escape($name),
        ));
    }

    public function remove(string $name): bool
    {
        $databaseDriver = $this->configuration->getDb();

        return (bool) $databaseDriver->query(sprintf(
            "DELETE FROM %sfaqplugins WHERE name = '%s'",
            Database::getTablePrefix(),
            $databaseDriver->escape($name),
        ));
    }

    /**
     * Every stored name, also of a row whose state is unreadable. A failing query reads as no names.
     *
     * @return list<string>
     */
    private function storedNames(): array
    {
        $databaseDriver = $this->configuration->getDb();
        $result = $databaseDriver->query(sprintf('SELECT name FROM %sfaqplugins', Database::getTablePrefix()));
        if ($result === false || $result === null) {
            return [];
        }

        $names = [];
        $row = $databaseDriver->fetchObject($result);
        while (is_object($row)) {
            $names[] = (string) $row->name;
            $row = $databaseDriver->fetchObject($result);
        }

        return $names;
    }

    /**
     * A failing query (the table does not exist before the update to 4.3 ran) reads as no plugins. A row with an
     * unknown state is skipped and logged, so a row edited by hand never becomes an active plugin.
     *
     * @return list<InstalledPlugin>
     */
    private function fetch(string $query): array
    {
        $databaseDriver = $this->configuration->getDb();
        $result = $databaseDriver->query($query);
        if ($result === false || $result === null) {
            return [];
        }

        $plugins = [];
        for (
            $row = $databaseDriver->fetchObject($result);
            is_object($row);
            $row = $databaseDriver->fetchObject($result)
        ) {
            $state = PluginState::tryFrom((string) ($row->state ?? ''));
            if (!$state instanceof PluginState) {
                $this->logger->warning('Plugin row skipped: unknown state', [
                    'plugin' => (string) $row->name,
                    'state' => (string) ($row->state ?? ''),
                ]);
                continue;
            }

            $plugins[] = new InstalledPlugin(
                name: (string) $row->name,
                version: (string) $row->version,
                state: $state,
                timestamps: new PluginTimestamps((string) $row->installed_at, (string) $row->updated_at),
                deactivationReason: (string) ($row->deactivation_reason ?? ''),
                manifestHash: (string) $row->manifest_hash,
                loadFailures: (int) $row->load_failures,
            );
        }

        return $plugins;
    }
}
