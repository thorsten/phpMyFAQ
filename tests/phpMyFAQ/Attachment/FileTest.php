<?php

namespace phpMyFAQ\Attachment;

use org\bovigo\vfs\vfsStream;
use org\bovigo\vfs\vfsStreamDirectory;
use phpMyFAQ\Attachment\Filesystem\AbstractFile as FilesystemFile;
use phpMyFAQ\Attachment\Filesystem\File\EncryptedFile;
use phpMyFAQ\Attachment\Filesystem\File\VanillaFile;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Storage\StorageException;
use phpMyFAQ\Storage\StorageInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

/**
 * Class FileTest
 *
 * @package phpMyFAQ\Attachment
 */
#[AllowMockObjectsWithoutExpectations]
class FileTest extends TestCase
{
    private File $file;
    private DatabaseDriver $mockDb;
    private vfsStreamDirectory $vfsRoot;

    protected function setUp(): void
    {
        // Setup virtual file system
        $this->vfsRoot = vfsStream::setup('attachments', 0777);

        // Mock database driver
        $this->mockDb = $this->createStub(DatabaseDriver::class);

        // Create File instance with mocked database
        $this->file = new class($this->mockDb) extends File {
            public function __construct(DatabaseDriver $mockDb, mixed $attachmentId = null)
            {
                $this->databaseDriver = $mockDb;
                if (null !== $attachmentId) {
                    $this->id = $attachmentId;
                    $this->getMeta();
                }
            }

            // Make protected/private methods public for testing
            public function testBuildFilePath(): string
            {
                return $this->buildFilePath();
            }

            public function testMkVirtualHash(): ?string
            {
                return $this->mkVirtualHash();
            }

            public function testLinkedRecords(): bool
            {
                return $this->linkedRecords();
            }

            public function testGetFile(string $mode = FilesystemFile::MODE_READ): EncryptedFile|VanillaFile
            {
                // Use reflection to call a private method
                $reflection = new ReflectionClass($this);
                $method = $reflection->getMethod('getFile');
                return $method->invoke($this, $mode);
            }
        };
    }

    public function testBuildFilePathWithValidHash(): void
    {
        // Set up properties for hash generation
        $reflection = new ReflectionClass($this->file);

        $properties = [
            'encrypted' => false,
            'realHash' => 'abcdefghijklmnopqrstuvwxyz123456',
        ];

        foreach ($properties as $prop => $value) {
            $property = $reflection->getProperty($prop);
            $property->setValue($this->file, $value);
        }

        // Mock PMF_ATTACHMENTS_DIR constant
        if (!defined('PMF_ATTACHMENTS_DIR')) {
            define('PMF_ATTACHMENTS_DIR', '/tmp/attachments');
        }

        $filePath = $this->file->testBuildFilePath();

        // Should create path with 3 subdirectories of 5 characters each
        $expectedPattern =
            \PMF_ATTACHMENTS_DIR
            . DIRECTORY_SEPARATOR
            . 'abcde'
            . DIRECTORY_SEPARATOR
            . 'fghij'
            . DIRECTORY_SEPARATOR
            . 'klmno'
            . DIRECTORY_SEPARATOR
            . 'pqrstuvwxyz123456';

        $this->assertEquals($expectedPattern, $filePath);
    }

    public function testCreateSubDirsSuccessful(): void
    {
        $testPath = vfsStream::url('attachments/test/deep/directory/file.txt');

        $result = $this->file->createSubDirs($testPath);

        $this->assertTrue($result);
        $this->assertTrue($this->vfsRoot->hasChild('test/deep/directory'));
    }

    public function testCreateSubDirsCreatesDirectoriesWithRestrictivePermissions(): void
    {
        $testPath = vfsStream::url('attachments/secure/subdir/file.txt');

        $result = $this->file->createSubDirs($testPath);

        $this->assertTrue($result);
        $created = $this->vfsRoot->getChild('secure/subdir');
        $this->assertNotNull($created);
        $this->assertSame(0o750, $created->getPermissions());
    }

