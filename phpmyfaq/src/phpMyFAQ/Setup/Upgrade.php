<?php

/**
 * The Upgrade class used for upgrading/installing phpMyFAQ from a ZIP file.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2023-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2023-06-30
 */

declare(strict_types=1);

namespace phpMyFAQ\Setup;

use FilesystemIterator;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\DownloadHostType;
use phpMyFAQ\Enums\ReleaseType;
use phpMyFAQ\System;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use ZipArchive;

class Upgrade extends AbstractSetup
{
    final public const string GITHUB_PATH = 'thorsten/phpMyFAQ/releases/download/development-nightly-%s/';

    private const string GITHUB_FILENAME = 'phpMyFAQ-nightly-%s.zip';

    private const string PHPMYFAQ_FILENAME = 'phpMyFAQ-%s.zip';

    /**
     * Package downloads, the extracted code and the full-installation backup
     * live below content/core/, which every shipped server configuration
     * refuses to serve, so an extracted PHP file can never be executed and
     * the backup (it contains the database credentials) is never downloadable.
     */
    public string $upgradeDirectory = PMF_CONTENT_DIR . '/core/upgrades';

    /**
     * Top-level directories of the package that are never copied into the
     * installation: the installer must not be re-deployed over a live site
     * and the configuration of the installation must never be replaced.
     */
    private const array PROTECTED_PACKAGE_PATHS = ['setup', 'content/core/config'];

    private string $installationDirectory;

    private bool $isNightly;

    private HttpClientInterface $httpClient;

    private PackageVerifier $packageVerifier;

    public function __construct(
        protected System $system,
        private readonly Configuration $configuration,
        ?HttpClientInterface $httpClient = null,
    ) {
        parent::__construct($this->system);

        $this->installationDirectory = (string) PMF_ROOT_DIR;

        $this->isNightly =
            $this->configuration->get(item: 'upgrade.releaseEnvironment') === ReleaseType::NIGHTLY->value;

        $this->httpClient = $httpClient ?? HttpClient::create(['timeout' => 60]);
        $this->packageVerifier = new PackageVerifier($this->configuration, $this->httpClient);
    }

    /**
     * Method to check if the filesystem is ready for the upgrade
     *
     * @throws Exception
     */
    public function checkFilesystem(): bool
    {
        if (!is_dir($this->upgradeDirectory) && !mkdir($this->upgradeDirectory, permissions: 0o755, recursive: true)) {
            throw new Exception(message: 'The folder ' . $this->upgradeDirectory . ' is missing.');
        }

        if (!is_dir(PMF_CONTENT_DIR . '/user/attachments')) {
            throw new Exception(message: 'The folder /content/user/attachments is missing.');
        }

        if (!is_dir(PMF_CONTENT_DIR . '/user/images')) {
            throw new Exception(message: 'The folder /content/user/images is missing.');
        }

        if (!is_dir(PMF_CONTENT_DIR . '/core/data')) {
            throw new Exception(message: 'The folder /content/core/data is missing.');
        }

        if (!is_dir((string) PMF_ROOT_DIR . '/assets/templates')) {
            throw new Exception(message: 'The folder /phpmyfaq/assets/templates is missing.');
        }

        if (
            !is_file(PMF_CONTENT_DIR . '/core/config/constants.php')
            || !is_file(PMF_CONTENT_DIR . '/core/config/database.php')
        ) {
            throw new Exception(message: 'The files /content/core/config/constant.php and'
            . ' /content/core/config/database.php are missing.');
        }

        if (
            $this->configuration->isElasticsearchActive()
            && !is_file(PMF_CONTENT_DIR . '/core/config/elasticsearch.php')
        ) {
            throw new Exception(message: 'The file /content/core/config/elasticsearch.php is missing.');
        }

        if ($this->configuration->isLdapActive() && !is_file(PMF_CONTENT_DIR . '/core/config/ldap.php')) {
            throw new Exception(message: 'The file /content/core/config/ldap.php is missing.');
        }

        if (
            $this->configuration->isSignInWithMicrosoftActive() && !is_file(PMF_CONTENT_DIR . '/core/config/azure.php')
        ) {
            throw new Exception(message: 'The file /content/core/config/azure.php is missing.');
        }

        // The install step overwrites the whole installation tree, so every
        // existing file and directory must be writable for the web server
        // user. A non-writable path would otherwise leave a partially updated
        // installation behind. The upgrade directory is skipped because it is
        // managed by the updater itself.
        $nonWritablePaths = WritablePathScanner::getNonWritablePaths(
            $this->installationDirectory,
            $this->upgradeDirectory,
        );

        if ($nonWritablePaths !== []) {
            throw new Exception(
                message: 'The following files or directories are not writable for the web server: '
                    . WritablePathScanner::formatPathList($nonWritablePaths),
            );
        }

        return true;
    }

