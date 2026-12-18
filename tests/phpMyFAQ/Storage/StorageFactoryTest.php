<?php

namespace phpMyFAQ\Storage;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database\PdoMysql;
use phpMyFAQ\Database\PdoPgsql;
use phpMyFAQ\Database\PdoSqlite;
use phpMyFAQ\Database\PdoSqlsrv;
use phpMyFAQ\Tenant\TenantContext;
use phpMyFAQ\Tenant\TenantQuotas;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(StorageFactory::class)]
#[UsesClass(FilesystemStorage::class)]
#[UsesClass(S3Storage::class)]
#[UsesClass(TenantScopedStorage::class)]
#[UsesClass(TenantContext::class)]
#[UsesClass(TenantQuotas::class)]
#[UsesClass(PdoMysql::class)]
#[UsesClass(PdoPgsql::class)]
#[UsesClass(PdoSqlsrv::class)]
#[UsesClass(PdoSqlite::class)]
class StorageFactoryTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirectories = [];

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->tempDirectories);
        $this->tempDirectories = [];
        parent::tearDown();
    }

    public function testCreateReturnsFilesystemStorageByDefault(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['storage.type',                     null],
                ['storage.filesystem.root',          null],
                ['storage.filesystem.publicBaseUrl', null],
            ]);

        $factory = new StorageFactory($configuration, $this->createTenantContext(7));
        $storage = $factory->create();

        $this->assertInstanceOf(TenantScopedStorage::class, $storage);
    }

    public function testCreateReturnsFilesystemStorageWhenConfigured(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['storage.type',                     'filesystem'],
                ['storage.filesystem.root',          '/tmp/phpmyfaq-storage'],
                ['storage.filesystem.publicBaseUrl', 'https://cdn.example.com/files'],
            ]);

        $factory = new StorageFactory($configuration, $this->createTenantContext(12));
        $storage = $factory->create();

        $this->assertInstanceOf(TenantScopedStorage::class, $storage);
    }

    public function testCreateThrowsForUnsupportedStorageType(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['storage.type', 'unsupported'],
            ]);

        $factory = new StorageFactory($configuration, $this->createTenantContext(5));

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Unsupported storage type: unsupported');
        $factory->create();
    }

    public function testCreateReturnsS3StorageWhenConfigured(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['storage.type',             's3'],
                ['storage.s3.bucket',        'pmf-bucket'],
                ['storage.s3.prefix',        null],
                ['storage.s3.publicBaseUrl', null],
                ['storage.s3.region',        null],
                ['storage.s3.endpoint',      null],
                ['storage.s3.key',           null],
                ['storage.s3.secret',        null],
                ['storage.s3.usePathStyle',  null],
            ]);

        $factory = new StorageFactory($configuration, $this->createTenantContext(8));
        $storage = $factory->create();
        $this->assertInstanceOf(TenantScopedStorage::class, $storage);
    }

    public function testCreateThrowsWhenFilesystemRootIsNotWritable(): void
    {
        // Use a path under /proc (Linux) or /System (macOS) that exists but is not writable
        $readOnlyDir = PHP_OS_FAMILY === 'Darwin' ? '/System' : '/proc';
        if (!is_dir($readOnlyDir) || is_writable($readOnlyDir)) {
            $this->markTestSkipped('No read-only directory available for this test.');
        }

        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['storage.type', 'filesystem'],
                ['storage.filesystem.root', $readOnlyDir . '/phpmyfaq-test-unwritable'],
                ['storage.filesystem.publicBaseUrl', null],
            ]);

        $factory = new StorageFactory($configuration, $this->createTenantContext(10));

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Storage root directory');
        $factory->create();
    }

    public function testCreateCreatesFilesystemRootIfMissing(): void
    {
        $tmpDir = sys_get_temp_dir() . '/phpmyfaq-factory-test-' . uniqid('', true);

        try {
            $configuration = $this->createStub(Configuration::class);
            $configuration
                ->method('get')
                ->willReturnMap([
                    ['storage.type',                     'filesystem'],
                    ['storage.filesystem.root',          $tmpDir],
                    ['storage.filesystem.publicBaseUrl', null],
                ]);

            $factory = new StorageFactory($configuration, $this->createTenantContext(9));
            $storage = $factory->create();

            $this->assertInstanceOf(TenantScopedStorage::class, $storage);
            $this->assertDirectoryExists($tmpDir);
        } finally {
            if (is_dir($tmpDir)) {
                rmdir($tmpDir);
            }
        }
    }

    public function testCreateThrowsWhenOnlyS3KeyProvided(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['storage.type',             's3'],
                ['storage.s3.bucket',        'pmf-bucket'],
                ['storage.s3.prefix',        null],
                ['storage.s3.publicBaseUrl', null],
                ['storage.s3.region',        null],
                ['storage.s3.endpoint',      null],
                ['storage.s3.key',           'AKIAIOSFODNN7EXAMPLE'],
                ['storage.s3.secret',        null],
                ['storage.s3.usePathStyle',  null],
            ]);

        $factory = new StorageFactory($configuration, $this->createTenantContext(11));

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Both storage.s3.key and storage.s3.secret must be provided together.');
        $factory->create();
    }

    public function testCreateThrowsWhenOnlyS3SecretProvided(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['storage.type',             's3'],
                ['storage.s3.bucket',        'pmf-bucket'],
                ['storage.s3.prefix',        null],
                ['storage.s3.publicBaseUrl', null],
                ['storage.s3.region',        null],
                ['storage.s3.endpoint',      null],
                ['storage.s3.key',           null],
                ['storage.s3.secret',        'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY'],
                ['storage.s3.usePathStyle',  null],
            ]);

        $factory = new StorageFactory($configuration, $this->createTenantContext(11));

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Both storage.s3.key and storage.s3.secret must be provided together.');
        $factory->create();
    }

    public function testCreateThrowsWhenRequiredS3BucketIsMissing(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['storage.type',             's3'],
                ['storage.s3.bucket',        '   '],
                ['storage.s3.prefix',        null],
                ['storage.s3.publicBaseUrl', null],
                ['storage.s3.region',        null],
                ['storage.s3.endpoint',      null],
                ['storage.s3.key',           null],
                ['storage.s3.secret',        null],
                ['storage.s3.usePathStyle',  null],
            ]);

        $factory = new StorageFactory($configuration, $this->createTenantContext(11));

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Missing required storage configuration key: storage.s3.bucket');
        $factory->create();
    }

    public function testCreateThrowsWhenFilesystemRootPointsToRegularFile(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'phpmyfaq-storage-file-');
        $this->assertNotFalse($tmpFile);

        try {
            $configuration = $this->createStub(Configuration::class);
            $configuration
                ->method('get')
                ->willReturnMap([
                    ['storage.type',                     'filesystem'],
                    ['storage.filesystem.root',          $tmpFile],
                    ['storage.filesystem.publicBaseUrl', null],
                ]);

            $factory = new StorageFactory($configuration, $this->createTenantContext(10));

            $this->expectException(StorageException::class);
            $this->expectExceptionMessage('Storage root directory could not be created');
            $factory->create();
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testCreatePrefixesFilesystemPathsWithTenantPath(): void
    {
        $tmpDir = sys_get_temp_dir() . '/phpmyfaq-factory-prefix-' . uniqid('', true);

        try {
            $configuration = $this->createStub(Configuration::class);
            $configuration
                ->method('get')
                ->willReturnMap([
                    ['storage.type',                     'filesystem'],
                    ['storage.filesystem.root',          $tmpDir],
                    ['storage.filesystem.publicBaseUrl', null],
                ]);

            $factory = new StorageFactory($configuration, $this->createTenantContext(42));
            $storage = $factory->create();
            $this->assertTrue($storage->put('my/file.txt', 'content'));

            $this->assertFileExists($tmpDir . '/42/attachments/my/file.txt');
        } finally {
            $this->removeDirectory($tmpDir);
        }
    }

    public function testCreateReturnsS3StorageWithEndpointCredentialsAndPathStyle(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['storage.type',             's3'],
                ['storage.s3.bucket',        'pmf-bucket'],
                ['storage.s3.prefix',        'uploads'],
                ['storage.s3.publicBaseUrl', 'https://cdn.example.com'],
                ['storage.s3.region',        'eu-central-1'],
                ['storage.s3.endpoint',      'https://minio.example.com:9000'],
                ['storage.s3.key',           'AKIAIOSFODNN7EXAMPLE'],
                ['storage.s3.secret',        'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY'],
                ['storage.s3.usePathStyle',  'true'],
            ]);

        $factory = new StorageFactory($configuration, $this->createTenantContext(13));
        $storage = $factory->create();

        $this->assertInstanceOf(TenantScopedStorage::class, $storage);
        $this->assertSame('https://cdn.example.com/uploads/13/attachments/my/file.txt', $storage->url('my/file.txt'));
    }

    public function testCreateThrowsWhenFilesystemRootExistsButIsNotWritable(): void
    {
        $tmpDir = sys_get_temp_dir() . '/phpmyfaq-factory-readonly-' . uniqid('', true);
        $this->assertTrue(mkdir($tmpDir, 0o555));

        try {
            if (is_writable($tmpDir)) {
                $this->markTestSkipped('The current user can write to read-only directories.');
            }

            $configuration = $this->createStub(Configuration::class);
            $configuration
                ->method('get')
                ->willReturnMap([
                    ['storage.type',                     'filesystem'],
                    ['storage.filesystem.root',          $tmpDir],
                    ['storage.filesystem.publicBaseUrl', null],
                ]);

            $factory = new StorageFactory($configuration, $this->createTenantContext(10));

            $this->expectException(StorageException::class);
            $this->expectExceptionMessage('Storage root directory is not writable: ' . $tmpDir);
            $factory->create();
        } finally {
            chmod($tmpDir, 0o755);
            rmdir($tmpDir);
        }
    }

    /**
     * PMF_ATTACHMENTS_DIR is only defined by the bootstrap of a real installation, so it is
     * defined here in an isolated process.
     */
    #[RunInSeparateProcess]
    public function testCreateFallsBackToTheAttachmentsDirectoryConstant(): void
    {
        $tmpDir = sys_get_temp_dir() . '/phpmyfaq-factory-attachments-' . uniqid('', true);
        if (!defined('PMF_ATTACHMENTS_DIR')) {
            define('PMF_ATTACHMENTS_DIR', $tmpDir);
        }

        try {
            $configuration = $this->createStub(Configuration::class);
            $configuration
                ->method('get')
                ->willReturnMap([
                    ['storage.type',                     'filesystem'],
                    ['storage.filesystem.root',          ''],
                    ['storage.filesystem.publicBaseUrl', null],
                ]);

            $factory = new StorageFactory($configuration, $this->createTenantContext(42));
            $storage = $factory->create();
            $this->assertTrue($storage->put('my/file.txt', 'content'));

            $this->assertFileExists(PMF_ATTACHMENTS_DIR . '/42/attachments/my/file.txt');
        } finally {
            $this->removeDirectory(PMF_ATTACHMENTS_DIR);
        }
    }

    public function testBackupsUseTheAttachmentBackendWithTheirOwnFolderByDefault(): void
    {
        $root = $this->temporaryDirectory();
        $factory = new StorageFactory($this->configurationWith([
            'storage.type' => 'filesystem',
            'storage.filesystem.root' => $root,
        ]));

        $factory->createForBackups()->put('set/manifest.json', '{}');

        $this->assertFileExists($root . '/0/backups/set/manifest.json');
        $this->assertSame(0o600, fileperms($root . '/0/backups/set/manifest.json') & 0o777);
    }

    public function testBackupsCanUseASeparateFilesystemRoot(): void
    {
        $attachments = $this->temporaryDirectory();
        $backups = $this->temporaryDirectory();
        $factory = new StorageFactory($this->configurationWith([
            'storage.type' => 'filesystem',
            'storage.filesystem.root' => $attachments,
            'storage.backup.type' => 'filesystem',
            'storage.backup.filesystem.root' => $backups,
        ]));

        $factory->createForBackups()->put('set/manifest.json', '{}');

        $this->assertFileExists($backups . '/0/backups/set/manifest.json');
        $this->assertDirectoryDoesNotExist($attachments . '/0/backups');
    }

    public function testBackupsCanUseTheirOwnS3BucketAndPrefix(): void
    {
        $factory = new StorageFactory($this->configurationWith([
            'storage.type' => 'filesystem',
            'storage.backup.type' => 's3',
            'storage.backup.s3.bucket' => 'pmf-backups',
            'storage.backup.s3.prefix' => 'nightly',
            'storage.s3.bucket' => 'pmf-attachments',
            'storage.s3.region' => 'eu-central-1',
            'storage.s3.key' => 'AKIAIOSFODNN7EXAMPLE',
            'storage.s3.secret' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
        ]));

        $storage = $factory->createForBackups();

        $this->assertInstanceOf(TenantScopedStorage::class, $storage);
        // The SDK builds the URL offline: it shows the bucket, the prefix and the backups folder.
        $this->assertSame(
            'https://pmf-backups.s3.eu-central-1.amazonaws.com/nightly/0/backups/set/manifest.json',
            $storage->url('set/manifest.json'),
        );
    }

    public function testASeparateFilesystemBackupLocationNeedsARoot(): void
    {
        $factory = new StorageFactory($this->configurationWith(['storage.backup.type' => 'filesystem']));

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('storage.backup.filesystem.root');
        $factory->createForBackups();
    }

    public function testAnUnknownBackupStorageTypeIsRejected(): void
    {
        $factory = new StorageFactory($this->configurationWith(['storage.backup.type' => 'ftp']));

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Unsupported backup storage type: ftp');
        $factory->createForBackups();
    }

    /**
     * @param array<string, string> $values
     */
    private function configurationWith(array $values): Configuration
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturnCallback(static fn(string $key): ?string => $values[$key] ?? null);

        return $configuration;
    }

    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/pmf-factory-' . bin2hex(random_bytes(4));
        $this->tempDirectories[] = $directory;

        return $directory;
    }

    private function createTenantContext(int $tenantId): TenantContext
    {
        return new TenantContext(
            tenantId: $tenantId,
            hostname: 'tenant.example.com',
            tablePrefix: '',
            configDir: '/tmp',
            plan: 'free',
            quotas: new TenantQuotas(),
        );
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $entries = scandir($directory);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . '/' . $entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
                continue;
            }

            unlink($path);
        }

        rmdir($directory);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function attachmentBuckets(): iterable
    {
        yield 'served publicly' => [['storage.s3.publicBaseUrl' => 'https://cdn.example.com']];
        yield 'without a public URL' => [[]];
    }

    /**
     * @param array<string, string> $bucketSettings
     */
    #[DataProvider('attachmentBuckets')]
    public function testBackupsAreNotWrittenToTheAttachmentBucketByDefault(array $bucketSettings): void
    {
        $s3 = $bucketSettings + [
            'storage.type' => 's3',
            'storage.s3.bucket' => 'pmf-attachments',
            'storage.s3.key' => 'AKIAIOSFODNN7EXAMPLE',
            'storage.s3.secret' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
        ];

        // A backup bucket of its own is the way out.
        $separate = new StorageFactory($this->configurationWith($s3 + [
            'storage.backup.type' => 's3',
            'storage.backup.s3.bucket' => 'pmf-backups',
        ]));
        $this->assertInstanceOf(TenantScopedStorage::class, $separate->createForBackups());

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('storage.backup.s3.bucket');
        new StorageFactory($this->configurationWith($s3))->createForBackups();
    }

    public function testAPubliclyServedAttachmentBucketCannotBeNamedAsTheBackupBucket(): void
    {
        $factory = new StorageFactory($this->configurationWith([
            'storage.type' => 's3',
            'storage.s3.bucket' => 'pmf-attachments',
            'storage.s3.publicBaseUrl' => 'https://cdn.example.com',
            'storage.s3.key' => 'AKIAIOSFODNN7EXAMPLE',
            'storage.s3.secret' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            'storage.backup.type' => 's3',
            'storage.backup.s3.bucket' => 'pmf-attachments',
        ]));

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('storage.s3.publicBaseUrl serves it publicly');
        $factory->createForBackups();
    }
}
