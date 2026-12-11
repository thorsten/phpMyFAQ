<?php

/**
 * Creates and extracts the archive of attachments and uploaded images of a backup set.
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
 * @since     2026-12-08
 */

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use FilesystemIterator;
use phpMyFAQ\Configuration;
use phpMyFAQ\Storage\StorageInterface;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Filesystem\Filesystem;
use ZipArchive;

final readonly class FilesArchiver
{
    public const string PART_NAME = 'files.zip';

    private const string OBJECT_FOLDER = 'storage';

    /** Suffixes a web server may execute or interpret as its configuration. */
    private const array FORBIDDEN_SUFFIXES = [
        'php',
        'php3',
        'php4',
        'php5',
        'php7',
        'php8',
        'phtml',
        'pht',
        'phps',
        'phar',
        'shtml',
        'cgi',
        'pl',
        'py',
        'asp',
        'aspx',
        'ashx',
        'asmx',
        'jsp',
        'htaccess',
        'ini',
        'config',
    ];

    /**
     * @param array<string, string> $directories archive folder => local directory
     * @param StorageInterface|null $objectStorage attachment storage that is not one of the directories
     * @param string|null $backupDirectory a backup storage on the local filesystem; never archived
     */
    public function __construct(
        private array $directories,
        private ?StorageInterface $objectStorage = null,
        private ?string $backupDirectory = null,
    ) {
    }

    /**
     * Unencrypted attachments go through the storage abstraction, encrypted ones are written
     * directly below the attachments directory, so both places belong to a backup.
     */
    public static function forInstallation(Configuration $configuration, StorageInterface $attachmentStorage): self
    {
        $attachments = defined('PMF_ATTACHMENTS_DIR') && PMF_ATTACHMENTS_DIR !== false
            ? (string) PMF_ATTACHMENTS_DIR
            : (string) PMF_ROOT_DIR . '/content/user/attachments';
        $directories = [
            'attachments' => $attachments,
            'images' => PMF_CONTENT_DIR . '/user/images',
        ];

        // A separate backup root may be anywhere, also below one of the directories.
        $backupRoot = $configuration->get('storage.backup.filesystem.root');
        $backupDirectory =
            strtolower(trim((string) ($configuration->get('storage.backup.type') ?? ''))) === 'filesystem'
            && is_string($backupRoot)
            && trim($backupRoot) !== ''
                ? trim($backupRoot)
                : null;

        if (strtolower((string) ($configuration->get('storage.type') ?? 'filesystem')) !== 'filesystem') {
            return new self($directories, $attachmentStorage, $backupDirectory);
        }

        $root = $configuration->get('storage.filesystem.root');
        if (is_string($root) && trim($root) !== '' && realpath(trim($root)) !== realpath($attachments)) {
            $directories['storage-root'] = trim($root);
        }

        return new self($directories, backupDirectory: $backupDirectory);
    }

    public function create(string $targetFile): FilesArchive
    {
        $filesystem = new Filesystem();
        $workDirectory = $targetFile . '.work';
        $skipped = [];

        $zip = new ZipArchive();
        if ($zip->open($targetFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw BackupException::archiveFailed($targetFile . ' cannot be created.');
        }

        try {
            $filesystem->mkdir($workDirectory, mode: 0o700);
            foreach ($this->directories as $folder => $directory) {
                // An entry per folder keeps the archive valid when there is nothing to back up.
                $zip->addEmptyDir($folder);
                foreach ($this->filesBelow($directory) as $relativePath => $file) {
                    if (!self::belongsInBackup($folder, $relativePath)) {
                        $skipped[] = self::leftOutByDesign($folder, $relativePath)
                            ? null
                            : $folder . '/' . $relativePath;
                        continue;
                    }

                    $this->add($zip, $file, $folder . '/' . $relativePath);
                }
            }

            if ($this->objectStorage !== null) {
                $zip->addEmptyDir(self::OBJECT_FOLDER);
                foreach ($this->objectStorage->list() as $number => $path) {
                    if (!self::belongsInBackup(self::OBJECT_FOLDER, $path)) {
                        $skipped[] = self::leftOutByDesign(self::OBJECT_FOLDER, $path)
                            ? null
                            : self::OBJECT_FOLDER . '/' . $path;
                        continue;
                    }

                    // ZipArchive reads the files when it is closed, so the copies must exist until then.
                    $copy = sprintf('%s/%d', $workDirectory, $number);
                    $this->copyStream($this->objectStorage->readStream($path), $copy);
                    $this->add($zip, $copy, self::OBJECT_FOLDER . '/' . $path);
                }
            }

            if (!$zip->close()) {
                throw BackupException::archiveFailed($targetFile . ' cannot be written.');
            }
        } finally {
            $filesystem->remove($workDirectory);
        }

        $skipped = array_values(array_filter($skipped, is_string(...)));
        sort($skipped);

        return new FilesArchive(BackupPart::fromFile(self::PART_NAME, $targetFile), $skipped);
    }

    /**
     * Checks every entry of the archive without writing anything.
     */
    public function assertExtractable(string $archiveFile): void
    {
        $zip = $this->open($archiveFile);
        try {
            $this->checkedEntries($zip);
        } finally {
            $zip->close();
        }
    }

    /**
     * @return int number of files written
     */
    public function extract(string $archiveFile): int
    {
        $zip = $this->open($archiveFile);

        try {
            // Check every entry before the first file is written.
            $entries = $this->checkedEntries($zip);

            foreach ($entries as $index => $name) {
                $stream = $zip->getStreamIndex($index);
                if ($stream === false) {
                    throw BackupException::archiveFailed(sprintf('the entry %s cannot be read.', $name));
                }

                [$folder, $relativePath] = explode('/', $name, limit: 2);
                if ($folder === self::OBJECT_FOLDER && $this->objectStorage !== null) {
                    $this->objectStorage->putStream($relativePath, $stream);
                    fclose($stream);
                    continue;
                }

                $this->copyStream($stream, $this->directories[$folder] . '/' . $relativePath);
            }
        } finally {
            $zip->close();
        }

        return count($entries);
    }

    private function open(string $archiveFile): ZipArchive
    {
        $zip = new ZipArchive();
        if ($zip->open($archiveFile, ZipArchive::RDONLY) !== true) {
            throw BackupException::archiveFailed($archiveFile . ' cannot be opened.');
        }

        return $zip;
    }

    /**
     * @return array<int, string> index => name of every file entry; folders are checked, not listed
     */
    private function checkedEntries(ZipArchive $zip): array
    {
        $entries = [];
        for ($index = 0; $index < $zip->numFiles; ++$index) {
            $name = (string) $zip->getNameIndex($index);
            if (str_ends_with($name, '/')) {
                $this->assertSafe(rtrim($name, characters: '/') . '/x');
                continue;
            }

            $this->assertSafe($name);
            $this->assertNoSymbolicLink($name);
            $entries[$index] = $name;
        }

        return $entries;
    }

    /**
     * @return iterable<string, string> relative path with "/" => absolute path
     */
    private function filesBelow(string $directory): iterable
    {
        if (!is_dir($directory)) {
            return;
        }

        // The backup directory is left out before it is entered, wherever it lies below the directory.
        $backupDirectory = $this->backupDirectory === null ? false : realpath($this->backupDirectory);
        if ($backupDirectory !== false && realpath($directory) === $backupDirectory) {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                static fn(mixed $file): bool => (
                    $backupDirectory === false
                    || !$file instanceof SplFileInfo
                    || $file->getRealPath() !== $backupDirectory
                ),
            ),
        );
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }

            $relativePath = substr($file->getPathname(), strlen(rtrim($directory, characters: '/\\')) + 1);
            // Only the separator of this system: on Linux a backslash is part of the file name.
            yield str_replace(search: DIRECTORY_SEPARATOR, replace: '/', subject: $relativePath) =>
                $file->getPathname();
        }
    }

    private function add(ZipArchive $zip, string $file, string $entry): void
    {
        if (!$zip->addFile($file, $entry)) {
            throw BackupException::archiveFailed(sprintf('%s cannot be added.', $entry));
        }
    }

    private function assertSafe(string $entry): void
    {
        $segments = explode('/', $entry);
        $folders = array_keys($this->directories);
        if ($this->objectStorage !== null) {
            $folders[] = self::OBJECT_FOLDER;
        }

        $unsafe =
            count($segments) < 2
            || str_contains($entry, '\\')
            || str_contains($entry, "\0")
            || !in_array($segments[0], $folders, strict: true)
            || array_intersect($segments, ['', '.', '..']) !== []
            || !self::belongsInBackup($segments[0], implode('/', array_slice($segments, 1)));

        if ($unsafe) {
            throw BackupException::unsafeArchiveEntry($entry);
        }
    }

    /**
     * A safe name is not enough: a symbolic link that already exists at the target, or at one of
     * its folders, would lead the write out of the directory. The directory itself may be a link.
     */
    private function assertNoSymbolicLink(string $entry): void
    {
        [$folder, $relativePath] = explode('/', $entry, limit: 2);
        if (!array_key_exists($folder, $this->directories)) {
            return;
        }

        $path = $this->directories[$folder];
        foreach (explode('/', $relativePath) as $segment) {
            $path .= '/' . $segment;
            if (is_link($path)) {
                throw BackupException::unsafeArchiveEntry($entry);
            }
        }
    }

    /**
     * The one rule for what a files backup holds, used to skip files on create and to refuse
     * an archive on extract: never backup storage, dotfiles, names Windows rewrites or that
     * contain a backslash, or anything a web server would run or read as configuration.
     */
    private static function belongsInBackup(string $folder, string $relativePath): bool
    {
        if (self::leftOutByDesign($folder, $relativePath)) {
            return false;
        }

        $segments = explode('/', $relativePath);
        foreach ($segments as $segment) {
            if (
                str_ends_with($segment, '.')
                || str_ends_with($segment, ' ')
                || preg_match('/[\\x00-\\x1f\\x7f:\\\\]/', $segment) === 1
            ) {
                return false;
            }
        }

        $suffixes = array_slice(explode('.', strtolower(end($segments))), 1);

        return array_intersect($suffixes, self::FORBIDDEN_SUFFIXES) === [];
    }

    /**
     * The backup storage and dotfiles such as .htaccess or .gitkeep: every installation has them,
     * so leaving them out is not worth a warning.
     */
    private static function leftOutByDesign(string $folder, string $relativePath): bool
    {
        $segments = explode('/', $relativePath);
        if ($folder !== self::OBJECT_FOLDER && ($segments[1] ?? null) === 'backups' && ctype_digit($segments[0])) {
            return true;
        }

        return array_filter($segments, static fn(string $segment): bool => str_starts_with($segment, '.')) !== [];
    }

    /**
     * @param resource $source closed by this method
     */
    private function copyStream(mixed $source, string $targetFile): void
    {
        new Filesystem()->mkdir(dirname($targetFile));
        $target = fopen($targetFile, mode: 'wb');
        try {
            if ($target === false || stream_copy_to_stream($source, $target) === false) {
                throw BackupException::archiveFailed($targetFile . ' cannot be written.');
            }
        } finally {
            fclose($source);
            if ($target !== false) {
                fclose($target);
            }
        }
    }
}