    public function testCreateSubDirsAlreadyExists(): void
    {
        // Create directory structure first
        vfsStream::create([
            'existing' => [
                'directory' => [],
            ],
        ], $this->vfsRoot);

        $testPath = vfsStream::url('attachments/existing/directory/file.txt');

        $result = $this->file->createSubDirs($testPath);

        $this->assertTrue($result);
    }

    public function testSaveWithNonExistentFile(): void
    {
        $nonExistentPath = vfsStream::url('attachments/nonexistent.txt');

        $result = $this->file->save($nonExistentPath);

        $this->assertFalse($result);
    }

    public function testDeleteWithLinkedRecords(): void
    {
        // Setup file properties
        $reflection = new ReflectionClass($this->file);
        $properties = [
            'encrypted' => false,
            'realHash' => 'testhash12345',
            'id' => 1,
        ];

        foreach ($properties as $prop => $value) {
            $property = $reflection->getProperty($prop);
            $property->setValue($this->file, $value);
        }

        // Mock database to return linked records exist
        $this->mockDb->method('fetchArray')->willReturn(['count' => 2]);
        $this->mockDb->method('query')->willReturn(true);

        $result = $this->file->delete();

        $this->assertTrue($result);
    }

    public function testBuildFilePathWithLongHash(): void
    {
        // Test with a very long hash
        $reflection = new ReflectionClass($this->file);
        $properties = [
            'encrypted' => false,
            'realHash' => 'verylonghashstringwithmorethan30charactersinthehashvalue123456789',
        ];

        foreach ($properties as $prop => $value) {
            $property = $reflection->getProperty($prop);
            $property->setValue($this->file, $value);
        }

        // Mock PMF_ATTACHMENTS_DIR constant
        if (!defined('PMF_ATTACHMENTS_DIR')) {
            define('PMF_ATTACHMENTS_DIR', '/tmp/attachments');
        }

        $filePath = $this->file->testBuildFilePath();

        // Should create proper subdirectories even with long hash
        $expectedPattern =
            \PMF_ATTACHMENTS_DIR
            . DIRECTORY_SEPARATOR
            . 'veryl'
            . DIRECTORY_SEPARATOR
            . 'ongha'
            . DIRECTORY_SEPARATOR
            . 'shstr'
            . DIRECTORY_SEPARATOR
            . 'ingwithmorethan30charactersinthehashvalue123456789';

        $this->assertEquals($expectedPattern, $filePath);
    }

    public function testMkVirtualHashMethod(): void
    {
        // Setup file properties
        $reflection = new ReflectionClass($this->file);
        $properties = [
            'encrypted' => false,
            'realHash' => 'test123456789',
        ];

        foreach ($properties as $prop => $value) {
            $property = $reflection->getProperty($prop);
            $property->setValue($this->file, $value);
        }

        $hash = $this->file->testMkVirtualHash();

        $this->assertNotNull($hash);
        $this->assertIsString($hash);
    }

    public function testBuildStoragePath(): void
    {
        $reflection = new ReflectionClass($this->file);
        $properties = [
            'encrypted' => false,
            'realHash' => 'abcdefghijklmnopqrstuvwxyz123456',
        ];

        foreach ($properties as $prop => $value) {
            $property = $reflection->getProperty($prop);
            $property->setValue($this->file, $value);
        }

        $method = $reflection->getMethod('buildStoragePath');
        $storagePath = $method->invoke($this->file);

        $this->assertEquals('abcde/fghij/klmno/pqrstuvwxyz123456', $storagePath);
    }

    public function testIsStorageOkReturnsTrueForCloudStorage(): void
    {
        $mockConfig = $this->createMock(Configuration::class);
        $mockConfig
            ->method('get')
            ->willReturnCallback(static fn(string $key): ?string => match ($key) {
                'storage.type' => 's3',
                default => null,
            });

        $configRef = new ReflectionClass(Configuration::class);
        $configProp = $configRef->getProperty('configuration');
        $previousConfig = $configProp->getValue(null);
        $configProp->setValue(null, $mockConfig);

        try {
            $reflection = new ReflectionClass($this->file);
            $reflection->getProperty('encrypted')->setValue($this->file, false);
            $reflection->getProperty('realHash')->setValue($this->file, 'abcdefghijklmnopqrstuvwxyz123456');

            self::assertTrue($this->file->isStorageOk());
        } finally {
            $configProp->setValue(null, $previousConfig);
        }
    }

