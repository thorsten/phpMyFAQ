<?php

/**
 * Decides whether an active plugin may be loaded, without running any of its code.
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

use Throwable;

/**
 * The checks run in this order, each only when the one before passed: a valid name, a readable and
 * valid plugin.json, plugin.json and the entry file unchanged since the activation (the stored
 * hash), the integrity check, and the supported phpMyFAQ versions. Required plugins are checked
 * by the manager, which knows which of them were loaded.
 *
 * A check never throws. What goes wrong while reading the files (a file missing or unreadable for
 * a moment, a deploy in progress) counts as a load failure. Only files that were read and differ,
 * symbolic links, files outside the plugin directory and an unsupported version switch the plugin
 * off at once.
 */
final readonly class ActivePluginCheck
{
    public function __construct(
        private string $pluginDirectory,
        private string $phpMyFaqVersion,
        private PluginIntegrityCheck $integrityCheck,
    ) {
    }

    public function check(InstalledPlugin $installed): PluginManifest|LoadRefusal
    {
        try {
            $manifest = $this->manifestOf($installed->name);

            return $this->refusalOf($installed, $manifest) ?? $manifest;
        } catch (Throwable $throwable) {
            // Core\Error turns a warning of the file system into an ErrorException
            return LoadRefusal::failure($throwable->getMessage());
        }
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

    private function refusalOf(InstalledPlugin $installed, PluginManifest $manifest): ?LoadRefusal
    {
        $hash = $manifest->hashOfReadableFiles();
        if ($hash === null) {
            return LoadRefusal::failure(sprintf(
                'The entry file "%s" is missing or cannot be read.',
                $manifest->entryFile(),
            ));
        }

        if (!hash_equals($installed->manifestHash, $hash)) {
            return LoadRefusal::deactivation(
                'plugin.json or the entry file changed since the plugin was activated. Check the files, then update or activate the plugin again.',
            );
        }

        $integrity = $this->integrityCheck->verify($manifest);
        if (!$integrity->passed()) {
            $reason = sprintf('The files do not match plugin.json: %s.', implode('; ', $integrity->violations()));

            return $integrity->onlyFilesUnavailable()
                ? LoadRefusal::failure($reason)
                : LoadRefusal::deactivation($reason);
        }

        if (!$manifest->supports($this->phpMyFaqVersion)) {
            return LoadRefusal::deactivation(sprintf(
                'Requires phpMyFAQ %s; this installation runs %s.',
                $manifest->phpMyFaqRange,
                $this->phpMyFaqVersion,
            ));
        }

        return null;
    }
}
