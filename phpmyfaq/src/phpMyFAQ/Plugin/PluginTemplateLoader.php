<?php

/**
 * Loads the templates of the active plugins, each only as the bytes plugin.json lists.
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

use Psr\Log\LoggerInterface;
use Throwable;
use Twig\Error\LoaderError;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * A plugin template is code: Twig is not sandboxed and calls PHP functions. So it answers only
 * names "@plugin_<slug>/<path>" of the plugins added to it, and a template is served only when
 * IncludablePluginFile finds it listed in plugin.json, a regular file inside the plugin directory
 * with no symbolic link on the way. Twig compiles the bytes this loader read through a handle that
 * follows no link, and only after their hash equalled the listed one, so no window opens between
 * the check and the compilation. Every other plugin template is "not found", and the refusal is
 * logged with the plugin and the relative path.
 *
 * Twig reaches every template of a plugin through this loader: render, include, extends, embed,
 * import, from and source() all ask the environment's loader. A name with an empty, "." or ".."
 * segment or a backslash is not found, so no name leaves the template directories of the plugin.
 *
 * The cache key holds the listed hash: a template compiled from other bytes has another key and is
 * never served for this listing. isFresh() hashes the file again and answers false once the bytes
 * differ, so with auto_reload (TwigWrapper sets it) an edited file is compiled anew, which
 * getSourceContext() refuses. The core templates never reach this loader.
 */
final class PluginTemplateLoader implements LoaderInterface
{
    private const string NAME_PATTERN = '#^@(plugin_[a-z0-9]+(?:-[a-z0-9]+)*)/(.+)$#Ds';

    /** @var array<string, list<array{PluginManifest, string, string}>> namespace => [manifest, real plugin directory, template directory relative to it] */
    private array $directories = [];

    /** @var array<string, array{PluginManifest, string, string, string}|LoaderError> name => [manifest, real file, relative path, listed hash] */
    private array $located = [];

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws PluginException when the directory is not inside the plugin directory
     */
    public function addDirectory(PluginManifest $manifest, string $directory): void
    {
        set_error_handler(static fn(): bool => true);

        try {
            $realPluginDirectory = realpath($manifest->directory);
            $realDirectory = realpath($directory);
        } finally {
            restore_error_handler();
        }

        if (
            $realPluginDirectory === false
            || $realDirectory === false
            || $realDirectory !== $realPluginDirectory
            && !str_starts_with($realDirectory, $realPluginDirectory . DIRECTORY_SEPARATOR)
        ) {
            throw new PluginException(sprintf(
                'The template directory "%s" of plugin "%s" is not inside the plugin directory.',
                $directory,
                $manifest->name,
            ));
        }

        $relativeDirectory = str_replace(
            DIRECTORY_SEPARATOR,
            replace: '/',
            subject: substr($realDirectory, strlen($realPluginDirectory) + 1),
        );
        $this->directories['plugin_' . $manifest->slug()][] = [$manifest, $realPluginDirectory, $relativeDirectory];
        $this->located = [];
    }

    public function hasDirectories(): bool
    {
        return $this->directories !== [];
    }

    public function getSourceContext(string $name): Source
    {
        [$manifest, $realFile, $relativePath, $listedHash] = $this->locate($name);
        $code = PluginFileHashes::readPlainFile($realFile, PluginFileHashes::MAX_BYTES);
        if ($code instanceof ExcludedFile) {
            throw $this->refuse($name, $manifest, $relativePath, $code);
        }

        if (!hash_equals($listedHash, PluginFileHashes::PREFIX . hash('sha256', $code))) {
            throw $this->refuse(
                $name,
                $manifest,
                $relativePath,
                ExcludedFile::tampered('does not match its hash in plugin.json'),
            );
        }

        return new Source($code, $name, $realFile);
    }

    public function getCacheKey(string $name): string
    {
        [, $realFile, , $listedHash] = $this->locate($name);

        return 'plugin:' . $listedHash . ':' . $realFile;
    }

    /**
     * Fresh while the file still has the listed bytes; the time does not matter, because the cache
     * key already names the bytes the template was compiled from.
     */
    public function isFresh(string $name, int $time): bool
    {
        [, $realFile, , $listedHash] = $this->locate($name);
        $currentHash = PluginFileHashes::ofPlainFile($realFile, PluginFileHashes::MAX_BYTES);

        return is_string($currentHash) && hash_equals($listedHash, $currentHash);
    }

    public function exists(string $name): bool
    {
        try {
            $this->locate($name);

            return true;
        } catch (LoaderError) {
            return false;
        }
    }

    /**
     * @return array{PluginManifest, string, string, string}
     * @throws LoaderError
     */
    private function locate(string $name): array
    {
        if (!array_key_exists($name, $this->located)) {
            $this->located[$name] = $this->find($name);
        }

        $located = $this->located[$name];
        if ($located instanceof LoaderError) {
            throw $located;
        }

        return $located;
    }

    /**
     * @return array{PluginManifest, string, string, string}|LoaderError
     */
    private function find(string $name): array|LoaderError
    {
        $matches = [];
        if (
            preg_match(self::NAME_PATTERN, $name, $matches) !== 1
            || !array_key_exists($matches[1], $this->directories)
        ) {
            return self::notFound($name);
        }

        if (!self::isPlainPath($matches[2])) {
            return self::notFound($name);
        }

        foreach ($this->directories[$matches[1]] as [$manifest, $realPluginDirectory, $relativeDirectory]) {
            $relativePath = ($relativeDirectory === '' ? '' : $relativeDirectory . '/') . $matches[2];
            $located = IncludablePluginFile::locate($manifest, $realPluginDirectory, $relativePath);
            if (is_array($located)) {
                return [$manifest, $located[0], $relativePath, $located[1]];
            }

            if ($located->isNoteworthy()) {
                return $this->refuse($name, $manifest, $relativePath, $located);
            }
        }

        return self::notFound($name);
    }

    private static function isPlainPath(string $path): bool
    {
        return (
            preg_match('/[\x00-\x1F\x7F\\\\:]/', $path) !== 1
            && array_all(
                explode('/', $path),
                static fn(string $segment): bool => $segment !== '' && $segment !== '.' && $segment !== '..',
            )
        );
    }

    private function refuse(
        string $name,
        PluginManifest $manifest,
        string $relativePath,
        ExcludedFile $excluded,
    ): LoaderError {
        $message = sprintf(
            'A template of plugin "%s" was not loaded: "%s" %s.',
            $manifest->name,
            $relativePath,
            $excluded->reason,
        );

        try {
            $this->logger->error($message, [
                'plugin' => $manifest->name,
                'file' => $relativePath,
                'template' => $name,
            ]);
        } catch (Throwable) {
            error_log('phpMyFAQ: ' . $message);
        }

        return self::notFound($name);
    }

    private static function notFound(string $name): LoaderError
    {
        return new LoaderError(sprintf('Unable to find template "%s".', $name));
    }
}
