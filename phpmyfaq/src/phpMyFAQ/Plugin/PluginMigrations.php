<?php

/**
 * Runs and reverts the database migrations of plugins.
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

use InvalidArgumentException;
use phpMyFAQ\Configuration;
use phpMyFAQ\Setup\Migration\MigrationExecutor;
use phpMyFAQ\Setup\Migration\MigrationInterface;
use phpMyFAQ\Setup\Migration\MigrationTracker;
use phpMyFAQ\Setup\Migration\Operations\OperationRecorder;
use Throwable;

/**
 * A migration is plugin code: whatever it throws, also from getVersion() or getDescription(), is
 * returned as an error message and never reaches the caller.
 */
final readonly class PluginMigrations
{
    public function __construct(
        private Configuration $configuration,
        private MigrationTracker $tracker,
        private MigrationExecutor $executor,
    ) {
    }

    /**
     * Runs the migrations that are not applied yet, in the given order. Stops at the first failure;
     * what ran before stays applied and is skipped by the next call.
     *
     * @param list<MigrationInterface> $migrations
     * @return string|null what failed, or null when every migration is applied
     */
    public function up(PluginManifest $manifest, array $migrations): ?string
    {
        if ($migrations === []) {
            return null;
        }

        try {
            $this->tracker->ensureTableExists();
        } catch (Throwable $throwable) {
            return 'The migration table could not be created: ' . $throwable->getMessage();
        }

        foreach ($migrations as $migration) {
            $error = $this->apply($manifest, $migration);
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    /**
     * Reverts the applied migrations in reverse order. Stops at the first failure; the record of
     * the failing migration is kept, so the next call tries it again.
     *
     * @param list<MigrationInterface> $migrations
     * @return string|null what failed, or null when every migration is reverted
     */
    public function down(PluginManifest $manifest, array $migrations): ?string
    {
        try {
            return $this->revertAll($manifest, $migrations);
        } catch (Throwable $throwable) {
            return sprintf(
                'The migrations of plugin "%s" could not be reverted: %s',
                $manifest->name,
                $throwable->getMessage(),
            );
        }
    }

    /**
     * @param list<MigrationInterface> $migrations
     */
    private function revertAll(PluginManifest $manifest, array $migrations): ?string
    {
        if ($migrations === [] || !$this->tracker->tableExists()) {
            return null;
        }

        foreach (array_reverse($migrations) as $migration) {
            try {
                $scoped = new ScopedPluginMigration($manifest->slug(), $migration);
            } catch (InvalidArgumentException) {
                // A migration with such a key was never applied
                continue;
            } catch (Throwable $throwable) {
                return sprintf('A migration of plugin "%s" failed: %s', $manifest->name, $throwable->getMessage());
            }

            if (!$this->tracker->isApplied($scoped->getVersion())) {
                continue;
            }

            $error = $this->revert($scoped);
            if ($error !== null) {
                return sprintf('Reverting migration "%s" failed: %s', $scoped->getVersion(), $error);
            }

            $this->tracker->removeMigration($scoped->getVersion());
            if ($this->tracker->isApplied($scoped->getVersion())) {
                return sprintf(
                    'Migration "%s" was reverted, but its record could not be removed from faqmigrations.',
                    $scoped->getVersion(),
                );
            }
        }

        return null;
    }

    /**
     * Removes every tracking record of the plugin. Used when the plugin is gone and its migrations
     * can no longer be reverted. Matches the exact prefix "plugin.<slug>.", so the records of
     * "reading-time-pro" or "readingtime" stay when "reading-time" is forgotten.
     *
     * @return bool false when the slug is empty or a record is still there afterwards
     */
    public function forget(string $slug): bool
    {
        if ($slug === '') {
            return false;
        }

        try {
            return $this->forgetRecords($slug);
        } catch (Throwable) {
            return false;
        }
    }

    private function forgetRecords(string $slug): bool
    {
        if (!$this->tracker->tableExists()) {
            return true;
        }

        $prefix = 'plugin.' . $slug . '.';
        $forgotten = true;
        foreach ($this->tracker->getAppliedVersions() as $version) {
            if (!str_starts_with($version, $prefix)) {
                continue;
            }

            $this->tracker->removeMigration($version);
            $forgotten = !$this->tracker->isApplied($version) && $forgotten;
        }

        return $forgotten;
    }

    private function apply(PluginManifest $manifest, MigrationInterface $migration): ?string
    {
        try {
            $scoped = new ScopedPluginMigration($manifest->slug(), $migration);
            if ($this->tracker->isApplied($scoped->getVersion())) {
                return null;
            }

            $result = $this->executor->executeMigration($scoped);
        } catch (Throwable $throwable) {
            return sprintf('A migration of plugin "%s" failed: %s', $manifest->name, $throwable->getMessage());
        }

        if ($result->isSuccess()) {
            return null;
        }

        return sprintf(
            'Migration "%s" failed: %s',
            $scoped->getVersion(),
            $result->getErrorMessage() ?? 'unknown error',
        );
    }

    private function revert(ScopedPluginMigration $migration): ?string
    {
        try {
            $recorder = new OperationRecorder($this->configuration);
            $migration->down($recorder);

            foreach ($recorder->getOperations() as $operation) {
                if (!$operation->execute()) {
                    return 'operation "' . $operation->getDescription() . '" failed';
                }
            }
        } catch (Throwable $throwable) {
            return $throwable->getMessage();
        }

        return null;
    }
}
