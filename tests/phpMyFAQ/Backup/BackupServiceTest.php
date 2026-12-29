<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use Closure;
use DateTimeImmutable;
use ErrorException;
use phpMyFAQ\Configuration;
use phpMyFAQ\Configuration\ConfigurationRepository;
use phpMyFAQ\Configuration\LayoutSettings;
use phpMyFAQ\Configuration\LdapSettings;
use phpMyFAQ\Configuration\MailSettings;
use phpMyFAQ\Configuration\SearchSettings;
use phpMyFAQ\Configuration\SecuritySettings;
use phpMyFAQ\Configuration\Storage\ConfigurationStorageSettings;
use phpMyFAQ\Configuration\Storage\ConfigurationStorageSettingsResolver;
use phpMyFAQ\Configuration\Storage\DatabaseConfigurationStore;
use phpMyFAQ\Configuration\Storage\FilesystemConfigurationCache;
use phpMyFAQ\Configuration\Storage\HybridConfigurationStore;
use phpMyFAQ\Configuration\UrlSettings;
use phpMyFAQ\Database;
use phpMyFAQ\Database\DatabaseHelper;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Environment;
use phpMyFAQ\Plugin\PluginDiscovery;
use phpMyFAQ\Plugin\PluginManager;
use phpMyFAQ\Setup\Installation\DatabaseSchema;
use phpMyFAQ\Setup\Migration\QueryBuilder\Dialect\SqliteDialect;
use phpMyFAQ\Setup\Migration\QueryBuilder\TableBuilder;
use phpMyFAQ\Storage\FilesystemStorage;
use phpMyFAQ\Storage\StorageException;
use phpMyFAQ\System;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use ZipArchive;

#[CoversClass(BackupService::class)]
#[CoversClass(RestoreOptions::class)]
#[CoversClass(RestoreResult::class)]
#[CoversClass(CreatedBackup::class)]
#[CoversClass(BackupListing::class)]
#[UsesClass(BackupException::class)]
#[UsesClass(BackupId::class)]
#[UsesClass(BackupManifest::class)]
#[UsesClass(BackupPart::class)]
#[UsesClass(DatabaseDump::class)]
#[UsesClass(GzipWriter::class)]
#[UsesClass(DatabaseDumper::class)]
#[UsesClass(DatabaseFamily::class)]
#[UsesClass(DatabaseRestorer::class)]
#[UsesClass(FilesArchiver::class)]
#[UsesClass(FilesArchive::class)]
#[UsesClass(InsertStatement::class)]
#[UsesClass(ManifestSigner::class)]
#[UsesClass(RetentionPolicy::class)]
#[UsesClass(SigningKey::class)]
#[UsesClass(SqlStatementReader::class)]
#[UsesClass(StorageBackupStorage::class)]
#[UsesClass(TableKeys::class)]
#[UsesClass(DatabaseHelper::class)]
#[UsesClass(FilesystemStorage::class)]
#[UsesClass(DatabaseSchema::class)]
#[UsesClass(TableBuilder::class)]
#[UsesClass(SqliteDialect::class)]
#[UsesClass(Configuration::class)]
#[UsesClass(ConfigurationRepository::class)]
#[UsesClass(LayoutSettings::class)]
#[UsesClass(LdapSettings::class)]
#[UsesClass(MailSettings::class)]
#[UsesClass(SearchSettings::class)]
#[UsesClass(SecuritySettings::class)]
#[UsesClass(ConfigurationStorageSettings::class)]
#[UsesClass(ConfigurationStorageSettingsResolver::class)]
#[UsesClass(DatabaseConfigurationStore::class)]
#[UsesClass(FilesystemConfigurationCache::class)]
#[UsesClass(HybridConfigurationStore::class)]
#[UsesClass(UrlSettings::class)]
#[UsesClass(Database::class)]
#[UsesClass(Sqlite3::class)]
#[UsesClass(Environment::class)]
#[UsesClass(PluginDiscovery::class)]
#[UsesClass(PluginManager::class)]
#[UsesClass(\phpMyFAQ\Plugin\NonThrowingLogger::class)]
#[UsesClass(System::class)]
#[UsesClass(Translation::class)]
final class BackupServiceTest extends TestCase
{
    use TestDatabaseTrait;