    /**
     * Method to download a phpMyFAQ package, throws an exception if it doesn't work
     *
     * @throws Exception
     * @todo handle possible proxy servers
     */
    public function downloadPackage(string $version): string
    {
        $url = $this->getDownloadHost() . $this->getPath() . $this->getFilename($version);

        $attempts = 3;
        $lastExceptionMessage = null;

        for ($i = 0; $i < $attempts; $i++) {
            try {
                $response = $this->httpClient->request(method: 'GET', url: $url);

                if ($response->getStatusCode() !== 200) {
                    throw new Exception(
                        message: 'Cannot download package (HTTP Status: ' . $response->getStatusCode() . ').',
                    );
                }

                $package = $response->getContent();

                $targetPath = $this->upgradeDirectory . DIRECTORY_SEPARATOR . $this->getFilename($version);
                file_put_contents($targetPath, $package);

                return $targetPath;
            } catch (
                TransportExceptionInterface|ClientExceptionInterface|RedirectionExceptionInterface|ServerExceptionInterface $exception
            ) {
                $lastExceptionMessage = $exception->getMessage();

                // After the last attempt, throw the exception outward
                if ($i === ($attempts - 1)) {
                    throw new Exception(
                        'Download failed after ' . $attempts . ' attempts: ' . $lastExceptionMessage,
                        previous: $exception,
                    );
                }

                // Short sleep to mitigate transient network issues
                usleep(microseconds: 250_000); // 250ms
            }
        }

        // Should not be reached, but for safety
        throw new Exception('Download failed: ' . $lastExceptionMessage);
    }

    /**
     * Verifies a downloaded release package against the published checksums.
     *
     * @param string $path | Path to a zip file
     * @param string $version | Version to verify
     * @throws TransportExceptionInterface
     */
    public function verifyPackage(string $path, string $version): bool
    {
        return $this->packageVerifier->verifyRelease($path, $version);
    }

    /**
     * Verifies a nightly build against the SHA-256 digest GitHub publishes in
     * the release asset metadata (see PackageVerifier::verifyNightly()).
     */
    public function verifyNightlyPackage(string $path): bool
    {
        return $this->packageVerifier->verifyNightly($path);
    }

    public function isUnverifiedNightlyAllowed(): bool
    {
        return $this->packageVerifier->isUnverifiedNightlyAllowed();
    }

