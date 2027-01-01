<?php

/**
 * Finds the controller classes in the controller directories of a plugin.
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

use FilesystemIterator;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Throwable;

/**
 * Finds the controller classes in the directories a plugin registered for one routing context.
 *
 * The directories were checked when the plugin registered them; they are checked again here,
 * because the file system may have changed since: each must still be a real directory inside the
 * plugin directory that neither is nor passes through a symbolic link. Symbolic links inside are
 * skipped, and so are the directories the plugin registered for other contexts.
 *
 * No file is included here. The class name follows from the path of the file (PSR-4 below
 * phpMyFAQ\Plugin\<Name>\). A file is handed to the autoloaders only when its text shows a plain
 * class file (PluginClassFile): a view or helper script with top-level code is never included.
 * Only the plugin autoloader of PluginLoader can then include it, with its checks. A class counts
 * only when it was declared in exactly the file it was derived from.
 */
final readonly class PluginControllerClasses
{
    private const string SEGMENT_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/D';

    public function __construct(
        private PluginManifest $manifest,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<string> $directories the directories registered for the context
     * @param list<string> $excluded the directories registered for the other contexts
     * @return list<ReflectionClass<object>>
     */
    public function in(array $directories, array $excluded): array
    {
        $pluginDirectory = $this->realPluginDirectory();
        if ($pluginDirectory === null) {
            $this->warn(sprintf(
                'its directory "%s" does not exist or is a symbolic link; no route was added',
                $this->manifest->directory,
            ));

            return [];
        }

        $classes = [];
        foreach ($directories as $directory) {
            if (!self::isInside($directory, $pluginDirectory)) {
                $this->warn(sprintf(
                    'the controller directory "%s" is not a directory inside the plugin (or it is, or passes through, a symbolic link); it was not scanned',
                    $directory,
                ));
                continue;
            }

            // Only a directory of another context nested in this one is skipped, not a parent of it
            $nested = array_values(array_filter($excluded, static fn(string $other): bool => str_starts_with(
                $other,
                $directory . DIRECTORY_SEPARATOR,
            )));
            foreach ($this->files($directory, $nested) as $file) {
                $class = $this->classOf($file, $pluginDirectory);
                if ($class instanceof ReflectionClass) {
                    $classes[] = $class;
                }
            }
        }

        return $classes;
    }

    private function realPluginDirectory(): ?string
    {
        $directory = $this->manifest->directory;
        $real = self::probe(static fn(): string|false => !is_link($directory) && is_dir($directory)
            ? realpath($directory)
            : false);

        return is_string($real) ? $real : null;
    }

    /**
     * The directory as it was registered: real (so neither it nor a parent is a symbolic link,
     * which realpath() would have resolved to another path) and strictly inside the plugin.
     */
    private static function isInside(string $directory, string $pluginDirectory): bool
    {
        return (
            str_starts_with($directory, $pluginDirectory . DIRECTORY_SEPARATOR)
            && self::probe(
                static fn(): bool => !is_link($directory) && is_dir($directory) && realpath($directory) === $directory,
            )
        );
    }

    /**
     * @param list<string> $excluded
     * @return list<string> the real paths of the PHP files below the directory
     */
    private function files(string $directory, array $excluded): array
    {
        $files = [];
        set_error_handler(static fn(): bool => true);

        try {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST,
                RecursiveIteratorIterator::CATCH_GET_CHILD,
            );

            foreach ($entries as $entry) {
                if (!$entry instanceof SplFileInfo || self::isBelowAny($entry->getPathname(), $excluded)) {
                    continue;
                }

                if ($entry->isLink()) {
                    $this->warn(sprintf('the file "%s" is a symbolic link; it was not loaded', $entry->getPathname()));
                    continue;
                }

                if ($entry->isFile() && strtolower($entry->getExtension()) === 'php') {
                    $files[] = $entry->getPathname();
                }
            }
        } catch (Throwable $throwable) {
            $this->warn(sprintf(
                'the controller directory "%s" could not be read: %s',
                $directory,
                $throwable->getMessage(),
            ));
        } finally {
            restore_error_handler();
        }

        sort($files);

        return $files;
    }

    /**
     * @param list<string> $directories
     */
    private static function isBelowAny(string $path, array $directories): bool
    {
        return array_any(
            $directories,
            static fn(string $directory): bool => (
                $path === $directory
                || str_starts_with($path, $directory . DIRECTORY_SEPARATOR)
                || str_starts_with($path, $directory . '/')
            ),
        );
    }

    /**
     * @return ReflectionClass<object>|null
     */
    private function classOf(string $file, string $pluginDirectory): ?ReflectionClass
    {
        $class = $this->classNameOf($file, $pluginDirectory);
        if ($class === null) {
            $this->warn(sprintf(
                'the file "%s" has no path a class name can be derived from; it was not loaded',
                $file,
            ));

            return null;
        }

        $violation = $this->classFileViolation($file, $class);
        if ($violation !== null) {
            $this->warn(sprintf('the file "%s" was not loaded: %s', $file, $violation));

            return null;
        }

        try {
            $declared = PluginOutput::discard($this->manifest->name, $this->logger, static fn(): bool => class_exists(
                $class,
            ));
        } catch (Throwable $throwable) {
            $this->warn(sprintf('loading the class "%s" failed: %s', $class, $throwable->getMessage()));

            return null;
        }

        $reflection = $declared ? new ReflectionClass($class) : null;
        $realFile = self::probe(static fn(): string|false => realpath($file));
        if (!$reflection instanceof ReflectionClass || $reflection->getFileName() !== $realFile) {
            $this->warn(sprintf(
                'the file "%s" does not declare the class "%s" (or the plugin autoloader may not load it); it was not loaded',
                $file,
                $class,
            ));

            return null;
        }

        return $reflection->isInstantiable() ? $reflection : null;
    }

    /**
     * Why the file may not be included, judged from its text alone (PluginClassFile): only a file
     * that declares nothing but the class is handed to the autoloader.
     */
    private function classFileViolation(string $file, string $class): ?string
    {
        $code = self::probe(static fn(): string|false => file_get_contents(
            $file,
            use_include_path: false,
            context: null,
            offset: 0,
            length: PluginClassFile::MAX_BYTES + 1,
        ));
        if (!is_string($code)) {
            return 'it cannot be read';
        }

        $separator = strrpos($class, needle: '\\');

        return PluginClassFile::violation(
            $code,
            substr($class, offset: 0, length: (int) $separator),
            substr($class, offset: (int) $separator + 1),
        );
    }

    /**
     * @return class-string|null
     */
    private function classNameOf(string $file, string $pluginDirectory): ?string
    {
        $relative = substr($file, strlen($pluginDirectory) + 1, -strlen('.php'));
        $segments = preg_split('#[/\\\\]#', $relative);
        if (
            $segments === false
            || !array_all(
                $segments,
                static fn(string $segment): bool => preg_match(self::SEGMENT_PATTERN, $segment) === 1,
            )
        ) {
            return null;
        }

        /** @var class-string */
        return $this->manifest->namespacePrefix() . implode('\\', $segments);
    }

    private function warn(string $problem): void
    {
        $this->logger->warning(sprintf('Plugin "%s": %s.', $this->manifest->name, $problem), [
            'plugin' => $this->manifest->name,
        ]);
    }

    /**
     * Core\Error turns every PHP warning into an exception; a probe of a path that may be gone
     * must not throw.
     *
     * @template T
     * @param callable(): T $probe
     * @return T
     */
    private static function probe(callable $probe): mixed
    {
        set_error_handler(static fn(): bool => true);

        try {
            return $probe();
        } finally {
            restore_error_handler();
        }
    }
}