    /**
     * Values that a naive dump or restore gets wrong. A NUL byte is not among them: the SQLite
     * driver cannot store one (escape() cuts the string at the NUL, a raw NUL breaks the query).
     */
    private const array AWKWARD_VALUES = [
        'backup.test.syntax' => "it's; a value\n-- that looks like a comment\n# and like another one",
        'backup.test.backslash' => 'ends with a backslash\\',
        'backup.test.multibyte' => 'ä€𝄞',
        'backup.test.digits' => '00123',
    ];

    private Configuration $configuration;

    private string $root;

    private DateTimeImmutable $now;

    private string $largeValue;

    protected function setUp(): void
    {
        $this->configuration = $this->createTestConfiguration();
        $this->root = sys_get_temp_dir() . '/pmf-service-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/sets', recursive: true);
        mkdir($this->root . '/images', recursive: true);
        file_put_contents($this->root . '/images/logo.png', 'png');
        $this->now = new DateTimeImmutable('2026-12-08 13:30:05 UTC');

        // More than 100 kB, with every kind of awkward character repeated.
        $this->largeValue = str_repeat("it's; ä€𝄞 \\\n-- x\n", 8000);

        $db = $this->configuration->getDb();
        foreach (self::AWKWARD_VALUES + ['backup.test.large' => $this->largeValue] as $name => $value) {
            $db->query(sprintf(
                "INSERT INTO faqconfig (config_name, config_value) VALUES ('%s', '%s')",
                $name,
                $db->escape($value),
            ));
        }

        $db->query("INSERT INTO faqgroup (group_id, name, description, auto_join) VALUES (77, 'backup', NULL, 0)");
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    /**
     * @param (Closure(): FilesArchiver)|null $archiver
     */
    private function service(
        ?BackupStorage $storage = null,
        string $keyFile = 'backup.key',
        ?Closure $archiver = null,
    ): BackupService {
        $keys = TableKeys::fromSchema(new DatabaseSchema(new SqliteDialect()));

        return new BackupService(
            $storage ?? new StorageBackupStorage(new FilesystemStorage($this->root . '/sets')),
            new ManifestSigner(new SigningKey($this->root . '/' . $keyFile)),
            new DatabaseDumper(
                $this->configuration,
                new DatabaseHelper($this->configuration),
                $keys,
                DatabaseFamily::Sqlite,
            ),
            new DatabaseRestorer($this->configuration, DatabaseFamily::Sqlite, $keys),
            $archiver ?? fn(): FilesArchiver => new FilesArchiver(['images' => $this->root . '/images']),
            $this->configuration,
            DatabaseFamily::Sqlite,
            fn(): DateTimeImmutable => $this->now,
        );
    }

    /** @return array<string, list<array<string, mixed>>> every row of every backed-up table */
    private function snapshot(): array
    {
        $db = $this->configuration->getDb();
        $snapshot = [];
        foreach ($db->getTableNames('') as $table) {
            $table = trim((string) $table);
            if (in_array(
                $table,
                [
                    'faqjobs',
                    'faqscheduler_tasks',
                    'faqoauth_access_tokens',
                    'faqoauth_auth_codes',
                    'faqoauth_refresh_tokens',
                ],
                true,
            )) {
                continue;
            }

            $rows = [];
            $result = $db->query('SELECT * FROM ' . $table);
            while (($row = $db->fetchArray($result)) !== false && $row !== null && $row !== []) {
                $rows[] = array_filter($row, is_string(...), ARRAY_FILTER_USE_KEY);
            }

            usort($rows, static fn(array $left, array $right): int => serialize($left) <=> serialize($right));
            $snapshot[$table] = $rows;
        }

        ksort($snapshot);

        return $snapshot;
    }

    private function storedValue(string $name): mixed
    {
        $db = $this->configuration->getDb();

        /** @var array{config_value: string|null} $row */
        $row = $db->fetchRow($db->query(sprintf("SELECT config_value FROM faqconfig WHERE config_name = '%s'", $name)));

        return $row['config_value'];
    }

    private function setFile(BackupManifest $manifest, string $name): string
    {
        return $this->root . '/sets/' . $manifest->id->value . '/' . $name;
    }