    /**
     * Method to extract the downloaded phpMyFAQ package
     *
     * @param string   $path | Path of the package
     * @throws Exception
     */
    public function extractPackage(string $path, callable $progressCallback): bool
    {
        $zipArchive = new ZipArchive();

        if (!is_file($path)) {
            throw new Exception(message: 'Given path to download package is not valid.');
        }

        // Defense in depth: the package must live inside the controlled upgrade
        // directory (where downloadPackage() stores verified downloads). This
        // prevents extraction of an arbitrary file path injected into the
        // upgrade.lastDownloadedPackage configuration value. Verified downloads
        // are stored directly in that directory, so files in subdirectories
        // (extracted packages, misplaced uploads) are rejected as well.
        $realPath = realpath($path);
        $realUpgradeDirectory = realpath($this->upgradeDirectory);

        if ($realPath === false || $realUpgradeDirectory === false || dirname($realPath) !== $realUpgradeDirectory) {
            throw new Exception(message: 'Given path to download package is outside the upgrade directory.');
        }

        // open() returns true or an error code; the archive must not be touched when it failed,
        // registering the progress callback on it would throw a ValueError instead.
        if ($zipArchive->open($realPath) !== true) {
            throw new Exception(message: 'Cannot open zipped download package.');
        }

        $zipArchive->registerProgressCallback(rate: 0.05, callback: static function (float $rate) use (
            $progressCallback,
        ): void {
            $progress = (int) ($rate * 100) . '%';
            $progressCallback($progress);
        });

        // Secure extraction to prevent Zip Slip vulnerability
        $extractPath = $this->upgradeDirectory . '/new/';
        $this->secureExtractZip($zipArchive, $extractPath);

        return $zipArchive->close();
    }

    /**
     * Securely extracts a ZIP archive, preventing Zip Slip attacks
     *
     * @param ZipArchive $zipArchive The ZIP archive to extract
     * @param string $destination The destination directory
     * @throws Exception If a malicious path is detected
     */
    private function secureExtractZip(ZipArchive $zipArchive, string $destination): void
    {
        // Normalize destination path
        $resolvedDestination = realpath($destination);
        $destination =
            rtrim($resolvedDestination !== false ? $resolvedDestination : $destination, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR;

        // Create destination directory if it doesn't exist
        if (!is_dir($destination)) {
            mkdir(directory: $destination, permissions: 0o755, recursive: true);
        }

        // Iterate through all entries in the archive
        for ($i = 0; $i < $zipArchive->numFiles; $i++) {
            $entry = $zipArchive->getNameIndex($i);
            if ($entry === false) {
                continue;
            }

            // Validate the entry path to prevent directory traversal
            if (!$this->isPathSafe($entry, $destination)) {
                $this->configuration->getLogger()->error('Zip Slip attack detected in package', [
                    'malicious_entry' => $entry,
                ]);
                throw new Exception(message: sprintf('Malicious path detected in archive: %s', $entry));
            }

            // Extract individual file
            $zipArchive->extractTo($destination, $entry);
        }
    }

    /**
     * Validates that a ZIP entry path is safe and doesn't escape the destination directory
     *
     * @param string $entryPath The path from the ZIP entry
     * @param string $destination The destination directory
     * @return bool True if path is safe, false otherwise
     */
    private function isPathSafe(string $entryPath, string $destination): bool
    {
        // Remove any null bytes
        $entryPath = str_replace(search: "\0", replace: '', subject: $entryPath);

        // Build the full destination path
        $fullPath = $destination . $entryPath;

        // Resolve the real path (this resolves .. and . sequences)
        $realPath = realpath(dirname($fullPath));
        if ($realPath === false) {
            // Path doesn't exist yet, construct it manually
            $realPath = (string) realpath($destination) . DIRECTORY_SEPARATOR . dirname($entryPath);
        }

        // Normalize both paths for comparison
        $resolvedNormalizedDestination = realpath($destination);
        $normalizedDestination = rtrim(
            $resolvedNormalizedDestination !== false ? $resolvedNormalizedDestination : $destination,
            DIRECTORY_SEPARATOR,
        );
        $normalizedPath = rtrim($realPath, DIRECTORY_SEPARATOR);

        // Check if the resolved path is within the destination directory
        if (!str_starts_with($normalizedPath, $normalizedDestination)) {
            return false;
        }

        // Additional check: reject paths with directory traversal sequences
        if (preg_match('#(\.\./)|(\.\.)|(\./)|(^/)#', $entryPath)) {
            return false;
        }

        // Check for absolute paths (Unix and Windows)
        if (str_starts_with($entryPath, '/') || preg_match('#^[a-zA-Z]:#', $entryPath)) {
            return false;
        }

        return true;
    }

    /**
     * Method to create a temporary backup of the current files
     *
     * @param string   $backupName | Name of the created backup
     * @throws Exception
     */
    public function createTemporaryBackup(string $backupName, callable $progressCallback): bool
    {
        $outputZipFile = $this->upgradeDirectory . DIRECTORY_SEPARATOR . $backupName;

        if (file_exists($outputZipFile)) {
            throw new Exception(message: 'Backup file already exists.');
        }

        // ZipArchive only reports a missing or read-only directory when the
        // archive is closed, as a PHP warning after the whole installation
        // has been read; check up front and name the directory instead.
        if (!is_dir($this->upgradeDirectory) || !is_writable($this->upgradeDirectory)) {
            throw new Exception(
                message: 'Cannot create backup file: the directory ' . $this->upgradeDirectory . ' is not writable.',
            );
        }

        $zipArchive = new ZipArchive();
        if ($zipArchive->open($outputZipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new Exception(message: 'Cannot create backup file.');
        }

        $sourceDir = (string) PMF_ROOT_DIR;
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDir),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        $zipArchive->registerProgressCallback(rate: 0.05, callback: static function (float $rate) use (
            $progressCallback,
        ): void {
            $progress = (int) ($rate * 100) . '%';
            $progressCallback($progress);
        });

        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }

            $filePath = $file->getRealPath();
            if ($filePath === false) {
                continue;
            }

            if (str_contains($filePath, $this->upgradeDirectory . DIRECTORY_SEPARATOR)) {
                continue;
            }

            if (is_dir($filePath)) {
                $zipArchive->addEmptyDir(str_replace(
                    $sourceDir . DIRECTORY_SEPARATOR,
                    replace: '',
                    subject: $filePath . DIRECTORY_SEPARATOR,
                ));
                continue;
            }

            if (!is_file($filePath)) {
                continue;
            }

            $zipArchive->addFile($filePath, str_replace(
                $sourceDir . DIRECTORY_SEPARATOR,
                replace: '',
                subject: $filePath,
            ));
        }

