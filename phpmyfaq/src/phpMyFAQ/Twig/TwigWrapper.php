<?php

/**
 * This class is just a wrapper for Twig v3
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2023-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2023-05-27
 */

declare(strict_types=1);

namespace phpMyFAQ\Twig;

use phpMyFAQ\Core\Exception;
use phpMyFAQ\Environment as phpMyFAQEnvironment;
use phpMyFAQ\System;
use phpMyFAQ\Twig\Extensions\AssetVersionTwigExtension;
use phpMyFAQ\Twig\Extensions\ContentSecurityPolicyTwigExtension;
use phpMyFAQ\Twig\Extensions\PluginTwigExtension;
use phpMyFAQ\Twig\Extensions\TranslateTwigExtension;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;
use Twig\Extension\AttributeExtension;
use Twig\Extension\DebugExtension;
use Twig\Extension\ExtensionInterface;
use Twig\Loader\FilesystemLoader;
use Twig\TemplateWrapper;
use Twig\TwigFilter;
use Twig\TwigFunction;

class TwigWrapper
{
    private readonly Environment $twigEnvironment;

    private readonly FilesystemLoader $filesystemLoader;

    /** @var string Name of an active template set. */
    private static string $templateSetName = 'default';

    /**
     * @throws LoaderError
     */
    public function __construct(
        string $templatePath,
        private bool $isSetup = false,
        ?string $templateSetName = null,
    ) {
        $resolvedTemplateSet = $this->resolveTemplateSetName($templatePath, $templateSetName);
        self::$templateSetName = $resolvedTemplateSet;

        $this->filesystemLoader = new FilesystemLoader();
        $this->filesystemLoader->addPath($templatePath . '/' . $resolvedTemplateSet);
        $this->filesystemLoader->addPath($templatePath . '/admin', namespace: 'admin');
        $this->filesystemLoader->addPath($templatePath . '/setup', namespace: 'setup');

        /** @var mixed $configuredCacheDir */
        $configuredCacheDir = phpMyFAQEnvironment::get('TWIG_CACHE_DIR');
        $this->twigEnvironment = new Environment($this->filesystemLoader, [
            'debug' => System::isDevelopmentVersion(),
            'cache' => TwigCacheResolver::resolve(
                debug: System::isDevelopmentVersion() || phpMyFAQEnvironment::isDebugMode(),
                enabled: phpMyFAQEnvironment::get('TWIG_CACHE_ENABLED'),
                configuredDir: is_string($configuredCacheDir) ? $configuredCacheDir : null,
                defaultDir: (string) PMF_ROOT_DIR . '/cache/twig',
            ),
            // Recompile when a template file changes, so self-hosted template
            // edits are picked up without a manual cache clear.
            'auto_reload' => true,
        ]);

        // Always add the translation, asset-versioning and CSP nonce extensions
        $this->twigEnvironment->addExtension(new AttributeExtension(TranslateTwigExtension::class));
        $this->twigEnvironment->addExtension(new AttributeExtension(AssetVersionTwigExtension::class));
        $this->twigEnvironment->addExtension(new AttributeExtension(ContentSecurityPolicyTwigExtension::class));

        // Add the plugin extension if it's not in the setup phase
        if (!$this->isSetup) {
            $this->twigEnvironment->addExtension(new AttributeExtension(PluginTwigExtension::class));
        }

        // If we're on a development version or debug is enabled, add the debug extension
        if (System::isDevelopmentVersion() || phpMyFAQEnvironment::isDebugMode()) {
            $this->twigEnvironment->addExtension(new DebugExtension());
        }
    }

    public function setSetup(bool $isSetup): void
    {
        $this->isSetup = $isSetup;
    }

    /**
     * @throws Exception
     */
    public function loadTemplate(string $templateFile): TemplateWrapper
    {
        try {
            return $this->twigEnvironment->load($templateFile);
        } catch (LoaderError|RuntimeError|SyntaxError $exception) {
            throw new Exception($exception->getMessage());
        }
    }

    public function addExtension(ExtensionInterface $extension): void
    {
        $this->twigEnvironment->addExtension($extension);
    }

    public function addFunction(TwigFunction $twigFunction): void
    {
        $this->twigEnvironment->addFunction($twigFunction);
    }

    /**
     * Makes the templates of a plugin loadable as "@<namespace>/<file>". A plugin namespace is
     * "plugin_" and the lower kebab case name of the plugin, so a plugin can add templates but
     * never replace the ones of the core or of another plugin.
     *
     * @throws \InvalidArgumentException when the namespace is not a plugin namespace
     * @throws LoaderError when the directory does not exist
     */
    public function addTemplateNamespace(string $namespace, string $path): void
    {
        if (preg_match('/^plugin_[a-z0-9]+(?:-[a-z0-9]+)*$/D', $namespace) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'Template namespace "%s" is refused; a plugin template namespace is "plugin_" and a lower kebab case plugin name.',
                $namespace,
            ));
        }

        $this->filesystemLoader->addPath($path, $namespace);
    }

    /**
     * @param class-string<ExtensionInterface> $class
     */
    public function getExtension(string $class): ExtensionInterface
    {
        return $this->twigEnvironment->getExtension($class);
    }

    public function addFilter(TwigFilter $twigFilter): void
    {
        $this->twigEnvironment->addFilter($twigFilter);
    }

    /**
     * Returns the name of the actual template set.
     */
    public static function getTemplateSetName(): string
    {
        return self::$templateSetName;
    }

    /**
     * Set the template set name to use.
     */
    public static function setTemplateSetName(string $tplSetName = 'default'): void
    {
        self::$templateSetName = $tplSetName;
    }

    private function resolveTemplateSetName(string $templatePath, ?string $templateSetName): string
    {
        $requestedTemplateSet = trim($templateSetName ?? self::$templateSetName);
        if ($requestedTemplateSet === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $requestedTemplateSet)) {
            $requestedTemplateSet = 'default';
        }

        $requestedPath = $templatePath . '/' . $requestedTemplateSet;
        if (is_dir($requestedPath)) {
            return $requestedTemplateSet;
        }

        return 'default';
    }
}