    public function testARestoredInstallationIsIdenticalToTheBackedUpOne(): void
    {
        $before = $this->snapshot();
        $this->assertSame($this->largeValue, $this->storedValue('backup.test.large'));
        $this->assertNull($before['faqgroup'][0]['description']);
        $manifest = $this->service()->create(withFiles: true)->manifest;

        $db = $this->configuration->getDb();
        $db->query('DELETE FROM faqgroup WHERE group_id = 77');
        $db->query("UPDATE faqconfig SET config_value = 'changed' WHERE config_name = 'backup.test.syntax'");
        $db->query('DELETE FROM faqconfig');
        $db->query('DELETE FROM faquser');
        $db->query('DELETE FROM faqright');
        unlink($this->root . '/images/logo.png');
        $this->assertNotEquals($before, $this->snapshot());

        $result = $this->service()->restore($manifest->id, new RestoreOptions(forceVersion: true));

        $this->assertEquals($before, $this->snapshot());
        foreach (self::AWKWARD_VALUES as $name => $value) {
            $this->assertSame($value, $this->storedValue($name), $name);
        }

        $this->assertSame($this->largeValue, $this->storedValue('backup.test.large'));
        $this->assertSame('png', file_get_contents($this->root . '/images/logo.png'));
        $this->assertTrue($result->signatureVerified);
        $this->assertSame(1, $result->files);
        $this->assertGreaterThan(5, $result->rows);
    }

    public function testTheManifestDescribesTheSet(): void
    {
        $manifest = $this->service()->create(withFiles: false)->manifest;

        $this->assertSame('20261208-133005', substr($manifest->id->value, 0, 15));
        $this->assertSame(DatabaseFamily::Sqlite, $manifest->databaseFamily);
        $this->assertContains('faqconfig', $manifest->tables);
        $this->assertNotContains('faqjobs', $manifest->tables);
        $this->assertNotNull($manifest->part('database.sql.gz'));
        $this->assertNull($manifest->part('files.zip'));
        $this->assertNotSame('', $manifest->signature);
        $this->assertEquals([$manifest], $this->service()->list()->manifests);
    }

    public function testCreateReportsTheFilesItLeftOut(): void
    {
        file_put_contents($this->root . '/images/screenshot.php.png', 'png');

        $this->assertSame(['images/screenshot.php.png'], $this->service()->create(withFiles: true)->skippedFiles);
        $this->assertSame([], $this->service()->create(withFiles: false)->skippedFiles);
    }

    public function testRestoreSkipsTheFilesOnRequest(): void
    {
        $manifest = $this->service()->create(withFiles: true)->manifest;
        unlink($this->root . '/images/logo.png');

        $result = $this->service()->restore($manifest->id, new RestoreOptions(skipFiles: true, forceVersion: true));

        $this->assertSame(0, $result->files);
        $this->assertFileDoesNotExist($this->root . '/images/logo.png');
    }

    /**
     * @param callable(BackupManifest): void $tamper
     */
    private function assertRestoreRefused(
        callable $tamper,
        string $expectedMessage,
        RestoreOptions $options = new RestoreOptions(forceVersion: true),
        bool $withFiles = false,
    ): void {
        $manifest = $this->service()->create($withFiles)->manifest;
        $this->configuration
            ->getDb()
            ->query("UPDATE faqconfig SET config_value = 'current' WHERE config_name = 'backup.test.syntax'");
        $current = $this->snapshot();

        $tamper($manifest);

        try {
            $this->service()->restore($manifest->id, $options);
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString($expectedMessage, $exception->getMessage());
        }

        $this->assertEquals($current, $this->snapshot(), 'A refused restore must not touch the database.');
        $this->assertSame('current', $this->storedValue('backup.test.syntax'));
    }

    public function testAChangedPartIsRefused(): void
    {
        $this->assertRestoreRefused(
            fn(BackupManifest $manifest): int|false => file_put_contents(
                $this->setFile($manifest, 'database.sql.gz'),
                'x',
                FILE_APPEND,
            ),
            'corrupted',
        );
    }

    public function testAReplacedPartWithARecomputedChecksumIsRefused(): void
    {
        $this->assertRestoreRefused(
            function (BackupManifest $manifest): void {
                $file = $this->setFile($manifest, 'database.sql.gz');
                file_put_contents(
                    'compress.zlib://' . $file,
                    "INSERT INTO faqconfig (config_name,config_value) VALUES ('backup.test.syntax','forged');\n",
                );
                $forged = new BackupManifest(
                    $manifest->id,
                    $manifest->createdAt,
                    $manifest->phpMyFaqVersion,
                    $manifest->schemaVersion,
                    $manifest->databaseFamily,
                    $manifest->tablePrefix,
                    $manifest->tables,
                    $manifest->statements,
                    $manifest->backslashEscapes,
                    [BackupPart::fromFile('database.sql.gz', $file)],
                    $manifest->signature,
                );
                file_put_contents($this->setFile($manifest, 'manifest.json'), $forged->toJson());
            },
            'signature',
        );
    }

