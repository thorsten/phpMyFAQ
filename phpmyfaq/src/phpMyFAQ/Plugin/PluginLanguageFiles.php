<?php

/**
 * Reads the language files of a plugin without letting them fail the caller.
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

/**
 * A plugin language file is plugin code that gets included. Only regular files (no symlink) named
 * language_<code>.php with a whitelisted language code are included, each in a scope of its own
 * with its output discarded; a file that throws, has a syntax error or raises a warning is
 * skipped and logged. Only string keys with a string or a list of strings as value are kept.
 * With the manifest of the plugin, a file is included only when plugin.json lists it with the hash
 * it has now (IncludablePluginFile); every v2 plugin passes it. It cannot guard against a file that
 * ends the process (exit) or never returns.
 */
final class PluginLanguageFiles
{
    /**
     * @return array<string, array<string, string|list<string>>> language code => messages
     */
    public static function load(
        string $plugin,
        string $directory,
        LoggerInterface $logger,
        ?PluginManifest $manifest = null,
    ): array {
        $languages = [];
        foreach (self::files($directory) as $langCode => $languageFile) {
            $languageFile = $manifest instanceof PluginManifest
                ? self::listed($manifest, $languageFile)
                : $languageFile;
            if ($languageFile instanceof ExcludedFile) {
                $logger->warning(
                    sprintf('A translation file of plugin "%s" was skipped: it %s.', $plugin, $languageFile->reason),
                    ['plugin' => $plugin],
                );
                continue;
            }

            try {
                $messages = PluginOutput::discard($plugin, $logger, static fn(): array => self::includeFile(
                    $languageFile,
                ));
            } catch (Throwable $throwable) {
                $logger->warning(
                    sprintf(
                        'The translation file "%s" of plugin "%s" was skipped: %s',
                        $languageFile,
                        $plugin,
                        $throwable->getMessage(),
                    ),
                    ['plugin' => $plugin, 'exception' => $throwable],
                );
                continue;
            }

            $languages[$langCode] = self::kept($messages);
        }

        return $languages;
    }

    /**
     * @return array<string, string> language code => path of a regular language_<code>.php file
     */
    private static function files(string $directory): array
    {
        set_error_handler(static fn(): bool => true);

        try {
            $entries = is_dir($directory) ? scandir($directory) : false;
            $files = [];
            foreach ($entries === false ? [] : $entries as $entry) {
                $matches = [];
                $path = $directory . DIRECTORY_SEPARATOR . $entry;
                if (
                    preg_match('/^language_([a-z]{2,3}(?:_[a-z]{2})?)\.php$/Di', $entry, $matches) === 1
                    && is_file($path)
                    && !is_link($path)
                ) {
                    $files[strtolower($matches[1])] = $path;
                }
            }

            return $files;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The real path of the language file when plugin.json lists it with its current hash.
     */
    private static function listed(PluginManifest $manifest, string $languageFile): string|ExcludedFile
    {
        set_error_handler(static fn(): bool => true);

        try {
            $realDirectory = realpath($manifest->directory);
        } finally {
            restore_error_handler();
        }

        if ($realDirectory === false || !str_starts_with($languageFile, $realDirectory . DIRECTORY_SEPARATOR)) {
            return ExcludedFile::tampered('lies outside the plugin directory');
        }

        $relativePath = substr($languageFile, strlen($realDirectory) + 1);

        return IncludablePluginFile::resolve(
            $manifest,
            $realDirectory,
            str_replace(DIRECTORY_SEPARATOR, replace: '/', subject: $relativePath),
        );
    }

    /**
     * @return array<mixed>
     */
    private static function includeFile(string $languageFile): array
    {
        $PMF_LANG = [];
        include $languageFile;

        return self::asArray(get_defined_vars()['PMF_LANG'] ?? null);
    }

    /**
     * @return array<mixed>
     */
    private static function asArray(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * @param array<mixed> $messages
     * @return array<string, string|list<string>>
     */
    private static function kept(array $messages): array
    {
        /** @var array<string, string|list<string>> $kept */
        $kept = array_filter(
            $messages,
            static fn(mixed $message, mixed $key): bool => is_string($key) && self::isMessage($message),
            ARRAY_FILTER_USE_BOTH,
        );
        ksort($kept);

        return $kept;
    }

    private static function isMessage(mixed $message): bool
    {
        return (
            is_string($message)
            || is_array($message)
            && array_is_list($message)
            && array_all($message, static fn(mixed $text): bool => is_string($text))
        );
    }
}
