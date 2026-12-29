<?php

/**
 * Collects all operations from a migration for review or execution.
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
 * @since     2026-01-25
 */

declare(strict_types=1);

namespace phpMyFAQ\Setup\Migration\Operations;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Filesystem\Filesystem;

/* @mago-expect lint:too-many-methods - one recording method per kind of migration operation */
class OperationRecorder
{
    /** @var OperationInterface[] */
    private array $operations = [];

    public function __construct(
        private readonly Configuration $configuration,
        private readonly ?Filesystem $filesystem = null,
    ) {
    }

    /**
     * Records a SQL query operation.
     */
    public function addSql(string $query, string $description = ''): self
    {
        $this->operations[] = new SqlOperation($this->configuration, $query, $description);
        return $this;
    }

    /**
     * Records a SQL query operation with database type condition.
     *
     * @param string|string[] $dbTypes One or more database types (mysqli, pgsql, sqlite3, sqlsrv)
     */
    public function addSqlForDbType(string $query, string|array $dbTypes, string $description = ''): self
    {
        $dbTypes = (array) $dbTypes;
        if (in_array(Database::getType(), $dbTypes, strict: true)) {
            $this->operations[] = new SqlOperation($this->configuration, $query, $description);
        }
        return $this;
    }

    /**
     * Records a configuration add operation.
     */
    public function addConfig(string $key, mixed $value): self
    {
        $this->operations[] = new ConfigAddOperation($this->configuration, $key, $value);
        return $this;
    }

    /**
     * Records a configuration delete operation.
     */
    public function deleteConfig(string $key): self
    {
        $this->operations[] = new ConfigDeleteOperation($this->configuration, $key);
        return $this;
    }

    /**
     * Records a configuration rename operation.
     */
    public function renameConfig(string $oldKey, string $newKey): self
    {
        $this->operations[] = new ConfigRenameOperation($this->configuration, $oldKey, $newKey);
        return $this;
    }

    /**
     * Records a configuration update operation.
     */
    public function updateConfig(string $key, mixed $value): self
    {
        $this->operations[] = new ConfigUpdateOperation($this->configuration, $key, $value);
        return $this;
    }

    /**
     * Records a file copy operation.
     */
    public function copyFile(string $source, string $destination, bool $onlyIfExists = true): self
    {
        $filesystem = $this->filesystem ?? new Filesystem((string) PMF_ROOT_DIR);
        $this->operations[] = new FileCopyOperation($filesystem, $source, $destination, $onlyIfExists);
        return $this;
    }

    /**
     * Records a directory copy operation.
     */
    public function copyDirectory(string $source, string $destination, bool $onlyIfExists = true): self
    {
        $filesystem = $this->filesystem ?? new Filesystem((string) PMF_ROOT_DIR);
        $this->operations[] = new DirectoryCopyOperation($filesystem, $source, $destination, $onlyIfExists);
        return $this;
    }

    /**
     * Records the deletion of the files matching a glob pattern.
     */
    public function deleteFiles(string $pattern): self
    {
        $this->operations[] = new FileDeleteOperation($pattern);
        return $this;
    }

    /**
     * Records the removal of a file that a bundled plugin no longer has, if it is unchanged.
     *
     * @param list<string> $releasedHashes SHA-256 hashes (hex) of every released version of the file
     */
    public function deleteObsoletePluginFile(
        string $pluginRoot,
        string $plugin,
        string $file,
        array $releasedHashes,
    ): self {
        $this->operations[] = new ObsoletePluginFileDeleteOperation(
            $this->configuration->getLogger(),
            $pluginRoot,
            $plugin,
            $file,
            $releasedHashes,
        );
        return $this;
    }

    /**
     * Records a permission grant operation. A right that already exists is left as it is,
     * so the operation is safe to re-run. With $requiredLogin the right is granted only when the
     * user carries that login; otherwise it is created and granted to nobody.
     */
    public function grantPermission(
        string $name,
        string $description,
        int $userId = 1,
        ?string $requiredLogin = null,
    ): self {
        $this->operations[] = new PermissionGrantOperation(
            $this->configuration,
            $name,
            $description,
            $userId,
            $requiredLogin,
        );
        return $this;
    }

