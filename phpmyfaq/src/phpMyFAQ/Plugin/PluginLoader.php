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
 * @copyright 2026-2027 phpMyFAQ Team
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
use Throwable;

/**
 * The only place that includes plugin code. Callers decide whether a plugin may be loaded at all
 * (state, integrity, compatibility) and catch whatever the plugin throws.
 *
 * A file is included only when the plugin directory is no symbolic link and IncludablePluginFile
 * found the file listed in the "files" of plugin.json with the hash it has right before the
 * include. An entry file that fails this check is refused with PluginFileRefused; a class file the
 * autoloader finds failing it is not included, and the violation is logged. Core\Error turns every
 * PHP warning into an ErrorException, so these checks run under an error handler that swallows
 * warnings; the handler is restored before any plugin code runs. Output of plugin code is
 * discarded (PluginOutput).
 *
 * A plugin stays autoloadable only after a successful load() and until forget() or reset(); a failed
 * load() puts the registry back as it was before the call. PHP cannot undeclare a class: classes a
 * plugin declared stay declared for the rest of the process. The loader therefore records the
 * SHA-256 of every plugin file it included and refuses to load a plugin again once one of those
 * files changed on disk, because the old code would run under the new manifest. Such a plugin needs
 * a new PHP process: with PHP-FPM or CGI the next request is one, a FrankenPHP worker has to be
 * restarted. forget() and reset() keep that record; IncludablePluginFile::currentHash() hashes each
 * recorded file again only when its file state changed.
 */
final class PluginLoader
{
    private const string RELATIVE_CLASS_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D';

    /** @var array<string, array{PluginManifest, string, LoggerInterface}> namespace prefix => manifest, real directory, logger */
    private static array $plugins = [];

    /** @var array<string, array<string, string>> namespace prefix => real path of an included file => "sha256:<hex>" */
    private static array $included = [];

    /** @var array<string, PluginFileRefused> namespace prefix => the first file the autoloader declined */
    private static array $declined = [];

    private static ?Closure $autoloader = null;

