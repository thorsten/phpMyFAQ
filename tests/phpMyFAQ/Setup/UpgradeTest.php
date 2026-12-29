<?php

namespace phpMyFAQ\Setup;

use FilesystemIterator;
use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\DownloadHostType;
use phpMyFAQ\System;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use ZipArchive;

#[AllowMockObjectsWithoutExpectations]
class UpgradeTest extends TestCase
{
    private Upgrade $upgrade;
    private HttpClientInterface $httpClientMock;
    private Configuration $configuration;
    private string $testDir;
    private Sqlite3 $dbHandle;
    private string $databasePath;
    private ?Configuration $previousConfiguration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $configurationReflection = new ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $this->previousConfiguration = $configurationProperty->getValue();

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-setup-upgrade-');
        self::assertNotFalse($databasePath);
        self::assertTrue(copy(PMF_TEST_DIR . '/test.db', $databasePath));
        $this->databasePath = $databasePath;

        $this->dbHandle = new Sqlite3();
        $this->dbHandle->connect($this->databasePath, '', '');
        $this->initializeDatabaseStatics($this->dbHandle);
        $configuration = new Configuration($this->dbHandle);
        $this->configuration = $configuration;

        $this->httpClientMock = $this->createMock(HttpClientInterface::class);
        $this->upgrade = new Upgrade(new System(), $configuration, $this->httpClientMock);
        $this->upgrade->setUpgradeDirectory(PMF_CONTENT_DIR . '/upgrades');

