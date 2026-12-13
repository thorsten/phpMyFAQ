<?php

namespace phpMyFAQ\Attachment\Filesystem\File;

use org\bovigo\vfs\vfsStream;
use org\bovigo\vfs\vfsStreamDirectory;
use phpMyFAQ\Attachment\Filesystem\AbstractFile;
use PHPUnit\Framework\TestCase;
use phpseclib3\Crypt\AES;

/**
 * Class EncryptedFileTest
 *
 * @package phpMyFAQ\Attachment\Filesystem\File
 */
class EncryptedFileTest extends TestCase
{
    /**
     * A 32 byte (AES-256) test key.
     */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    private vfsStreamDirectory $vfsRoot;

    protected function setUp(): void
    {
        $this->vfsRoot = vfsStream::setup('attachments', 0777);
    }

    public function testConstructorAcceptsFilesystemWriteMode(): void
    {
        // Regression test: the fopen() mode must not be used as the AES cipher
        // mode, which threw a phpseclib3 BadModeException for 'wb'.
        $path = vfsStream::url('attachments/encrypted.bin');
        $encryptedFile = new EncryptedFile($path, AbstractFile::MODE_WRITE, self::KEY);

        $this->assertTrue($encryptedFile->isOk());
        $this->assertEquals(AbstractFile::MODE_WRITE, $encryptedFile->getMode());
    }

    public function testEncryptedRoundTrip(): void
    {
        $path = vfsStream::url('attachments/encrypted.bin');
        $plaintext = 'This is a secret attachment payload.';

        $writer = new EncryptedFile($path, AbstractFile::MODE_WRITE, self::KEY);
        $this->assertNotFalse($writer->putChunk($plaintext));
        unset($writer);

        $this->assertStringNotContainsString($plaintext, (string) file_get_contents($path));

        $reader = new EncryptedFile($path, AbstractFile::MODE_READ, self::KEY);
        $decrypted = '';
        while (!$reader->eof()) {
            $decrypted .= $reader->getChunk();
        }

        $this->assertEquals($plaintext, $decrypted);
    }

    public function testCopyToDecryptsIntoVanillaFile(): void
    {
        $encryptedPath = vfsStream::url('attachments/encrypted.bin');
        $decryptedPath = vfsStream::url('attachments/decrypted.txt');
        $plaintext = 'Round trip via copyTo().';

        $writer = new EncryptedFile($encryptedPath, AbstractFile::MODE_WRITE, self::KEY);
        $writer->putChunk($plaintext);
        unset($writer);

        $reader = new EncryptedFile($encryptedPath, AbstractFile::MODE_READ, self::KEY);
        $target = new VanillaFile($decryptedPath, AbstractFile::MODE_WRITE);

        $this->assertTrue($reader->copyTo($target));
        unset($target);

        $this->assertEquals($plaintext, file_get_contents($decryptedPath));
    }

    public function testEncryptionFromVanillaSourceAsInSave(): void
    {
        // Mirrors File::save(): a VanillaFile source is moved into an
        // EncryptedFile target via copyTo()/putChunk().
        $sourcePath = vfsStream::url('attachments/upload.tmp');
        $targetPath = vfsStream::url('attachments/stored.bin');
        $plaintext = str_repeat('phpMyFAQ attachment content. ', 40);

        file_put_contents($sourcePath, $plaintext);

        $source = new VanillaFile($sourcePath);
        $target = new EncryptedFile($targetPath, AbstractFile::MODE_WRITE, self::KEY);

        $this->assertTrue($source->copyTo($target));
        unset($source, $target);

        $this->assertStringNotContainsString('phpMyFAQ', (string) file_get_contents($targetPath));

        $reader = new EncryptedFile($targetPath, AbstractFile::MODE_READ, self::KEY);
        $decrypted = '';
        while (!$reader->eof()) {
            $decrypted .= $reader->getChunk();
        }

        $this->assertEquals($plaintext, $decrypted);
    }

