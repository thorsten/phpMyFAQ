<?php

/**
 * Resolves the paths a plugin hands to the registrar.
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
 * Resolves a path a plugin hands to the registrar. The path is untrusted: it must be relative,
 * plain, and lead to an existing directory or file inside the plugin directory without passing
 * through a symlink. Filesystem probes run under a handler that swallows warnings, because the
 * application turns every PHP warning into an exception.
 */
final readonly class PluginPaths
{
    public function __construct(
        private string $pluginName,
        private string $pluginDirectory,
    ) {
    }

    /**
     * @return string the real, absolute path of the directory
     * @throws PluginException
     */
    public function directory(string $method, string $path): string
    {
        $segments = $this->segments($method, $path);
        $resolved = $this->resolve($segments);
        if ($resolved === null || !self::probe(static fn(): bool => is_dir($resolved))) {
            throw $this->notInside($method, $path, 'directory');
        }

        return $resolved;
    }

    /**
     * @param string $extension the required ending, such as ".css"
     * @return string the path relative to the plugin directory, with "/" separators
     * @throws PluginException
     */
    public function file(string $method, string $path, string $extension): string
    {
        $segments = $this->segments($method, $path);
        $resolved = $this->resolve($segments);
        if ($resolved === null || !self::probe(static fn(): bool => is_file($resolved))) {
            throw $this->notInside($method, $path, 'file');
        }

        // From the real file, so the stored form and the extension are those of the file system
        $base = (string) self::probe(fn(): string|false => realpath($this->pluginDirectory));
        $relative = str_replace(DIRECTORY_SEPARATOR, replace: '/', subject: substr($resolved, strlen($base) + 1));
        if (!str_ends_with($relative, $extension)) {
            throw RegistrationRefusal::of(
                $this->pluginName,
                $method,
                sprintf('"%s" must end in "%s"', RegistrationRefusal::printable($path), $extension),
            );
        }

        return $relative;
    }

    /**
     * @return non-empty-list<string> the segments without "." and empty ones
     * @throws PluginException
     */
    private function segments(string $method, string $path): array
    {
        $plain =
            $path !== ''
            && preg_match('/[\x00-\x1f\x7f\\\\]/', $path) !== 1
            && !str_starts_with($path, '/')
            && preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $path) !== 1;

        $segments = $plain
            ? array_values(array_filter(explode('/', $path), static fn(string $segment): bool => $segment !== '.'))
            : [];

        if ($segments === [] || in_array('..', $segments, strict: true) || in_array('', $segments, strict: true)) {
            throw RegistrationRefusal::of(
                $this->pluginName,
                $method,
                sprintf(
                    '"%s" is not a plain path inside the plugin directory (relative, no "..", no empty segment, no absolute path, no backslash or control character)',
                    RegistrationRefusal::printable($path),
                ),
            );
        }

        return $segments;
    }

    /**
     * @param non-empty-list<string> $segments
     * @return string|null the real path, or null when a step is a symlink or leaves the plugin directory
     */
    private function resolve(array $segments): ?string
    {
        $base = self::probe(fn(): string|false => realpath($this->pluginDirectory));
        if ($base === false) {
            return null;
        }

        $current = $base;
        foreach ($segments as $segment) {
            $current .= DIRECTORY_SEPARATOR . $segment;
            if (self::probe(static fn(): bool => is_link($current))) {
                return null;
            }
        }

        $resolved = self::probe(static fn(): string|false => realpath($current));
        if ($resolved === false || !str_starts_with($resolved, $base . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $resolved;
    }

    private function notInside(string $method, string $path, string $kind): PluginException
    {
        return RegistrationRefusal::of(
            $this->pluginName,
            $method,
            sprintf(
                '"%s" is not a %s inside the plugin directory (or it is, or passes through, a symlink)',
                RegistrationRefusal::printable($path),
                $kind,
            ),
        );
    }

    /**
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
