<?php

/**
 * Serves the core templates and, by their namespace, the templates of the active plugins.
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

namespace phpMyFAQ\Twig;

use phpMyFAQ\Plugin\PluginTemplateLoader;
use phpMyFAQ\Plugin\PluginTemplateRefused;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * A name "@plugin_<slug>/…" goes to the plugin loader of that namespace, every other name to the
 * core loader; the core never holds a plugin namespace. Unlike Twig's ChainLoader it does not
 * catch: the PluginTemplateRefused of a plugin template reaches the request as it is, so the
 * request can answer "not found" for it, and the error of a core template stays what it was.
 */
final readonly class PluginAwareTemplateLoader implements LoaderInterface
{
    private const string PLUGIN_PREFIX = '@plugin_';

    /**
     * @param list<PluginTemplateLoader> $pluginLoaders
     */
    public function __construct(
        private LoaderInterface $coreLoader,
        private array $pluginLoaders,
    ) {
    }

    public function getSourceContext(string $name): Source
    {
        return $this->loaderOf($name)->getSourceContext($name);
    }

    public function getCacheKey(string $name): string
    {
        return $this->loaderOf($name)->getCacheKey($name);
    }

    public function isFresh(string $name, int $time): bool
    {
        return $this->loaderOf($name)->isFresh($name, $time);
    }

    public function exists(string $name): bool
    {
        try {
            return $this->loaderOf($name)->exists($name);
        } catch (PluginTemplateRefused) {
            return false;
        }
    }

    /**
     * @throws PluginTemplateRefused for a plugin name no plugin loader serves
     */
    private function loaderOf(string $name): LoaderInterface
    {
        if (!str_starts_with($name, self::PLUGIN_PREFIX)) {
            return $this->coreLoader;
        }

        $loader = array_find($this->pluginLoaders, static fn(PluginTemplateLoader $loader): bool => $loader->handles(
            $name,
        ));

        return $loader ?? throw PluginTemplateRefused::notFound($name);
    }
}
