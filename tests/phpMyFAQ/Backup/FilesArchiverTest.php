<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use phpMyFAQ\Storage\FilesystemStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use ZipArchive;

#[CoversClass(FilesArchiver::class)]
#[UsesClass(BackupPart::class)]
#[UsesClass(BackupException::class)]
#[UsesClass(FilesystemStorage::class)]
final class FilesArchiverTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/pmf-files-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/attachments/ab/cd', recursive: true);
        mkdir($this->root . '/images', recursive: true);
        mkdir($this->root . '/objects', recursive: true);
        file_put_contents($this->root . '/attachments/ab/cd/file.bin', "\x00\x01binary");
        file_put_contents($this->root . '/images/logo.png', 'png');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    private function archiver(): FilesArchiver
    {
        return new FilesArchiver(
            ['attachments' => $this->root . '/attachments', 'images' => $this->root . '/images'],
            new FilesystemStorage($this->root . '/objects'),
        );
    }

    public function testFilesComeBackAfterBeingDeleted(): void
    {
        new FilesystemStorage($this->root . '/objects')->put('1/2/object.txt', 'object');
        $archive = $this->root . '/files.zip';

        $part = $this->archiver()->create($archive);
        $this->assertSame('files.zip', $part->name);
        $this->assertTrue($part->matches($archive));

        new Filesystem()->remove([$this->root . '/attachments/ab', $this->root . '/images/logo.png', $this->root . '/objects/1']);
        $written = $this->archiver()->extract($archive);

        $this->assertSame(3, $written);
        $this->assertSame("\x00\x01binary", file_get_contents($this->root . '/attachments/ab/cd/file.bin'));
        $this->assertSame('png', file_get_contents($this->root . '/images/logo.png'));
        $this->assertSame('object', file_get_contents($this->root . '/objects/1/2/object.txt'));
    }

    public function testFilesThatAreNotInTheArchiveAreLeftInPlace(): void
    {
        $archive = $this->root . '/files.zip';
        $this->archiver()->create($archive);
        file_put_contents($this->root . '/images/added-later.png', 'new');

        $this->archiver()->extract($archive);

        $this->assertFileExists($this->root . '/images/added-later.png');
    }

    public function testEmptyAndMissingDirectoriesGiveAValidArchive(): void
    {
        $archiver = new FilesArchiver(['images' => $this->root . '/does-not-exist']);
        $archive = $this->root . '/files.zip';

        $part = $archiver->create($archive);

        $this->assertGreaterThan(0, $part->size);
        $this->assertSame(0, $archiver->extract($archive));
    }

    public function testSymbolicLinksAreNotArchived(): void
    {
        file_put_contents($this->root . '/secret.txt', 'secret');
        symlink($this->root . '/secret.txt', $this->root . '/images/link.txt');
        $archive = $this->root . '/files.zip';

        $this->archiver()->create($archive);

        $zip = new ZipArchive();
        $zip->open($archive);
        $this->assertFalse($zip->locateName('images/link.txt'));
        $zip->close();
    }

    public function testAnExistingEmptyTargetFileIsOverwritten(): void
    {
        $archive = (string) tempnam(sys_get_temp_dir(), 'pmf-zip');

        try {
            $part = $this->archiver()->create($archive);

            $this->assertTrue($part->matches($archive));
            $this->assertSame(2, $this->archiver()->extract($archive));
        } finally {
            unlink($archive);
        }
    }

    public function testObjectsAreStreamedBackIntoTheObjectStorage(): void
    {
        $storage = new FilesystemStorage($this->root . '/objects');
        $storage->put('a/b.txt', 'streamed');
        $archive = $this->root . '/files.zip';
        $this->archiver()->create($archive);
        new Filesystem()->remove($this->root . '/objects/a');

        $this->archiver()->extract($archive);

        $this->assertSame('streamed', $storage->get('a/b.txt'));
    }

    public function testAnArchiveThatCannotBeOpenedIsReported(): void
    {
        file_put_contents($this->root . '/broken.zip', 'not a zip');

        $this->expectException(BackupException::class);

        $this->archiver()->extract($this->root . '/broken.zip');
    }

    #[DataProvider('unsafeEntries')]
    public function testAnArchiveWithAnUnsafeEntryIsRejectedBeforeAnythingIsWritten(string $entry): void
    {
        $archive = $this->root . '/evil.zip';
        $zip = new ZipArchive();
        $zip->open($archive, ZipArchive::CREATE);
        $zip->addFromString('images/fine.png', 'fine');
        $zip->addFromString($entry, 'evil');
        $zip->close();

        try {
            $this->archiver()->extract($archive);
            $this->fail('Expected a BackupException.');
        } catch (BackupException) {
            $this->assertFileDoesNotExist($this->root . '/images/fine.png');
            $this->assertFileDoesNotExist($this->root . '/escaped.txt');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeEntries(): iterable
    {
        yield 'parent directory' => ['images/../../escaped.txt'];
        yield 'absolute path' => ['/tmp/escaped.txt'];
        yield 'unknown folder' => ['config/database.php'];
        yield 'backslash' => ['images\\..\\escaped.txt'];
        yield 'top-level file' => ['escaped.txt'];
        yield 'empty segment' => ['images//escaped.txt'];
    }
}
