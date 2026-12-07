<?php

namespace phpMyFAQ;

use phpMyFAQ\Database\DatabaseDriver;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[AllowMockObjectsWithoutExpectations]
class SystemTest extends TestCase
{
    public function testGetPoweredByPlainString(): void
    {
        $this->assertEquals(
            sprintf('powered with ❤️ and ☕️ by phpMyFAQ %s', System::getVersion()),
            System::getPoweredByPlainString(),
        );
    }

    public function testGetPoweredByString(): void
    {
        $this->assertEquals(
            sprintf(
                'powered with ❤️ and ☕️ by <a class="link-light text-decoration-none" target="_blank" href="https://www.phpmyfaq.de/">phpMyFAQ</a> %s',
                System::getVersion(),
            ),
            System::getPoweredByString(),
        );
    }

    /**
     * The release package is built from the tracked files. A tracked database.php
     * makes the installer report "already installed" on a fresh installation.
     *
     * @see https://github.com/thorsten/phpMyFAQ/issues/5003
     */
    public function testSourcesShipNoDatabaseConfiguration(): void
    {
        $repositoryRoot = dirname(__DIR__, 2);
        $output = [];
        $exitCode = 1;
        exec(
            sprintf(
                'git -C %s ls-files -- phpmyfaq/multisite phpmyfaq/config phpmyfaq/content/core/config 2>/dev/null',
                escapeshellarg($repositoryRoot),
            ),
            $output,
            $exitCode,
        );

        if ($exitCode !== 0) {
            $this->markTestSkipped('Not a git checkout.');
        }

        $databaseFiles = array_filter(
            $output,
            static fn(string $file): bool => basename($file) === 'database.php',
        );

        $this->assertSame([], array_values($databaseFiles));
    }

    public function testIsSqlite(): void
    {
        $this->assertTrue(System::isSqlite('sqlite3'));
        $this->assertTrue(System::isSqlite('pdo_sqlite'));
        $this->assertFalse(System::isSqlite(''));
        $this->assertFalse(System::isSqlite('pdo_mysql'));
    }

    public function testIsUpdateNecessary(): void
    {
        // An outdated installed version requires an update
        $this->assertTrue(System::isUpdateNecessary('1.0.0'));

        // The current code base version is up to date
        $this->assertFalse(System::isUpdateNecessary(System::getVersion()));

        // A newer installed version is not treated as outdated
        $this->assertFalse(System::isUpdateNecessary('999.0.0'));

        // Empty or unknown versions must not trigger a redirect to the updater
        $this->assertFalse(System::isUpdateNecessary(''));
        $this->assertFalse(System::isUpdateNecessary(null));
    }

    public function testIsUpdateExemptRequestForUpdaterAndApiContexts(): void
    {
        // The standalone updater, installer and REST endpoints must never be
        // redirected, otherwise the recovery process would loop or break.
        $this->assertTrue(System::isUpdateExemptRequest('/update/index.php', '/'));
        $this->assertTrue(System::isUpdateExemptRequest('/setup/index.php', '/'));
        $this->assertTrue(System::isUpdateExemptRequest('/api/index.php', '/version'));
        $this->assertTrue(System::isUpdateExemptRequest('/admin/api/index.php', '/update-database'));
    }

    public function testIsUpdateExemptRequestForRoutedUpdateWizard(): void
    {
        // Since 4.2 the update wizard is a Symfony route served by the main
        // front controller, so the script name is always /index.php and only
        // the path identifies the updater. Without this exemption the update
        // redirect in Bootstrap.php loops onto itself.
        $this->assertTrue(System::isUpdateExemptRequest('/index.php', '/update'));
        $this->assertTrue(System::isUpdateExemptRequest('/index.php', '/update/'));

        // Unrelated paths that merely start with "update" must still redirect
        $this->assertFalse(System::isUpdateExemptRequest('/index.php', '/update-news'));
    }

    public function testGetUpdateRedirectPath(): void
    {
        // Blocked admin requests must land on the admin update page: it is
        // exempt, its auth guard redirects to the exempt login page, and it is
        // where the maintenance mode is enabled. Sending admins to the public
        // wizard instead would strand them, because the wizard's "go back to
        // the admin backend" link would bounce right back to the wizard.
        $this->assertSame('admin/update', System::getUpdateRedirectPath('/admin/index.php'));

        // All other front-facing requests go to the public update wizard
        $this->assertSame('update/', System::getUpdateRedirectPath('/index.php'));
    }

