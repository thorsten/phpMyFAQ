<?php

/**
 * Makes the template directories of the active plugins loadable in Twig.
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
use phpMyFAQ\Twig\TwigWrapper;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Adds the template directories of the loaded plugins to a Twig wrapper, each under the namespace
 * "@plugin_<slug>", through a PluginTemplateLoader: a plugin template is compiled only from the
 * bytes its plugin.json lists. Each directory is resolved again against the plugin directory
 * first. A plugin whose slug an earlier plugin owns gets no namespace. Without a plugin template
 * directory the wrapper keeps the core loader alone. Nothing here throws into a page render.
 */
final readonly class PluginTemplates
{
    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Adds the templates of the active plugins of the configuration to the wrapper. While a plugin
     * is being loaded nothing is added: asking for the registrations would load the plugins again.
     */
    public static function addActiveTo(TwigWrapper $twigWrapper, Configuration $configuration): void
    {
        try {
            $pluginManager = $configuration->getPluginManager();
            $logger = new NonThrowingLogger($configuration->getLogger());
            if ($pluginManager->isLoading()) {
                return;
            }

            new self($logger)->addTo($twigWrapper, $pluginManager->registrations());
        } catch (Throwable $throwable) {
            error_log('phpMyFAQ: the plugin templates could not be added: ' . $throwable->getMessage());
        }
    }

    /**
     * @param array<string, PluginRegistrations> $registrations the loaded, active plugins only
     */
    public function addTo(TwigWrapper $twigWrapper, array $registrations): void
    {
        try {
            $resources = new PluginResourcePaths($this->logger);
            $loader = new PluginTemplateLoader($this->logger);
            foreach ($resources->ownersOfTheirSlug($registrations) as $registration) {
                foreach ($registration->templatePaths as $stored) {
                    $this->addDirectory($loader, $resources, $registration->manifest, $stored);
                }
            }

            if ($loader->hasDirectories()) {
                $twigWrapper->addPluginTemplateLoader($loader);
            }
        } catch (Throwable $throwable) {
            $this->logger->error(
                sprintf('The templates of the plugins could not be added: %s', $throwable->getMessage()),
                ['exception' => $throwable],
            );
        }
    }

    private function addDirectory(
        PluginTemplateLoader $loader,
        PluginResourcePaths $resources,
        PluginManifest $manifest,
        string $stored,
    ): void {
        $directory = $resources->directory($manifest, $stored);
        if ($directory === null) {
            return;
        }

        try {
            $loader->addDirectory($manifest, $directory);
        } catch (Throwable $throwable) {
            $resources->refuse($manifest, $stored, $throwable->getMessage());
        }
    }
}
