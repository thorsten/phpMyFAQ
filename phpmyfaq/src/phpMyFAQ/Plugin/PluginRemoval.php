<?php

/**
 * Removes what phpMyFAQ stores for an uninstalled plugin.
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
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Everything is found by the slug of the plugin, so this also works when the directory of the
 * plugin is gone and nothing can be asked from its code. Each prefix "plugin.<slug>." is compared
 * exactly, so removing "faq" never touches "faq-tools" or "faqtools". The directory is deleted
 * last, after every stored record is gone.
 */
final readonly class PluginRemoval
{
    public function __construct(
        private Configuration $configuration,
        private PluginRepository $repository,
        private PluginMigrations $migrations,
        private PluginRightsStore $rights,
        private PluginDirectory $directory,
        private LoggerInterface $logger,
    ) {
    }

    public function removeEverythingStoredFor(string $name): LifecycleOutcome
    {
        $slug = PluginManifest::slugOf($name);

        if (!$this->deleteSettings($slug)) {
            return LifecycleOutcome::refused(LifecycleStep::Settings, sprintf(
                'A setting of plugin "%s" could not be deleted. Uninstall it again.',
                $name,
            ));
        }

        if (!self::succeeded(fn(): bool => $this->rights->removeAllOf($slug))) {
            return LifecycleOutcome::refused(LifecycleStep::Permissions, sprintf(
                'A right of plugin "%s" could not be removed. Uninstall it again.',
                $name,
            ));
        }

        if (!self::succeeded(fn(): bool => $this->migrations->forget($slug))) {
            return LifecycleOutcome::refused(LifecycleStep::Migrations, sprintf(
                'A migration record of plugin "%s" could not be removed. Uninstall it again.',
                $name,
            ));
        }

        if (!self::succeeded(fn(): bool => $this->repository->remove($name))) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf(
                'Plugin "%s" could not be removed from faqplugins. Uninstall it again.',
                $name,
            ));
        }

        $this->logger->info('Plugin uninstalled.', ['plugin' => $name]);

        $problem = $this->directory->remove($name);
        if ($problem !== null) {
            return LifecycleOutcome::refused(LifecycleStep::Files, sprintf(
                'Plugin "%s" is uninstalled, but its directory was not removed: %s',
                $name,
                $problem,
            ));
        }

        return LifecycleOutcome::done();
    }

    private function deleteSettings(string $slug): bool
    {
        if ($slug === '') {
            return false;
        }

        $prefix = 'plugin.' . $slug . '.';
        $deleted = true;

        try {
            foreach (array_keys($this->configuration->getAll()) as $key) {
                if (!str_starts_with($key, $prefix)) {
                    continue;
                }

                $deleted = $this->configuration->delete($key) && $deleted;
            }
        } catch (Throwable) {
            // Most drivers throw on a failed statement
            return false;
        }

        return $deleted;
    }

    /**
     * A write that throws counts as failed, so the order of the removal holds on every driver.
     *
     * @param callable(): bool $write
     */
    private static function succeeded(callable $write): bool
    {
        try {
            return $write();
        } catch (Throwable) {
            return false;
        }
    }
}
