<?php

/**
 * The Update class updates phpMyFAQ. Classy.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2023-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2023-04-03
 */

declare(strict_types=1);

namespace phpMyFAQ\Setup;

use phpMyFAQ\Administration\AdminLogRepository;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filesystem\Filesystem;
use phpMyFAQ\Forms;
use phpMyFAQ\Plugin\PluginCompatibilityCheck;
use phpMyFAQ\Setup\Installation\DefaultDataSeeder;
use phpMyFAQ\Setup\Installation\SchemaInstaller;
use phpMyFAQ\Setup\Migration\AbstractMigration;
use phpMyFAQ\Setup\Migration\MigrationExecutor;
use phpMyFAQ\Setup\Migration\MigrationInterface;
use phpMyFAQ\Setup\Migration\MigrationRegistry;
use phpMyFAQ\Setup\Migration\MigrationResult;
use phpMyFAQ\Setup\Migration\MigrationTracker;
use phpMyFAQ\System;
use phpMyFAQ\User\CurrentUser;
use Random\RandomException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\HttpFoundation\Request;
use ZipArchive;

class Update extends AbstractSetup
{
    public string $version {
        set {
            $this->version = $value;
        }
    }

    /** @var string[] Legacy queries array for backward compatibility */
    private array $queries = [];

    public bool $dryRun = false {
        set {
            $this->dryRun = $value;
        }
    }

    /** @var string[] Legacy dry-run queries for backward compatibility */
    public array $dryRunQueries = [];

    /** @var MigrationResult[] */
    public array $migrationResults = [];

    private ?string $backupFilename = null;

    private MigrationRegistry $migrationRegistry;

    private MigrationTracker $migrationTracker;

    private MigrationExecutor $migrationExecutor;

    /** The directory the plugins live in; a test points it somewhere else. */
    public string $pluginDirectory;

    /** @var list<string> */
    private array $deactivatedPlugins = [];

    public function __construct(
        protected System $system,
        private readonly Configuration $configuration,
    ) {
        parent::__construct($this->system);

        $this->migrationRegistry = new MigrationRegistry($this->configuration);
        $this->migrationTracker = new MigrationTracker($this->configuration);
        $this->migrationExecutor = new MigrationExecutor(
            $this->configuration,
            $this->migrationTracker,
            new Filesystem((string) PMF_ROOT_DIR),
        );
        $this->pluginDirectory = PMF_CONTENT_DIR . '/plugins';
    }

    /**
     * Checks if the "faqconfig" table is available
     */
    public function isConfigTableNotAvailable(DatabaseDriver $databaseDriver): bool
    {
        $query = sprintf('SELECT * FROM %s%s', Database::getTablePrefix(), 'faqconfig');
        $result = $databaseDriver->query($query);
        return $databaseDriver->numRows($result) === 0;
    }

