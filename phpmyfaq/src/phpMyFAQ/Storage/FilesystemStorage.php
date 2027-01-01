<?php

/**
 * Filesystem storage implementation.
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
 * @since     2026-02-08
 */

declare(strict_types=1);

namespace phpMyFAQ\Storage;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final readonly class FilesystemStorage implements StorageInterface
{
    private string $rootPath;

    public function __construct(
        string $rootPath,
        private ?string $publicBaseUrl = null,
        private bool $private = false,
    ) {
        $this->rootPath = rtrim(string: $rootPath, characters: '/\\');
    }

    public function put(string $path, string $contents): bool
    {
        $fullPath = $this->buildFullPath($path);
        $this->createDirectory(dirname($fullPath));

        $result = file_put_contents(filename: $fullPath, data: $contents, flags: LOCK_EX);
        if ($result === false) {
            throw new StorageException('Unable to write file to storage path: ' . $path);
        }

        if ($this->private) {
            chmod($fullPath, permissions: 0o600);
        }

        return true;
    }

    public function putStream(string $path, mixed $stream): bool
    {
        if (!is_resource($stream)) {
            throw new StorageException('Stream must be a valid resource.');
        }

        $fullPath = $this->buildFullPath($path);
        $this->createDirectory(dirname($fullPath));

        $target = fopen(filename: $fullPath, mode: 'wb');
        if ($target === false) {
            throw new StorageException('Unable to open file for writing: ' . $path);
        }

        try {
            if (stream_copy_to_stream($stream, $target) === false) {
                throw new StorageException('Unable to write stream contents: ' . $path);
            }
        } finally {
            fclose($target);
        }

        if ($this->private) {
            chmod($fullPath, permissions: 0o600);
        }

        return true;
    }

    public function get(string $path): string
    {
        $fullPath = $this->buildFullPath($path);
        $contents = file_get_contents($fullPath);

        if ($contents === false) {
            throw new StorageException('Unable to read file from storage path: ' . $path);
        }

        return $contents;
    }

    public function delete(string $path): bool
    {
        $fullPath = $this->buildFullPath($path);
        if (!file_exists($fullPath)) {
            return false;
        }

        $result = unlink($fullPath);
        if ($result === false) {
            throw new StorageException('Unable to delete file from storage path: ' . $path);
        }

        $this->removeEmptyPrivateDirectory(dirname($fullPath));

        return true;
    }

    public function exists(string $path): bool
    {
        return file_exists($this->buildFullPath($path));
    }

    public function url(string $path): string
    {
        $normalizedPath = $this->normalizePathForUrl($path);
        if ($this->publicBaseUrl !== null && $this->publicBaseUrl !== '') {
            return rtrim(string: $this->publicBaseUrl, characters: '/') . '/' . $normalizedPath;
        }

        return str_replace(search: '\\', replace: '/', subject: $this->buildFullPath($path));
    }

    public function size(string $path): int
    {
        $fullPath = $this->buildFullPath($path);
        $size = filesize($fullPath);

        if ($size === false) {
            throw new StorageException('Unable to fetch file size for storage path: ' . $path);
        }

        return $size;
    }

    /**
     * In private mode only the folder of the file is owner-only: its parents are shared with
     * other files of the installation, such as the attachments of a tenant, and are created
     * like any other folder.
     */
    private function createDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        if ($this->private) {
            $this->makeDirectory(dirname($directory), permissions: 0o775);
        }

        $this->makeDirectory($directory, permissions: $this->private ? 0o700 : 0o775);
    }

    private function makeDirectory(string $directory, int $permissions): void
    {
        if (
            !is_dir($directory)
            && !mkdir(directory: $directory, permissions: $permissions, recursive: true)
            && !is_dir($directory)
        ) {
            throw new StorageException('Unable to create directory for storage path: ' . $directory);
        }
    }

    /**
     * A private folder holds one backup set; once its last file is gone, the folder goes too.
     */
    private function removeEmptyPrivateDirectory(string $directory): void
    {
        if (!$this->private || $directory === $this->rootPath || new FilesystemIterator($directory)->valid()) {
            return;
        }

        rmdir($directory);
    }

    private function buildFullPath(string $path): string
    {
        return $this->rootPath . DIRECTORY_SEPARATOR . $this->normalizePath($path);
    }

    private function normalizePathForUrl(string $path): string
    {
        $normalizedPath = ltrim(string: str_replace(search: '\\', replace: '/', subject: trim($path)), characters: '/');
        if ($normalizedPath === '') {
            throw new StorageException('Invalid storage path.');
        }

        $segments = explode('/', $normalizedPath);
        foreach ($segments as $segment) {
            if ($segment === '..' || $segment === '') {
                throw new StorageException('Invalid storage path.');
            }
        }

        return $normalizedPath;
    }

    private function normalizePath(string $path): string
    {
        return str_replace('/', DIRECTORY_SEPARATOR, $this->normalizePathForUrl($path));
    }

    public function readStream(string $path): mixed
    {
        $fullPath = $this->buildFullPath($path);
        $stream = is_file($fullPath) ? fopen($fullPath, mode: 'rb') : false;
        if ($stream === false) {
            throw new StorageException('Unable to open file from storage path: ' . $path);
        }

        return $stream;
    }

    public function list(string $prefix = ''): array
    {
        $directory = $prefix === '' ? $this->rootPath : $this->buildFullPath($prefix);
        if (!is_dir($directory)) {
            return [];
        }

        $paths = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $directory,
            FilesystemIterator::SKIP_DOTS,
        ));
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }

            $relativePath = substr($file->getPathname(), strlen($this->rootPath) + 1);
            $paths[] = str_replace(search: '\\', replace: '/', subject: $relativePath);
        }

        sort($paths);

        return $paths;
    }
}