    public function testADumpTruncatedOnAStatementBoundaryIsRefusedEvenWhenSigned(): void
    {
        $this->assertRestoreRefused(
            function (BackupManifest $manifest): void {
                $file = $this->setFile($manifest, 'database.sql.gz');
                $lines = (array) file('compress.zlib://' . $file);
                $cut = array_search("-- Table: faquser\n", $lines, strict: true);
                $this->assertIsInt($cut);
                file_put_contents('compress.zlib://' . $file, implode('', array_slice($lines, 0, $cut)));
                $this->signChangedPart($manifest, 'database.sql.gz');
            },
            'statements',
        );
    }

    /**
     * Signs the manifest again after a part was changed, as somebody with the key could.
     */
    private function signChangedPart(BackupManifest $manifest, string $name): void
    {
        $parts = array_map(
            fn(BackupPart $part): BackupPart => $part->name === $name
                ? BackupPart::fromFile($name, $this->setFile($manifest, $name))
                : $part,
            $manifest->parts,
        );
        $changed = new BackupManifest(
            $manifest->id,
            $manifest->createdAt,
            $manifest->phpMyFaqVersion,
            $manifest->schemaVersion,
            $manifest->databaseFamily,
            $manifest->tablePrefix,
            $manifest->tables,
            $manifest->statements,
            $manifest->backslashEscapes,
            $parts,
        );
        $signer = new ManifestSigner(new SigningKey($this->root . '/backup.key'));
        file_put_contents($this->setFile($manifest, 'manifest.json'), $signer->sign($changed)->toJson());
    }

    /** @return iterable<string, array{string, string}> */
    public static function filesArchivesThatCannotBeExtracted(): iterable
    {
        yield 'not a zip' => ['', 'cannot be opened'];
        yield 'unsafe entry' => ['images/../../escaped.txt', 'must not be extracted'];
    }

    #[DataProvider('filesArchivesThatCannotBeExtracted')]
    public function testAFilesArchiveThatCannotBeExtractedIsRefusedBeforeTheDatabase(string $entry, string $message): void
    {
        $this->assertRestoreRefused(
            function (BackupManifest $manifest) use ($entry): void {
                $file = $this->setFile($manifest, 'files.zip');
                unlink($file);
                if ($entry === '') {
                    file_put_contents($file, 'not a zip');
                } else {
                    $zip = new ZipArchive();
                    $zip->open($file, ZipArchive::CREATE);
                    $zip->addFromString($entry, 'evil');
                    $zip->close();
                }

                $this->signChangedPart($manifest, 'files.zip');
            },
            $message,
            withFiles: true,
        );
    }

    public function testAFilesFailureAfterTheDatabaseSaysThatOnlyTheDatabaseWasRestored(): void
    {
        $manifest = $this->service()->create(withFiles: true)->manifest;
        $db = $this->configuration->getDb();
        $db->query("UPDATE faqconfig SET config_value = 'current' WHERE config_name = 'backup.test.syntax'");
        // The images folder is a file now, so writing images/logo.png must fail.
        new Filesystem()->remove($this->root . '/images');
        file_put_contents($this->root . '/images', 'in the way');

        try {
            $this->service()->restore($manifest->id, new RestoreOptions(forceVersion: true));
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('database was restored', $exception->getMessage());
            $this->assertStringContainsString('files were not', $exception->getMessage());
        }

        $this->assertSame(self::AWKWARD_VALUES['backup.test.syntax'], $this->storedValue('backup.test.syntax'));
    }

