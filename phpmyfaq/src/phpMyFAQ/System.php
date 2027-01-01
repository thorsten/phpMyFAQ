<?php

/**
 * Class for checking system requirements.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2010-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2010-01-13
 */

declare(strict_types=1);

namespace phpMyFAQ;

use DateTime;
use DirectoryIterator;
use Exception;
use FilesystemIterator;
use phpMyFAQ\Bootstrap\MultisiteInstances;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Twig\TwigWrapper;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\HttpFoundation\Request;

/**
 * Class System
 *
 * @package phpMyFAQ
 */
class System
{
    /**
     * Major version.
     */
    private const int VERSION_MAJOR = 4;

    /**
     * Minor version.
     */
    private const int VERSION_MINOR = 2;

    /**
     * Patch level.
     */
    private const int VERSION_PATCH_LEVEL = 0;

    /**
     * Pre-release version.
     */
    private const string VERSION_PRE_RELEASE = 'RC.4';

    /**
     * API version.
     */
    private const string VERSION_API = '4.0';

    /**
     * Plugin version.
     */
    private const string PLUGIN_VERSION = '0.2.0';

    /**
     * MCP Server version
     */
    private const string MCP_SERVER_VERSION = '0.1.0';

    /**
     * Minimum required PHP version.
     */
    final public const string VERSION_MINIMUM_PHP = '8.4.0';

    /**
     * phpMyFAQ homepage URL
     */
    final public const string PHPMYFAQ_URL = 'https://www.phpmyfaq.de/';

    /**
     * GitHub Issues URL
     */
    final public const string GITHUB_ISSUES_URL = 'https://github.com/thorsten/phpMyFAQ/issues';

    /**
     * Professional support page on the phpMyFAQ website, the only place that lists plans and prices.
     */
    final public const string PROFESSIONAL_SUPPORT_URL = 'https://www.phpmyfaq.de/support/cost/';

    /**
     * Last day on which this release branch receives security updates, as YYYY-MM-DD.
     * Empty while the branch is supported without a known end; set per release.
     */
    final public const string END_OF_SECURITY_SUPPORT = '';

    /**
     * Array of required PHP extensions.
     *
     * @var array<non-empty-string>
     */
    private array $requiredExtensions = [
        'curl',
        'dom',
        'fileinfo',
        'filter',
        'gd',
        'intl',
        'json',
        'mbstring',
        'openssl',
        'sodium',
        'xml',
        'zip',
    ];

    /**
     * Array of missing PHP extensions.
     *
     * @var array<string>
     */
    private array $missingExtensions = [];

    /**
     * Supported databases for phpMyFAQ.
     *
     * @var array<non-empty-string, array<int, string>>
     */
    private array $supportedDatabases = [
        'pdo_mysql' => [
            self::VERSION_MINIMUM_PHP,
            'MySQL v8 / MariaDB v10 / Percona Server v8 / Galera Cluster v4 (PDO_MYSQL, preferred)',
        ],
        'mysqli' => [
            self::VERSION_MINIMUM_PHP,
            'MySQL v8 / MariaDB v10 / Percona Server v8 / Galera Cluster v4 (ext/mysqli)',
        ],
        'pdo_pgsql' => [
            self::VERSION_MINIMUM_PHP,
            'PostgreSQL v10 or later (PDO_PGSQL, preferred)',
        ],
        'pgsql' => [
            self::VERSION_MINIMUM_PHP,
            'PostgreSQL v10 or later',
        ],
        'pdo_sqlite' => [
            self::VERSION_MINIMUM_PHP,
            'SQLite 3 (PDO_SQLITE, preferred)',
        ],
        'sqlite3' => [
            self::VERSION_MINIMUM_PHP,
            'SQLite 3',
        ],
        'pdo_sqlsrv' => [
            self::VERSION_MINIMUM_PHP,
            'MS SQL Server 2016 or later / SQL Azure (PDO_SQLSRV, preferred)',
        ],
        'sqlsrv' => [
            self::VERSION_MINIMUM_PHP,
            'MS SQL Server 2016 or later',
        ],
    ];

