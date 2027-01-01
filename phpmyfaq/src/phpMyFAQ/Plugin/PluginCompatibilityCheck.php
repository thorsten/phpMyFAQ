<?php

/**
 * Deactivates active plugins that do not support the phpMyFAQ version an update installs.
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
 * Runs during a phpMyFAQ update, before the new version number is stored. It reads plugin.json only:
 * a plugin written for the old version must not get the chance to break the new one, so none of its
 * code runs, not even its deactivate() hook.
 *
 * Nothing in here throws: a plugin problem must never stop or fail an update. A plugin whose
 * manifest cannot be read (the directory is gone, invalid JSON, a read error for a moment) stays
 * active and is logged; the per-request check of the plugin manager handles it with its
 * three-strikes rule, and also refuses it when its range excludes the version. A failed write is
 * logged and the plugin is not reported as deactivated.
 */
final readonly class PluginCompatibilityCheck
{
    private LoggerInterface $logger;

    public function __construct(
        private PluginRepository $repository,
        private string $pluginDirectory,
        LoggerInterface $logger,
    ) {
        $this->logger = new NonThrowingLogger($logger);
    }

    public static function forConfiguration(Configuration $configuration, string $pluginDirectory): self
    {
        return new self(
            new PluginRepository($configuration, new NonThrowingLogger($configuration->getLogger())),
            $pluginDirectory,
            $configuration->getLogger(),
        );
    }

    /**
     * The step of the update: never throws, also not when the registry table does not exist yet or
     * the configuration cannot hand out its database or logger.
     *
     * @return list<string> the names of the plugins that were deactivated
     */
    public static function afterUpdate(Configuration $configuration, string $pluginDirectory, string $version): array
    {
        try {
            return self::forConfiguration($configuration, $pluginDirectory)->deactivateIncompatible($version);
        } catch (Throwable $throwable) {
            error_log('phpMyFAQ: the plugins could not be checked for the update: ' . $throwable->getMessage());

            return [];
        }
    }

    /**
     * The first request of the new code may have loaded the plugins before this step ran; its check
     * switched an incompatible plugin off already, with the same reason. Both are reported.
     *
     * @return list<string> the names of the plugins deactivated because they do not support this
     *     version, sorted by name
     */
    public function deactivateIncompatible(string $phpMyFaqVersion): array
    {
        foreach ($this->repository->active() as $installed) {
            try {
                $this->deactivateIfIncompatible($installed->name, $phpMyFaqVersion);
            } catch (Throwable $throwable) {
                $this->logger->warning('A plugin could not be checked for the new phpMyFAQ version.', [
                    'plugin' => $installed->name,
                    'error' => $throwable->getMessage(),
                ]);
            }
        }

        return $this->deactivatedFor($phpMyFaqVersion);
    }

    /**
     * @return list<string>
     */
    private function deactivatedFor(string $phpMyFaqVersion): array
    {
        try {
            $installedPlugins = $this->repository->all();
        } catch (PluginRegistryUnreadable $pluginRegistryUnreadable) {
            $this->logger->warning('The deactivated plugins could not be listed.', [
                'error' => $pluginRegistryUnreadable->getMessage(),
            ]);

            return [];
        }

        $names = [];
        foreach ($installedPlugins as $installed) {
            if (
                $installed->state !== PluginState::Deactivated
                || !IncompatibilityReason::isFor($installed->deactivationReason, $phpMyFaqVersion)
            ) {
                continue;
            }

            $names[] = $installed->name;
        }

        sort($names, SORT_STRING);

        return $names;
    }

    private function deactivateIfIncompatible(string $name, string $phpMyFaqVersion): void
    {
        $manifest = $this->manifestOf($name);
        if ($manifest->supports($phpMyFaqVersion)) {
            return;
        }

        $reason = IncompatibilityReason::of($manifest, $phpMyFaqVersion);
        if (!$this->repository->changeState($name, PluginState::Deactivated, $reason)) {
            $this->logger->error('An incompatible plugin could not be deactivated.', [
                'plugin' => $name,
                'reason' => $reason,
            ]);

            return;
        }

        $this->logger->warning('An incompatible plugin was deactivated.', ['plugin' => $name, 'reason' => $reason]);
    }

    /**
     * @throws InvalidManifest
     */
    private function manifestOf(string $name): PluginManifest
    {
        if (preg_match(PluginManifest::NAME_PATTERN, $name) !== 1) {
            throw new InvalidManifest(sprintf('"%s" is not a valid plugin name.', $name));
        }

        return PluginManifest::fromFile(
            rtrim($this->pluginDirectory, characters: '/') . '/' . $name . '/' . PluginManifest::FILE_NAME,
        );
    }
}