    /**
     * Creates a backup of the current config files and returns the path to the archive.
     *
     * @throws Exception
     * @throws RandomException
     */
    public function createConfigBackup(string $configDir): string
    {
        $outputZipFile = $configDir . DIRECTORY_SEPARATOR . $this->getBackupFilename();

        $zipArchive = new ZipArchive();
        if ($zipArchive->open($outputZipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new Exception('Cannot create config backup file.');
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($configDir),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($files as $file) {
            $filePath = is_string($file) ? $file : (string) $file;
            $realPath = realpath($filePath);
            $filePath = $realPath !== false ? $realPath : $filePath;
            $isDir = is_dir($filePath);
            $isFile = is_file($filePath);

            if ($file instanceof SplFileInfo) {
                $realPath = $file->getRealPath();
                $filePath = $realPath !== false ? $realPath : $file->getPathname();
                $isDir = $file->isDir();
                $isFile = $file->isFile();
            }
            if ($filePath === '') {
                continue;
            }

            // Exclude the zip we are currently writing
            if ($filePath === $outputZipFile) {
                continue;
            }

            // Only include entries inside the config directory
            if (!str_contains($filePath, $configDir . DIRECTORY_SEPARATOR) && $filePath !== $configDir) {
                continue;
            }

            // Compute a relative path inside the archive
            $relativePath = str_replace(search: $configDir . DIRECTORY_SEPARATOR, replace: '', subject: $filePath);
            $relativePath = ltrim($relativePath, DIRECTORY_SEPARATOR);

            if ($isDir) {
                // Ensure directory entries end with a slash
                $zipArchive->addEmptyDir(rtrim($relativePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
            }

            if ($isFile) {
                $zipArchive->addFile($filePath, $relativePath);
            }
        }

        $zipArchive->close();

        if (!file_exists($outputZipFile)) {
            throw new Exception('Cannot store config backup file.');
        }

        // The archive holds the database credentials, so we return the path on the file
        // system and never a URL: the backup is not meant to be downloaded over HTTP.
        return $outputZipFile;
    }

    /**
     * @throws Exception
     */
    /**
     * Adjusts the RewriteBase of the shipped .htaccess to the request path.
     * The update page is reachable without authentication, so the file (and
     * its backup copy) is only touched during installation, i.e. while no
     * database configuration exists yet, or when an administrator is logged in.
     */
    public function checkInitialRewriteBasePath(Request $request): bool
    {
        if (!$this->isRewriteBaseUpdateAllowed()) {
            return true;
        }

        $basePath = $request->getBasePath();
        if (str_ends_with($basePath, 'update')) {
            $basePath = substr($basePath, offset: 0, length: -strlen('update'));
        }

        $htaccessPath = (string) PMF_ROOT_DIR . '/.htaccess';

        $htaccessUpdater = new HtaccessUpdater();
        return $htaccessUpdater->updateRewriteBase($htaccessPath, $basePath);
    }

    public function isRewriteBaseUpdateAllowed(): bool
    {
        if (!is_file((string) PMF_CONFIG_DIR . '/database.php')) {
            return true;
        }

        try {
            $currentUser = CurrentUser::getCurrentUser($this->configuration);

            if (!$currentUser->isLoggedIn()) {
                return false;
            }

            return $currentUser->isSuperAdmin()
            || $currentUser->perm->hasPermission($currentUser->getUserId(), PermissionType::CONFIGURATION_EDIT->value);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function applyUpdates(): bool
    {
        // Ensure the migration tracking table exists (only when not in dry-run mode)
        if (!$this->dryRun) {
            $this->migrationTracker->ensureTableExists();
        }

        $pendingMigrations = $this->selectPendingMigrations();

        // Set dry-run mode
        $this->migrationExecutor->setDryRun($this->dryRun);

        // Execute migrations
        $this->migrationResults = $this->migrationExecutor->executeMigrations($pendingMigrations);
        $allSucceeded = $this->allMigrationsSucceeded();

        // If dry-run, collect all SQL queries for backward compatibility
        if ($this->dryRun) {
            $this->collectDryRunQueries($pendingMigrations);
            return $allSucceeded;
        }

        if (!$allSucceeded) {
            return false;
        }

        // Special handling for migrations that require immediate execution
        $this->runPostMigrationTasks();
        $this->createMissingTables();
        $this->executeQueries();
        $this->deactivateIncompatiblePlugins();
        $this->updateVersion();

        return true;
    }

    /**
     * Returns true if all migrations succeeded.
     */
    private function allMigrationsSucceeded(): bool
    {
        return array_all($this->migrationResults, static fn($result) => $result->isSuccess());
    }

    /**
     * Converges the live database towards the authoritative DatabaseSchema: creates
     * tables and appends columns it defines that are missing — e.g. for an installation
     * made at, or already past, a version whose migration gained the table or column
     * later. Version-based and checksum-based migration selection cannot see this state.
     */
    private function createMissingTables(): void
    {
        $schemaInstaller = new SchemaInstaller($this->configuration);
        $schemaInstaller->createMissingTables();
        $schemaInstaller->addMissingColumns();
    }

    /**
     * Returns the migrations this update has to execute, in version order: everything newer
     * than the installed version, already-applied migrations that were amended after this
     * installation executed them, back-ported migrations it never executed, and the migration
     * of an installed development version when this installation never executed it.
     *
     * @return array<string, MigrationInterface>
     */
    private function selectPendingMigrations(): array
    {
        $appliedChecksums = $this->migrationTracker->getAppliedChecksums();

        $pendingMigrations = $this->migrationRegistry->getPendingMigrations($this->version);
        $pendingMigrations += $this->getAmendedAppliedMigrations($appliedChecksums);
        $pendingMigrations += $this->migrationRegistry->getMissedBackports(
            $this->version,
            array_keys($appliedChecksums),
        );
        $pendingMigrations += $this->getUnrecordedDevelopmentMigration($appliedChecksums);
        uksort($pendingMigrations, callback: 'version_compare');

        return $pendingMigrations;
    }

    /**
     * Returns the migration of an installed development version when no execution of it is
     * recorded. An installation made at that version got its schema from the installer, which
     * records no migration: the migration of an unreleased version keeps growing, and its later
     * steps would never reach such an installation, as it is neither older than the migration
     * nor known to have applied it. Migration operations are required to be re-run safe.
     *
     * Released versions are left alone: their migrations are final, so an installation made at
     * one has nothing to catch up on.
     *
     * @param array<string, string|null> $appliedChecksums
     * @return array<string, MigrationInterface>
     */
    private function getUnrecordedDevelopmentMigration(array $appliedChecksums): array
    {
        if (!str_ends_with($this->version, '-dev') || array_key_exists($this->version, $appliedChecksums)) {
            return [];
        }

        $migration = $this->migrationRegistry->getMigration($this->version);

        return $migration instanceof MigrationInterface ? [$this->version => $migration] : [];
    }

    /**
     * Returns already-applied migrations whose registered definition changed after this
     * installation executed them — e.g. a migration of an unreleased version that was
     * amended later. Re-running keeps such installations in sync; migration operations
     * are required to be re-run safe.
     *
     * @param array<string, string|null> $appliedChecksums
     * @return array<string, MigrationInterface>
     */
    private function getAmendedAppliedMigrations(array $appliedChecksums): array
    {
        $amendedMigrations = [];
        foreach ($this->migrationRegistry->getMigrations() as $version => $migration) {
            if (!array_key_exists($version, $appliedChecksums)) {
                continue;
            }

            if (!$migration instanceof AbstractMigration) {
                continue;
            }

            // A NULL checksum means the row predates checksum recording; such an
            // installation can never match and would silently miss every amendment,
            // so treat it as amended — migrations are required to be re-run safe.
            $appliedChecksum = $appliedChecksums[$version];
            if ($appliedChecksum === null || $appliedChecksum !== $migration->getChecksum()) {
                $amendedMigrations[$version] = $migration;
            }
        }

        return $amendedMigrations;
    }

    /**
     * Collects SQL queries from migrations for dry-run backward compatibility.
     *
     * @param array<string, MigrationInterface> $migrations
     */
    private function collectDryRunQueries(array $migrations): void
    {
        $report = $this->migrationExecutor->generateDryRunReport($migrations);

        foreach ($report['migrations'] as $migrationData) {
            $operations = $migrationData['operations'] ?? [];
            foreach (is_array($operations) ? $operations : [] as $operation) {
                if (!is_array($operation) || ($operation['type'] ?? null) !== 'sql') {
                    continue;
                }

                $this->dryRunQueries[] = (string) ($operation['query'] ?? '');
            }
        }
    }

    /**
     * Run any post-migration tasks that can't be handled by the migration system.
     */
    private function runPostMigrationTasks(): void
    {
        // Insert form inputs for 4.0.0-alpha.2
        if (version_compare(version1: $this->version, version2: '4.0.0-alpha.2', operator: '<')) {
            $this->insertFormInputs();
        }

        // Handle admin log hash migration for 4.2.0-alpha
        if (version_compare(version1: $this->version, version2: '4.2.0-alpha', operator: '<')) {
            $this->migrateAdminLogHashes();
        }
    }

    /**
     * Insert form inputs (special handling required due to complex business logic).
     */
    private function insertFormInputs(): void
    {
        try {
            // A failed update attempt may already have inserted the default form data,
            // so the table is emptied before the defaults are inserted again.
            $this->queries[] = sprintf('DELETE FROM %sfaqforms', Database::getTablePrefix());

            $forms = new Forms($this->configuration);
            $seeder = new DefaultDataSeeder();
            foreach ($seeder->getFormInputs() as $input) {
                $this->queries[] = $forms->getInsertQueries($input);
            }
        } catch (\Exception) {
            // Form inputs may already exist
            return;
        }
    }

    /**
     * Returns detailed dry-run results including all operation types.
     *
     * @return array<string, mixed>
     */
    public function getDryRunResults(): array
    {
        return $this->migrationExecutor->generateDryRunReport($this->selectPendingMigrations());
    }

    /**
     * Returns the formatted dry-run report as a string.
     */
    public function getFormattedDryRunReport(): string
    {
        $report = $this->migrationExecutor->generateDryRunReport($this->selectPendingMigrations());
        return $this->migrationExecutor->formatDryRunReport($report);
    }

    /**
     * @throws Exception
     */
    private function executeQueries(): void
    {
        if ($this->dryRun) {
            foreach ($this->queries as $query) {
                $this->dryRunQueries[] = $query;
            }

            return;
        }

        foreach ($this->queries as $query) {
            try {
                $result = $this->configuration->getDb()->query($query);
            } catch (\Throwable $throwable) {
                // The failing statement is essential for diagnosing update problems
                throw new Exception(sprintf('%s (Query: %s)', $throwable->getMessage(), $query), previous: $throwable);
            }

            // Some drivers (e.g. PostgreSQL) return false instead of throwing
            if ($result === false) {
                throw new Exception(sprintf('%s (Query: %s)', $this->configuration->getDb()->error(), $query));
            }
        }
    }

    /**
     * The version is read from the System.php on disk: when the files were replaced earlier in
     * this process, the loaded System class still reports the version from before the update,
     * and storing that one would make the next request run the migrations again.
     */
    private function updateVersion(): void
    {
        $installedCode = $this->installedCode();

        $this->configuration->update([
            'main.currentApiVersion' => $installedCode->apiVersion() ?? System::getApiVersion(),
        ]);
        $this->configuration->update(['main.currentVersion' => $installedCode->version() ?? System::getVersion()]);
    }

    private function installedCode(): SystemFileVersion
    {
        return new SystemFileVersion((string) new \ReflectionClass(System::class)->getFileName());
    }

    /**
     * Runs after the migrations created the plugin table and before the new version is stored, so no
     * request of the new version loads a plugin that does not support it. None of its code runs and
     * nothing here can fail the update.
     */
    private function deactivateIncompatiblePlugins(): void
    {
        $this->deactivatedPlugins = PluginCompatibilityCheck::afterUpdate(
            $this->configuration,
            $this->pluginDirectory,
            $this->installedCode()->version() ?? System::getVersion(),
        );
    }

    /**
     * The plugins deactivated because they do not support the new version: by the last applyUpdates()
     * or, before it ran, by the check of the plugin manager in the first request of the new code.
     *
     * @return list<string>
     */
    public function getDeactivatedPlugins(): array
    {
        return $this->deactivatedPlugins;
    }

    /**
     * @throws RandomException
     */
    private function getBackupFilename(): string
    {
        if ($this->backupFilename === null) {
            $randomHash = bin2hex(random_bytes(4)); // 8-character hex string
            $this->backupFilename = sprintf('phpmyfaq-config-backup.%s.%s.zip', date(format: 'Y-m-d'), $randomHash);
        }

        return $this->backupFilename;
    }

    private function migrateAdminLogHashes(): void
    {
        if (version_compare(version1: $this->version, version2: '4.2.0-alpha', operator: '<')) {
            $repository = new AdminLogRepository($this->configuration);

            try {
                $entries = $repository->getAll();
                $previousHash = null;

                foreach ($entries as $entity) {
                    // An entry hashed by an interrupted run is the predecessor of the next one
                    if ($entity->getHash() !== null) {
                        $previousHash = $entity->getHash();
                        continue;
                    }

                    $entity->setPreviousHash($previousHash);
                    $hash = $entity->calculateHash();

                    // Execute UPDATE directly instead of adding to the queries array
                    $updateQuery = sprintf(
                        "UPDATE %sfaqadminlog SET hash = '%s', previous_hash = %s WHERE id = %d",
                        Database::getTablePrefix(),
                        $this->configuration->getDb()->escape($hash),
                        $previousHash !== null
                            ? "'" . $this->configuration->getDb()->escape($previousHash) . "'"
                            : 'NULL',
                        $entity->getId(),
                    );

                    $this->configuration->getDb()->query($updateQuery);

                    $previousHash = $hash;
                }
            } catch (\Exception $e) {
                $this->configuration->getLogger()->error('Admin log hash migration failed: ' . $e->getMessage());
            }
        }
    }
}
