<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use phpMyFAQ\Configuration;
use phpMyFAQ\Storage\FilesystemStorage;
use phpMyFAQ\Storage\StorageInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use ZipArchive;

#[CoversClass(FilesArchiver::class)]
#[UsesClass(BackupPart::class)]
#[UsesClass(BackupException::class)]
#[CoversClass(FilesArchive::class)]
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
        return new FilesArchiver([
            'attachments' => $this->root . '/attachments',
            'images' => $this->root . '/images',
        ], new FilesystemStorage($this->root . '/objects'));
    }

    public function testFilesComeBackAfterBeingDeleted(): void
    {
        new FilesystemStorage($this->root . '/objects')->put('1/2/object.txt', 'object');
        $archive = $this->root . '/files.zip';

        $part = $this->archiver()->create($archive)->part;
        $this->assertSame('files.zip', $part->name);
        $this->assertTrue($part->matches($archive));

        new Filesystem()->remove([
            $this->root . '/attachments/ab',
            $this->root . '/images/logo.png',
            $this->root . '/objects/1',
        ]);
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

        $part = $archiver->create($archive)->part;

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
            $part = $this->archiver()->create($archive)->part;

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
            $this->assertFileDoesNotExist(dirname($this->root) . '/escaped.txt');
            $this->assertFileDoesNotExist($this->root . '/escaped.txt');
            $this->assertFileDoesNotExist($this->root . '/' . $entry);
        }
    }

    public function testTheCheckAloneWritesNothing(): void
    {
        $archive = $this->root . '/files.zip';
        $this->archiver()->create($archive);
        unlink($this->root . '/images/logo.png');

        $this->archiver()->assertExtractable($archive);
        $this->assertFileDoesNotExist($this->root . '/images/logo.png');

        $zip = new ZipArchive();
        $zip->open($archive);
        $zip->addFromString('images/x.php', 'evil');
        $zip->close();

        $this->expectException(BackupException::class);
        $this->archiver()->assertExtractable($archive);
    }

    public function testFilesThatAreLeftOutAreReported(): void
    {
        file_put_contents($this->root . '/images/screenshot.php.png', 'png');
        file_put_contents($this->root . '/images/back\\slash.png', 'png');
        file_put_contents($this->root . '/images/.hidden', 'x');
        mkdir($this->root . '/attachments/0/backups/20261208-133005-0a1b2c3d', recursive: true);
        file_put_contents($this->root . '/attachments/0/backups/20261208-133005-0a1b2c3d/manifest.json', '{}');
        new FilesystemStorage($this->root . '/objects')->put('settings.ini', 'x');
        $archive = $this->root . '/files.zip';

        $files = $this->archiver()->create($archive);

        // Hidden files and the backup storage are left out by design and not worth a warning.
        $this->assertSame(
            ['images/back\\slash.png', 'images/screenshot.php.png', 'storage/settings.ini'],
            $files->skipped,
        );
        $this->assertTrue($files->part->matches($archive));
        $zip = new ZipArchive();
        $zip->open($archive);
        $names = array_map(fn(int $index): string => (string) $zip->getNameIndex($index), range(0, $zip->count() - 1));
        $zip->close();
        $this->assertNotContains('images/back/slash.png', $names);
        $this->assertNotContains('images/back\\slash.png', $names);

        // An archive written this way can be restored.
        $this->assertSame(2, $this->archiver()->extract($archive));
    }

    public function testBackupSetsAndExecutableFilesAreLeftOutOfTheArchive(): void
    {
        $set = $this->root . '/attachments/0/backups/20261208-133005-0a1b2c3d';
        mkdir($set, recursive: true);
        file_put_contents($set . '/files.zip', 'old backup');
        file_put_contents($this->root . '/attachments/.htaccess', 'Require all denied');
        file_put_contents($this->root . '/attachments/evil.php', '<?php');
        $archive = $this->root . '/files.zip';

        $this->archiver()->create($archive);

        $zip = new ZipArchive();
        $zip->open($archive);
        $this->assertNotFalse($zip->locateName('attachments/ab/cd/file.bin'));
        $this->assertFalse($zip->locateName('attachments/0/backups/20261208-133005-0a1b2c3d/files.zip'));
        $this->assertFalse($zip->locateName('attachments/.htaccess'));
        $this->assertFalse($zip->locateName('attachments/evil.php'));
        $zip->close();
    }

    public function testFilesWithControlCharactersInTheNameAreLeftOutOfTheArchive(): void
    {
        file_put_contents($this->root . "/images/a\x01b.png", 'x');
        $archive = $this->root . '/files.zip';

        $this->archiver()->create($archive);

        // ZipArchive itself rewrites control characters, so count the entries instead of looking one up.
        $zip = new ZipArchive();
        $zip->open($archive);
        $images = array_filter(
            array_map(fn(int $index): string => (string) $zip->getNameIndex($index), range(0, $zip->count() - 1)),
            static fn(string $name): bool => str_starts_with($name, 'images/') && $name !== 'images/',
        );
        $zip->close();
        $this->assertSame(['images/logo.png'], array_values($images));
    }

    #[DataProvider('acceptedEntries')]
    public function testRegularEntriesAreAccepted(string $entry): void
    {
        $archive = $this->root . '/fine.zip';
        $zip = new ZipArchive();
        $zip->open($archive, ZipArchive::CREATE);
        $zip->addFromString($entry, 'fine');
        $zip->close();

        $this->assertSame(1, $this->archiver()->extract($archive));
        $this->assertFileExists($this->root . '/' . $entry);
    }

    /** @return iterable<string, array{string}> */
    public static function acceptedEntries(): iterable
    {
        yield 'image' => ['images/photo.jpg'];
        yield 'dots in name' => ['images/a.b.png'];
        yield 'encrypted attachment layout' => ['attachments/b5ddd/7e3a6/2047c/b670b35188426e280'];
        yield 'tenant attachments' => ['attachments/0/attachments/file.pdf'];
        yield 'backups deeper down' => ['attachments/10/other/backups/file.pdf'];
    }

    public function testObjectEntriesAreRefusedWithoutObjectStorage(): void
    {
        $archive = $this->root . '/objects.zip';
        $zip = new ZipArchive();
        $zip->open($archive, ZipArchive::CREATE);
        $zip->addFromString('storage/file.txt', 'x');
        $zip->close();

        $this->expectException(BackupException::class);

        new FilesArchiver(['images' => $this->root . '/images'])->extract($archive);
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
        yield 'backup set' => ['attachments/0/backups/20261208-133005-0a1b2c3d/manifest.json'];
        yield 'backup folder of another tenant' => ['attachments/7/backups/x'];
        yield 'attachments htaccess' => ['attachments/.htaccess'];
        yield 'user ini' => ['images/.user.ini'];
        yield 'hidden file in folder' => ['images/sub/.hidden'];
        yield 'php' => ['images/x.php'];
        yield 'upper case php' => ['images/x.PHP'];
        yield 'double suffix' => ['images/x.php.jpg'];
        yield 'phtml' => ['images/x.phtml'];
        yield 'web config' => ['images/web.config'];
        yield 'trailing dot' => ['images/trailingdot.'];
        yield 'trailing space' => ['images/trailingspace '];
        yield 'colon' => ['images/a:b'];
        yield 'executable object' => ['storage/x.php'];
    }

    public function testASeparateBackupDirectoryBelowADirectoryIsLeftOutOfTheArchive(): void
    {
        $set = $this->root . '/attachments/my-backups/0/backups/20261208-133005-0a1b2c3d';
        mkdir($set, recursive: true);
        file_put_contents($set . '/database.sql.gz', 'old backup');
        $archive = $this->root . '/files.zip';
        $archiver = new FilesArchiver(
            ['attachments' => $this->root . '/attachments', 'images' => $this->root . '/images'],
            backupDirectory: $this->root . '/attachments/my-backups',
        );

        $this->assertSame([], $archiver->create($archive)->skipped);

        $zip = new ZipArchive();
        $zip->open($archive);
        $this->assertSame(
            ['attachments/', 'attachments/ab/cd/file.bin', 'images/', 'images/logo.png'],
            array_map($zip->getNameIndex(...), range(0, $zip->numFiles - 1)),
        );
        $zip->close();
    }

    public function testABackupDirectoryThatIsADirectoryItselfLeavesOutOnlyTheBackupSets(): void
    {
        $set = $this->root . '/attachments/0/backups/20261208-133005-0a1b2c3d';
        mkdir($set, recursive: true);
        file_put_contents($set . '/database.sql.gz', 'old backup');
        $archive = $this->root . '/files.zip';
        $archiver = new FilesArchiver(
            ['attachments' => $this->root . '/attachments', 'images' => $this->root . '/images'],
            backupDirectory: $this->root . '/attachments',
        );

        $this->assertSame([], $archiver->create($archive)->skipped);

        $zip = new ZipArchive();
        $zip->open($archive);
        $this->assertSame(
            ['attachments/', 'attachments/ab/cd/file.bin', 'images/', 'images/logo.png'],
            array_map($zip->getNameIndex(...), range(0, $zip->numFiles - 1)),
        );
        $zip->close();
    }

    /** @return iterable<string, array{string, string}> link => entry */
    public static function symbolicLinksAtTheTarget(): iterable
    {
        yield 'a folder of the target' => ['images/sub', 'images/sub/logo.png'];
        yield 'the target itself' => ['images/logo.png', 'images/logo.png'];
    }

    #[DataProvider('symbolicLinksAtTheTarget')]
    public function testAnEntryIsNotWrittenThroughASymbolicLink(string $link, string $entry): void
    {
        $archive = $this->root . '/files.zip';
        $zip = new ZipArchive();
        $zip->open($archive, ZipArchive::CREATE);
        $zip->addFromString($entry, 'from the archive');
        $zip->close();
        mkdir($this->root . '/outside');
        file_put_contents($this->root . '/outside/logo.png', 'outside');
        new Filesystem()->remove($this->root . '/' . $link);
        symlink(
            $link === $entry ? $this->root . '/outside/logo.png' : $this->root . '/outside',
            $this->root . '/' . $link,
        );

        foreach (['assertExtractable', 'extract'] as $method) {
            try {
                $this->archiver()->$method($archive);
                $this->fail('Expected a BackupException.');
            } catch (BackupException $exception) {
                $this->assertStringContainsString($entry, $exception->getMessage());
            }
        }

        $this->assertSame('outside', file_get_contents($this->root . '/outside/logo.png'));
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function configurationWith(array $settings): Configuration
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturnCallback(static fn(string $key): mixed => $settings[$key] ?? null);

        return $configuration;
    }

    /** @return list<string> */
    private function entriesOf(string $archive): array
    {
        $zip = new ZipArchive();
        $zip->open($archive);
        $names = array_map(fn(int $index): string => (string) $zip->getNameIndex($index), range(0, $zip->numFiles - 1));
        $zip->close();

        return $names;
    }

    public function testAnInstallationOnTheFilesystemArchivesItsStorageRootToo(): void
    {
        mkdir($this->root . '/storage-files/my-backups/set', recursive: true);
        file_put_contents($this->root . '/storage-files/doc.txt', 'doc');
        file_put_contents($this->root . '/storage-files/my-backups/set/database.sql.gz', 'old backup');
        $configuration = $this->configurationWith([
            'storage.type' => 'filesystem',
            'storage.filesystem.root' => $this->root . '/storage-files',
            'storage.backup.type' => ' Filesystem ',
            'storage.backup.filesystem.root' => $this->root . '/storage-files/my-backups',
        ]);
        $archive = $this->root . '/files.zip';

        FilesArchiver::forInstallation($configuration, new FilesystemStorage($this->root . '/objects'))->create($archive);

        $names = $this->entriesOf($archive);
        $this->assertContains('attachments/', $names);
        $this->assertContains('images/', $names);
        $this->assertContains('storage-root/', $names);
        $this->assertContains('storage-root/doc.txt', $names);
        $this->assertNotContains('storage-root/my-backups/set/database.sql.gz', $names);
        $this->assertNotContains('storage/', $names);
    }

    public function testAnInstallationWithObjectStorageArchivesTheObjectsInsteadOfAStorageRoot(): void
    {
        $objects = new FilesystemStorage($this->root . '/objects');
        $objects->put('1/object.txt', 'object');
        $configuration = $this->configurationWith([
            'storage.type' => 's3',
            'storage.filesystem.root' => $this->root . '/storage-files',
        ]);
        $archive = $this->root . '/files.zip';

        FilesArchiver::forInstallation($configuration, $objects)->create($archive);

        $names = $this->entriesOf($archive);
        $this->assertContains('storage/1/object.txt', $names);
        $this->assertNotContains('storage-root/', $names);
    }

    public function testAnObjectThatDisappearsBeforeTheArchiveIsClosedFailsTheBackup(): void
    {
        $archive = $this->root . '/files.zip';
        $storage = $this->createStub(StorageInterface::class);
        $storage->method('list')->willReturn(['a.txt', 'b.txt']);
        $storage
            ->method('readStream')
            ->willReturnCallback(static function (string $path) use ($archive) {
                if ($path === 'b.txt') {
                    // The first copy is added to the archive but read only when the archive is closed.
                    unlink($archive . '.work/0');
                }

                $stream = fopen('php://memory', 'rb+');
                fwrite($stream, 'object');
                rewind($stream);

                return $stream;
            });

        // ZipArchive::close() warns about the vanished copy and then fails.
        set_error_handler(static fn(): bool => true);
        try {
            new FilesArchiver([], $storage)->create($archive);
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString($archive . ' cannot be written.', $exception->getMessage());
        } finally {
            restore_error_handler();
        }

        $this->assertDirectoryDoesNotExist($archive . '.work');
    }

    public function testAnArchiveThatCannotBeCreatedAtTheTargetIsReported(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage($this->root . '/images cannot be created.');
        $this->archiver()->create($this->root . '/images');
    }

    public function testAnEntryThatCannotBeReadIsReportedAndNothingIsWritten(): void
    {
        $archive = $this->root . '/encrypted.zip';
        $zip = new ZipArchive();
        $zip->open($archive, ZipArchive::CREATE);
        $zip->addFromString('images/secret.png', 'secret');
        $zip->setEncryptionName('images/secret.png', ZipArchive::EM_AES_256, 'password');
        $zip->close();

        try {
            $this->archiver()->extract($archive);
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('the entry images/secret.png cannot be read.', $exception->getMessage());
        }

        $this->assertFileDoesNotExist($this->root . '/images/secret.png');
    }

    public function testAFileThatCannotBeWrittenIsReported(): void
    {
        $archive = $this->root . '/files.zip';
        $zip = new ZipArchive();
        $zip->open($archive, ZipArchive::CREATE);
        $zip->addFromString('images/folder', 'file');
        $zip->close();
        mkdir($this->root . '/images/folder');

        // fopen() warns about the directory; the archiver reports it as a failed backup part.
        set_error_handler(static fn(): bool => true);
        try {
            $this->archiver()->extract($archive);
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('images/folder cannot be written.', $exception->getMessage());
        } finally {
            restore_error_handler();
        }
    }

    public function testObjectsThatAreLeftOutByDesignAreNotReported(): void
    {
        $storage = new FilesystemStorage($this->root . '/objects');
        $storage->put('.hidden', 'x');
        $archive = $this->root . '/files.zip';

        $this->assertSame([], $this->archiver()->create($archive)->skipped);
        $this->assertNotContains('storage/.hidden', $this->entriesOf($archive));
    }
}