        $zipArchive->close();

        return file_exists($outputZipFile);
    }

    /**
     * Method to install the package. Throws an exception if any file cannot
     * be copied, so a partially updated installation is never reported as a
     * success.
     *
     * @throws Exception
     */
    public function installPackage(callable $progressCallback): bool
    {
        // realpath() is required because getRealPath() below returns resolved
        // paths: with a symlinked installation the configured prefix would
        // never match and every file would be copied to a wrong destination.
        $sourceDir = realpath($this->upgradeDirectory . '/new/phpmyfaq');

        if ($sourceDir === false) {
            throw new Exception(message: 'The extracted package is missing, please run the extract step again.');
        }

        $destinationDir = $this->installationDirectory;

        $sourceDirIterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        $totalFiles = iterator_count($sourceDirIterator);
        $currentFile = 0;
        $failedPaths = [];

        // Failures are collected and reported via the exception below; the
        // error handler keeps PHP warnings from failed copies out of the
        // streamed JSON progress response.
        set_error_handler(static fn(): bool => true);

        try {
            foreach ($sourceDirIterator as $item) {
                if (!$item instanceof \SplFileInfo) {
                    continue;
                }

                $source = $item->getRealPath();
                if ($source === false) {
                    continue;
                }

                $relativePath = substr($source, strlen($sourceDir) + 1);
                $destination = $destinationDir . DIRECTORY_SEPARATOR . $relativePath;

                if (self::isProtectedPackagePath($relativePath)) {
                    ++$currentFile;
                    continue;
                }

                if ($item->isDir()) {
                    if (!is_dir($destination) && !mkdir($destination, permissions: 0o755, recursive: true)) {
                        $failedPaths[] = $relativePath;
                    }
                }

                if (!$item->isDir() && !copy($source, $destination)) {
                    $failedPaths[] = $relativePath;
                }

                ++$currentFile;
                if (($currentFile % 10) !== 0) {
                    continue;
                }

                $progress = 100;
                if ($totalFiles > 0) {
                    $progress = (int) (($currentFile / $totalFiles) * 100) . '%';
                }

                $progressCallback($progress);
            }
        } finally {
            restore_error_handler();
        }

        if ($failedPaths !== []) {
            throw new Exception(message: sprintf(
                'Could not copy %d path(s) into the installation directory: %s.'
                . ' Please check the file permissions and run the update again.',
                count($failedPaths),
                WritablePathScanner::formatPathList($failedPaths),
            ));
        }

        $this->resetOpcache();

        return true;
    }

    /**
     * Returns true for package paths that must never be copied into a live
     * installation (see PROTECTED_PACKAGE_PATHS).
     */
    public static function isProtectedPackagePath(string $relativePath): bool
    {
        $normalizedPath = str_replace(search: '\\', replace: '/', subject: $relativePath);
        return array_any(
            self::PROTECTED_PACKAGE_PATHS,
            fn($protectedPath): bool => $normalizedPath === $protectedPath
            || str_starts_with($normalizedPath, $protectedPath . '/'),
        );
    }

    /**
     * Drops all cached bytecode after the files have been replaced. With
     * opcache.validate_timestamps=0 (or an exhausted cache) PHP would
     * otherwise keep executing classes of the previous version and fail with
     * undefined-method errors against the freshly installed code.
     */
    private function resetOpcache(): void
    {
        if (!function_exists('opcache_reset')) {
            return;
        }

        // opcache.restrict_api can make the reset fail with a warning; a
        // failed reset must not abort an otherwise successful installation.
        set_error_handler(static fn(): bool => true);

        try {
            opcache_reset();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Removes everything the update left behind: the extracted package, the
     * downloaded archive and the temporary full-installation backup (which
     * contains the configuration files and must not linger on disk).
     */
    public function cleanUp(): bool
    {
        $success = $this->removeDirectory($this->upgradeDirectory . '/new');

        $archives = glob($this->upgradeDirectory . '/*.zip');

        foreach ($archives === false ? [] : $archives as $archive) {
            if (!is_file($archive) || unlink($archive)) {
                continue;
            }

            $success = false;
        }

        return $success;
    }

    private function removeDirectory(string $directory): bool
    {
        if (!is_dir($directory)) {
            return true;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }

            $filePath = $file->getPathname();

            if ($file->isDir()) {
                rmdir($filePath);
                continue;
            }

            unlink($filePath);
        }

        return rmdir($directory);
    }

    /**
     * Returns the host for download packages, so either github.com or download.phpmyfaq.de
     */
    public function getDownloadHost(): string
    {
        if ($this->isNightly()) {
            return DownloadHostType::GITHUB->value;
        }

        return DownloadHostType::PHPMYFAQ->value;
    }

    /**
     * Returns the path to the download package, it's an empty string for development and production releases
     */
    public function getPath(): string
    {
        if ($this->isNightly()) {
            return sprintf(self::GITHUB_PATH, date(format: 'Y-m-d'));
        }

        return '';
    }

    /**
     * Returns the filename of the download package
     */
    public function getFilename(string $version): string
    {
        if ($this->isNightly()) {
            return sprintf(self::GITHUB_FILENAME, date(format: 'Y-m-d'));
        }

        return sprintf(self::PHPMYFAQ_FILENAME, $version);
    }

    public function setUpgradeDirectory(string $upgradeDirectory): void
    {
        $this->upgradeDirectory = $upgradeDirectory;
    }

    public function setInstallationDirectory(string $installationDirectory): void
    {
        $this->installationDirectory = $installationDirectory;
    }

    public function isNightly(): bool
    {
        return $this->isNightly;
    }

    public function setIsNightly(bool $isNightly): void
    {
        $this->isNightly = $isNightly;
    }

    public function isMaintenanceEnabled(): bool
    {
        return true === $this->configuration->get(item: 'main.maintenanceMode');
    }
}
