<?php

/**
 * The main phpMyFAQ instances class for instance clients.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2012-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2012-03-31
 */

declare(strict_types=1);

namespace phpMyFAQ\Instance;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Enums\TenantIsolationMode;
use phpMyFAQ\Filesystem\Filesystem;
use phpMyFAQ\Instance;
use phpMyFAQ\Instance\Database as InstanceDatabase;

/**
 * Class Client
 *
 * @package phpMyFAQ\Instance
 */
/* @mago-expect lint:too-many-methods - covers the full tenant-provisioning lifecycle; split planned with the multi-tenancy rework */
class Client extends Instance
{
    /**
     * Secrets that must never be copied from the master into a new tenant.
     */
    private const array TENANT_SECRET_CONFIG_KEYS = [
        'api.apiClientToken',
        'keycloak.clientSecret',
        'mail.mailgunApiKey',
        'mail.remoteSMTPPassword',
        'mail.sendgridApiKey',
        'mail.sesSecretAccessKey',
        'oidc.clientSecret',
        'push.vapidPrivateKey',
        'push.vapidPublicKey',
    ];

    private ?Filesystem $filesystem = null;

    private readonly string $clientFolder;

    private string $clientUrl;

    private string $clientTemplateSet = 'default';

    /**
     * Constructor.
     */
    public function __construct(Configuration $configuration)
    {
        parent::__construct($configuration);

        $this->clientFolder = (string) PMF_ROOT_DIR . '/multisite/';
    }

    /**
     * Sets client URL.
     */
    public function setClientUrl(string $clientUrl): void
    {
        $this->clientUrl = $clientUrl;
    }

    public function setClientTemplateSet(string $templateSet): void
    {
        $templateSet = trim($templateSet);
        if ($templateSet === '') {
            $templateSet = 'default';
        }

        $this->clientTemplateSet = $templateSet;
    }

    /**
     * Sets the Filesystem.
     */
    public function setFileSystem(Filesystem $fileSystem): void
    {
        $this->filesystem = $fileSystem;
    }

    /**
     * Returns the Filesystem or fails loudly when setFileSystem() was not
     * called before a filesystem operation.
     */
    private function filesystem(): Filesystem
    {
        return (
            $this->filesystem ?? throw new \LogicException(
                'Client::setFileSystem() must be called before filesystem operations.',
            )
        );
    }

    public function createClient(Instance $instance): void
    {
        $instance->addConfig('isMaster', 'false');
    }

    /**
     * Adds a new folder named by the given hostname in /path/to/faq/multisite/.
     *
     * @param string $hostname Hostname of the client instance
     */
    public function createClientFolder(string $hostname): bool
    {
        if (!$this->isMultiSiteWriteable() || !$this->isValidClientHostname($hostname)) {
            return false;
        }

        return $this->filesystem()->createDirectory($this->buildClientFolderPath($hostname));
    }

    /**
     * Creates client database isolation based on the configured tenant isolation mode.
     *
     * Supports three isolation strategies:
     * - prefix: Table prefix isolation in a shared database (default, delegates to createClientTables)
     * - schema: Schema-per-tenant in a shared database
     * - database: Separate database per tenant
     *
     * @param string $tenantIdentifier The prefix, schema name, or database name for the tenant
     * @param TenantIsolationMode|null $mode Isolation mode defaults to reading from PMF_TENANT_ISOLATION_MODE env var
     */
    public function createClientDatabase(string $tenantIdentifier, ?TenantIsolationMode $mode = null): void
    {
        $envValue = getenv('PMF_TENANT_ISOLATION_MODE');
        $mode ??=
            TenantIsolationMode::tryFrom($envValue !== false && $envValue !== '' ? $envValue : 'prefix')
            ?? TenantIsolationMode::PREFIX;

        match ($mode) {
            TenantIsolationMode::PREFIX => $this->createClientTables($tenantIdentifier),
            TenantIsolationMode::SCHEMA => $this->createClientTablesWithSchema($tenantIdentifier),
            TenantIsolationMode::DATABASE => $this->createClientTablesWithDatabase($tenantIdentifier),
        };
    }

