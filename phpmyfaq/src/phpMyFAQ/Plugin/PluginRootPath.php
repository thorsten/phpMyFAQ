<?php

/**
 * Shows paths below the plugin directory relative to the installation.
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

/**
 * Refusals, integrity violations, invalid manifests and errors raised in plugin code name files with
 * their absolute path ("called in /srv/www/faq/src/... on line 12"). A page shows them relative to
 * the installation instead ("content/plugins/<Name>/...", "src/..."), which tells an administrator
 * the same without the layout of the server. Only whole directory names are replaced: a sibling
 * such as ".../plugins2" stays as it is. The text is not escaped here; the template escapes it.
 */
final readonly class PluginRootPath
{
    private string $installationRoot;

    private string $contentDirectory;

    /**
     * @param string|null $installationRoot PMF_ROOT_DIR when null
     * @param string|null $contentDirectory PMF_CONTENT_DIR when null
     */
    public function __construct(
        private string $pluginDirectory,
        ?string $installationRoot = null,
        ?string $contentDirectory = null,
    ) {
        $this->installationRoot = $installationRoot ?? (string) PMF_ROOT_DIR;
        $this->contentDirectory = $contentDirectory ?? PMF_CONTENT_DIR;
    }

    public function shorten(string $text): string
    {
        $replacements = $this->replacements();
        if ($replacements === []) {
            return $text;
        }

        // The longest path first, so that the plugin directory wins over the installation root
        $paths = array_keys($replacements);
        usort($paths, static fn(string $first, string $second): int => strlen($second) <=> strlen($first));
        $pattern = sprintf('~(%s)(?:([/\\\\])|(?=[^A-Za-z0-9_.-]|$))~', implode('|', array_map(
            static fn(string $path): string => preg_quote($path, delimiter: '~'),
            $paths,
        )));

        return (string) preg_replace_callback(
            $pattern,
            static fn(array $match): string => self::shown($replacements[$match[1]] ?? $match[1], $match[2] ?? ''),
            $text,
        );
    }

    /**
     * "src/x.php" rather than "./src/x.php" for a file below the installation root.
     */
    private static function shown(string $shownAs, string $separator): string
    {
        if ($separator === '') {
            return $shownAs;
        }

        return $shownAs === '.' ? '' : $shownAs . '/';
    }

    /**
     * @return array<string, string> absolute path (as given and real) => how it is shown
     */
    private function replacements(): array
    {
        $replacements = [];
        foreach ([
            [$this->installationRoot, '.'],
            [$this->contentDirectory, 'content'],
            [$this->pluginDirectory, 'content/plugins'],
        ] as [$directory, $shownAs]) {
            foreach ([$directory, realpath($directory)] as $path) {
                $path = is_string($path) ? rtrim($path, characters: '/' . DIRECTORY_SEPARATOR) : '';
                if ($path !== '') {
                    $replacements[$path] = $shownAs;
                }
            }
        }

        return $replacements;
    }
}