    /**
     * Database handle.
     */
    private ?DatabaseDriver $databaseDriver = null;

    /**
     * Returns the current version of phpMyFAQ for installation and
     * version in the database.
     * Releases will be numbered with the following format:
     * <major>.<minor>.<patch>[-<prerelease>]
     */
    public static function getVersion(): string
    {
        $version = self::VERSION_MAJOR . '.' . self::VERSION_MINOR . '.' . self::VERSION_PATCH_LEVEL;
        return $version . (self::isDevelopmentVersion() ? '-' . self::VERSION_PRE_RELEASE : '');
    }

    /**
     * Returns true if the installed database version is older than the current
     * code base and the installation therefore needs to be updated. An empty or
     * unknown installed version is not treated as outdated to avoid redirecting
     * brand-new or non-installed setups to the updater.
     */
    public static function isUpdateNecessary(?string $installedVersion): bool
    {
        $installedVersion = (string) $installedVersion;

        if ('' === $installedVersion) {
            return false;
        }

        return version_compare(version1: $installedVersion, version2: self::getVersion(), operator: '<');
    }

    /**
     * Admin page paths (by PATH_INFO) that must stay reachable while an update
     * is pending, so the administrator can log in and start the update. The
     * matching admin REST endpoints run through a separate /api/ front
     * controller and are already exempt via the generic /api/ rule below.
     *
     * @var string[]
     */
    private const array UPDATE_RECOVERY_ADMIN_PATHS = [
        '/login',
        '/authenticate',
        '/check',
        '/token',
        '/update',
    ];

    /**
     * Returns true if the given request must NOT be redirected to the updater
     * while an update is pending.
     *
     * Exempt are the update wizard, the installer and all REST endpoints
     * (to keep the update process functional and avoid redirect loops), plus a
     * small allow-list of administration pages required to recover: the login
     * flow and the upgrade UI. Content-facing admin pages stay blocked because
     * they would hit the outdated database schema.
     */
    public static function isUpdateExemptRequest(string $scriptName, string $pathInfo): bool
    {
        if (
            str_contains($scriptName, '/update/')
            || str_contains($scriptName, '/setup/')
            || str_contains($scriptName, '/api/')
        ) {
            return true;
        }

        if (str_contains($scriptName, '/admin/')) {
            return in_array(needle: $pathInfo, haystack: self::UPDATE_RECOVERY_ADMIN_PATHS, strict: true);
        }

        // The update wizard is a Symfony route served by the main front
        // controller, so only the path identifies it there.
        return $pathInfo === '/update' || str_starts_with($pathInfo, '/update/');
    }

    /**
     * Returns the path (relative to the system URI) a request blocked during a
     * pending update must be redirected to.
     *
     * Admin requests go to the admin update page: it is exempt, its auth guard
     * redirects logged-out users to the exempt login page, and it is where the
     * maintenance mode is enabled. All other requests go to the update wizard.
     */
    public static function getUpdateRedirectPath(string $scriptName): string
    {
        return str_contains($scriptName, '/admin/') ? 'admin/update' : 'update/';
    }

    /**
     * Returns the current major version of phpMyFAQ
     */
    public static function getMajorVersion(): string
    {
        return self::VERSION_MAJOR . '.' . self::VERSION_MINOR;
    }

    /**
     * Returns the current API version of phpMyFAQ for installation and
     * version in the database.
     */
    public static function getApiVersion(): string
    {
        return self::VERSION_API;
    }

    /**
     * Returns the current plugin version of phpMyFAQ
     */
    public static function getPluginVersion(): string
    {
        return self::PLUGIN_VERSION;
    }

    /**
     * Returns the current MCP Server version of phpMyFAQ
     */
    public static function getMcpServerVersion(): string
    {
        return self::MCP_SERVER_VERSION;
    }

    public static function getPoweredByString(): string
    {
        return 'powered with ❤️ and ☕️ by <a class="link-light text-decoration-none" target="_blank" href="'
        . self::PHPMYFAQ_URL
        . '">phpMyFAQ</a> '
        . self::getVersion();
    }