    public function testIsStorageOkReturnsFalseWhenDirMissing(): void
    {
        // Only the storage type is configured: the storage root falls back to the attachments directory.
        $mockConfig = $this->createMock(Configuration::class);
        $mockConfig
            ->method('get')
            ->willReturnCallback(static fn(string $key): ?string => match ($key) {
                'storage.type' => 'filesystem',
                default => null,
            });

        $configRef = new ReflectionClass(Configuration::class);
        $configProp = $configRef->getProperty('configuration');
        $previousConfig = $configProp->getValue(null);
        $configProp->setValue(null, $mockConfig);

        try {
            $reflection = new ReflectionClass($this->file);
            $reflection->getProperty('encrypted')->setValue($this->file, false);
            $reflection->getProperty('realHash')->setValue($this->file, 'missing-storage-hash-987654321');

            self::assertFalse($this->file->isStorageOk());
        } finally {
            $configProp->setValue(null, $previousConfig);
        }
    }

    public function testDeleteWithNoLinkedRecordsUnencrypted(): void
    {
        $mockStorage = $this->createMock(StorageInterface::class);
        $mockStorage->method('delete')->willReturn(true);

        $mockConfig = $this->createMock(Configuration::class);
        $mockConfig->method('get')->willReturn('filesystem');

        $configRef = new ReflectionClass(Configuration::class);
        $configProp = $configRef->getProperty('configuration');
        $previousConfig = $configProp->getValue(null);
        $configProp->setValue(null, $mockConfig);

        try {
            $reflection = new ReflectionClass($this->file);
            $reflection->getProperty('encrypted')->setValue($this->file, false);
            $reflection->getProperty('realHash')->setValue($this->file, 'abcdefghijklmnopqrstuvwxyz123456');
            $reflection->getProperty('id')->setValue($this->file, 1);

            $storageProp = new ReflectionClass(File::class)->getProperty('storage');
            $storageProp->setValue($this->file, $mockStorage);

            $this->mockDb->method('fetchArray')->willReturn(['count' => 0]);
            $this->mockDb->method('query')->willReturn(true);

            $result = $this->file->delete();

            self::assertTrue($result);
        } finally {
            $configProp->setValue(null, $previousConfig);
        }
    }

    public function testSaveWithCustomFilename(): void
    {
        $testContent = 'save test content';
        $filePath = vfsStream::url('attachments/upload.txt');
        file_put_contents($filePath, $testContent);

        $reflection = new ReflectionClass($this->file);
        $reflection->getProperty('encrypted')->setValue($this->file, false);

        $mockStorage = $this->createMock(StorageInterface::class);
        $mockStorage->method('put')->willReturn(true);

        $storageProp = new ReflectionClass(File::class)->getProperty('storage');
        $storageProp->setValue($this->file, $mockStorage);

        $this->mockDb->method('query')->willReturn(true);
        $this->mockDb->method('fetchArray')->willReturn(['count' => 0]);

        $result = $this->file->save($filePath, 'custom-name.txt');

        self::assertTrue($result);
        self::assertSame('custom-name.txt', $reflection->getProperty('filename')->getValue($this->file));
    }

    public function testSaveUsesBasenameWhenNoCustomFilename(): void
    {
        $filePath = vfsStream::url('attachments/original.txt');
        file_put_contents($filePath, 'content');

        $reflection = new ReflectionClass($this->file);
        $reflection->getProperty('encrypted')->setValue($this->file, false);

        $mockStorage = $this->createMock(StorageInterface::class);
        $mockStorage->method('put')->willReturn(true);
        $storageProp = new ReflectionClass(File::class)->getProperty('storage');
        $storageProp->setValue($this->file, $mockStorage);

        $this->mockDb->method('query')->willReturn(true);
        $this->mockDb->method('fetchArray')->willReturn(['count' => 0]);

        $result = $this->file->save($filePath);

        self::assertTrue($result);
        self::assertSame('original.txt', $reflection->getProperty('filename')->getValue($this->file));
    }

