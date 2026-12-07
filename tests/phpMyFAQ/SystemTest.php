<?php

namespace phpMyFAQ;

use phpMyFAQ\Database\DatabaseDriver;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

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

    public function testHasDatabaseConfigurationDetectsLegacyConfigDuringUpgrade(): void
    {
        $root = sys_get_temp_dir() . '/pmf-system-' . uniqid();
        mkdir($root . '/content/core/config', 0777, true);
        mkdir($root . '/config', 0777, true);

        $configDirs = [$root . '/content/core/config', $root . '/config'];

        try {
            // Fresh package: no database.php anywhere, installer may run
            $this->assertFalse(System::hasDatabaseConfiguration($configDirs));

            // 3.x upgrade window: only the legacy file exists, installer must refuse
            file_put_contents($root . '/config/database.php', '<?php');
            $this->assertTrue(System::hasDatabaseConfiguration($configDirs));

            // 4.x layout
            unlink($root . '/config/database.php');
            file_put_contents($root . '/content/core/config/database.php', '<?php');
            $this->assertTrue(System::hasDatabaseConfiguration($configDirs));
        } finally {
            @unlink($root . '/config/database.php');
            @unlink($root . '/content/core/config/database.php');
            rmdir($root . '/content/core/config');
            rmdir($root . '/content/core');
            rmdir($root . '/content');
            rmdir($root . '/config');
            rmdir($root);
        }
    }

    public function testGetMultisiteConfigDirsBlocksInstallerForTenantConfigurations(): void
    {
        $root = sys_get_temp_dir() . '/pmf-multisite-check-' . uniqid('', true);
        $multisiteDir = $root . '/multisite';
        mkdir($multisiteDir . '/tenant.example.org', 0o777, true);
        mkdir($multisiteDir . '/empty.example.org', 0o777, true);
        file_put_contents($multisiteDir . '/multisite.php', '<?php');

        try {
            // No multisite directory at all
            $this->assertSame([], System::getMultisiteConfigDirs($root . '/does-not-exist'));

            // Tenant directories without a database.php do not block the installer
            $configDirs = System::getMultisiteConfigDirs($multisiteDir);
            sort($configDirs);
            $this->assertSame(
                [$multisiteDir . '/empty.example.org', $multisiteDir . '/tenant.example.org'],
                $configDirs,
            );
            $this->assertFalse(System::hasDatabaseConfiguration($configDirs));

            // Multisite deployment without a master configuration: installer must refuse
            file_put_contents($multisiteDir . '/tenant.example.org/database.php', '<?php');
            $this->assertTrue(System::hasDatabaseConfiguration(System::getMultisiteConfigDirs($multisiteDir)));
        } finally {
            @unlink($multisiteDir . '/tenant.example.org/database.php');
            @unlink($multisiteDir . '/multisite.php');
            rmdir($multisiteDir . '/tenant.example.org');
            rmdir($multisiteDir . '/empty.example.org');
            rmdir($multisiteDir);
            rmdir($root);
        }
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
        $this->assertFalse(System::isSqlite(''));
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
        $database = $this->getMockBuilder(DatabaseDriver::class)->getMock();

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
        $system = new System();
        $result = $system->getHttpsStatus();

        $this->assertFalse($result); // because we're on the CLI
    }

    public function testCheckRequiredExtensions(): void
    {
        $system = new System();
        $result = $system->checkRequiredExtensions();

        $this->assertTrue($result);
    }

    public function testGetDocumentationUrl(): void
    {
        $expectedUrl = 'https://www.phpmyfaq.de/docs/4.1';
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
        $configuration = Configuration::getConfigurationInstance();
        $configuration->set('main.referenceURL', 'https://example.com');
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

    public function testGetMissingExtensions(): void
    {
        $system = new System();
        $result = $system->getMissingExtensions();

        $this->assertEquals([], $result);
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
}
