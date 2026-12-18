<?php

declare(strict_types=1);

namespace phpMyFAQ\Attachment\Filesystem\File;

use phpMyFAQ\Attachment\LegacyEncryptedFileTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[CoversClass(EncryptedFile::class)]
#[UsesClass(VanillaFile::class)]
final class EncryptedFileTest extends TestCase
{
    use LegacyEncryptedFileTrait;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/pmf-encrypted-file-test-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }

        rmdir($dir);
    }

    public function testConstructorInitializesAes(): void
    {
        $path = $this->tempDir . '/test-encrypted.bin';
        file_put_contents($path, '');

        $file = new EncryptedFile($path, 'wb', str_repeat('k', 16));

        $ref = new ReflectionClass($file);
        $aesProp = $ref->getProperty('aes');
        $aes = $aesProp->getValue($file);

        self::assertNotNull($aes);
    }

    public function testPutChunkWritesEncryptedData(): void
    {
        $key = str_repeat('k', 16);
        $path = $this->tempDir . '/write.bin';
        file_put_contents($path, '');

        $file = new EncryptedFile($path, 'wb', $key);
        $result = $file->putChunk('hello');
        unset($file);

        self::assertIsInt($result);
        self::assertGreaterThan(0, $result);

        $raw = file_get_contents($path);
        self::assertNotSame('hello', $raw);
        self::assertNotEmpty($raw);
    }

    public function testPutChunkAndGetChunkRoundtrip(): void
    {
        $key = str_repeat('k', 16);
        $path = $this->tempDir . '/roundtrip.bin';
        file_put_contents($path, '');

        $writeFile = new EncryptedFile($path, 'wb', $key);
        $writeFile->putChunk('hello encrypted world');
        unset($writeFile);

        $readFile = new EncryptedFile($path, 'rb', $key);
        $decrypted = $readFile->getChunk();

        self::assertSame('hello encrypted world', $decrypted);
    }

    public function testMultipleChunksEncryptDecrypt(): void
    {
        $key = str_repeat('m', 16);
        $path = $this->tempDir . '/multi.bin';
        file_put_contents($path, '');

        $writeFile = new EncryptedFile($path, 'wb', $key);
        $writeFile->putChunk('chunk one');
        $writeFile->putChunk('chunk two');
        unset($writeFile);

        $readFile = new EncryptedFile($path, 'rb', $key);

        self::assertSame('chunk one', $readFile->getChunk());
        self::assertSame('chunk two', $readFile->getChunk());
    }

    public function testCopyToDecryptsToTarget(): void
    {
        $key = str_repeat('c', 16);
        $encPath = $this->tempDir . '/enc-src.bin';
        $decPath = $this->tempDir . '/dec-target.bin';
        file_put_contents($encPath, '');
        file_put_contents($decPath, '');

        $writeFile = new EncryptedFile($encPath, 'wb', $key);
        $writeFile->putChunk('secret data');
        unset($writeFile);

        $readFile = new EncryptedFile($encPath, 'rb', $key);

        $result = $readFile->copyTo($decPath);

        self::assertTrue($result);
        self::assertSame('secret data', file_get_contents($decPath));
    }

    public function testCopyToRejectsAnObjectThatIsNotAFile(): void
    {
        $encPath = $this->tempDir . '/enc-src.bin';
        file_put_contents($encPath, '');

        $file = new EncryptedFile($encPath, 'rb', str_repeat('c', 16));

        $this->expectException(FileException::class);
        $this->expectExceptionMessage('copyTo() expects a file path or an AbstractFile instance.');

        $file->copyTo(new \stdClass());
    }

    public function testGetChunkReturnsEmptyStringAtEof(): void
    {
        $key = str_repeat('e', 16);
        $path = $this->tempDir . '/empty-read.bin';
        file_put_contents($path, '');

        $file = new EncryptedFile($path, 'rb', $key);

        self::assertSame('', $file->getChunk());
    }

    public function testEncryptionFromVanillaSourceAsInSave(): void
    {
        // Mirrors File::save(): a VanillaFile source is moved into an
        // EncryptedFile target via copyTo()/putChunk().
        $key = str_repeat('f', 16);
        $sourcePath = $this->tempDir . '/upload.tmp';
        $targetPath = $this->tempDir . '/stored.bin';
        $plaintext = str_repeat('phpMyFAQ attachment content. ', 40);

        file_put_contents($sourcePath, $plaintext);

        $source = new VanillaFile($sourcePath, 'rb');
        $target = new EncryptedFile($targetPath, 'wb', $key);

        self::assertTrue($source->copyTo($target));
        unset($source, $target);

        self::assertStringNotContainsString('phpMyFAQ', (string) file_get_contents($targetPath));

        $reader = new EncryptedFile($targetPath, 'rb', $key);
        $decrypted = '';
        while (!$reader->eof()) {
            $decrypted .= $reader->getChunk();
        }

        self::assertSame($plaintext, $decrypted);
    }

    /**
     * Stores one attachment the way File::save() does and returns the raw stored bytes.
     */
    private function storeEncrypted(string $name, string $key, string $plaintext): string
    {
        $path = $this->tempDir . '/' . $name;

        $file = new EncryptedFile($path, 'wb', $key);
        foreach (str_split($plaintext, 512) as $chunk) {
            $file->putChunk($chunk);
        }

        unset($file);

        return (string) file_get_contents($path);
    }

    private function readDecrypted(string $name, string $key): string
    {
        $reader = new EncryptedFile($this->tempDir . '/' . $name, 'rb', $key);
        $decrypted = '';
        while (!$reader->eof()) {
            $decrypted .= $reader->getChunk();
        }

        return $decrypted;
    }

    public function testTheSameContentStoredTwiceUnderOneKeyYieldsDifferentCiphertext(): void
    {
        $key = str_repeat('K', 32);
        $plaintext = str_repeat('A', 512);

        $first = $this->storeEncrypted('first.bin', $key, $plaintext);
        $second = $this->storeEncrypted('second.bin', $key, $plaintext);

        self::assertNotSame($first, $second);
        self::assertSame($plaintext, $this->readDecrypted('first.bin', $key));
        self::assertSame($plaintext, $this->readDecrypted('second.bin', $key));
    }

    public function testIdenticalChunksOfOneFileYieldDifferentCiphertextRecords(): void
    {
        $key = str_repeat('K', 32);
        $delimiter = (string) new ReflectionClass(EncryptedFile::class)->getConstant('CHUNK_DELIMITER');

        $stored = $this->storeEncrypted('repeated.bin', $key, str_repeat('A', 1024));
        $records = array_values(array_filter(explode($delimiter, $stored), static fn(string $r): bool => $r !== ''));

        self::assertCount(2, $records);
        self::assertNotSame(substr($records[0], -528), substr($records[1], -528));
        self::assertSame(str_repeat('A', 1024), $this->readDecrypted('repeated.bin', $key));
    }

    public function testAFileStoredWithTheFormerKeyDerivedIvIsStillDecrypted(): void
    {
        $key = str_repeat('L', 32);
        $legacy = self::encryptWithKeyDerivedIv($key, str_repeat('A', 512) . 'tail');
        file_put_contents($this->tempDir . '/legacy.bin', $legacy);

        self::assertSame(str_repeat('A', 512) . 'tail', $this->readDecrypted('legacy.bin', $key));
    }

    public function testChunksAppendedToAStoredFileAreDecryptedWithTheRest(): void
    {
        $key = str_repeat('P', 16);
        $this->storeEncrypted('appended.bin', $key, 'first part, ');

        $file = new EncryptedFile($this->tempDir . '/appended.bin', 'ab', $key);
        $file->putChunk('second part');
        unset($file);

        self::assertSame('first part, second part', $this->readDecrypted('appended.bin', $key));
    }

    public function testOnlyAFileWrittenWithTheFormerKeyDerivedIvIsReportedAsSuch(): void
    {
        $key = str_repeat('L', 32);
        file_put_contents($this->tempDir . '/legacy.bin', self::encryptWithKeyDerivedIv($key, 'content'));
        file_put_contents($this->tempDir . '/empty.bin', '');
        $this->storeEncrypted('current.bin', $key, 'content');

        self::assertTrue(EncryptedFile::isStoredWithKeyDerivedIv($this->tempDir . '/legacy.bin'));
        self::assertFalse(EncryptedFile::isStoredWithKeyDerivedIv($this->tempDir . '/current.bin'));
        self::assertFalse(EncryptedFile::isStoredWithKeyDerivedIv($this->tempDir . '/empty.bin'));
    }
}
