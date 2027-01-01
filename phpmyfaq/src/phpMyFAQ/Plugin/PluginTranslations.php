<?php

/**
 * Hands the translations of the active plugins to the translation store.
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

use phpMyFAQ\Translation;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Registers the translation directories of the loaded plugins under the slug of each plugin, so a
 * key of a plugin is read as "plugin.<slug>.<key>". Each directory is resolved again against the
 * plugin directory first. A plugin whose slug an earlier plugin owns registers nothing, so it
 * cannot add to or replace the keys of the other one. Nothing here throws.
 */
final readonly class PluginTranslations
{
    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, PluginRegistrations> $registrations the loaded, active plugins only
     */
    public function register(array $registrations): void
    {
        try {
            $this->registerAll(new PluginResourcePaths($this->logger)->ownersOfTheirSlug($registrations));
        } catch (Throwable $throwable) {
            $this->logger->error(
                sprintf('The translations of the plugins could not be loaded: %s', $throwable->getMessage()),
                ['exception' => $throwable],
            );
        }
    }

    /**
     * @param array<string, PluginRegistrations> $registrations
     */
    private function registerAll(array $registrations): void
    {
        $resources = new PluginResourcePaths($this->logger);
        foreach ($registrations as $registration) {
            foreach ($registration->translationDirectories as $stored) {
                $directory = $resources->directory($registration->manifest, $stored);
                if ($directory !== null) {
                    Translation::getInstance()->registerPluginTranslations(
                        $registration->manifest->slug(),
                        $directory,
                        $registration->manifest,
                        $this->logger,
                    );
                }
            }
        }
    }
}
