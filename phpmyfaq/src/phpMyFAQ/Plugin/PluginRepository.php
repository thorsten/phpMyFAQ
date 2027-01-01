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
 * @copyright 2026-2027 phpMyFAQ Team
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
use Throwable;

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
     * @throws PluginRegistryUnreadable when the table cannot be read
     */
    public function all(): array
    {
        return $this->lookUp('SELECT all', sprintf(
            'SELECT %s FROM %sfaqplugins ORDER BY name ASC',
            self::COLUMNS,
            Database::getTablePrefix(),
        ));
    }

    /**
     * Lenient on purpose: the bootstrap calls this on every request, also on an installation whose
     * update to 4.3 has not created the table yet. A failed query reads as no active plugin and is
     * logged; it never breaks the request.
     *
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

    /**
     * @throws PluginRegistryUnreadable when the table cannot be read
     */
    public function find(string $name): ?InstalledPlugin
    {
        $plugins = $this->lookUp('SELECT by name', sprintf(
            "SELECT %s FROM %sfaqplugins WHERE name = '%s'",
            self::COLUMNS,
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($name),
        ));

        return $plugins[0] ?? null;
    }

    /**
     * The slug is derived from the name and not stored, so the lookup compares the slug of every readable row.
     *
     * @throws PluginRegistryUnreadable when the table cannot be read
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
     *
     * Returns false for a taken name, a taken slug and a failed query alike; a caller that needs the reason calls
     * find() / findBySlug() first. Nothing is inserted when the stored names cannot be read. The slug check and the
     * insert are not atomic: the database layer has no transactions before phpMyFAQ 5.0 and the table has no slug
     * column, so two concurrent installs of names with the same slug can both succeed. The primary key covers only
     * the same name.
     */
    public function add(string $name, string $version, string $manifestHash): bool
    {
        $slug = PluginManifest::slugOf($name);
        $storedNames = $this->storedNames();
        if ($storedNames === null) {
            return false;
        }

        foreach ($storedNames as $storedName) {
            if ($storedName === $name || PluginManifest::slugOf($storedName) === $slug) {
                return false;
            }
        }

        $databaseDriver = $this->configuration->getDb();
        $now = date(DATE_ATOM);

        return $this->write('INSERT', $name, static fn() => $databaseDriver->query(sprintf(
            "INSERT INTO %sfaqplugins (%s) VALUES ('%s', '%s', '%s', '%s', '%s', '', '%s', 0)",
            Database::getTablePrefix(),
            self::COLUMNS,
            $databaseDriver->escape($name),
            $databaseDriver->escape($version),
            PluginState::Installed->value,
            $now,
            $now,
            $databaseDriver->escape($manifestHash),
        )));
    }

    /**
     * Returns true when the statement ran, also when no row matched; a caller checks with find() first.
     */
    public function changeState(string $name, PluginState $state, string $reason = ''): bool
    {
        $databaseDriver = $this->configuration->getDb();

        return $this->write('UPDATE state', $name, static fn() => $databaseDriver->query(sprintf(
            "UPDATE %sfaqplugins SET state = '%s', deactivation_reason = '%s', updated_at = '%s' WHERE name = '%s'",
            Database::getTablePrefix(),
            $state->value,
            // At most 255 bytes: never more characters (MySQL, PostgreSQL) or UTF-16 code units (SQL Server)
            $databaseDriver->escape(Utf8Text::cut($reason, self::REASON_MAX_LENGTH)),
            date(DATE_ATOM),
            $databaseDriver->escape($name),
        )));
    }

    /**
     * Returns true when the statement ran, also when no row matched; a caller checks with find() first.
     */
    public function changeVersion(string $name, string $version, string $manifestHash): bool
    {
        $databaseDriver = $this->configuration->getDb();

        return $this->write('UPDATE version', $name, static fn() => $databaseDriver->query(sprintf(
            "UPDATE %sfaqplugins SET version = '%s', manifest_hash = '%s', updated_at = '%s' WHERE name = '%s'",
            Database::getTablePrefix(),
            $databaseDriver->escape($version),
            $databaseDriver->escape($manifestHash),
            date(DATE_ATOM),
            $databaseDriver->escape($name),
        )));
    }

    /**
     * @return int the number of consecutive failures now stored; 0 when the plugin is unknown
     */
    public function recordLoadFailure(string $name): int
    {
        $databaseDriver = $this->configuration->getDb();
        $this->write('UPDATE load_failures', $name, static fn() => $databaseDriver->query(sprintf(
            "UPDATE %sfaqplugins SET load_failures = load_failures + 1 WHERE name = '%s'",
            Database::getTablePrefix(),
            $databaseDriver->escape($name),
        )));

        try {
            return $this->find($name)->loadFailures ?? 0;
        } catch (PluginRegistryUnreadable) {
            return 0;
        }
    }

    /**
     * Returns true when the statement ran, also when no row matched; a caller checks with find() first.
     */
    public function resetLoadFailures(string $name): bool
    {
        $databaseDriver = $this->configuration->getDb();

        return $this->write('UPDATE load_failures', $name, static fn() => $databaseDriver->query(sprintf(
            "UPDATE %sfaqplugins SET load_failures = 0 WHERE name = '%s'",
            Database::getTablePrefix(),
            $databaseDriver->escape($name),
        )));
    }

    /**
     * Returns true when the statement ran, also when no row matched; a caller checks with find() first.
     */
    public function remove(string $name): bool
    {
        $databaseDriver = $this->configuration->getDb();

        return $this->write('DELETE', $name, static fn() => $databaseDriver->query(sprintf(
            "DELETE FROM %sfaqplugins WHERE name = '%s'",
            Database::getTablePrefix(),
            $databaseDriver->escape($name),
        )));
    }

    /**
     * Every stored name, also of a row whose state is unreadable; null when the query fails.
     *
     * @return list<string>|null
     */
    private function storedNames(): ?array
    {
        $databaseDriver = $this->configuration->getDb();

        try {
            $result = $databaseDriver->query(sprintf('SELECT name FROM %sfaqplugins', Database::getTablePrefix()));
            if ($result === false || $result === null) {
                return null;
            }

            $names = [];
            $row = $databaseDriver->fetchObject($result);
            while (is_object($row)) {
                $names[] = (string) $row->name;
                $row = $databaseDriver->fetchObject($result);
            }
        } catch (Throwable $throwable) {
            $this->logFailure('SELECT names', '', $throwable);

            return null;
        }

        return $names;
    }

    /**
     * A failing query (the table does not exist before the update to 4.3 ran) reads as no plugins and is logged.
     *
     * @return list<InstalledPlugin>
     */
    private function fetch(string $query): array
    {
        try {
            return $this->fetchRows($query) ?? [];
        } catch (Throwable $throwable) {
            $this->logFailure('SELECT active', '', $throwable);

            return [];
        }
    }

    /**
     * A lookup tells "no row" from "could not read": a failed query throws.
     *
     * @return list<InstalledPlugin>
     * @throws PluginRegistryUnreadable
     */
    private function lookUp(string $kind, string $query): array
    {
        try {
            $plugins = $this->fetchRows($query);
        } catch (Throwable $throwable) {
            $this->logFailure($kind, '', $throwable);

            throw new PluginRegistryUnreadable(
                sprintf('The plugin registry (table faqplugins) could not be read (%s).', $kind),
                previous: $throwable,
            );
        }

        if ($plugins === null) {
            throw new PluginRegistryUnreadable(sprintf(
                'The plugin registry (table faqplugins) could not be read (%s).',
                $kind,
            ));
        }

        return $plugins;
    }

    /**
     * A row with an unknown state is skipped and logged, so a row edited by hand never becomes an active plugin.
     *
     * @return list<InstalledPlugin>|null null when the query failed without throwing (Sqlite3)
     */
    private function fetchRows(string $query): ?array
    {
        $databaseDriver = $this->configuration->getDb();
        $result = $databaseDriver->query($query);
        if ($result === false || $result === null) {
            return null;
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

    /**
     * Runs a write. Most drivers throw on a failed statement, Sqlite3 returns false: either way the
     * caller gets false, so the order of a multi-step write holds on every database.
     *
     * @param callable(): mixed $statement
     */
    private function write(string $kind, string $name, callable $statement): bool
    {
        try {
            return !in_array($statement(), [false, null], strict: true);
        } catch (Throwable $throwable) {
            $this->logFailure($kind, $name, $throwable);

            return false;
        }
    }

    private function logFailure(string $kind, string $name, Throwable $throwable): void
    {
        $this->logger->warning('A statement on faqplugins failed.', [
            'statement' => $kind,
            'plugin' => $name,
            'error' => $throwable::class,
        ]);
    }
}