    public function __construct(
        private readonly Configuration $configuration,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws StalePluginCode when code of another version of the plugin is already loaded
     * @throws PluginFileRefused when the entry file is not listed in plugin.json with its current
     *     hash, or loading failed after the autoloader declined such a file of the plugin
     * @throws PluginException when the plugin directory may not be included, the entry class is
     *     missing, declared elsewhere or no Plugin; and whatever the plugin throws
     */
    public function load(PluginManifest $manifest): LoadedPlugin
    {
        $realDirectory = $this->realDirectory($manifest);
        self::refuseChangedCode($manifest);
        $previous = self::$plugins[$manifest->namespacePrefix()] ?? null;
        self::register($manifest, $realDirectory, $this->logger);
        unset(self::$declined[$manifest->namespacePrefix()]);

        try {
            return PluginOutput::discard($manifest->name, $this->logger, fn(): LoadedPlugin => $this->instantiate(
                $manifest,
                $realDirectory,
            ));
        } catch (Throwable $throwable) {
            // The registry returns to its state before this call: a plugin that was loadable
            // (an active plugin whose update failed to load) stays so, any other is forgotten
            self::forget($manifest->name);
            if ($previous !== null) {
                self::register($previous[0], $previous[1], $previous[2]);
            }

            // A missing class is the consequence; the declined file is the cause
            throw self::$declined[$manifest->namespacePrefix()] ?? $throwable;
        }
    }

    /**
     * Makes the plugin no longer autoloadable. Classes it declared stay declared.
     */
    public static function forget(string $name): void
    {
        unset(self::$plugins['phpMyFAQ\\Plugin\\' . $name . '\\']);
        if (self::$plugins === []) {
            self::unregisterAutoloader();
        }
    }

    /**
     * Makes no plugin autoloadable any more; called before every request of a long-running worker.
     */
    public static function reset(): void
    {
        self::$plugins = [];
        self::$declined = [];
        self::unregisterAutoloader();
    }

    /**
     * @throws PluginException
     */
    private function instantiate(PluginManifest $manifest, string $realDirectory): LoadedPlugin
    {
        $entry = $manifest->entry;
        $entryFile = IncludablePluginFile::resolve($manifest, $realDirectory, basename($manifest->entryFile()));
        if (!is_string($entryFile)) {
            throw new PluginFileRefused(
                sprintf(
                    'The entry class "%s" of plugin "%s" was not loaded: the file "%s" %s.',
                    $entry,
                    $manifest->name,
                    $manifest->entryFile(),
                    $entryFile->reason,
                ),
                $entryFile->kind ?? IntegrityViolationKind::Unavailable,
            );
        }

        $declaredBefore = class_exists($entry, autoload: false);
        if (!$declaredBefore) {
            self::includeFile($manifest->namespacePrefix(), $entryFile);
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

        if ($declaredBefore && !array_key_exists($entryFile, self::$included[$manifest->namespacePrefix()] ?? [])) {
            throw self::alreadyLoaded($manifest, $manifest->entryFile());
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
     * Refuses a plugin when a file it included earlier in this process has changed since.
     *
     * @throws PluginException
     */
    private static function refuseChangedCode(PluginManifest $manifest): void
    {
        foreach (self::$included[$manifest->namespacePrefix()] ?? [] as $file => $hash) {
            if (!hash_equals($hash, IncludablePluginFile::currentHash($file))) {
                throw self::alreadyLoaded($manifest, $file);
            }
        }
    }

    private static function alreadyLoaded(PluginManifest $manifest, string $file): StalePluginCode
    {
        return new StalePluginCode(sprintf(
            'Code of plugin "%s" from another version is already loaded in this PHP process ("%s" was included before it changed, or not by the plugin loader). Restart the PHP process (in FrankenPHP worker mode: restart the worker); with PHP-FPM or CGI, repeating the operation in a new request is enough.',
            $manifest->name,
            $file,
        ));
    }

    /**
     * Maps the namespace phpMyFAQ\Plugin\<Name>\ to the plugin directory (PSR-4). Nothing else in
     * content/plugins is ever autoloadable. One autoloader serves every plugin of the process and
     * always applies the manifest of the latest load, so an earlier manifest of the same plugin
     * (for example one without "files") never widens what is included.
     */
    private static function register(PluginManifest $manifest, string $realDirectory, LoggerInterface $logger): void
    {
        self::$plugins[$manifest->namespacePrefix()] = [$manifest, $realDirectory, $logger];
        self::$autoloader ??= self::autoload(...);
        if (in_array(self::$autoloader, spl_autoload_functions(), strict: true)) {
            return;
        }

        spl_autoload_register(self::$autoloader);
    }

    private static function unregisterAutoloader(): void
    {
        if (self::$autoloader instanceof Closure) {
            spl_autoload_unregister(self::$autoloader);
        }
    }

    private static function autoload(string $class): void
    {
        foreach (self::$plugins as $prefix => [$manifest, $realDirectory, $logger]) {
            if (!str_starts_with($class, $prefix)) {
                continue;
            }

            $relativeClass = substr($class, strlen($prefix));
            if (preg_match(self::RELATIVE_CLASS_PATTERN, $relativeClass) !== 1) {
                return;
            }

            $relativePath = str_replace('\\', replace: '/', subject: $relativeClass) . '.php';
            $file = IncludablePluginFile::resolve($manifest, $realDirectory, $relativePath);
            if (is_string($file)) {
                PluginOutput::discard($manifest->name, $logger, static fn() => self::includeFile($prefix, $file));

                return;
            }

            if ($file->isNoteworthy()) {
                self::reportExcluded($logger, $manifest, $relativePath, $class, $file);
            }

            if ($file->isViolation()) {
                self::$declined[$prefix] ??= new PluginFileRefused(
                    sprintf(
                        'The file "%s" of plugin "%s" was not included: it %s.',
                        $relativePath,
                        $manifest->name,
                        $file->reason,
                    ),
                    $file->kind ?? IntegrityViolationKind::Unavailable,
                );
            }

            return;
        }
    }

    /**
     * The autoloader runs inside class_exists() and "new" of any caller: a logger that fails must
     * not turn a declined class into an exception there.
     */
    private static function reportExcluded(
        LoggerInterface $logger,
        PluginManifest $manifest,
        string $relativePath,
        string $class,
        ExcludedFile $excluded,
    ): void {
        $message = sprintf(
            'A file of plugin "%s" was not included: "%s" %s.',
            $manifest->name,
            $relativePath,
            $excluded->reason,
        );

        try {
            $logger->error($message, ['plugin' => $manifest->name, 'file' => $relativePath, 'class' => $class]);
        } catch (Throwable) {
            error_log('phpMyFAQ: ' . $message);
        }
    }

    /**
     * Includes a file without access to the loader's scope and records its hash.
     */
    private static function includeFile(string $prefix, string $file): void
    {
        self::$included[$prefix][$file] = IncludablePluginFile::currentHash($file);

        (static function (string $file): void {
            require_once $file;
        })($file);
    }
}