    public function testIdenticalPlaintextProducesDifferentCiphertextAcrossFiles(): void
    {
        // CWE-329: the IV must be random, not derived from the key, so two
        // files with the same content under the same key must not be equal.
        $firstPath = vfsStream::url('attachments/first.bin');
        $secondPath = vfsStream::url('attachments/second.bin');
        $plaintext = str_repeat('A', 512);

        foreach ([$firstPath, $secondPath] as $path) {
            $writer = new EncryptedFile($path, AbstractFile::MODE_WRITE, self::KEY);
            $writer->putChunk($plaintext);
            unset($writer);
        }

        $this->assertNotSame(file_get_contents($firstPath), file_get_contents($secondPath));
    }

    public function testIdenticalChunksProduceDifferentCiphertextWithinFile(): void
    {
        $path = vfsStream::url('attachments/encrypted.bin');
        $chunk = str_repeat('A', 512);

        $writer = new EncryptedFile($path, AbstractFile::MODE_WRITE, self::KEY);
        $firstLength = $writer->putChunk($chunk);
        $secondLength = $writer->putChunk($chunk);
        unset($writer);

        $this->assertSame($firstLength, $secondLength);

        $stored = (string) file_get_contents($path);
        $firstRecord = substr($stored, -2 * $secondLength, $secondLength);
        $secondRecord = substr($stored, -$secondLength);

        $this->assertNotSame($firstRecord, $secondRecord);
        // No 16 byte cipher block may repeat anywhere in the stored file.
        $blocks = str_split($firstRecord . $secondRecord, 16);
        $this->assertCount(count($blocks), array_unique($blocks));

        $this->assertSame($chunk . $chunk, $this->readAll($path));
    }

    public function testLegacyFilesWithKeyDerivedIvAreStillReadable(): void
    {
        // Files written by phpMyFAQ 4.1.9 - 4.1.13 carry no header and use an
        // IV derived from the key; they must remain readable after the fix.
        $path = vfsStream::url('attachments/legacy.bin');
        $plaintext = str_repeat('Legacy attachment content. ', 60);

        $aes = new AES('cbc');
        $aes->setKey(self::KEY);
        $aes->setIV(substr(hash('sha256', self::KEY, binary: true), offset: 0, length: 16));

        $stored = '';
        foreach (str_split($plaintext, 512) as $chunk) {
            $stored .= $aes->encrypt($chunk) . 'ฒૐᥤ';
        }

        file_put_contents($path, $stored);

        $this->assertSame($plaintext, $this->readAll($path));
    }

    public function testAppendKeepsFileReadable(): void
    {
        $path = vfsStream::url('attachments/encrypted.bin');

        $writer = new EncryptedFile($path, AbstractFile::MODE_WRITE, self::KEY);
        $writer->putChunk('first chunk, ');
        unset($writer);

        $appender = new EncryptedFile($path, AbstractFile::MODE_APPEND, self::KEY);
        $appender->putChunk('second chunk');
        unset($appender);

        $this->assertSame('first chunk, second chunk', $this->readAll($path));
    }

    public function testAppendToLegacyFileKeepsFileReadable(): void
    {
        $path = vfsStream::url('attachments/legacy.bin');

        $aes = new AES('cbc');
        $aes->setKey(self::KEY);
        $aes->setIV(substr(hash('sha256', self::KEY, binary: true), offset: 0, length: 16));
        file_put_contents($path, $aes->encrypt('legacy chunk, ') . 'ฒૐᥤ');

        $appender = new EncryptedFile($path, AbstractFile::MODE_APPEND, self::KEY);
        $appender->putChunk('appended chunk');
        unset($appender);

        $this->assertSame('legacy chunk, appended chunk', $this->readAll($path));
    }

    public function testEmptyFileRoundTrip(): void
    {
        $sourcePath = vfsStream::url('attachments/empty.tmp');
        $targetPath = vfsStream::url('attachments/empty.bin');
        file_put_contents($sourcePath, '');

        $source = new VanillaFile($sourcePath);
        $target = new EncryptedFile($targetPath, AbstractFile::MODE_WRITE, self::KEY);
        $this->assertTrue($source->copyTo($target));
        unset($source, $target);

        $this->assertSame('', $this->readAll($targetPath));
    }

    private function readAll(string $path): string
    {
        $reader = new EncryptedFile($path, AbstractFile::MODE_READ, self::KEY);
        $decrypted = '';
        while (!$reader->eof()) {
            $decrypted .= $reader->getChunk();
        }

        return $decrypted;
    }
}