    public function testIsUpdateExemptRequestAllowsAdminRecoveryPages(): void
    {
        // Admin login and the upgrade UI must stay reachable during a pending
        // update so the maintenance mode can be enabled and the update started.
        $this->assertTrue(System::isUpdateExemptRequest('/admin/index.php', '/login'));
        $this->assertTrue(System::isUpdateExemptRequest('/admin/index.php', '/authenticate'));
        $this->assertTrue(System::isUpdateExemptRequest('/admin/index.php', '/check'));
        $this->assertTrue(System::isUpdateExemptRequest('/admin/index.php', '/token'));
        $this->assertTrue(System::isUpdateExemptRequest('/admin/index.php', '/update'));
    }

    public function testIsUpdateExemptRequestBlocksOtherAdminAndFrontendPages(): void
    {
        // Content-facing admin pages still hit the outdated schema and must be
        // redirected to the updater.
        $this->assertFalse(System::isUpdateExemptRequest('/admin/index.php', '/dashboard'));
        $this->assertFalse(System::isUpdateExemptRequest('/admin/index.php', '/'));
        $this->assertFalse(System::isUpdateExemptRequest('/admin/index.php', '/category'));

        // The front-end must not be unlocked just because a path happens to look
        // like an admin recovery route.
        $this->assertFalse(System::isUpdateExemptRequest('/index.php', '/login'));
        $this->assertFalse(System::isUpdateExemptRequest('/index.php', '/'));
    }

    public function testSetDatabase(): void
    {
        // Create a mock DatabaseDriver object
        $database = $this->createMock(DatabaseDriver::class);

        // Create a System object and set the mock database driver
        $system = new System();
        $result = $system->setDatabase($database);

        // Check that the System object was returned
        $this->assertInstanceOf(System::class, $result);

        // Check that the database driver was set correctly
        $this->assertSame($database, $system->getDatabase());
    }

    public function testGetHttpsStatus(): void
    {
        $previousHttps = $_SERVER['HTTPS'] ?? null;
        unset($_SERVER['HTTPS']);

        try {
            $system = new System();
            $result = $system->getHttpsStatus();

            $this->assertFalse($result); // because we're on the CLI
        } finally {
            if ($previousHttps !== null) {
                $_SERVER['HTTPS'] = $previousHttps;
            }
        }
    }

    public function testCheckRequiredExtensions(): void
    {
        $system = new System();
        $result = $system->checkRequiredExtensions();

        $this->assertTrue($result);
    }

    public function testGetApiVersion(): void
    {
        $result = System::getApiVersion();

        $this->assertIsString($result);
        $this->assertNotEmpty($result);
    }

    public function testGetPluginVersion(): void
    {
        $result = System::getPluginVersion();

        $this->assertIsString($result);
        $this->assertNotEmpty($result);
    }

    public function testGetMcpServerVersion(): void
    {
        $result = System::getMcpServerVersion();

        $this->assertIsString($result);
        $this->assertNotEmpty($result);
    }

    public function testGetDocumentationUrl(): void
    {
        $expectedUrl = 'https://www.phpmyfaq.de/docs/4.2';
        $actualUrl = System::getDocumentationUrl();

        $this->assertEquals($expectedUrl, $actualUrl);
    }

    public function testGetGitHubIssuesUrl(): void
    {
        $expectedUrl = 'https://github.com/thorsten/phpMyFAQ/issues';
        $actualUrl = System::getGitHubIssuesUrl();

        $this->assertEquals($expectedUrl, $actualUrl);
    }

