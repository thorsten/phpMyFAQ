<?php

namespace phpMyFAQ\Category;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Instance\ImageDirectory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Class ImageTest
 */
#[AllowMockObjectsWithoutExpectations]
class ImageTest extends TestCase
{
    private Image $image;
    private Configuration $configurationMock;

    protected function setUp(): void
    {
        $this->configurationMock = $this->createMock(Configuration::class);
        $this->image = new Image($this->configurationMock);
    }

    protected function tearDown(): void
    {
        // Clean up any test files that might have been created
        $testDir = PMF_CONTENT_DIR . '/user/images/';
        if (is_dir($testDir)) {
            $files = glob($testDir . 'category-test-*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    public function testConstructor(): void
    {
        $this->assertInstanceOf(Image::class, $this->image);
    }

    public function testSetUploadedFileWithValidFile(): void
    {
        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->expects($this->once())->method('isValid')->willReturn(true);

        $result = $this->image->setUploadedFile($uploadedFileMock);

        $this->assertInstanceOf(Image::class, $result);
        $this->assertSame($this->image, $result);
    }

    public function testSetUploadedFileWithInvalidFile(): void
    {
        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->expects($this->once())->method('isValid')->willReturn(false);

        $result = $this->image->setUploadedFile($uploadedFileMock);

        $this->assertInstanceOf(Image::class, $result);
    }

    public function testSetFileName(): void
    {
        $fileName = 'test-image.jpg';
        $result = $this->image->setFileName($fileName);

        $this->assertInstanceOf(Image::class, $result);
        $this->assertSame($this->image, $result);
    }

    public function testGetFileNameWithUploadJpeg(): void
    {
        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->expects($this->once())->method('isValid')->willReturn(true);
        $uploadedFileMock->expects($this->once())->method('getMimeType')->willReturn('image/jpeg');

        $this->image->setUploadedFile($uploadedFileMock);
        $fileName = $this->image->getFileName(123, 'test-category');

        $this->assertEquals('category-123-test-category.jpg', $fileName);
    }

    public function testGetFileNameWithUploadPng(): void
    {
        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->expects($this->once())->method('isValid')->willReturn(true);
        $uploadedFileMock->expects($this->once())->method('getMimeType')->willReturn('image/png');

        $this->image->setUploadedFile($uploadedFileMock);
        $fileName = $this->image->getFileName(123, 'test-category');

        $this->assertEquals('category-123-test-category.png', $fileName);
    }

    public function testGetFileNameWithUploadGif(): void
    {
        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->expects($this->once())->method('isValid')->willReturn(true);
        $uploadedFileMock->expects($this->once())->method('getMimeType')->willReturn('image/gif');

        $this->image->setUploadedFile($uploadedFileMock);
        $fileName = $this->image->getFileName(123, 'test-category');

        $this->assertEquals('category-123-test-category.gif', $fileName);
    }

    public function testGetFileNameWithUploadWebp(): void
    {
        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->expects($this->once())->method('isValid')->willReturn(true);
        $uploadedFileMock->expects($this->once())->method('getMimeType')->willReturn('image/webp');

        $this->image->setUploadedFile($uploadedFileMock);
        $fileName = $this->image->getFileName(123, 'test-category');

        $this->assertEquals('category-123-test-category.webp', $fileName);
    }

    public function testGetFileNameWithUploadUnknownMimeType(): void
    {
        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->expects($this->once())->method('isValid')->willReturn(true);
        $uploadedFileMock->expects($this->once())->method('getMimeType')->willReturn('unknown/mime');

        $this->image->setUploadedFile($uploadedFileMock);
        $fileName = $this->image->getFileName(123, 'test-category');

        $this->assertEquals('category-123-test-category.png', $fileName);
    }

    public function testGetFileNameWithoutUpload(): void
    {
        $fileName = $this->image->getFileName(123, 'test-category');
        $this->assertEquals('', $fileName);
    }

    public function testUploadValidImage(): void
    {
        // Create a temporary test file
        $tempFile = tempnam(sys_get_temp_dir(), 'test_image');
        file_put_contents($tempFile, 'fake image content');

        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->expects($this->atLeastOnce())->method('isValid')->willReturn(true);
        $uploadedFileMock->expects($this->atLeastOnce())->method('getSize')->willReturn(1024); // 1 KB
        $uploadedFileMock->expects($this->once())->method('getClientMimeType')->willReturn('image/jpeg');
        $uploadedFileMock->expects($this->once())->method('move')->willReturnSelf(); // Return UploadedFile instance instead of bool

        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('records.maxAttachmentSize')
            ->willReturn(2048); // 2KB limit

        $this->image->setUploadedFile($uploadedFileMock);
        $this->image->setFileName('test-image.jpg');

        $result = $this->image->upload();

        $this->assertTrue($result);

        // Clean up
        if (file_exists($tempFile)) {
            unlink($tempFile);
        }
    }

    public function testUploadClearsConsumedFileFromGlobals(): void
    {
        // Simulate a PHP file upload whose temp file no longer exists after move()
        $_FILES['image'] = [
            'name' => 'icon.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '/tmp/phpDoesNotExist',
            'error' => UPLOAD_ERR_OK,
            'size' => 1024,
        ];

        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->expects($this->atLeastOnce())->method('isValid')->willReturn(true);
        $uploadedFileMock->expects($this->atLeastOnce())->method('getSize')->willReturn(1024);
        $uploadedFileMock->expects($this->once())->method('getClientMimeType')->willReturn('image/jpeg');
        $uploadedFileMock->expects($this->once())->method('move')->willReturnSelf();

        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('records.maxAttachmentSize')
            ->willReturn(2048);

        $this->image->setUploadedFile($uploadedFileMock);
        $this->image->setFileName('category-test-globals.jpg');

        $this->assertTrue($this->image->upload());

        // Subsequent Request::createFromGlobals() must not rebuild a dead UploadedFile
        $this->assertArrayNotHasKey('image', $_FILES);
    }

    public function testUploadThrowsWhenUploadDirectoryCannotBeCreated(): void
    {
        $userDirectory = PMF_CONTENT_DIR . '/user';
        $uploadDirectory = $userDirectory . '/images';
        $parkedDirectory = $userDirectory . '/images-parked-' . uniqid();
        if (!is_dir($userDirectory)) {
            mkdir($userDirectory, 0o755, true);
        }

        $hadUploadDirectory = is_dir($uploadDirectory);
        if ($hadUploadDirectory) {
            rename($uploadDirectory, $parkedDirectory);
        }

        // A read-only parent makes mkdir() fail for the upload directory.
        chmod($userDirectory, 0o555);

        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->method('isValid')->willReturn(true);
        $uploadedFileMock->method('getSize')->willReturn(1024);
        $uploadedFileMock->method('getClientMimeType')->willReturn('image/jpeg');
        $uploadedFileMock->expects($this->never())->method('move');

        $this->configurationMock->method('get')->willReturn(2048);

        $this->image->setUploadedFile($uploadedFileMock);
        $this->image->setFileName('category-test-no-directory.jpg');

        try {
            $this->image->upload();
            $this->fail('upload() must fail when the upload directory cannot be created');
        } catch (Exception $exception) {
            $this->assertStringContainsString(
                'Upload directory does not exist and could not be created',
                $exception->getMessage(),
            );
        } finally {
            chmod($userDirectory, 0o755);
            if ($hadUploadDirectory) {
                rename($parkedDirectory, $uploadDirectory);
            }
        }
    }

    public function testUploadWithInvalidFile(): void
    {
        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->expects($this->atLeastOnce())->method('isValid')->willReturn(false);

        $this->image->setUploadedFile($uploadedFileMock);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Uploaded image is too big');

        $this->image->upload();
    }

    public function testUploadWithFileTooLarge(): void
    {
        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->expects($this->atLeastOnce())->method('isValid')->willReturn(true);
        $uploadedFileMock->expects($this->once())->method('getSize')->willReturn(3072); // 3KB

        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('records.maxAttachmentSize')
            ->willReturn(2048); // 2KB limit

        $this->image->setUploadedFile($uploadedFileMock);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Uploaded image is too big');

        $this->image->upload();
    }

    public function testUploadWithUndetectableSize(): void
    {
        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->expects($this->atLeastOnce())->method('isValid')->willReturn(true);
        $uploadedFileMock->expects($this->atLeastOnce())->method('getSize')->willReturn(false);

        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('records.maxAttachmentSize')
            ->willReturn(2048);

        $this->image->setUploadedFile($uploadedFileMock);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Cannot detect image size');

        $this->image->upload();
    }

    public function testUploadWithInvalidMimeType(): void
    {
        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->expects($this->atLeastOnce())->method('isValid')->willReturn(true);
        $uploadedFileMock->expects($this->atLeastOnce())->method('getSize')->willReturn(1024);
        $uploadedFileMock->expects($this->once())->method('getClientMimeType')->willReturn('text/plain');

        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('records.maxAttachmentSize')
            ->willReturn(2048);

        $this->image->setUploadedFile($uploadedFileMock);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Image MIME type validation failed.');

        $this->image->upload();
    }

    public function testDeleteExistingFile(): void
    {
        // Create a test file
        $testDir = PMF_CONTENT_DIR . '/user/images/';
        if (!is_dir($testDir)) {
            mkdir($testDir, 0755, true);
        }

        $testFile = $testDir . 'category-test-delete.jpg';
        file_put_contents($testFile, 'test content');

        $this->image->setFileName('category-test-delete.jpg');
        $result = $this->image->delete();

        $this->assertTrue($result);
        $this->assertFalse(file_exists($testFile));
    }

    public function testUploadOfAClientInstanceGoesIntoItsOwnDirectory(): void
    {
        $client = $this->clientImageDirectory();

        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->method('isValid')->willReturn(true);
        $uploadedFileMock->method('getSize')->willReturn(1024);
        $uploadedFileMock->method('getClientMimeType')->willReturn('image/png');
        $uploadedFileMock
            ->expects($this->once())
            ->method('move')
            ->with($client->path, 'category-1-en.png')
            ->willReturnSelf();

        $this->configurationMock->method('get')->willReturn(2048);

        $image = new Image($this->configurationMock, $client);
        $image->setUploadedFile($uploadedFileMock);
        $image->setFileName('category-1-en.png');

        try {
            $this->assertTrue($image->upload());
            $this->assertDirectoryExists($client->path);
        } finally {
            $this->removeClientImageDirectory($client);
        }
    }

    /**
     * Category ids restart at 1 in every instance and all instances share one content
     * directory: a client instance must not be able to delete the files of the master.
     */
    public function testDeleteOfAClientInstanceLeavesTheFilesOfTheSharedDirectoryAlone(): void
    {
        $client = $this->clientImageDirectory();
        mkdir($client->path, 0o755, recursive: true);

        $masterFile = $client->rootPath . '/category-test-master.png';
        $clientFile = $client->path . '/category-test-master.png';
        file_put_contents($masterFile, 'master');
        file_put_contents($clientFile, 'client');

        $image = new Image($this->configurationMock, $client);
        $image->setFileName('category-test-master.png');

        try {
            $this->assertTrue($image->delete());
            $this->assertFileDoesNotExist($clientFile);
            $this->assertFileExists($masterFile);

            // Nothing is left in the directory of the client: the file of the master stays.
            $this->assertTrue($image->delete());
            $this->assertFileExists($masterFile);
        } finally {
            unlink($masterFile);
            $this->removeClientImageDirectory($client);
        }
    }

    private function clientImageDirectory(): ImageDirectory
    {
        return new ImageDirectory(PMF_CONTENT_DIR, '/srv/www/phpmyfaq/multisite/category-test-' . uniqid() . '.faq.test');
    }

    private function removeClientImageDirectory(ImageDirectory $client): void
    {
        if (is_dir($client->path)) {
            rmdir($client->path);
        }

        // Other tests may use the directory of the clients at the same time: only remove it when empty.
        $clientsDirectory = dirname($client->path);
        if (is_dir($clientsDirectory) && count((array) scandir($clientsDirectory)) === 2) {
            @rmdir($clientsDirectory);
        }
    }

    public function testDeleteNonExistingFile(): void
    {
        $this->image->setFileName('non-existing-file.jpg');
        $result = $this->image->delete();

        $this->assertTrue($result);
    }

    public function testDeleteWithEmptyFileNameReturnsTrue(): void
    {
        $this->image->setFileName('');

        $this->assertTrue($this->image->delete());
    }

    public function testDeleteRejectsPathTraversal(): void
    {
        // Create a file outside the upload directory that a traversal payload
        // would target, then ensure delete() refuses to remove it.
        $targetFile = PMF_CONTENT_DIR . '/category-traversal-target.txt';
        file_put_contents($targetFile, 'do not delete');

        $this->image->setFileName('../category-traversal-target.txt');
        $result = $this->image->delete();

        $this->assertFalse($result);
        $this->assertTrue(file_exists($targetFile));

        unlink($targetFile);
    }

    public function testDeleteRejectsNestedPathTraversal(): void
    {
        $this->image->setFileName('../../core/config/database.php');

        $this->assertFalse($this->image->delete());
    }

    public function testDeleteRejectsFileNameWithDirectorySeparator(): void
    {
        $this->image->setFileName('subdir/category-test.jpg');

        $this->assertFalse($this->image->delete());
    }

    public function testClientInstanceUploadsIntoItsOwnDirectory(): void
    {
        $contentDir = $this->createContentDirectory();

        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->method('isValid')->willReturn(true);
        $uploadedFileMock->method('getSize')->willReturn(1024);
        $uploadedFileMock->method('getClientMimeType')->willReturn('image/png');
        $uploadedFileMock
            ->expects($this->once())
            ->method('move')
            ->with($contentDir . '/user/images/multisite/a.faq.test', 'category-1-en.png')
            ->willReturnSelf();

        $this->configurationMock->method('get')->willReturn(2048);

        $image = new Image($this->configurationMock, new ImageDirectory($contentDir, '/srv/multisite/a.faq.test'));
        $image->setUploadedFile($uploadedFileMock);
        $image->setFileName('category-1-en.png');

        try {
            $this->assertTrue($image->upload());
            $this->assertDirectoryExists($contentDir . '/user/images/multisite/a.faq.test');
        } finally {
            $this->removeDirectory($contentDir);
        }
    }

    /**
     * Category ids restart at 1 in every instance, and all instances share one content
     * directory: a client must not reach the master's file of the same name.
     */
    public function testClientInstanceDoesNotDeleteAFileOfTheSharedDirectory(): void
    {
        $contentDir = $this->createContentDirectory();
        $masterFile = $contentDir . '/user/images/category-1-en.png';
        file_put_contents($masterFile, 'master');

        $image = new Image($this->configurationMock, new ImageDirectory($contentDir, '/srv/multisite/a.faq.test'));
        $image->setFileName('category-1-en.png');

        try {
            $this->assertTrue($image->delete());
            $this->assertFileExists($masterFile);
        } finally {
            $this->removeDirectory($contentDir);
        }
    }

    public function testClientInstanceDeletesItsOwnImage(): void
    {
        $contentDir = $this->createContentDirectory();
        $clientDirectory = $contentDir . '/user/images/multisite/a.faq.test';
        mkdir($clientDirectory, 0o755, true);
        file_put_contents($clientDirectory . '/category-1-en.png', 'client');

        $image = new Image($this->configurationMock, new ImageDirectory($contentDir, '/srv/multisite/a.faq.test'));
        $image->setFileName('category-1-en.png');

        try {
            $this->assertTrue($image->delete());
            $this->assertFileDoesNotExist($clientDirectory . '/category-1-en.png');
        } finally {
            $this->removeDirectory($contentDir);
        }
    }

    private function createContentDirectory(): string
    {
        $contentDir = sys_get_temp_dir() . '/pmf-category-image-' . uniqid();
        mkdir($contentDir . '/user/images', 0o755, true);

        return $contentDir;
    }

    private function removeDirectory(string $directory): void
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($directory);
    }
}
