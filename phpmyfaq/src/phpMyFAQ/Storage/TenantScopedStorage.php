<?php

/**
 * Tenant-scoped storage wrapper.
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
 * @since     2026-02-09
 */

declare(strict_types=1);

namespace phpMyFAQ\Storage;

final readonly class TenantScopedStorage implements StorageInterface
{
    public function __construct(
        private StorageInterface $storage,
        private string $tenantPrefix,
    ) {
    }

    public function put(string $path, string $contents): bool
    {
        return $this->storage->put($this->prefixPath($path), $contents);
    }

    public function putStream(string $path, mixed $stream): bool
    {
        return $this->storage->putStream($this->prefixPath($path), $stream);
    }

    public function get(string $path): string
    {
        return $this->storage->get($this->prefixPath($path));
    }

    public function delete(string $path): bool
    {
        return $this->storage->delete($this->prefixPath($path));
    }

    public function exists(string $path): bool
    {
        return $this->storage->exists($this->prefixPath($path));
    }

    public function url(string $path): string
    {
        return $this->storage->url($this->prefixPath($path));
    }

    public function size(string $path): int
    {
        return $this->storage->size($this->prefixPath($path));
    }

    public function readStream(string $path): mixed
    {
        return $this->storage->readStream($this->prefixPath($path));
    }

    public function list(string $prefix = ''): array
    {
        $tenantPrefix = trim(string: $this->tenantPrefix, characters: '/') . '/';

        return array_map(static fn(string $path): string => substr(
            $path,
            strlen($tenantPrefix),
        ), $this->storage->list($this->prefixPath($prefix)));
    }

    private function prefixPath(string $path): string
    {
        $normalizedPath = ltrim(
            string: str_replace(search: '\\', replace: '/', subject: trim(string: $path)),
            characters: '/',
        );
        $prefix = trim(string: $this->tenantPrefix, characters: '/');

        if ($normalizedPath === '') {
            return $prefix;
        }

        return $prefix . '/' . $normalizedPath;
    }
}