    /**
     * Records a permission rename operation.
     *
     * The rename only happens when the new name does not exist yet, so it is safe to re-run
     * and a no-op on installations that already carry the new name.
     */
    public function renamePermission(string $oldName, string $newName): self
    {
        $this->operations[] = new PermissionRenameOperation($this->configuration, $oldName, $newName);
        return $this;
    }

    /**
     * Records a permission backfill operation.
     *
     * Unlike grantPermission(), this also grants an already existing right and reaches every
     * matching user and group, so an existing-but-unenforced right can start being enforced
     * without revoking access from anybody.
     */
    public function backfillPermission(
        string $name,
        string $description,
        bool $grantToAllUsers = false,
        bool $grantToAllGroups = false,
        ?string $mirrorFrom = null,
        bool $mirrorRestrictions = false,
    ): self {
        $this->operations[] = new PermissionBackfillOperation(
            $this->configuration,
            $name,
            $description,
            $grantToAllUsers,
            $grantToAllGroups,
            $mirrorFrom,
            $mirrorRestrictions,
        );
        return $this;
    }

    /**
     * Records a user creation operation.
     */
    public function createUser(
        string $loginName,
        #[\SensitiveParameter]
        string $password,
        string $displayName,
        string $email,
        int $userId,
        bool $isSuperAdmin = false,
        string $status = 'protected',
    ): self {
        $this->operations[] = new UserCreateOperation(
            $this->configuration,
            $loginName,
            $password,
            $displayName,
            $email,
            $userId,
            $isSuperAdmin,
            $status,
        );
        return $this;
    }

    /**
     * Records a form input insertion operation.
     *
     * @param array<string, int|string> $formInput
     */
    public function insertFormInput(array $formInput): self
    {
        $this->operations[] = new FormInputInsertOperation($this->configuration, $formInput);
        return $this;
    }

    /**
     * Records a custom operation.
     */
    public function addOperation(OperationInterface $operation): self
    {
        $this->operations[] = $operation;
        return $this;
    }

    /**
     * Returns all recorded operations.
     *
     * @return OperationInterface[]
     */
    public function getOperations(): array
    {
        return $this->operations;
    }

    /**
     * Returns operations filtered by type.
     *
     * @return OperationInterface[]
     */
    public function getOperationsByType(string $type): array
    {
        return array_filter($this->operations, static fn(OperationInterface $op): bool => $op->getType() === $type);
    }

    /**
     * Returns all SQL queries.
     *
     * @return string[]
     */
    public function getSqlQueries(): array
    {
        return array_map(static fn(OperationInterface $op): string => $op instanceof SqlOperation
            ? $op->getQuery()
            : '', $this->getOperationsByType('sql'));
    }

    /**
     * Returns the count of operations by type.
     *
     * @return array<string, int>
     */
    public function getOperationCounts(): array
    {
        $counts = [];
        foreach ($this->operations as $operation) {
            $type = $operation->getType();
            $counts[$type] = ($counts[$type] ?? 0) + 1;
        }
        return $counts;
    }

    /**
     * Returns all operations as an array for dry-run output.
     *
     * @return array<int, array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_map(static fn(OperationInterface $op): array => $op->toArray(), array_values($this->operations));
    }

    /**
     * Clears all recorded operations.
     */
    public function clear(): self
    {
        $this->operations = [];
        return $this;
    }

    /**
     * Returns the total count of operations.
     */
    public function count(): int
    {
        return count($this->operations);
    }

    /**
     * Records the conversion of the news entries and their comments into pages of the type "news".
     */
    public function convertNewsToPages(): self
    {
        $this->operations[] = new NewsToPagesOperation($this->configuration);
        return $this;
    }

    /**
     * Records the renaming of an API scope in the stored API keys and OAuth2 scopes.
     */
    public function renameScope(string $oldScope, string $newScope): self
    {
        $this->operations[] = new ScopeRenameOperation($this->configuration, $oldScope, $newScope);
        return $this;
    }
}