    public static function getPoweredByPlainString(): string
    {
        return 'powered with ❤️ and ☕️ by phpMyFAQ ' . self::getVersion();
    }

    /**
     * Returns the URL of the documentation
     */
    public static function getDocumentationUrl(): string
    {
        return self::PHPMYFAQ_URL . 'docs/' . self::getMajorVersion();
    }

    public static function getGitHubIssuesUrl(): string
    {
        return self::GITHUB_ISSUES_URL;
    }

    /**
     * Returns true or false on SQLite3.
     *
     * @static
     */
    public static function isSqlite(string $dbType): bool
    {
        return 'sqlite3' === $dbType || 'pdo_sqlite' === $dbType;
    }

    public static function isDevelopmentVersion(): bool
    {
        return self::VERSION_PRE_RELEASE !== '';
    }

    public function getDatabase(): ?DatabaseDriver
    {
        return $this->databaseDriver;
    }

    public function setDatabase(DatabaseDriver $databaseDriver): System
    {
        $this->databaseDriver = $databaseDriver;
        return $this;
    }

    /**
     * Returns all available templates as array.
     *
     * @return array<string, bool>
     */
    public function getAvailableTemplates(): array
    {
        $templates = [];
        $systemFolder = ['admin', 'setup', 'error'];

        foreach (new DirectoryIterator((string) PMF_ROOT_DIR . '/assets/templates/') as $item) {
            $basename = $item->getBasename();
            if ($item->isDot()) {
                continue;
            }

            if (!$item->isDir()) {
                continue;
            }

            if (in_array($basename, $systemFolder, strict: true)) {
                continue;
            }

            $templates[$basename] = TwigWrapper::getTemplateSetName() === $basename;
        }

        return $templates;
    }

    /**
     * Returns the locally supported databases.
     *
     * @return array<string, string>
     */
    public function getSupportedSafeDatabases(): array
    {
        $databases = [];
        foreach ($this->getSupportedDatabases() as $extension => $database) {
            if (!extension_loaded($extension)) {
                continue;
            }

            if (version_compare(PHP_VERSION, $database[0]) < 0) {
                continue;
            }

            $databases[$extension] = $database[1];
        }

        return $databases;
    }

    /**
     * Returns the supported databases.
     *
     * @return array<non-empty-string, array<int, string>>
     */
    public function getSupportedDatabases(): array
    {
        return $this->supportedDatabases;
    }

    /**
     * Checks if the system URI is running with http or https.
     */
    public function getSystemUri(Configuration $configuration): string
    {
        $mainUrl = $configuration->getDefaultUrl();

        if (Request::createFromGlobals()->isSecure() && !str_contains($mainUrl, needle: 'https')) {
            $mainUrl = str_replace(search: 'http://', replace: 'https://', subject: $mainUrl);
        }

        if (!str_ends_with($mainUrl, needle: '/')) {
            $mainUrl .= '/';
        }

        return $mainUrl;
    }

    /**
     * Returns true if phpMyFAQ is running on HTTPS
     */
    public function getHttpsStatus(): bool
    {
        return Request::createFromGlobals()->isSecure();
    }