        // Setup test directory for Zip Slip tests
        $this->testDir = sys_get_temp_dir() . '/zip_slip_test_' . uniqid();
        mkdir($this->testDir);
        mkdir($this->testDir . '/extract');
    }

    protected function tearDown(): void
    {
        $configurationReflection = new ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $configurationProperty->setValue(null, $this->previousConfiguration);

        if (isset($this->dbHandle)) {
            $this->dbHandle->close();
        }

        if (isset($this->databasePath) && is_file($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();

        // Clean up test files
        if (is_dir($this->testDir)) {
            $this->recursiveDelete($this->testDir);
        }
    }

    private function initializeDatabaseStatics(Sqlite3 $dbHandle): void
    {
        $databaseReflection = new ReflectionClass(Database::class);
        $databaseDriverProperty = $databaseReflection->getProperty('databaseDriver');
        $databaseDriverProperty->setValue(null, $dbHandle);
        $dbTypeProperty = $databaseReflection->getProperty('dbType');
        $dbTypeProperty->setValue(null, 'sqlite3');
        Database::setTablePrefix('');
    }

    private function recursiveDelete(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->recursiveDelete($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }

    /**
     * @throws Exception
     */
    public function testDownloadPackageSuccessful(): void
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getContent')->willReturn('zip-binary-content');

        $this->httpClientMock
            ->expects($this->once())
            ->method('request')
            ->with('GET', $this->isString())
            ->willReturn($response);

        $path = $this->upgrade->downloadPackage('3.1.15');

        $this->assertIsString($path);
        $this->assertFileExists($path);
        $this->assertSame('zip-binary-content', file_get_contents($path));
    }

    /**
     * @throws Exception
     */
    public function testDownloadPackageThrowsOnHttpError(): void
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(404);

        $this->httpClientMock->expects($this->once())->method('request')->willReturn($response);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Cannot download package (HTTP Status: 404).');

        $this->upgrade->downloadPackage('1.2.3');
    }

    /**
     * @throws Exception
     */
    public function testCheckFilesystemValid(): void
    {
        touch(PMF_CONTENT_DIR . '/core/config/constants.php');

        $this->assertTrue($this->upgrade->checkFilesystem());

        unlink(PMF_CONTENT_DIR . '/core/config/constants.php');
    }

    /**
     * @throws Exception
     */
    public function testCheckFilesystemMissingConfigFiles(): void
    {
        $this->expectException('phpMyFAQ\\Core\\Exception');
        $this->expectExceptionMessage(
            'The files /content/core/config/constant.php and /content/core/config/database.php are missing.',
        );
        $this->upgrade->checkFilesystem();
    }

    public function testGetDownloadHostForNightly(): void
    {
        $this->upgrade->setIsNightly(true);

        $this->assertEquals(DownloadHostType::GITHUB->value, $this->upgrade->getDownloadHost());
    }

    public function testGetDownloadHostForNonNightly(): void
    {
        $this->upgrade->setIsNightly(false);

        $this->assertEquals(DownloadHostType::PHPMYFAQ->value, $this->upgrade->getDownloadHost());
    }

    public function testGetPathForNightly(): void
    {
        $this->upgrade->setIsNightly(true);

        $expectedPath = sprintf(Upgrade::GITHUB_PATH, date(format: 'Y-m-d'));
        $this->assertEquals($expectedPath, $this->upgrade->getPath());
    }

    public function testGetPathForNonNightly(): void
    {
        $this->upgrade->setIsNightly(false);

        $this->assertEquals('', $this->upgrade->getPath());
    }

    // Zip Slip vulnerability tests

    public function testIsPathSafeRejectsDotDotSlash(): void
    {
        $reflection = new ReflectionClass($this->upgrade);
        $method = $reflection->getMethod('isPathSafe');

        $result = $method->invoke($this->upgrade, '../../../etc/passwd', $this->testDir . '/extract/');
        $this->assertFalse($result);
    }

    public function testIsPathSafeRejectsDotDot(): void
    {
        $reflection = new ReflectionClass($this->upgrade);
        $method = $reflection->getMethod('isPathSafe');

        $result = $method->invoke($this->upgrade, 'subdir/../../etc/passwd', $this->testDir . '/extract/');
        $this->assertFalse($result);
    }

    public function testIsPathSafeRejectsAbsolutePath(): void
    {
        $reflection = new ReflectionClass($this->upgrade);
        $method = $reflection->getMethod('isPathSafe');

        $result = $method->invoke($this->upgrade, '/etc/passwd', $this->testDir . '/extract/');
        $this->assertFalse($result);
    }

    public function testIsPathSafeRejectsWindowsAbsolutePath(): void
    {
        $reflection = new ReflectionClass($this->upgrade);
        $method = $reflection->getMethod('isPathSafe');

        $result = $method->invoke($this->upgrade, 'C:\\Windows\\System32\\evil.exe', $this->testDir . '/extract/');
        $this->assertFalse($result);
    }

    public function testIsPathSafeAcceptsSafePath(): void
    {
        $reflection = new ReflectionClass($this->upgrade);
        $method = $reflection->getMethod('isPathSafe');

        $result = $method->invoke($this->upgrade, 'subdir/file.txt', $this->testDir . '/extract/');
        $this->assertTrue($result);
    }

    public function testIsPathSafeAcceptsSafeNestedPath(): void
    {
        $reflection = new ReflectionClass($this->upgrade);
        $method = $reflection->getMethod('isPathSafe');

        $result = $method->invoke($this->upgrade, 'a/b/c/d/file.txt', $this->testDir . '/extract/');
        $this->assertTrue($result);
    }

    public function testIsPathSafeRemovesNullBytes(): void
    {
        $reflection = new ReflectionClass($this->upgrade);
        $method = $reflection->getMethod('isPathSafe');

        $result = $method->invoke($this->upgrade, "file.txt\0.php", $this->testDir . '/extract/');
        // Should still be safe after null byte removal
        $this->assertTrue($result);
    }

    public function testSecureExtractZipRejectsMaliciousArchive(): void
    {
        // Create a malicious ZIP archive
        $zipPath = $this->testDir . '/malicious.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);

        // Add a file with directory traversal
        $zip->addFromString('../../../evil.txt', 'malicious content');
        $zip->close();

        // Try to extract
        $zip->open($zipPath);

        $reflection = new ReflectionClass($this->upgrade);
        $method = $reflection->getMethod('secureExtractZip');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Malicious path detected in archive');

        $method->invoke($this->upgrade, $zip, $this->testDir . '/extract/');
    }

    public function testSecureExtractZipAllowsSafeArchive(): void
    {
        // Create a safe ZIP archive
        $zipPath = $this->testDir . '/safe.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);

        // Add safe files
        $zip->addFromString('file1.txt', 'content 1');
        $zip->addFromString('subdir/file2.txt', 'content 2');
        $zip->close();

        // Extract
        $zip->open($zipPath);

        $reflection = new ReflectionClass($this->upgrade);
        $method = $reflection->getMethod('secureExtractZip');

        $method->invoke($this->upgrade, $zip, $this->testDir . '/extract/');
        $zip->close();

        // Verify files were extracted
        $this->assertFileExists($this->testDir . '/extract/file1.txt');
        $this->assertFileExists($this->testDir . '/extract/subdir/file2.txt');
        $this->assertEquals('content 1', file_get_contents($this->testDir . '/extract/file1.txt'));
        $this->assertEquals('content 2', file_get_contents($this->testDir . '/extract/subdir/file2.txt'));
    }

    public function testSecureExtractZipDoesNotEscapeDirectory(): void
    {
        // Create a malicious ZIP that tries to escape
        $zipPath = $this->testDir . '/escape.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);

        // Try various escape techniques
        $zip->addFromString('../../outside.txt', 'should not be here');
        $zip->addFromString('a/../../../outside2.txt', 'should not be here');
        $zip->close();

        // Try to extract
        $zip->open($zipPath);

        $reflection = new ReflectionClass($this->upgrade);
        $method = $reflection->getMethod('secureExtractZip');

        try {
            $method->invoke($this->upgrade, $zip, $this->testDir . '/extract/');
            $this->fail('Should have thrown an exception');
        } catch (Exception $e) {
            $this->assertStringContainsString('Malicious path detected', $e->getMessage());
        }

        $zip->close();

        // Verify files were NOT created outside the extract directory
        $this->assertFileDoesNotExist($this->testDir . '/outside.txt');
        $this->assertFileDoesNotExist($this->testDir . '/outside2.txt');
    }

    /**
     * @throws Exception
     */
    public function testExtractPackageThrowsForPackageInSubdirectoryOfUpgradeDirectory(): void
    {
        // Verified downloads are stored directly in the upgrade directory. A file in
        // a subdirectory (e.g. an uploaded attachment) is never a legitimate package.
        $directory = PMF_CONTENT_DIR . '/upgrades/abcde';
        $packagePath = $directory . '/nested-package.zip';
        @mkdir($directory);
        $zip = new \ZipArchive();
        $zip->open($packagePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('phpmyfaq/nested-extract.php', "<?php\n");
        $zip->close();

        try {
            $this->expectException(Exception::class);
            $this->expectExceptionMessage('Given path to download package is outside the upgrade directory.');

            $this->upgrade->extractPackage($packagePath, function (): void {
            });
        } finally {
            unlink($packagePath);
            rmdir($directory);
            @unlink(PMF_CONTENT_DIR . '/upgrades/new/phpmyfaq/nested-extract.php');
        }
    }

    /**
     * @throws Exception
     */
    public function testInstallPackageCopiesAllFilesIntoInstallationDirectory(): void
    {
        $sourceDir = PMF_CONTENT_DIR . '/upgrades/new/phpmyfaq';
        mkdir($sourceDir . '/src/phpMyFAQ', recursive: true);
        file_put_contents($sourceDir . '/index.php', "<?php // new\n");
        file_put_contents($sourceDir . '/src/phpMyFAQ/System.php', "<?php // new\n");

        $installationDir = PMF_TEST_DIR . '/install-target';
        mkdir($installationDir);
        $this->upgrade->setInstallationDirectory($installationDir);

        try {
            $this->assertTrue($this->upgrade->installPackage(function (): void {}));
            $this->assertFileExists($installationDir . '/index.php');
            $this->assertFileExists($installationDir . '/src/phpMyFAQ/System.php');
        } finally {
            $this->removeDirectory(PMF_CONTENT_DIR . '/upgrades/new');
            $this->removeDirectory($installationDir);
        }
    }

    /**
     * @throws Exception
     */
    public function testInstallPackageThrowsWhenAFileCannotBeOverwritten(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('File permissions are not enforced for the root user.');
        }

        $sourceDir = PMF_CONTENT_DIR . '/upgrades/new/phpmyfaq';
        mkdir($sourceDir, recursive: true);
        file_put_contents($sourceDir . '/locked.php', "<?php // new\n");

        $installationDir = PMF_TEST_DIR . '/install-target-locked';
        mkdir($installationDir);
        file_put_contents($installationDir . '/locked.php', "<?php // old\n");
        chmod($installationDir . '/locked.php', 0o444);

        $this->upgrade->setInstallationDirectory($installationDir);

        try {
            $this->expectException(Exception::class);
            $this->expectExceptionMessage('Could not copy 1 path(s) into the installation directory: locked.php');

            $this->upgrade->installPackage(function (): void {});
        } finally {
            chmod($installationDir . '/locked.php', 0o644);
            $this->assertStringEqualsFile($installationDir . '/locked.php', "<?php // old\n");
            $this->removeDirectory(PMF_CONTENT_DIR . '/upgrades/new');
            $this->removeDirectory($installationDir);
        }
    }

    /**
     * @throws Exception
     */
    public function testInstallPackageThrowsWhenExtractedPackageIsMissing(): void
    {
        $this->removeDirectory(PMF_CONTENT_DIR . '/upgrades/new');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('The extracted package is missing, please run the extract step again.');

        $this->upgrade->installPackage(function (): void {});
    }

    /**
     * @throws Exception
     */
    public function testCheckFilesystemThrowsForNonWritableInstallationPath(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('File permissions are not enforced for the root user.');
        }

        touch(PMF_CONTENT_DIR . '/core/config/constants.php');

        $installationDir = PMF_TEST_DIR . '/install-target-readonly';
        mkdir($installationDir);
        file_put_contents($installationDir . '/locked.php', "<?php\n");
        chmod($installationDir . '/locked.php', 0o444);

        if (is_writable($installationDir . '/locked.php')) {
            $this->removeDirectory($installationDir);
            unlink(PMF_CONTENT_DIR . '/core/config/constants.php');
            $this->markTestSkipped('The filesystem does not enforce file permissions.');
        }

        $this->upgrade->setInstallationDirectory($installationDir);

        try {
            $this->expectException(Exception::class);
            $this->expectExceptionMessage('not writable for the web server');

            $this->upgrade->checkFilesystem();
        } finally {
            chmod($installationDir . '/locked.php', 0o644);
            $this->removeDirectory($installationDir);
            unlink(PMF_CONTENT_DIR . '/core/config/constants.php');
        }
    }

    public function testDefaultUpgradeDirectoryIsBelowContentCore(): void
    {
        $upgrade = new Upgrade(new System(), $this->configuration, $this->httpClientMock);

        $this->assertSame(PMF_CONTENT_DIR . '/core/upgrades', $upgrade->upgradeDirectory);
    }

    /**
     * @throws \JsonException
     */
    public function testVerifyPackagePrefersSha256OverMd5(): void
    {
        $package = $this->createPackageFile('sha256-package');

        $this->mockReleaseInfo([
            'zip' => ['md5' => md5_file($package), 'sha256' => hash_file('sha256', $package)],
        ]);

        $this->assertTrue($this->upgrade->verifyPackage($package, '4.2.0'));
    }

    /**
     * @throws \JsonException
     */
    public function testVerifyPackageFailsWhenSha256DoesNotMatchEvenIfMd5Matches(): void
    {
        $package = $this->createPackageFile('tampered-package');

        $this->mockReleaseInfo([
            'zip' => ['md5' => md5_file($package), 'sha256' => str_repeat('0', 64)],
        ]);

        $this->assertFalse($this->upgrade->verifyPackage($package, '4.2.0'));
    }

    /**
     * @throws \JsonException
     */
    public function testVerifyPackageFallsBackToMd5ForLegacyReleaseInformation(): void
    {
        $package = $this->createPackageFile('legacy-package');

        $this->mockReleaseInfo(['zip' => ['md5' => md5_file($package)]]);

        $this->assertTrue($this->upgrade->verifyPackage($package, '3.2.0'));
    }

    /**
     * @throws \JsonException
     */
    public function testVerifyPackageFailsWithoutAnyPublishedChecksum(): void
    {
        $package = $this->createPackageFile('unchecked-package');

        $this->mockReleaseInfo(['zip' => []]);

        $this->assertFalse($this->upgrade->verifyPackage($package, '4.2.0'));
    }

    public function testVerifyNightlyPackageAcceptsMatchingGitHubDigest(): void
    {
        $package = $this->createPackageFile('nightly-ok', sprintf('phpMyFAQ-nightly-%s.zip', date('Y-m-d')));

        $this->mockReleaseInfo([
            'assets' => [
                ['name' => 'other.zip', 'digest' => 'sha256:' . str_repeat('a', 64)],
                ['name' => basename($package), 'digest' => 'sha256:' . hash_file('sha256', $package)],
            ],
        ]);

        $this->assertTrue($this->upgrade->verifyNightlyPackage($package));
    }

    public function testVerifyNightlyPackageRejectsMismatchingGitHubDigest(): void
    {
        $package = $this->createPackageFile('nightly-bad', sprintf('phpMyFAQ-nightly-%s.zip', date('Y-m-d')));

        $this->mockReleaseInfo([
            'assets' => [['name' => basename($package), 'digest' => 'sha256:' . str_repeat('b', 64)]],
        ]);

        $this->assertFalse($this->upgrade->verifyNightlyPackage($package));
    }

    public function testVerifyNightlyPackageRefusesMissingDigestByDefault(): void
    {
        $package = $this->createPackageFile('nightly-nodigest', sprintf('phpMyFAQ-nightly-%s.zip', date('Y-m-d')));

        $this->mockReleaseInfo(['assets' => [['name' => basename($package)]]]);

        $this->assertFalse($this->upgrade->isUnverifiedNightlyAllowed());
        $this->assertFalse($this->upgrade->verifyNightlyPackage($package));
    }

    public function testVerifyNightlyPackageAcceptsMissingDigestWhenExplicitlyAllowed(): void
    {
        $package = $this->createPackageFile('nightly-allowed', sprintf('phpMyFAQ-nightly-%s.zip', date('Y-m-d')));
        // The key is seeded by the installer; an existing installation gets it through a migration
        $this->configuration->add('upgrade.allowUnverifiedNightly', 'false');
        $this->configuration->set('upgrade.allowUnverifiedNightly', 'true');

        $this->mockReleaseInfo(['assets' => []]);

        $this->assertTrue($this->upgrade->isUnverifiedNightlyAllowed());
        $this->assertTrue($this->upgrade->verifyNightlyPackage($package));
    }

    public function testVerifyNightlyPackageRefusesWhenGitHubIsUnreachable(): void
    {
        $package = $this->createPackageFile('nightly-offline', sprintf('phpMyFAQ-nightly-%s.zip', date('Y-m-d')));

        $this->httpClientMock
            ->method('request')
            ->willThrowException(new class('offline') extends \RuntimeException implements
                \Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface {});

        $this->assertFalse($this->upgrade->verifyNightlyPackage($package));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function protectedPackagePathProvider(): iterable
    {
        yield 'installer directory' => ['setup', true];
        yield 'installer file' => ['setup/index.php', true];
        yield 'configuration directory' => ['content/core/config', true];
        yield 'configuration file' => ['content/core/config/database.php', true];
        yield 'windows separators' => ['content\\core\\config\\database.php', true];
        yield 'application code' => ['src/phpMyFAQ/System.php', false];
        yield 'similar prefix' => ['setup-notes.md', false];
        yield 'other core directory' => ['content/core/data/.gitkeep', false];
    }

    #[DataProvider('protectedPackagePathProvider')]
    public function testIsProtectedPackagePath(string $relativePath, bool $expected): void
    {
        $this->assertSame($expected, Upgrade::isProtectedPackagePath($relativePath));
    }

    /**
     * @throws Exception
     */
    public function testInstallPackageNeverCopiesInstallerOrConfiguration(): void
    {
        $sourceDir = PMF_CONTENT_DIR . '/upgrades/new/phpmyfaq';
        mkdir($sourceDir . '/setup', recursive: true);
        mkdir($sourceDir . '/content/core/config', recursive: true);
        file_put_contents($sourceDir . '/index.php', "<?php // new\n");
        file_put_contents($sourceDir . '/setup/index.php', "<?php // installer\n");
        file_put_contents($sourceDir . '/content/core/config/database.php', "<?php // attacker config\n");

        $installationDir = PMF_TEST_DIR . '/install-target-protected';
        mkdir($installationDir . '/content/core/config', recursive: true);
        file_put_contents($installationDir . '/content/core/config/database.php', "<?php // live config\n");
        $this->upgrade->setInstallationDirectory($installationDir);

        try {
            $this->assertTrue($this->upgrade->installPackage(function (): void {}));
            $this->assertFileExists($installationDir . '/index.php');
            $this->assertFileDoesNotExist($installationDir . '/setup/index.php');
            $this->assertStringEqualsFile(
                $installationDir . '/content/core/config/database.php',
                "<?php // live config\n",
            );
        } finally {
            $this->removeDirectory(PMF_CONTENT_DIR . '/upgrades/new');
            $this->removeDirectory($installationDir);
        }
    }

    public function testCleanUpRemovesExtractedPackageDownloadsAndBackups(): void
    {
        $upgradeDir = PMF_CONTENT_DIR . '/upgrades';
        mkdir($upgradeDir . '/new/phpmyfaq/setup', recursive: true);
        file_put_contents($upgradeDir . '/new/phpmyfaq/setup/index.php', '<?php');
        file_put_contents($upgradeDir . '/phpMyFAQ-4.2.0.zip', 'package');
        file_put_contents($upgradeDir . '/' . bin2hex(random_bytes(4)) . '.zip', 'backup with database.php');
        file_put_contents($upgradeDir . '/.gitkeep', '');

        $this->assertTrue($this->upgrade->cleanUp());

        $this->assertDirectoryDoesNotExist($upgradeDir . '/new');
        $this->assertSame([], glob($upgradeDir . '/*.zip'));
        $this->assertFileExists($upgradeDir . '/.gitkeep');
    }

    public function testCleanUpSucceedsWhenNothingWasExtracted(): void
    {
        $this->removeDirectory(PMF_CONTENT_DIR . '/upgrades/new');

        $this->assertTrue($this->upgrade->cleanUp());
    }

    public function testExtractPackageUnpacksIntoTheNewDirectoryOfTheUpgradeDirectory(): void
    {
        $this->upgrade->setUpgradeDirectory($this->testDir);

        $zipPath = $this->testDir . '/phpMyFAQ-4.2.0.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('phpmyfaq/index.php', '<?php echo "new";');
        $zip->addFromString('phpmyfaq/assets/app.js', 'console.log(1);');
        $zip->close();

        $progress = [];
        $result = $this->upgrade->extractPackage($zipPath, static function (string $value) use (&$progress): void {
            $progress[] = $value;
        });

        $this->assertTrue($result);
        $this->assertFileExists($this->testDir . '/new/phpmyfaq/index.php');
        $this->assertSame('<?php echo "new";', file_get_contents($this->testDir . '/new/phpmyfaq/index.php'));
        $this->assertFileExists($this->testDir . '/new/phpmyfaq/assets/app.js');
        foreach ($progress as $value) {
            $this->assertMatchesRegularExpression('/^\d+%$/', $value);
        }
    }

    public function testExtractPackageRejectsAMissingFile(): void
    {
        $this->upgrade->setUpgradeDirectory($this->testDir);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Given path to download package is not valid.');

        $this->upgrade->extractPackage($this->testDir . '/does-not-exist.zip', static fn(string $value): null => null);
    }

    public function testExtractPackageRefusesPackagesOutsideTheUpgradeDirectory(): void
    {
        $this->upgrade->setUpgradeDirectory($this->testDir . '/extract');

        $outside = $this->testDir . '/outside.zip';
        $zip = new ZipArchive();
        $zip->open($outside, ZipArchive::CREATE);
        $zip->addFromString('phpmyfaq/index.php', '<?php');
        $zip->close();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('outside the upgrade directory');

        $this->upgrade->extractPackage($outside, static fn(string $value): null => null);
    }

    public function testExtractPackageRejectsACorruptArchive(): void
    {
        $this->upgrade->setUpgradeDirectory($this->testDir);
        $corrupt = $this->testDir . '/corrupt.zip';
        file_put_contents($corrupt, 'this is not a zip file');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Cannot open zipped download package.');

        $this->upgrade->extractPackage($corrupt, static fn(string $value): null => null);
    }

    public function testCreateTemporaryBackupRefusesToOverwriteAnExistingBackup(): void
    {
        $this->upgrade->setUpgradeDirectory($this->testDir);
        file_put_contents($this->testDir . '/existing.zip', 'older backup');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Backup file already exists.');

        $this->upgrade->createTemporaryBackup('existing.zip', static fn(string $value): null => null);
    }

    private function createPackageFile(string $name, ?string $filename = null): string
    {
        $path = $this->testDir . '/' . ($filename ?? $name . '.zip');
        file_put_contents($path, 'binary content of ' . $name);

        return $path;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function mockReleaseInfo(array $payload): void
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getContent')->willReturn(json_encode($payload, JSON_THROW_ON_ERROR));

        $this->httpClientMock->method('request')->willReturn($response);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($directory);
    }
}