    public function testAnUnverifiedManifestCannotChooseATableOutsideTheInstallation(): void
    {
        $db = $this->configuration->getDb();
        $db->query('CREATE TABLE otherapp_users (id INTEGER NOT NULL, PRIMARY KEY (id))');
        $db->query('INSERT INTO otherapp_users (id) VALUES (1)');

        $this->assertRestoreRefused(
            function (BackupManifest $manifest): void {
                $file = $this->setFile($manifest, 'manifest.json');
                /** @var array{tables: list<string>} $data */
                $data = json_decode((string) file_get_contents($file), associative: true, flags: JSON_THROW_ON_ERROR);
                $data['tables'][] = 'otherapp_users';
                file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR));
                unlink($this->root . '/backup.key');
            },
            'otherapp_users',
            new RestoreOptions(forceVersion: true, skipSignature: true),
        );

        $this->assertSame([1], array_column((array) $db->fetchAll($db->query('SELECT id FROM otherapp_users')), 'id'));
    }

    public function testAPartLongerThanTheManifestSaysIsNotDownloadedInFull(): void
    {
        $manifest = $this->service()->create(withFiles: false)->manifest;
        $size = $manifest->part('database.sql.gz')?->size ?? 0;
        $inner = new StorageBackupStorage(new FilesystemStorage($this->root . '/sets'));
        $endless = new class($inner) implements BackupStorage {
            public function __construct(
                private BackupStorage $inner,
            ) {
            }

            public function writePart(BackupId $id, string $name, string $localFile): void
            {
                $this->inner->writePart($id, $name, $localFile);
            }

            public function readPart(BackupId $id, string $name): mixed
            {
                return fopen(CountingStream::PROTOCOL . '://part', 'rb');
            }

            public function writeManifest(BackupId $id, string $json): void
            {
                $this->inner->writeManifest($id, $json);
            }

            public function readManifest(BackupId $id): string
            {
                return $this->inner->readManifest($id);
            }

            public function completeIds(): array
            {
                return $this->inner->completeIds();
            }

            public function incompleteIds(): array
            {
                return $this->inner->incompleteIds();
            }

            public function delete(BackupId $id): void
            {
                $this->inner->delete($id);
            }
        };

        CountingStream::register(size: $size + 10_000_000);
        try {
            $this->service($endless)->restore($manifest->id, new RestoreOptions(forceVersion: true));
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('corrupted', $exception->getMessage());
            $this->assertLessThanOrEqual($size + 1 + 8192, CountingStream::$read);
        } finally {
            CountingStream::unregister();
        }
    }

    public function testAMissingPartIsRefused(): void
    {
        $this->assertRestoreRefused(
            fn(BackupManifest $manifest) => unlink($this->setFile($manifest, 'database.sql.gz')),
            'missing',
        );
    }

    public function testAMissingManifestIsRefused(): void
    {
        $this->assertRestoreRefused(
            fn(BackupManifest $manifest) => unlink($this->setFile($manifest, 'manifest.json')),
            'no manifest',
        );
    }

    public function testAManifestOfAnotherSetIsRefused(): void
    {
        $this->assertRestoreRefused(
            function (BackupManifest $manifest): void {
                $this->now = $this->now->modify('+1 hour');
                $other = $this->service()->create(withFiles: false)->manifest;
                copy($this->setFile($other, 'manifest.json'), $this->setFile($manifest, 'manifest.json'));
            },
            'another backup set',
        );
    }

    public function testABackupSignedWithAnotherKeyIsRefused(): void
    {
        $manifest = $this->service(keyFile: 'other.key')->create(withFiles: false)->manifest;
        $this->service()->create(withFiles: false);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('signature');
        $this->service()->restore($manifest->id, new RestoreOptions(forceVersion: true));
    }

    public function testWithoutAKeyTheSignatureCheckMustBeSkippedExplicitly(): void
    {
        $manifest = $this->service()->create(withFiles: false)->manifest;
        unlink($this->root . '/backup.key');

        try {
            $this->service()->restore($manifest->id, new RestoreOptions(forceVersion: true));
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('--skip-signature', $exception->getMessage());
        }

        $result = $this->service()->restore($manifest->id, new RestoreOptions(forceVersion: true, skipSignature: true));
        $this->assertFalse($result->signatureVerified);
    }

    public function testSkippingTheSignatureDoesNotSkipAMismatchWhenAKeyExists(): void
    {
        $manifest = $this->service(keyFile: 'other.key')->create(withFiles: false)->manifest;
        $this->service()->create(withFiles: false);

        $this->expectException(BackupException::class);
        $this->service()->restore($manifest->id, new RestoreOptions(forceVersion: true, skipSignature: true));
    }

    public function testAnotherSchemaVersionIsRefusedUnlessForced(): void
    {
        $manifest = $this->service()->create(withFiles: false)->manifest;
        $this->configuration
            ->getDb()
            ->query("UPDATE faqconfig SET config_value = '9.9.9' WHERE config_name = 'main.currentVersion'");
        $this->configuration->getAll();
        $this->assertSame('9.9.9', $this->configuration->get('main.currentVersion'));

        try {
            $this->service()->restore($manifest->id, new RestoreOptions());
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('--force-version', $exception->getMessage());
        }

        $this->assertSame('9.9.9', $this->storedValue('main.currentVersion'));

        $this->service()->restore($manifest->id, new RestoreOptions(forceVersion: true));
        $this->assertSame($manifest->schemaVersion, $this->storedValue('main.currentVersion'));
    }

    public function testAnotherDatabaseTypeIsRefused(): void
    {
        $manifest = $this->service()->create(withFiles: false)->manifest;
        $keys = new TableKeys([], []);
        $onMysql = new BackupService(
            new StorageBackupStorage(new FilesystemStorage($this->root . '/sets')),
            new ManifestSigner(new SigningKey($this->root . '/backup.key')),
            new DatabaseDumper(
                $this->configuration,
                new DatabaseHelper($this->configuration),
                $keys,
                DatabaseFamily::Mysql,
            ),
            new DatabaseRestorer($this->configuration, DatabaseFamily::Mysql, $keys),
            static fn(): FilesArchiver => new FilesArchiver([]),
            $this->configuration,
            DatabaseFamily::Mysql,
        );

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('across database types');
        $onMysql->restore($manifest->id, new RestoreOptions(forceVersion: true));
    }

    public function testAFailedCreateLeavesNoSetBehind(): void
    {
        $inner = new StorageBackupStorage(new FilesystemStorage($this->root . '/sets'));
        $failing = new class($inner) implements BackupStorage {
            public function __construct(
                private BackupStorage $inner,
            ) {
            }

            public function writePart(BackupId $id, string $name, string $localFile): void
            {
                $this->inner->writePart($id, $name, $localFile);
            }

            public function readPart(BackupId $id, string $name): mixed
            {
                return $this->inner->readPart($id, $name);
            }

            public function writeManifest(BackupId $id, string $json): void
            {
                throw new RuntimeException('storage is full');
            }

            public function readManifest(BackupId $id): string
            {
                return $this->inner->readManifest($id);
            }

            public function completeIds(): array
            {
                return $this->inner->completeIds();
            }

            public function incompleteIds(): array
            {
                return $this->inner->incompleteIds();
            }

            public function delete(BackupId $id): void
            {
                $this->inner->delete($id);
            }
        };

        try {
            $this->service($failing)->create(withFiles: true);
            $this->fail('Expected the storage failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('storage is full', $exception->getMessage());
        }

        $this->assertSame([], $inner->completeIds());
        $this->assertSame([], $inner->incompleteIds());
        $this->assertSame([], glob(sys_get_temp_dir() . '/pmf-backup-' . getmypid() . '-*') ?: []);
    }

    public function testAFailedCreateReportsItsOwnFailureWhenTheCleanUpFailsToo(): void
    {
        $inner = new StorageBackupStorage(new FilesystemStorage($this->root . '/sets'));
        $failing = new class($inner) implements BackupStorage {
            public function __construct(
                private BackupStorage $inner,
            ) {
            }

            public function writePart(BackupId $id, string $name, string $localFile): void
            {
                $this->inner->writePart($id, $name, $localFile);
            }

            public function readPart(BackupId $id, string $name): mixed
            {
                return $this->inner->readPart($id, $name);
            }

            public function writeManifest(BackupId $id, string $json): void
            {
                throw new RuntimeException('storage is full');
            }

            public function readManifest(BackupId $id): string
            {
                return $this->inner->readManifest($id);
            }

            public function completeIds(): array
            {
                return $this->inner->completeIds();
            }

            public function incompleteIds(): array
            {
                return $this->inner->incompleteIds();
            }

            public function delete(BackupId $id): void
            {
                throw new RuntimeException('storage is unreachable');
            }
        };

        try {
            $this->service($failing)->create(withFiles: false);
            $this->fail('Expected the storage failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('storage is full', $exception->getMessage());
        }

        // The incomplete set stays for phpmyfaq:backup:prune.
        $this->assertCount(1, $inner->incompleteIds());
    }

    public function testListSkipsASetWhoseManifestCannotBeRead(): void
    {
        $manifest = $this->service()->create(withFiles: false)->manifest;
        $this->now = $this->now->modify('+1 hour');
        $broken = $this->service()->create(withFiles: false)->manifest;
        file_put_contents($this->setFile($broken, 'manifest.json'), '{');

        $listing = $this->service()->list();

        $this->assertEquals([$manifest], $listing->manifests);
        $this->assertSame([$broken->id->value], array_keys($listing->skipped));
    }

    public function testListReportsASetWhoseManifestTheStorageFailsToRead(): void
    {
        $manifest = $this->service()->create(withFiles: false)->manifest;
        $this->now = $this->now->modify('+1 hour');
        $unreadable = $this->service()->create(withFiles: false)->manifest;
        $storage = new UnreadableManifestStorage(
            new StorageBackupStorage(new FilesystemStorage($this->root . '/sets')),
            $unreadable->id,
        );

        $listing = $this->service($storage)->list();

        $this->assertEquals([$manifest], $listing->manifests);
        $this->assertSame([$unreadable->id->value => 'connection timed out'], $listing->skipped);
    }

    public function testListReportsASetWhoseManifestReadRaisesAWarning(): void
    {
        $manifest = $this->service()->create(withFiles: false)->manifest;
        $this->now = $this->now->modify('+1 hour');
        $unreadable = $this->service()->create(withFiles: false)->manifest;
        // What the error handler of phpMyFAQ makes of a warning of file_get_contents().
        $storage = new UnreadableManifestStorage(
            new StorageBackupStorage(new FilesystemStorage($this->root . '/sets')),
            $unreadable->id,
            new ErrorException('file_get_contents(): Failed to open stream: Permission denied', 0, E_WARNING),
        );

        $listing = $this->service($storage)->list();

        $this->assertEquals([$manifest], $listing->manifests);
        $this->assertSame([$unreadable->id->value], array_keys($listing->skipped));

        // Pruning still stops: the warning says nothing about the set.
        $this->expectException(ErrorException::class);
        $this->service($storage)->prune(new RetentionPolicy(keepLast: 1, keepDays: null), dryRun: false);
    }

    public function testPruneDeletesNothingWhenTheStorageFailsToReadAManifest(): void
    {
        $this->now = new DateTimeImmutable('2026-11-01 12:00 UTC');
        $unreadable = $this->service()->create(withFiles: false)->manifest;
        $this->now = new DateTimeImmutable('2026-12-03 13:00 UTC');
        $newer = $this->service()->create(withFiles: false)->manifest;
        $storage = new UnreadableManifestStorage(
            new StorageBackupStorage(new FilesystemStorage($this->root . '/sets')),
            $unreadable->id,
        );

        try {
            $this->service($storage)->prune(new RetentionPolicy(keepLast: 1, keepDays: null), dryRun: false);
            $this->fail('A storage that fails must stop the pruning.');
        } catch (StorageException) {
            $this->assertEquals([$newer, $unreadable], $this->service()->list()->manifests);
        }
    }

    public function testListIsNewestFirst(): void
    {
        $older = $this->service()->create(withFiles: false)->manifest;
        $this->now = $this->now->modify('+1 hour');
        $newer = $this->service()->create(withFiles: false)->manifest;

        $this->assertEquals([$newer, $older], $this->service()->list()->manifests);
    }

    public function testPruneDeletesExpiredSetsAndStaleIncompleteOnes(): void
    {
        $this->now = new DateTimeImmutable('2026-12-01 12:00 UTC');
        $oldest = $this->service()->create(withFiles: false)->manifest;
        $this->now = new DateTimeImmutable('2026-12-02 12:00 UTC');
        $middle = $this->service()->create(withFiles: false)->manifest;
        $this->now = new DateTimeImmutable('2026-12-03 12:00 UTC');
        $newest = $this->service()->create(withFiles: false)->manifest;
        mkdir($this->root . '/sets/20261201-000000-0000dead');
        file_put_contents($this->root . '/sets/20261201-000000-0000dead/database.sql.gz', 'x');
        mkdir($this->root . '/sets/20261203-110000-0000beef');
        file_put_contents($this->root . '/sets/20261203-110000-0000beef/database.sql.gz', 'x');

        $policy = new RetentionPolicy(keepLast: 2, keepDays: null);
        $wouldDelete = $this->service()->prune($policy, dryRun: true);
        $this->assertCount(3, $this->service()->list()->manifests);
        $this->assertDirectoryExists($this->root . '/sets/20261201-000000-0000dead');

        $deleted = $this->service()->prune($policy, dryRun: false);

        $this->assertEquals($wouldDelete, $deleted);
        $this->assertEqualsCanonicalizing(
            [$oldest->id->value, '20261201-000000-0000dead'],
            array_map(strval(...), $deleted),
        );
        $this->assertEquals([$newest, $middle], $this->service()->list()->manifests);
        $this->assertSame([], glob($this->root . '/sets/' . $oldest->id->value . '/*'));
        $this->assertSame([], glob($this->root . '/sets/20261201-000000-0000dead/*'));
        // An incomplete set younger than 24 hours may be a backup that is still running.
        $this->assertDirectoryExists($this->root . '/sets/20261203-110000-0000beef');
    }

    public function testPruneCountsOnlyReadableSetsAndTreatsUnreadableOnesAsIncomplete(): void
    {
        $this->now = new DateTimeImmutable('2026-11-01 12:00 UTC');
        $oldBroken = $this->service()->create(withFiles: false)->manifest;
        $this->now = new DateTimeImmutable('2026-12-01 12:00 UTC');
        $older = $this->service()->create(withFiles: false)->manifest;
        $this->now = new DateTimeImmutable('2026-12-02 12:00 UTC');
        $newer = $this->service()->create(withFiles: false)->manifest;
        $this->now = new DateTimeImmutable('2026-12-03 12:00 UTC');
        $newBroken = $this->service()->create(withFiles: false)->manifest;
        file_put_contents($this->setFile($oldBroken, 'manifest.json'), '{');
        file_put_contents($this->setFile($newBroken, 'manifest.json'), '{');
        $this->now = new DateTimeImmutable('2026-12-03 13:00 UTC');

        $deleted = $this->service()->prune(new RetentionPolicy(keepLast: 1, keepDays: null), dryRun: false);

        $this->assertEqualsCanonicalizing([$older->id->value, $oldBroken->id->value], array_map(strval(...), $deleted));
        $this->assertEquals([$newer], $this->service()->list()->manifests);
        // A set whose manifest cannot be read gets the same 24 hours as a set without one.
        $this->assertFileExists($this->setFile($newBroken, 'manifest.json'));
    }

    public function testListSkipsASetWhoseManifestBelongsToAnotherSet(): void
    {
        $manifest = $this->service()->create(withFiles: false)->manifest;
        $this->now = $this->now->modify('+1 hour');
        $other = $this->service()->create(withFiles: false)->manifest;
        copy($this->setFile($manifest, 'manifest.json'), $this->setFile($other, 'manifest.json'));

        $this->assertEquals([$manifest], $this->service()->list()->manifests);
    }

    public function testListSkipsASetWhoseManifestDateCannotBeParsed(): void
    {
        $manifest = $this->service()->create(withFiles: false)->manifest;
        $this->now = $this->now->modify('+1 hour');
        $broken = $this->service()->create(withFiles: false)->manifest;
        $fields = json_decode((string) file_get_contents($this->setFile($broken, 'manifest.json')), associative: true);
        file_put_contents(
            $this->setFile($broken, 'manifest.json'),
            json_encode(['createdAt' => $fields['createdAt'] . "\0"] + $fields),
        );

        $this->assertEquals([$manifest], $this->service()->list()->manifests);
    }

    public function testTheFilesArchiverIsOnlyResolvedWhenFilesAreArchivedOrRestored(): void
    {
        $service = $this->service(archiver: static fn(): FilesArchiver => throw new RuntimeException(
            'Unsupported storage type: ftp',
        ));

        $manifest = $service->create(withFiles: false)->manifest;
        $this->assertEquals([$manifest], $service->list()->manifests);
        $this->assertSame([], $service->prune(new RetentionPolicy(keepLast: 1, keepDays: null), dryRun: false));
        $service->restore($manifest->id, new RestoreOptions(forceVersion: true));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported storage type: ftp');
        $service->create(withFiles: true);
    }

    public function testARestoreRefreshesTheConfigurationCaches(): void
    {
        $manifest = $this->service()->create(withFiles: false)->manifest;
        $configuration = $this->createMock(Configuration::class);
        $configuration->expects($this->once())->method('refreshStorageCaches');
        $keys = TableKeys::fromSchema(new DatabaseSchema(new SqliteDialect()));

        new BackupService(
            new StorageBackupStorage(new FilesystemStorage($this->root . '/sets')),
            new ManifestSigner(new SigningKey($this->root . '/backup.key')),
            new DatabaseDumper(
                $this->configuration,
                new DatabaseHelper($this->configuration),
                $keys,
                DatabaseFamily::Sqlite,
            ),
            new DatabaseRestorer($this->configuration, DatabaseFamily::Sqlite, $keys),
            static fn(): FilesArchiver => new FilesArchiver([]),
            $configuration,
            DatabaseFamily::Sqlite,
        )->restore($manifest->id, new RestoreOptions(forceVersion: true));
    }
}