    public function testGetAvailableTemplates()
    {
        $system = new System();
        $result = $system->getAvailableTemplates();

        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    public function testGetSupportedSafeDatabases()
    {
        $system = new System();
        $result = $system->getSupportedSafeDatabases();

        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    public function testGetSystemUri(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDefaultUrl')->willReturn('https://example.com');

        $system = new System();
        $result = $system->getSystemUri($configuration);

        $this->assertIsString($result);
        $this->assertNotEmpty($result);
        $this->assertStringContainsString('http', $result);
    }

    public function testCheckDatabase(): void
    {
        $system = new System();
        $result = $system->checkDatabase();

        $this->assertTrue($result);
    }

    public function testCheckInstallation(): void
    {
        $system = new System();
        $result = $system->checkInstallation();

        $this->assertIsBool($result);
    }

    public function testHasDatabaseConfigFileDetectsCurrentAndLegacyConfigDirectory(): void
    {
        $tempDir = sys_get_temp_dir() . '/pmf-system-test-' . uniqid();
        $configDir = $tempDir . '/content/core/config';
        $legacyConfigDir = $tempDir . '/config';
        mkdir($configDir, 0777, true);
        mkdir($legacyConfigDir, 0777, true);

        try {
            $this->assertFalse(System::hasDatabaseConfigFile($configDir, $legacyConfigDir));
            $this->assertFalse(System::hasDatabaseConfigFile($configDir, null));

            // An instance upgraded from phpMyFAQ 3.x only has the legacy file.
            touch($legacyConfigDir . '/database.php');
            $this->assertTrue(System::hasDatabaseConfigFile($configDir, $legacyConfigDir));
            $this->assertFalse(System::hasDatabaseConfigFile($configDir, null));

            touch($configDir . '/database.php');
            $this->assertTrue(System::hasDatabaseConfigFile($configDir, $legacyConfigDir));
            $this->assertTrue(System::hasDatabaseConfigFile($configDir, null));

            // Trailing separators must not change the result.
            $this->assertTrue(System::hasDatabaseConfigFile($configDir . '/', $legacyConfigDir . '/'));
        } finally {
            @unlink($configDir . '/database.php');
            @unlink($legacyConfigDir . '/database.php');
            @rmdir($legacyConfigDir);
            @rmdir($configDir);
            @rmdir($tempDir . '/content/core');
            @rmdir($tempDir . '/content');
            @rmdir($tempDir);
        }
    }

    public function testGetMissingExtensions(): void
    {
        $system = new System();
        $result = $system->getMissingExtensions();

        $this->assertEquals([], $result);
    }

    public function testTheDomExtensionIsRequiredBecauseTheSvgSanitizerParsesUploadsWithIt(): void
    {
        $requiredExtensions = new ReflectionProperty(System::class, 'requiredExtensions')->getValue(new System());

        $this->assertContains('dom', $requiredExtensions);
    }

    public function testGetSystemUriWithHttpUrl(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDefaultUrl')->willReturn('http://example.com');

        $system = new System();
        $result = $system->getSystemUri($configuration);

        $this->assertIsString($result);
        $this->assertStringEndsWith('/', $result);
    }

    public function testGetSystemUriConvertsHttpToHttpsWhenSecure(): void
    {
        $_SERVER['HTTPS'] = 'on';

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDefaultUrl')->willReturn('http://example.com');

        $system = new System();
        $result = $system->getSystemUri($configuration);

        $this->assertStringStartsWith('https://', $result);
        $this->assertStringEndsWith('/', $result);

        unset($_SERVER['HTTPS']);
    }

    public function testGetSystemUriWithTrailingSlash(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDefaultUrl')->willReturn('https://example.com/');

        $system = new System();
        $result = $system->getSystemUri($configuration);

        $this->assertEquals('https://example.com/', $result);
    }

    public function testGetVersion(): void
    {
        $version = System::getVersion();

        $this->assertIsString($version);
        // Semver allows dot-separated pre-release identifiers, e.g. 4.2.0-alpha.2
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+(-\w+(\.\w+)*)?$/', $version);
    }

    public function testGetMajorVersion(): void
    {
        $majorVersion = System::getMajorVersion();

        $this->assertIsString($majorVersion);
        $this->assertMatchesRegularExpression('/^\d+\.\d+$/', $majorVersion);
    }

    public function testIsDevelopmentVersion(): void
    {
        $result = System::isDevelopmentVersion();

        $this->assertIsBool($result);
    }

    public function testGetDatabaseReturnsNullByDefault(): void
    {
        $system = new System();

        $this->assertNull($system->getDatabase());
    }

    /**
     * @throws \Exception
     */
    public function testCreateHashes(): void
    {
        $system = new System();
        $result = $system->createHashes();

        $this->assertIsString($result);
        $this->assertNotEmpty($result);
        $this->assertStringContainsString('created', $result);
    }

    /**
     * @throws \Exception
     */
    public function testCreateHashesExcludesMultisiteAndUpgrade(): void
    {
        $multisiteDir = PMF_ROOT_DIR . '/multisite/sub';
        $upgradeDir = PMF_ROOT_DIR . '/upgrade/sub';

        @mkdir($multisiteDir, 0755, true);
        @mkdir($upgradeDir, 0755, true);

        file_put_contents($multisiteDir . '/test.php', '<?php // test');
        file_put_contents($upgradeDir . '/test.php', '<?php // test');

        $system = new System();
        $result = $system->createHashes();
        $decoded = json_decode($result, true);

        $this->assertArrayNotHasKey('/multisite/sub/test.php', $decoded);
        $this->assertArrayNotHasKey('/upgrade/sub/test.php', $decoded);

        @unlink($multisiteDir . '/test.php');
        @unlink($upgradeDir . '/test.php');
        @rmdir($multisiteDir);
        @rmdir(PMF_ROOT_DIR . '/multisite');
        @rmdir($upgradeDir);
        @rmdir(PMF_ROOT_DIR . '/upgrade');
    }

    public function testGetAvailableTemplatesIgnoresFilesAndSystemFolders(): void
    {
        $strayFile = PMF_ROOT_DIR . '/assets/templates/stray-file.txt';
        file_put_contents($strayFile, 'not a template');

        try {
            $templates = new System()->getAvailableTemplates();
        } finally {
            @unlink($strayFile);
        }

        $this->assertArrayHasKey('default', $templates);
        $this->assertArrayNotHasKey('stray-file.txt', $templates);
        $this->assertArrayNotHasKey('admin', $templates);
        $this->assertArrayNotHasKey('setup', $templates);
    }

    public function testGetSupportedSafeDatabasesSkipsMissingExtensionsAndTooNewRequirements(): void
    {
        $system = new System();
        new ReflectionProperty(System::class, 'supportedDatabases')->setValue($system, [
            'pmf_missing_extension' => ['5.6.0', 'Missing'],
            'json' => ['99.0.0', 'Too new'],
            'pdo' => ['5.6.0', 'PDO'],
        ]);

        $this->assertSame(['pdo' => 'PDO'], $system->getSupportedSafeDatabases());
    }

    public function testCheckDatabaseFailsWithoutAnyLoadedDatabaseExtension(): void
    {
        $system = new System();
        new ReflectionProperty(System::class, 'supportedDatabases')->setValue($system, [
            'pmf_missing_extension' => ['5.6.0', 'Missing'],
        ]);

        $this->assertFalse($system->checkDatabase());
    }

    public function testCheckRequiredExtensionsReportsMissingExtensions(): void
    {
        $system = new System();
        new ReflectionProperty(System::class, 'requiredExtensions')->setValue($system, [
            'json',
            'pmf_missing_extension',
        ]);

        $this->assertFalse($system->checkRequiredExtensions());
        $this->assertSame(['pmf_missing_extension'], $system->getMissingExtensions());
    }

    /**
     * The unreadable directory lives in a private temporary tree: creating it inside the
     * shared phpmyfaq/ directory would break every test scanning that tree at the same time
     * (ParaTest runs them concurrently) and, after an aborted run, every later run as well.
     *
     * @throws \Exception
     */
    public function testCreateHashesRecordsADirectoryThatCannotBeRead(): void
    {
        $root = sys_get_temp_dir() . '/pmf-system-test-' . bin2hex(random_bytes(4));
        $lockedDir = $root . '/upgrade/locked';
        mkdir($lockedDir, 0755, true);
        file_put_contents($root . '/index.php', '<?php // test');
        chmod($lockedDir, 0o000);

        try {
            if (is_readable($lockedDir)) {
                $this->markTestSkipped('The current user can read directories without permissions.');
            }

            $decoded = json_decode(new System()->createHashes($root), true);
        } finally {
            chmod($lockedDir, 0o755);
            rmdir($lockedDir);
            rmdir($root . '/upgrade');
            unlink($root . '/index.php');
            rmdir($root);
        }

        $failures = array_filter(
            $decoded,
            static fn(string $key): bool => str_ends_with($key, ' failed'),
            ARRAY_FILTER_USE_KEY,
        );
        $this->assertCount(1, $failures);
        $this->assertStringContainsString('upgrade/locked', (string) reset($failures));
        $this->assertArrayHasKey('/index.php', $decoded);
    }
}