    /**
     * Checks for installed database extensions, if the first supported
     * extension is enabled, return true.
     */
    public function checkDatabase(): bool
    {
        foreach (array_keys($this->supportedDatabases) as $extension) {
            if (!extension_loaded($extension)) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Checks for required PHP extensions.
     */
    public function checkRequiredExtensions(): bool
    {
        foreach ($this->requiredExtensions as $requiredExtension) {
            if (extension_loaded($requiredExtension)) {
                continue;
            }

            $this->missingExtensions[] = $requiredExtension;
        }

        return count($this->missingExtensions) <= 0;
    }

    /**
     * A multisite tenant boots from its own config directory (PMF_MULTI_INSTANCE_CONFIG_DIR);
     * only the master instance may change infrastructure settings shared with the tenants.
     */
    public function isMasterInstance(): bool
    {
        return !defined('PMF_MULTI_INSTANCE_CONFIG_DIR');
    }

    /**
     * Checks for an installed phpMyFAQ version. Returns true when no instance exists yet,
     * i.e. when the installer may run.
     *
     * Every config directory the application would boot from is inspected, not only the
     * current one: an instance upgraded from phpMyFAQ 3.x still runs from the legacy
     * config directory until the 4.0.0-alpha migration copies the file over. Treating such
     * an instance as "not installed" would let the installer overwrite a live site.
     */
    public function checkInstallation(): bool
    {
        $configDir = defined('PMF_CONFIG_DIR')
            ? (string) PMF_CONFIG_DIR
            : (string) PMF_ROOT_DIR . '/content/core/config';

        // A multi-instance config directory never falls back to the legacy location.
        $legacyConfigDir = null;
        if (!defined('PMF_MULTI_INSTANCE_CONFIG_DIR')) {
            $legacyConfigDir = defined('PMF_LEGACY_CONFIG_DIR')
                ? PMF_LEGACY_CONFIG_DIR
                : (string) PMF_ROOT_DIR . '/config';
        }

        if (self::hasDatabaseConfigFile($configDir, $legacyConfigDir)) {
            return false;
        }

        // Multisite instances boot from their own config directory, which is resolved per
        // host. All of them are checked, whatever host was requested: otherwise a deployment
        // without a master configuration could be installed again by an unauthenticated request.
        $multisiteInstances = new MultisiteInstances((string) PMF_ROOT_DIR . '/multisite');
        foreach ($multisiteInstances->configDirectories() as $instanceConfigDir) {
            if (self::hasDatabaseConfigFile($instanceConfigDir, legacyConfigDir: null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Tells whether a database configuration file exists in any of the given config directories.
     */
    public static function hasDatabaseConfigFile(string $configDir, ?string $legacyConfigDir): bool
    {
        foreach ([$configDir, $legacyConfigDir] as $directory) {
            if ($directory === null) {
                continue;
            }

            if (is_file(rtrim($directory, characters: '/\\') . '/database.php')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string>
     */
    public function getMissingExtensions(): array
    {
        return $this->missingExtensions;
    }

    /**
     * Creates a JSON object with all .php files of phpMyFAQ with their sha1 hashes.
     *
     * @param string|null $rootDirectory The installation to scan; defaults to this one.
     * @throws Exception
     */
    public function createHashes(?string $rootDirectory = null): string
    {
        $rootDirectory ??= (string) PMF_ROOT_DIR;
        $dateTime = new DateTime();
        // Unreadable directories are recorded below and then skipped instead of
        // aborting the whole scan with PHP's own, version-dependent message.
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($rootDirectory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
            RecursiveIteratorIterator::CATCH_GET_CHILD,
        );

        $hashes = [
            'created' => $dateTime->format(format: 'Y-m-d H:i:sP'),
        ];
        $ignoredFiles = [
            '/content/core/config/azure.php' => false,
            '/content/core/config/constants.php' => false,
            '/content/core/config/constants_elasticsearch.php' => false,
            '/content/core/config/database.php' => false,
            '/content/core/config/elasticsearch.php' => false,
            '/content/core/config/ldap.php' => false,
        ];

        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }

            $current = str_replace($rootDirectory, replace: '', subject: $file->getPathname());

            if ($file->isDir() && !$file->isReadable()) {
                $hashes[$current . ' failed'] = sprintf('The directory %s is not readable.', $current);
                continue;
            }

            if (!$file->isFile() || !$file->isReadable()) {
                continue;
            }

            if ('php' !== pathinfo($file->getFilename(), PATHINFO_EXTENSION)) {
                continue;
            }

            if (str_contains($file->getPath(), needle: '/tests/')) {
                continue;
            }

            if (str_contains($file->getPath(), needle: '/multisite/')) {
                continue;
            }

            if (str_contains($file->getPath(), needle: '/upgrade/')) {
                continue;
            }

            if (array_key_exists($current, $ignoredFiles)) {
                continue;
            }

            $contents = file_get_contents($file->getPathname());
            if ($contents === false) {
                continue;
            }

            $hashes[$current] = sha1($contents);
        }

        return json_encode($hashes, JSON_THROW_ON_ERROR);
    }
}
