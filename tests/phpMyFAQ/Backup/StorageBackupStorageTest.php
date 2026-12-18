<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use phpMyFAQ\Storage\FilesystemStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(StorageBackupStorage::class)]
#[UsesClass(BackupId::class)]
#[UsesClass(BackupException::class)]
#[UsesClass(FilesystemStorage::class)]
final class StorageBackupStorageTest extends TestCase
{
    private string $root;

    private StorageBackupStorage $storage;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/pmf-sets-' . bin2hex(random_bytes(4));
        mkdir($this->root);
        $this->storage = new StorageBackupStorage(new FilesystemStorage($this->root));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    private function localFile(string $content): string
    {
        $file = $this->root . '/local-' . bin2hex(random_bytes(4));
        file_put_contents($file, $content);

        return $file;
    }

    public function testPartsAndManifestAreStoredBelowTheSetId(): void
    {
        $id = BackupId::fromString('20261208-133005-0a1b2c3d');

        $this->storage->writePart($id, 'database.sql.gz', $this->localFile('dump'));
        $this->storage->writeManifest($id, '{"a":1}');

        $this->assertFileExists($this->root . '/20261208-133005-0a1b2c3d/database.sql.gz');
        $stream = $this->storage->readPart($id, 'database.sql.gz');
        $this->assertSame('dump', stream_get_contents($stream));
        fclose($stream);
        $this->assertSame('{"a":1}', $this->storage->readManifest($id));
    }

    public function testCompleteSetsAreListedNewestFirstAndIncompleteOnesSeparately(): void
    {
        $old = BackupId::fromString('20261201-000000-00000001');
        $new = BackupId::fromString('20261208-000000-00000002');
        $incomplete = BackupId::fromString('20261205-000000-00000003');
        $this->storage->writeManifest($old, '{}');
        $this->storage->writeManifest($new, '{}');
        $this->storage->writePart($incomplete, 'database.sql.gz', $this->localFile('dump'));
        mkdir($this->root . '/not-a-set');
        file_put_contents($this->root . '/not-a-set/manifest.json', '{}');

        $this->assertEquals([$new, $old], $this->storage->completeIds());
        $this->assertEquals([$incomplete], $this->storage->incompleteIds());
    }

    public function testDeleteRemovesEveryFileOfTheSet(): void
    {
        $id = BackupId::fromString('20261208-133005-0a1b2c3d');
        $this->storage->writePart($id, 'database.sql.gz', $this->localFile('dump'));
        $this->storage->writeManifest($id, '{}');

        $this->storage->delete($id);

        $this->assertSame([], $this->storage->completeIds());
        $this->assertSame([], $this->storage->incompleteIds());
    }

    public function testMissingManifestAndPartAreReportedAsSuch(): void
    {
        $id = BackupId::fromString('20261208-133005-0a1b2c3d');

        try {
            $this->storage->readManifest($id);
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('no manifest', $exception->getMessage());
        }

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('database.sql.gz');
        $this->storage->readPart($id, 'database.sql.gz');
    }
}