    public function testGetRetrievesContentFromStorage(): void
    {
        $mockStorage = $this->createMock(StorageInterface::class);
        $mockStorage->method('get')->willReturn('stored content');

        $mockConfig = $this->createMock(Configuration::class);
        $mockConfig->method('get')->willReturn('filesystem');

        $configRef = new ReflectionClass(Configuration::class);
        $configProp = $configRef->getProperty('configuration');
        $previousConfig = $configProp->getValue(null);
        $configProp->setValue(null, $mockConfig);

        try {
            $reflection = new ReflectionClass($this->file);
            $reflection->getProperty('encrypted')->setValue($this->file, false);
            $reflection->getProperty('realHash')->setValue($this->file, 'abcdefghijklmnopqrstuvwxyz123456');

            $storageProp = new ReflectionClass(File::class)->getProperty('storage');
            $storageProp->setValue($this->file, $mockStorage);

            $content = $this->file->get();

            self::assertSame('stored content', $content);
        } finally {
            $configProp->setValue(null, $previousConfig);
        }
    }

    public function testRawOutOutputsUnencryptedStorageContent(): void
    {
        $mockStorage = $this->createMock(StorageInterface::class);
        $mockStorage->method('get')->willReturn('raw attachment content');

        $mockConfig = $this->createMock(Configuration::class);
        $mockConfig->method('get')->willReturn('filesystem');

        $configRef = new ReflectionClass(Configuration::class);
        $configProp = $configRef->getProperty('configuration');
        $previousConfig = $configProp->getValue(null);
        $configProp->setValue(null, $mockConfig);

        try {
            $reflection = new ReflectionClass($this->file);
            $reflection->getProperty('encrypted')->setValue($this->file, false);
            $reflection->getProperty('realHash')->setValue($this->file, 'abcdefghijklmnopqrstuvwxyz123456');

            $storageProp = new ReflectionClass(File::class)->getProperty('storage');
            $storageProp->setValue($this->file, $mockStorage);

            ob_start();
            $this->file->rawOut();
            $output = ob_get_clean();

            self::assertSame('raw attachment content', $output);
        } finally {
            $configProp->setValue(null, $previousConfig);
        }
    }

    public function testGetStorageReturnsInjectedStorageInstance(): void
    {
        $mockStorage = $this->createMock(StorageInterface::class);
        $storageProp = new ReflectionClass(File::class)->getProperty('storage');
        $storageProp->setValue($this->file, $mockStorage);

        $method = new ReflectionMethod(File::class, 'getStorage');
        $storage = $method->invoke($this->file);

        self::assertSame($mockStorage, $storage);
    }

    public function testUsesCloudStorageReturnsFalseForFilesystemConfiguration(): void
    {
        $mockConfig = $this->createMock(Configuration::class);
        $mockConfig->expects($this->once())->method('get')->with('storage.type')->willReturn('filesystem');

        $configRef = new ReflectionClass(Configuration::class);
        $configProp = $configRef->getProperty('configuration');
        $previousConfig = $configProp->getValue(null);
        $configProp->setValue(null, $mockConfig);

        try {
            $method = new ReflectionMethod(File::class, 'usesCloudStorage');
            $result = $method->invoke($this->file);

            self::assertFalse($result);
        } finally {
            $configProp->setValue(null, $previousConfig);
        }
    }

    public function testUsesCloudStorageReturnsTrueForS3Configuration(): void
    {
        $mockConfig = $this->createMock(Configuration::class);
        $mockConfig->expects($this->once())->method('get')->with('storage.type')->willReturn('S3');

        $configRef = new ReflectionClass(Configuration::class);
        $configProp = $configRef->getProperty('configuration');
        $previousConfig = $configProp->getValue(null);
        $configProp->setValue(null, $mockConfig);

        try {
            $method = new ReflectionMethod(File::class, 'usesCloudStorage');
            $result = $method->invoke($this->file);

            self::assertTrue($result);
        } finally {
            $configProp->setValue(null, $previousConfig);
        }
    }