    /**
     * Creates all tables in a dedicated schema or database for tenant isolation.
     *
     * @param string $schema Schema or database name for the tenant
     * @throws Exception
     */
    private function createClientTablesWithSchema(string $schema): void
    {
        try {
            if (!preg_match('/^[A-Za-z0-9_]+$/', $schema)) {
                throw new Exception('Invalid tenant schema identifier.');
            }

            $instanceDatabase = InstanceDatabase::factory($this->configuration, Database::getType());
            if (!$instanceDatabase->createTables('', $schema)) {
                throw new Exception('Failed to create tenant tables in schema.');
            }

            $this->copyBaseDataToSchema($schema);
        } catch (Exception $exception) {
            $this->configuration->getLogger()->error('Failed to create tenant schema tables.', [
                'message' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
                'schema' => $schema,
            ]);
            throw $exception;
        }
    }

    /**
     * Creates all tables in a dedicated database for tenant isolation.
     *
     * Supported drivers: PostgreSQL, SQL Server.
     *
     * @throws Exception
     */
    private function createClientTablesWithDatabase(string $databaseName): void
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $databaseName)) {
            throw new Exception('Invalid tenant database identifier.');
        }

        $dbType = strtolower(Database::getType());
        if (!str_contains($dbType, 'pgsql') && !str_contains($dbType, 'sqlsrv')) {
            throw new Exception(sprintf(
                'Database-per-tenant isolation is not supported for driver "%s". Use PostgreSQL or SQL Server.',
                Database::getType(),
            ));
        }

        $credentials = $this->getDatabaseCredentials();
        if ($credentials === null) {
            throw new Exception(sprintf('Database credentials not found for tenant database "%s".', $databaseName));
        }

        $sourcePrefix = Database::getTablePrefix();
        $targetPrefix = $sourcePrefix;
        $seedRows = $this->collectSeedRows($sourcePrefix);
        $sourceDatabase = $credentials['database'];

        try {
            if (!InstanceDatabase::createTenantDatabase($this->configuration, Database::getType(), $databaseName)) {
                throw new Exception(sprintf('Failed to create tenant database "%s".', $databaseName));
            }

            if (!$this->configuration->getDb()->connect(
                $credentials['server'],
                $credentials['user'],
                $credentials['password'],
                $databaseName,
                $credentials['port'],
            )) {
                throw new Exception(sprintf(
                    'Failed to connect to tenant database "%s" on server "%s": %s',
                    $databaseName,
                    $credentials['server'],
                    $this->configuration->getDb()->error(),
                ));
            }

            $instanceDatabase = InstanceDatabase::factory($this->configuration, Database::getType());
            if (!$instanceDatabase->createTables($targetPrefix)) {
                throw new Exception(sprintf(
                    'Failed to create tables in tenant database "%s" with prefix "%s".',
                    $databaseName,
                    $targetPrefix,
                ));
            }

            $this->insertSeedRows($targetPrefix, $seedRows);
        } catch (Exception $exception) {
            $this->configuration->getLogger()->error('Failed to create tenant database tables.', [
                'message' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
                'database' => $databaseName,
            ]);
            throw $exception;
        } finally {
            try {
                $this->configuration->getDb()->connect(
                    $credentials['server'],
                    $credentials['user'],
                    $credentials['password'],
                    $sourceDatabase,
                    $credentials['port'],
                );
            } catch (\Throwable $reconnectException) {
                $this->configuration->getLogger()->error('Failed to reconnect to source database.', [
                    'message' => $reconnectException->getMessage(),
                    'trace' => $reconnectException->getTraceAsString(),
                    'database' => $sourceDatabase,
                ]);
            }
        }
    }

    /**
     * Copies base configuration, rights, and user data into a tenant's schema/database.
     *
     * @throws Exception
     */
    private function copyBaseDataToSchema(string $schema): void
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $schema)) {
            throw new Exception('Invalid tenant schema identifier.');
        }

        $dbType = Database::getType();
        $sourcePrefix = Database::getTablePrefix();
        $escapedClientUrl = $this->configuration->getDb()->escape($this->clientUrl);

        $targetPrefix = sprintf('`%s`.', $schema);

        if (str_contains($dbType, 'pgsql') || str_contains($dbType, 'Pgsql')) {
            $targetPrefix = sprintf('"%s".', $schema);
            $this->executeSchemaQuery(
                sprintf('SET search_path TO "%s"', $schema),
                'SET search_path',
                $targetPrefix,
                $sourcePrefix,
            );
        }

        if (str_contains($dbType, 'sqlsrv') || str_contains($dbType, 'Sqlsrv')) {
            $targetPrefix = sprintf('[%s].', $schema);
        }

        $this->executeSchemaQuery(
            sprintf('INSERT INTO %sfaqconfig SELECT * FROM %sfaqconfig', $targetPrefix, $sourcePrefix),
            'INSERT faqconfig',
            $targetPrefix,
            $sourcePrefix,
        );

        $this->executeSchemaQuery(
            sprintf(
                "UPDATE %sfaqconfig SET config_value = '%s' WHERE config_name = 'main.referenceURL'",
                $targetPrefix,
                $escapedClientUrl,
            ),
            'UPDATE faqconfig',
            $targetPrefix,
            $sourcePrefix,
        );

        $this->executeSchemaQuery(
            sprintf(
                "UPDATE %sfaqconfig SET config_value = '%s' WHERE config_name = 'layout.templateSet'",
                $targetPrefix,
                $this->configuration->getDb()->escape($this->clientTemplateSet),
            ),
            'UPDATE faqconfig',
            $targetPrefix,
            $sourcePrefix,
        );

        foreach ($this->tenantConfigurationResetQueries($targetPrefix) as $query) {
            $this->executeSchemaQuery($query, 'UPDATE faqconfig', $targetPrefix, $sourcePrefix);
        }

        $this->executeSchemaQuery(
            sprintf('INSERT INTO %sfaqright SELECT * FROM %sfaqright', $targetPrefix, $sourcePrefix),
            'INSERT faqright',
            $targetPrefix,
            $sourcePrefix,
        );

        $this->executeSchemaQuery(
            sprintf(
                'INSERT INTO %sfaquser_right SELECT * FROM %sfaquser_right WHERE user_id = 1',
                $targetPrefix,
                $sourcePrefix,
            ),
            'INSERT faquser_right',
            $targetPrefix,
            $sourcePrefix,
        );
    }

    /**
     * Executes a query during schema data copy and throws on failure.
     *
     * @throws Exception
     */
    private function executeSchemaQuery(
        string $query,
        string $operation,
        string $targetPrefix,
        string $sourcePrefix,
    ): void {
        $result = $this->configuration->getDb()->query($query);

        if ($result === false) {
            throw new Exception(sprintf(
                'Failed to %s (target: %s, source: %s): %s',
                $operation,
                $targetPrefix,
                $sourcePrefix,
                $this->configuration->getDb()->error(),
            ));
        }
    }

    /**
     * @return array{server: string, port: int|null, user: string, password: string, database: string}|null
     */
    private function getDatabaseCredentials(): ?array
    {
        $databaseFile = (string) PMF_CONFIG_DIR . '/database.php';
        if (!file_exists($databaseFile)) {
            return null;
        }

        /** @var array<string, mixed> $DB populated by the included configuration file */
        $DB = [];
        include $databaseFile;

        if (
            !array_key_exists('server', $DB)
            || !array_key_exists('user', $DB)
            || !array_key_exists('password', $DB)
            || !array_key_exists('db', $DB)
        ) {
            return null;
        }

        return [
            'server' => (string) $DB['server'],
            'port' => ($DB['port'] ?? '') === '' ? null : (int) $DB['port'],
            'user' => (string) $DB['user'],
            'password' => (string) $DB['password'],
            'database' => (string) $DB['db'],
        ];
    }

    /**
     * Reads seed data from source database before switching to the tenant database.
     *
     * @return array<string, array<array-key, mixed>>
     */
    private function collectSeedRows(string $prefix): array
    {
        $tables = [
            'faqconfig' => sprintf('SELECT * FROM %sfaqconfig', $prefix),
            'faqright' => sprintf('SELECT * FROM %sfaqright', $prefix),
            'faquser_right' => sprintf('SELECT * FROM %sfaquser_right WHERE user_id = 1', $prefix),
        ];

        $rows = [];
        foreach ($tables as $table => $query) {
            $result = $this->configuration->getDb()->query($query);
            $rows[$table] = $result === false ? [] : $this->configuration->getDb()->fetchAll($result) ?? [];
        }

        return $rows;
    }

    /**
     * @param array<string, array<array-key, mixed>> $seedRows
     */
    private function insertSeedRows(string $prefix, array $seedRows): void
    {
        $this->insertRows($prefix . 'faqconfig', $seedRows['faqconfig'] ?? []);
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "UPDATE %sfaqconfig SET config_value = '%s' WHERE config_name = 'main.referenceURL'",
                $prefix,
                $this->configuration->getDb()->escape($this->clientUrl),
            ));
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "UPDATE %sfaqconfig SET config_value = '%s' WHERE config_name = 'layout.templateSet'",
                $prefix,
                $this->configuration->getDb()->escape($this->clientTemplateSet),
            ));
        foreach ($this->tenantConfigurationResetQueries($prefix) as $query) {
            $this->configuration->getDb()->query($query);
        }

        $this->insertRows($prefix . 'faqright', $seedRows['faqright'] ?? []);
        $this->insertRows($prefix . 'faquser_right', $seedRows['faquser_right'] ?? []);
    }

    /**
     * The tenant starts from a copy of the master faqconfig. Everything that would let the
     * tenant admin reach the master instance is reset: the shared Redis configuration storage
     * stays off until the tenant opts in, every secret is blanked and the tenant gets its own
     * phpMyFAQ token and web cron token. The last-run state of the job runners starts empty.
     *
     * @return list<string>
     */
    private function tenantConfigurationResetQueries(string $targetPrefix): array
    {
        $secretKeys = implode(', ', array_map(static fn(string $key): string => sprintf(
            "'%s'",
            $key,
        ), self::TENANT_SECRET_CONFIG_KEYS));

        return [
            sprintf(
                "UPDATE %sfaqconfig SET config_value = 'false' WHERE config_name = 'storage.useRedisForConfiguration'",
                $targetPrefix,
            ),
            sprintf("UPDATE %sfaqconfig SET config_value = '' WHERE config_name IN (%s)", $targetPrefix, $secretKeys),
            sprintf(
                "UPDATE %sfaqconfig SET config_value = '%s' WHERE config_name = 'main.phpMyFAQToken'",
                $targetPrefix,
                bin2hex(random_bytes(16)),
            ),
            // The web cron token is a secret like the one above; the run state belongs to the master.
            sprintf(
                "UPDATE %sfaqconfig SET config_value = '%s' WHERE config_name = 'queue.webCronToken'",
                $targetPrefix,
                bin2hex(random_bytes(32)),
            ),
            sprintf("UPDATE %sfaqconfig SET config_value = '0' WHERE config_name = 'queue.lastRunAt'", $targetPrefix),
            sprintf("UPDATE %sfaqconfig SET config_value = '' WHERE config_name = 'queue.lastRunBy'", $targetPrefix),
        ];
    }

    private function insertRows(string $table, array $rows): void
    {
        foreach ($rows as $row) {
            if (!is_array($row) && !is_object($row)) {
                continue;
            }

            $rowData = is_array($row) ? $row : get_object_vars($row);
            $quotedColumns = array_map(fn(int|string $column): string => $this->quoteIdentifier(
                (string) $column,
            ), array_keys($rowData));
            $values = array_map(fn(mixed $value): string => $value === null
                ? 'NULL'
                : sprintf("'%s'", $this->configuration->getDb()->escape((string) $value)), array_values($rowData));

            $query = sprintf(
                'INSERT INTO %s (%s) VALUES (%s)',
                $table,
                implode(', ', $quotedColumns),
                implode(', ', $values),
            );

            $result = $this->configuration->getDb()->query($query);

            if ($result === false) {
                $dbError = $this->configuration->getDb()->error();
                $this->configuration->getLogger()->error('Failed to insert row into tenant table.', [
                    'table' => $table,
                    'query' => $query,
                    'error' => $dbError,
                ]);

                throw new \RuntimeException(sprintf('Failed to insert row into %s: %s', $table, $dbError));
            }
        }
    }

    /**
     * Quotes a column or table identifier for the current database driver.
     */
    private function quoteIdentifier(string $name): string
    {
        $dbType = Database::getType();

        if (str_contains($dbType, 'sqlsrv') || str_contains($dbType, 'Sqlsrv')) {
            return sprintf('[%s]', str_replace(search: ']', replace: ']]', subject: $name));
        }

        if (str_contains($dbType, 'pgsql') || str_contains($dbType, 'Pgsql') || str_contains($dbType, 'sqlite')) {
            return sprintf('"%s"', str_replace(search: '"', replace: '""', subject: $name));
        }

        return sprintf('`%s`', str_replace(search: '`', replace: '``', subject: $name));
    }

    /**
     * Creates all tables with the given table prefix from the primary tables.
     *
     * @param string $prefix SQL table prefix
     * @throws Exception
     */
    public function createClientTables(string $prefix): void
    {
        try {
            // First, create the client tables
            $instanceDatabase = InstanceDatabase::factory($this->configuration, Database::getType());
            $instanceDatabase->createTables($prefix);

            // Then, copy data from the tables "faqconfig", "faqright" and "faquser_right"
            $this->configuration
                ->getDb()
                ->query(sprintf(
                    'INSERT INTO %sfaqconfig SELECT * FROM %sfaqconfig',
                    $prefix,
                    Database::getTablePrefix(),
                ));
            $this->configuration
                ->getDb()
                ->query(sprintf(
                    "UPDATE %sfaqconfig SET config_value = '%s' WHERE config_name = 'main.referenceURL'",
                    $prefix,
                    $this->configuration->getDb()->escape($this->clientUrl),
                ));
            $this->configuration
                ->getDb()
                ->query(sprintf(
                    "UPDATE %sfaqconfig SET config_value = '%s' WHERE config_name = 'layout.templateSet'",
                    $prefix,
                    $this->configuration->getDb()->escape($this->clientTemplateSet),
                ));
            foreach ($this->tenantConfigurationResetQueries($prefix) as $query) {
                $this->configuration->getDb()->query($query);
            }
            $this->configuration
                ->getDb()
                ->query(sprintf(
                    'INSERT INTO %sfaqright SELECT * FROM %sfaqright',
                    $prefix,
                    Database::getTablePrefix(),
                ));
            $this->configuration
                ->getDb()
                ->query(sprintf(
                    'INSERT INTO %sfaquser_right SELECT * FROM %sfaquser_right WHERE user_id = 1',
                    $prefix,
                    Database::getTablePrefix(),
                ));
        } catch (Exception $exception) {
            $this->configuration->getLogger()->error('Failed to create tenant prefix tables.', [
                'message' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
                'prefix' => $prefix,
            ]);
            throw $exception;
        }
    }

    /**
     * Copies the config/constants.php file to a new client instance.
     *
     * @param string $destination Destination file
     * @throws Exception
     */
    public function copyConstantsFile(string $destination): bool
    {
        return $this->filesystem()->copy(
            $this->filesystem()->getRootPath() . '/content/core/config/constants.php',
            $destination,
        );
    }

    /**
     * Copies a defined template folder to a new client instance; by default,
     * the default template located at ./assets/templates/default/ will be copied.
     *
     * @param string $destination Destination folder
     * @param string $templateDir Template folder
     * @param bool $copyTemplateFiles Set to false to only reference the template set in config
     * @throws Exception
     */
    public function copyTemplateFolder(
        string $destination,
        string $templateDir = 'default',
        bool $copyTemplateFiles = true,
    ): void {
        $this->setClientTemplateSet($templateDir);

        if (!$copyTemplateFiles) {
            return;
        }

        $sourceTpl = $this->filesystem()->getRootPath() . '/assets/templates/' . $templateDir;
        $destTpl = $destination . '/assets/templates/';

        $this->filesystem()->recursiveCopy($sourceTpl, $destTpl);
    }

    /**
     * Moves the entire folder to the new destination
     */
    public function moveClientFolder(string $sourceUrl, string $destinationUrl): bool
    {
        if (!$this->isMultiSiteWriteable()) {
            return false;
        }

        $sourceHost = $this->extractClientHostnameFromUrl($sourceUrl);
        $destinationHost = $this->extractClientHostnameFromUrl($destinationUrl);
        if ($sourceHost === null || $destinationHost === null) {
            return false;
        }

        return $this->filesystem()->moveDirectory(
            $this->buildClientFolderPath($sourceHost),
            $this->buildClientFolderPath($destinationHost),
        );
    }

    /**
     * Deletes the given client folder
     */
    public function deleteClientFolder(string $sourceUrl): bool
    {
        if (!$this->isMultiSiteWriteable()) {
            return false;
        }

        $sourceHost = $this->extractClientHostnameFromUrl($sourceUrl);
        if ($sourceHost === null) {
            return false;
        }

        return $this->filesystem()->deleteDirectory($this->buildClientFolderPath($sourceHost));
    }

    public function isValidClientUrl(string $clientUrl): bool
    {
        return $this->extractClientHostnameFromUrl($clientUrl) !== null;
    }

    public function isValidClientHostname(string $hostname): bool
    {
        return (
            $hostname !== ''
            && preg_match('/^[a-z0-9][a-z0-9.-]*$/i', $hostname) === 1
            && !str_contains($hostname, '..')
        );
    }

    /**
     * Checks if the multisite/ folder is writeable
     */
    public function isMultiSiteWriteable(): bool
    {
        return is_writable($this->clientFolder);
    }

    private function extractClientHostnameFromUrl(string $clientUrl): ?string
    {
        $parsedUrl = parse_url($clientUrl);
        if (
            !is_array($parsedUrl)
            || ($parsedUrl['scheme'] ?? '') !== 'https'
            || !array_key_exists('host', $parsedUrl)
        ) {
            return null;
        }

        if (($parsedUrl['path'] ?? '') !== '' && ($parsedUrl['path'] ?? '') !== '/') {
            return null;
        }

        if (
            array_key_exists('query', $parsedUrl)
            || array_key_exists('fragment', $parsedUrl)
            || array_key_exists('user', $parsedUrl)
            || array_key_exists('pass', $parsedUrl)
            || array_key_exists('port', $parsedUrl)
        ) {
            return null;
        }

        return $this->isValidClientHostname($parsedUrl['host']) ? $parsedUrl['host'] : null;
    }

    private function buildClientFolderPath(string $hostname): string
    {
        return rtrim($this->clientFolder, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $hostname;
    }
}
