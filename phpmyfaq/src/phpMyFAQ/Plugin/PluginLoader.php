<?php

/**
 * Loads the code of one plugin.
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

use Closure;
use phpMyFAQ\Configuration;
use Psr\Log\LoggerInterface;
use ReflectionClass;

/**
 * The only place that includes plugin code. Callers decide whether a plugin may be loaded at all
 * (state, integrity, compatibility) and catch whatever the plugin throws.
 *
 * A file is included only when it is a regular file (no symbolic link) inside the plugin directory,
 * the plugin directory itself is no symbolic link, and, when plugin.json lists its files, the file
 * is one of them. Core\Error turns every PHP warning into an ErrorException, so these checks run
 * under an error handler that swallows warnings; the handler is restored before any plugin code runs.
 */
final class PluginLoader
{
    private const string RELATIVE_CLASS_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D';

    /** @var array<string, array{PluginManifest, string}> namespace prefix => manifest and real directory */
    private static array $plugins = [];

    private static ?Closure $autoloader = null;

    public function __construct(
        private readonly Configuration $configuration,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws PluginException when the plugin directory or the entry file may not be included, or
     *     the entry class is missing, declared elsewhere or no Plugin; and whatever the plugin throws
     */
    public function load(PluginManifest $manifest): LoadedPlugin
    {
        $realDirectory = $this->realDirectory($manifest);
        self::registerAutoloader($manifest, $realDirectory);

        $entry = $manifest->entry;
        $entryFile = self::includableFile($manifest, $realDirectory, basename($manifest->entryFile()));
        if (!is_string($entryFile)) {
            throw new PluginException(sprintf(
                'The entry class "%s" of plugin "%s" was not loaded: the file "%s" %s.',
                $entry,
                $manifest->name,
                $manifest->entryFile(),
                $entryFile->reason,
            ));
        }

        if (!class_exists($entry, autoload: false)) {
            self::includeFile($entryFile);
        }

        if (!class_exists($entry, autoload: false)) {
            throw new PluginException(sprintf(
                'The entry class "%s" of plugin "%s" was not found; it is expected in "%s".',
                $entry,
                $manifest->name,
                $manifest->entryFile(),
            ));
        }

        $class = new ReflectionClass($entry);
        if ($class->getFileName() !== $entryFile) {
            throw new PluginException(sprintf(
                'The entry class "%s" of plugin "%s" is not declared in its entry file "%s".',
                $entry,
                $manifest->name,
                $manifest->entryFile(),
            ));
        }

        if (!$class->implementsInterface(Plugin::class) || !$class->isInstantiable()) {
            throw new PluginException(sprintf(
                'The entry class "%s" of plugin "%s" does not implement %s or cannot be instantiated.',
                $entry,
                $manifest->name,
                Plugin::class,
            ));
        }

        /** @var Plugin $plugin */
        $plugin = $class->newInstance();
        $registrar = new PluginRegistrar(
            $manifest,
            new DatabasePluginContext($this->configuration, $manifest, $this->logger),
        );
        $plugin->register($registrar);

        return new LoadedPlugin($manifest, $plugin, $registrar->registrations());
    }

    /**
     * @throws PluginException
     */
    private function realDirectory(PluginManifest $manifest): string
    {
        set_error_handler(static fn(): bool => true);

        try {
            $isLink = is_link($manifest->directory);
            $realDirectory = !$isLink && is_dir($manifest->directory) ? realpath($manifest->directory) : false;
        } finally {
            restore_error_handler();
        }

        if ($isLink) {
            throw new PluginException(sprintf(
                'The directory "%s" of plugin "%s" is a symbolic link; plugins are not loaded through links.',
                $manifest->directory,
                $manifest->name,
            ));
        }

        if ($realDirectory === false) {
            throw new PluginException(sprintf(
                'The directory "%s" of plugin "%s" does not exist.',
                $manifest->directory,
                $manifest->name,
            ));
        }

        return $realDirectory;
    }

    /**
     * The real path of a file the loader may include, or why it may not.
     */
    private static function includableFile(
        PluginManifest $manifest,
        string $realDirectory,
        string $relativePath,
    ): string|ExcludedFile {
        if ($manifest->files !== [] && !array_key_exists($relativePath, $manifest->files)) {
            return new ExcludedFile('is not listed in the "files" of plugin.json');
        }

        $file = $manifest->directory . '/' . $relativePath;
        set_error_handler(static fn(): bool => true);

        try {
            $realFile = match (true) {
                is_link($file) => new ExcludedFile('is a symbolic link'),
                !is_file($file) => new ExcludedFile('does not exist or is not a regular file'),
                default => realpath($file),
            };
        } finally {
            restore_error_handler();
        }

        if (is_string($realFile) && str_starts_with($realFile, $realDirectory . '/')) {
            return $realFile;
        }

        return $realFile instanceof ExcludedFile ? $realFile : new ExcludedFile('lies outside the plugin directory');
    }

    /**
     * Maps the namespace phpMyFAQ\Plugin\<Name>\ to the plugin directory (PSR-4). Nothing else in
     * content/plugins is ever autoloadable. One autoloader serves every plugin of the process and
     * always applies the manifest of the latest load, so an earlier manifest of the same plugin
     * (for example one without "files") never widens what is included.
     */
    private static function registerAutoloader(PluginManifest $manifest, string $realDirectory): void
    {
        self::$plugins[$manifest->namespacePrefix()] = [$manifest, $realDirectory];
        self::$autoloader ??= self::autoload(...);
        if (in_array(self::$autoloader, spl_autoload_functions(), strict: true)) {
            return;
        }

        spl_autoload_register(self::$autoloader);
    }

    private static function autoload(string $class): void
    {
        foreach (self::$plugins as $prefix => [$manifest, $realDirectory]) {
            if (!str_starts_with($class, $prefix)) {
                continue;
            }

            $relativeClass = substr($class, strlen($prefix));
            if (preg_match(self::RELATIVE_CLASS_PATTERN, $relativeClass) !== 1) {
                return;
            }

            $relativePath = str_replace('\\', replace: '/', subject: $relativeClass) . '.php';
            $file = self::includableFile($manifest, $realDirectory, $relativePath);
            if (is_string($file)) {
                self::includeFile($file);
            }

            return;
        }
    }

    /**
     * Includes a file without access to the loader's scope.
     */
    private static function includeFile(string $file): void
    {
        (static function (string $file): void {
            require_once $file;
        })($file);
    }
}