    public function testGetFileReturnsVanillaFileForUnencryptedAttachment(): void
    {
        $reflection = new ReflectionClass($this->file);
        $reflection->getProperty('encrypted')->setValue($this->file, false);
        $reflection->getProperty('realHash')->setValue($this->file, 'abcdefghijklmnopqrstuvwxyz123456');

        $path = $this->file->testBuildFilePath();
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, 'vanilla');

        try {
            $file = $this->file->testGetFile();
        } finally {
            // Plain attachments fall back to this pre-4.2 location; do not leave the file to other tests.
            unlink($path);
        }

        self::assertInstanceOf(VanillaFile::class, $file);
    }

    public function testGetFileReturnsEncryptedFileForEncryptedAttachment(): void
    {
        $reflection = new ReflectionClass($this->file);
        $reflection->getProperty('encrypted')->setValue($this->file, true);
        $reflection->getProperty('id')->setValue($this->file, 1);
        $reflection->getProperty('recordId')->setValue($this->file, 99);
        $reflection->getProperty('realHash')->setValue($this->file, 'abcdefghijklmnopqrstuvwxyz123456');
        $reflection->getProperty('filename')->setValue($this->file, 'encrypted.txt');
        $reflection->getProperty('key')->setValue($this->file, '12345678901234567890123456789012');

        $path = $this->file->testBuildFilePath();
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, 'encrypted');

        $file = $this->file->testGetFile(FilesystemFile::MODE_WRITE);

        self::assertInstanceOf(EncryptedFile::class, $file);
    }

    public function testSaveWithLinkedRecordsSkipsFileWrite(): void
    {
        $filePath = vfsStream::url('attachments/linked.txt');
        file_put_contents($filePath, 'linked content');

        $reflection = new ReflectionClass($this->file);
        $reflection->getProperty('encrypted')->setValue($this->file, false);
        $reflection->getProperty('realHash')->setValue($this->file, 'abcdefghijklmnopqrstuvwxyz123456');

        $this->mockDb->method('query')->willReturn(true);
        $this->mockDb->method('fetchArray')->willReturn(['count' => 2]);

        $result = $this->file->save($filePath);

        self::assertTrue($result);
    }

    public function testSaveRejectsUnsupportedKeyLengthBeforeWritingMeta(): void
    {
        $upload = vfsStream::newFile('upload.txt')->at($this->vfsRoot)->setContent('payload');

        $db = $this->createMock(DatabaseDriver::class);
        $db->expects($this->never())->method('query');
        $db->expects($this->never())->method('nextId');

        $reflection = new ReflectionClass($this->file);
        $reflection->getProperty('databaseDriver')->setValue($this->file, $db);
        $reflection->getProperty('encrypted')->setValue($this->file, true);
        $reflection->getProperty('key')->setValue($this->file, '123456789012345'); // 15 bytes
        $this->file->setRecordId(1);
        $this->file->setRecordLang('en');

        $this->expectException(AttachmentException::class);
        $this->expectExceptionMessage('not 16, 24 or 32 bytes long');

        $this->file->save($upload->url());
    }

    public function testSaveRollsBackMetaWhenStoringThrows(): void
    {
        $upload = vfsStream::newFile('upload.txt')->at($this->vfsRoot)->setContent('payload');

        $queries = [];
        $db = $this->createMock(DatabaseDriver::class);
        $db->method('nextId')->willReturn(42);
        $db->method('escape')->willReturnArgument(0);
        $db->method('query')->willReturnCallback(static function (string $sql) use (&$queries): bool {
            $queries[] = $sql;
            return true;
        });

        $file = new class($db) extends File {
            public function __construct(DatabaseDriver $mockDb)
            {
                $this->databaseDriver = $mockDb;
            }

            protected function storeFile(string $filePath): bool
            {
                throw new RuntimeException('storage failed');
            }
        };
        $file->setRecordId(1);
        $file->setRecordLang('en');
        $file->setKey(null);

        try {
            $file->save($upload->url());
            $this->fail('The storage failure must be re-thrown');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('storage failed', $runtimeException->getMessage());
        }

        $this->assertCount(2, $queries);
        $this->assertStringContainsString('INSERT INTO', $queries[0]);
        $this->assertStringContainsString('DELETE FROM', $queries[1]);
        $this->assertStringContainsString('id = 42', $queries[1]);
    }

    public function testGetFileConvertsUnsupportedKeyLengthIntoAttachmentException(): void
    {
        $reflection = new ReflectionClass($this->file);
        $properties = [
            'encrypted' => true,
            'id' => 7,
            'recordId' => 1,
            'realHash' => 'abcdefghijklmnopqrstuvwxyz123456',
            'filename' => 'test.txt',
            'key' => '123456789012345', // 15 bytes
        ];

        foreach ($properties as $prop => $value) {
            $reflection->getProperty($prop)->setValue($this->file, $value);
        }

        $this->expectException(AttachmentException::class);
        $this->expectExceptionMessage('not 16, 24 or 32 bytes long');

        $this->file->testGetFile();
    }

    public function testSaveDeletesTheAttachmentWhenTheStorageRefusesTheFile(): void
    {
        $filePath = vfsStream::url('attachments/refused.txt');
        file_put_contents($filePath, 'content');

        $reflection = new ReflectionClass($this->file);
        $reflection->getProperty('encrypted')->setValue($this->file, false);

        $mockStorage = $this->createMock(StorageInterface::class);
        $mockStorage->method('put')->willReturn(false);
        $mockStorage->expects($this->once())->method('delete')->willReturn(true);
        new ReflectionClass(File::class)
            ->getProperty('storage')
            ->setValue($this->file, $mockStorage);

        $this->mockDb->method('query')->willReturn(true);
        $this->mockDb->method('fetchArray')->willReturn(['count' => 0]);

        self::assertFalse($this->file->save($filePath));
    }

    public function testSaveConvertsStorageFailuresIntoAttachmentExceptions(): void
    {
        $filePath = vfsStream::url('attachments/failing.txt');
        file_put_contents($filePath, 'content');

        $reflection = new ReflectionClass($this->file);
        $reflection->getProperty('encrypted')->setValue($this->file, false);

        $mockStorage = $this->createMock(StorageInterface::class);
        $mockStorage->method('put')->willThrowException(new StorageException('bucket unavailable'));
        new ReflectionClass(File::class)
            ->getProperty('storage')
            ->setValue($this->file, $mockStorage);

        $this->mockDb->method('query')->willReturn(true);
        $this->mockDb->method('fetchArray')->willReturn(['count' => 0]);

        $this->expectException(AttachmentException::class);
        $this->expectExceptionMessage('bucket unavailable');

        $this->file->save($filePath);
    }

    public function testDeleteConvertsStorageFailuresIntoAttachmentExceptions(): void
    {
        $mockStorage = $this->createMock(StorageInterface::class);
        $mockStorage->method('delete')->willThrowException(new StorageException('delete denied'));

        $reflection = new ReflectionClass($this->file);
        $reflection->getProperty('encrypted')->setValue($this->file, false);
        $reflection->getProperty('realHash')->setValue($this->file, 'abcdefghijklmnopqrstuvwxyz123456');
        $reflection->getProperty('id')->setValue($this->file, 1);
        new ReflectionClass(File::class)
            ->getProperty('storage')
            ->setValue($this->file, $mockStorage);

        $this->mockDb->method('fetchArray')->willReturn(['count' => 0]);
        $this->mockDb->method('query')->willReturn(true);

        $this->expectException(AttachmentException::class);
        $this->expectExceptionMessage('delete denied');

        $this->file->delete();
    }

    public function testGetConvertsStorageFailuresIntoAttachmentExceptions(): void
    {
        $mockStorage = $this->createMock(StorageInterface::class);
        $mockStorage->method('get')->willThrowException(new StorageException('object missing'));

        $reflection = new ReflectionClass($this->file);
        $reflection->getProperty('encrypted')->setValue($this->file, false);
        $reflection->getProperty('realHash')->setValue($this->file, 'abcdefghijklmnopqrstuvwxyz123456');
        new ReflectionClass(File::class)
            ->getProperty('storage')
            ->setValue($this->file, $mockStorage);

        $this->expectException(AttachmentException::class);
        $this->expectExceptionMessage('object missing');

        $this->file->get();
    }

    public function testGetFileRefusesEncryptedAttachmentsWithoutAKey(): void
    {
        $reflection = new ReflectionClass($this->file);
        $reflection->getProperty('encrypted')->setValue($this->file, true);
        $reflection->getProperty('realHash')->setValue($this->file, 'abcdefghijklmnopqrstuvwxyz123456');
        $reflection->getProperty('key')->setValue($this->file, null);

        $this->expectException(AttachmentException::class);
        $this->expectExceptionMessage('Cannot open an encrypted attachment without a key.');

        $this->file->testGetFile();
    }

    public function testIsStorageOkFallsBackToLocalStorageWithoutABootstrappedConfiguration(): void
    {
        $configRef = new ReflectionClass(Configuration::class);
        $configProp = $configRef->getProperty('configuration');
        $previousConfig = $configProp->getValue(null);
        $configProp->setValue(null, null);

        try {
            $reflection = new ReflectionClass($this->file);
            $reflection->getProperty('encrypted')->setValue($this->file, false);
            $reflection->getProperty('realHash')->setValue($this->file, 'missing-storage-hash-123456789');

            self::assertFalse($this->file->isStorageOk());
        } finally {
            $configProp->setValue(null, $previousConfig);
        }
    }

    /**
     * The attachments directory constant is only defined by the application bootstrap; this test
     * needs a fresh process where no earlier test has defined it.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testIsStorageOkReturnsFalseWithoutTheAttachmentsDirectoryConstant(): void
    {
        $this->assertFalse(defined('PMF_ATTACHMENTS_DIR'));

        $reflection = new ReflectionClass($this->file);
        $reflection->getProperty('encrypted')->setValue($this->file, false);
        $reflection->getProperty('realHash')->setValue($this->file, 'abcdefghijklmnopqrstuvwxyz123456');

        $this->assertFalse($this->file->isStorageOk());
    }

    public function testStoreEncryptedFileReturnsFalseWhenTheSubDirectoriesCannotBeCreated(): void
    {
        $file = new class($this->mockDb) extends File {
            public function __construct(DatabaseDriver $mockDb)
            {
                $this->databaseDriver = $mockDb;
            }

            public function createSubDirs(string $filepath): bool
            {
                return false;
            }
        };

        // A plain hash keeps the path deterministic; storeEncryptedFile() itself does not check the flag.
        $reflection = new ReflectionClass($file);
        $reflection->getProperty('encrypted')->setValue($file, false);
        $reflection->getProperty('realHash')->setValue($file, 'abcdefghijklmnopqrstuvwxyz123456');

        $storeEncryptedFile = new ReflectionMethod(File::class, 'storeEncryptedFile');

        $this->assertFalse($storeEncryptedFile->invoke($file, vfsStream::url('attachments/source.bin')));
        $this->assertSame([], $this->vfsRoot->getChildren());
    }

    public function testStorePlainFileReturnsFalseWhenTheSourceFileCannotBeRead(): void
    {
        $storage = $this->createMock(StorageInterface::class);
        $storage->expects($this->never())->method('put');
        new ReflectionClass(File::class)
            ->getProperty('storage')
            ->setValue($this->file, $storage);

        $reflection = new ReflectionClass($this->file);
        $reflection->getProperty('encrypted')->setValue($this->file, false);
        $reflection->getProperty('realHash')->setValue($this->file, 'abcdefghijklmnopqrstuvwxyz123456');

        $storePlainFile = new ReflectionMethod(File::class, 'storePlainFile');

        // Reading a missing file emits a warning; silence it to reach the false return value.
        set_error_handler(static fn(): bool => true);
        try {
            $result = $storePlainFile->invoke($this->file, vfsStream::url('attachments/missing.bin'));
        } finally {
            restore_error_handler();
        }

        $this->assertFalse($result);
    }
}
