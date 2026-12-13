<?php

declare(strict_types=1);

namespace phpMyFAQ\Command;

use Closure;
use phpMyFAQ\Backup\BackupException;
use phpMyFAQ\Backup\BackupId;
use phpMyFAQ\Backup\BackupListing;
use phpMyFAQ\Backup\BackupManifest;
use phpMyFAQ\Backup\BackupPart;
use phpMyFAQ\Backup\BackupService;
use phpMyFAQ\Backup\CreatedBackup;
use phpMyFAQ\Backup\FilesArchive;
use phpMyFAQ\Backup\DatabaseDump;
use phpMyFAQ\Backup\DatabaseDumper;
use phpMyFAQ\Backup\GzipWriter;
use phpMyFAQ\Backup\DatabaseFamily;
use phpMyFAQ\Backup\DatabaseRestorer;
use phpMyFAQ\Backup\InsertStatement;
use phpMyFAQ\Backup\FilesArchiver;
use phpMyFAQ\Backup\ManifestSigner;
use phpMyFAQ\Backup\RestoreOptions;
use phpMyFAQ\Backup\RestoreResult;
use phpMyFAQ\Backup\RetentionPolicy;
use phpMyFAQ\Backup\SigningKey;
use phpMyFAQ\Backup\SqlStatementReader;
use phpMyFAQ\Backup\StorageBackupStorage;
use phpMyFAQ\Backup\TableKeys;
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
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Environment;
use phpMyFAQ\Plugin\PluginDiscovery;
use phpMyFAQ\Plugin\PluginManager;
use phpMyFAQ\System;
use phpMyFAQ\Translation;
use phpMyFAQ\Database\DatabaseHelper;
use phpMyFAQ\Storage\FilesystemStorage;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(BackupCreateCommand::class)]
#[CoversClass(BackupListCommand::class)]
#[CoversClass(BackupRestoreCommand::class)]
#[CoversClass(BackupPruneCommand::class)]
#[UsesClass(BackupException::class)]
#[UsesClass(BackupId::class)]
#[UsesClass(BackupListing::class)]
#[UsesClass(BackupManifest::class)]
#[UsesClass(BackupPart::class)]
#[UsesClass(DatabaseDump::class)]
#[UsesClass(GzipWriter::class)]
#[UsesClass(BackupService::class)]
#[UsesClass(DatabaseDumper::class)]
#[UsesClass(DatabaseFamily::class)]
#[UsesClass(DatabaseRestorer::class)]
#[UsesClass(FilesArchiver::class)]
#[UsesClass(FilesArchive::class)]
#[UsesClass(CreatedBackup::class)]
#[UsesClass(InsertStatement::class)]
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
#[UsesClass(ManifestSigner::class)]
#[UsesClass(RestoreOptions::class)]
#[UsesClass(RestoreResult::class)]
#[UsesClass(RetentionPolicy::class)]
#[UsesClass(SigningKey::class)]
#[UsesClass(SqlStatementReader::class)]
#[UsesClass(StorageBackupStorage::class)]
#[UsesClass(TableKeys::class)]
#[UsesClass(DatabaseHelper::class)]
#[UsesClass(FilesystemStorage::class)]
final class BackupCommandsTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    private string $root;

    private BackupService $service;

    protected function setUp(): void
    {
        $this->configuration = $this->createTestConfiguration();
        $this->root = sys_get_temp_dir() . '/pmf-commands-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/sets', recursive: true);
        mkdir($this->root . '/images', recursive: true);
        $keys = new TableKeys([], []);
        $this->service = new BackupService(
            new StorageBackupStorage(new FilesystemStorage($this->root . '/sets')),
            new ManifestSigner(new SigningKey($this->root . '/backup.key')),
            new DatabaseDumper($this->configuration, new DatabaseHelper($this->configuration), $keys, DatabaseFamily::Sqlite),
            new DatabaseRestorer($this->configuration, DatabaseFamily::Sqlite, $keys),
            fn(): FilesArchiver => new FilesArchiver(['images' => $this->root . '/images']),
            $this->configuration,
            DatabaseFamily::Sqlite,
        );
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    /** @return Closure(): BackupService */
    private function lazyService(): Closure
    {
        return fn(): BackupService => $this->service;
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string> $answers
     */
    private function run_(Command $command, array $input = [], array $answers = [], bool $interactive = true): CommandTester
    {
        $tester = new CommandTester($command);
        $tester->setInputs($answers);
        $tester->execute($input, ['interactive' => $interactive, 'capture_stderr_separately' => true]);

        return $tester;
    }

    public function testABackupStorageThatCannotBeBuiltOnlyFailsTheBackupCommands(): void
    {
        $broken = static fn(): BackupService => throw new RuntimeException(
            'Missing required storage configuration key: storage.backup.s3.bucket',
        );
        $application = new Application();
        $application->addCommand(new BackupCreateCommand($broken));
        $application->addCommand(new BackupListCommand($broken));
        $application->addCommand(new BackupRestoreCommand($broken));
        $application->addCommand(new BackupPruneCommand($broken));

        $this->assertTrue($application->has('phpmyfaq:backup:list'));
        $commands = [
            'phpmyfaq:backup:create' => [],
            'phpmyfaq:backup:list' => [],
            'phpmyfaq:backup:restore' => ['id' => '20261208-133005-0a1b2c3d'],
            'phpmyfaq:backup:prune' => ['--keep-last' => '1'],
        ];
        foreach ($commands as $name => $input) {
            $tester = $this->run_($application->find($name), $input, interactive: false);
            $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $name);
            $this->assertStringContainsString('storage.backup.s3.bucket', $tester->getErrorOutput(), $name);
        }
    }

    public function testCreatePrintsTheIdAndTheParts(): void
    {
        $tester = $this->run_(new BackupCreateCommand($this->lazyService()), ['--with-files' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $id = $this->service->list()->manifests[0]->id->value;
        $this->assertStringContainsString($id, $tester->getDisplay());
        $this->assertStringContainsString('database.sql.gz', $tester->getDisplay());
        $this->assertStringContainsString('files.zip', $tester->getDisplay());
    }

    public function testCreateWarnsAboutFilesItLeftOutAndNamesThemWhenVerbose(): void
    {
        file_put_contents($this->root . '/images/screenshot.php.png', 'png');

        $quiet = $this->run_(new BackupCreateCommand($this->lazyService()), ['--with-files' => true]);
        $this->assertSame(Command::SUCCESS, $quiet->getStatusCode());
        $this->assertStringContainsString('1 file was left out', $quiet->getErrorOutput());
        $this->assertStringNotContainsString('screenshot.php.png', $quiet->getErrorOutput() . $quiet->getDisplay());

        $tester = new CommandTester(new BackupCreateCommand($this->lazyService()));
        $tester->execute(['--with-files' => true], [
            'capture_stderr_separately' => true,
            'verbosity' => OutputInterface::VERBOSITY_VERBOSE,
        ]);
        $this->assertStringContainsString('images/screenshot.php.png', $tester->getErrorOutput());
    }

    public function testListShowsSetsAsATableOrAsJson(): void
    {
        $empty = $this->run_(new BackupListCommand($this->lazyService()));
        $this->assertStringContainsString('No backups', $empty->getDisplay());

        $manifest = $this->service->create(withFiles: false)->manifest;

        $table = $this->run_(new BackupListCommand($this->lazyService()));
        $this->assertStringContainsString($manifest->id->value, $table->getDisplay());

        $json = $this->run_(new BackupListCommand($this->lazyService()), ['--format' => 'json']);
        $decoded = json_decode($json->getDisplay(), associative: true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($manifest->id->value, $decoded[0]['id']);
        $this->assertSame($manifest->totalSize(), $decoded[0]['size']);
        $this->assertSame(['database.sql.gz'], $decoded[0]['parts']);
    }

    public function testListWarnsAboutASetItCannotRead(): void
    {
        $manifest = $this->service->create(withFiles: false)->manifest;
        $set = glob($this->root . '/*/' . $manifest->id->value . '/manifest.json') ?: [];
        $this->assertCount(1, $set);
        file_put_contents($set[0], '{');

        $json = $this->run_(new BackupListCommand($this->lazyService()), ['--format' => 'json']);

        $this->assertSame(Command::SUCCESS, $json->getStatusCode());
        $this->assertSame([], json_decode($json->getDisplay(), associative: true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringContainsString($manifest->id->value, $json->getErrorOutput());
    }

    public function testListRefusesAnUnknownFormat(): void
    {
        $tester = $this->run_(new BackupListCommand($this->lazyService()), ['--format' => 'xml']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('xml', $tester->getErrorOutput());
        $this->assertStringContainsString('table', $tester->getErrorOutput());
        $this->assertStringContainsString('json', $tester->getErrorOutput());
    }

    public function testListSurvivesASetWithHostilePartSizes(): void
    {
        $good = $this->service->create(withFiles: false)->manifest;
        sleep(1);
        $hostile = $this->service->create(withFiles: false)->manifest;

        $file = $this->root . '/sets/' . $hostile->id->value . '/manifest.json';
        /** @var array{parts: list<array<string, mixed>>} $data */
        $data = json_decode((string) file_get_contents($file), associative: true, flags: JSON_THROW_ON_ERROR);
        $data['parts'] = [
            ['name' => 'one', 'size' => PHP_INT_MAX, 'sha256' => str_repeat('a', 64)],
            ['name' => 'two', 'size' => PHP_INT_MAX, 'sha256' => str_repeat('b', 64)],
        ];
        file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR));

        $json = $this->run_(new BackupListCommand($this->lazyService()), ['--format' => 'json']);
        $this->assertSame(Command::SUCCESS, $json->getStatusCode());
        $decoded = json_decode($json->getDisplay(), associative: true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(2, $decoded);
        $this->assertSame($hostile->id->value, $decoded[0]['id']);
        $this->assertNull($decoded[0]['size']);
        $this->assertSame($good->id->value, $decoded[1]['id']);
        $this->assertSame($good->totalSize(), $decoded[1]['size']);

        $table = $this->run_(new BackupListCommand($this->lazyService()));
        $this->assertSame(Command::SUCCESS, $table->getStatusCode());
        $this->assertStringContainsString($hostile->id->value, $table->getDisplay());
        $this->assertStringContainsString($good->id->value, $table->getDisplay());
    }

    public function testRestoreAsksBeforeItReplacesTheDatabase(): void
    {
        $manifest = $this->service->create(withFiles: false)->manifest;
        $this->configuration->getDb()->query("DELETE FROM faqconfig WHERE config_name = 'main.titleFAQ'");
        $arguments = ['id' => $manifest->id->value, '--force-version' => true];

        $declined = $this->run_(new BackupRestoreCommand($this->lazyService()), $arguments, ['no']);
        $this->assertSame(Command::FAILURE, $declined->getStatusCode());
        $this->assertFalse($this->titleExists());

        $confirmed = $this->run_(new BackupRestoreCommand($this->lazyService()), $arguments, ['yes']);
        $this->assertSame(Command::SUCCESS, $confirmed->getStatusCode());
        $this->assertTrue($this->titleExists());
    }

    public function testRestoreRunsWithoutAPromptWhenNotInteractive(): void
    {
        $manifest = $this->service->create(withFiles: false)->manifest;
        $this->configuration->getDb()->query("DELETE FROM faqconfig WHERE config_name = 'main.titleFAQ'");

        $tester = $this->run_(
            new BackupRestoreCommand($this->lazyService()),
            ['id' => $manifest->id->value, '--force-version' => true],
            interactive: false,
        );

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertTrue($this->titleExists());
    }

    public function testRestoreWithoutAnAnswerRestoresNothing(): void
    {
        // Cron or docker exec without -i: the question reads the end of the input, which means no.
        $manifest = $this->service->create(withFiles: false)->manifest;
        $this->configuration->getDb()->query("DELETE FROM faqconfig WHERE config_name = 'main.titleFAQ'");

        $tester = $this->run_(
            new BackupRestoreCommand($this->lazyService()),
            ['id' => $manifest->id->value, '--force-version' => true],
        );

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Nothing was restored', $tester->getErrorOutput());
        $this->assertFalse($this->titleExists());
    }

    public function testRestoreWithQuietRunsWithoutAPrompt(): void
    {
        $manifest = $this->service->create(withFiles: false)->manifest;
        $this->configuration->getDb()->query("DELETE FROM faqconfig WHERE config_name = 'main.titleFAQ'");
        $application = new Application();
        $application->setAutoExit(false);
        $application->addCommand(new BackupRestoreCommand($this->lazyService()));

        $tester = new ApplicationTester($application);
        $tester->run(
            ['command' => 'phpmyfaq:backup:restore', 'id' => $manifest->id->value, '--force-version' => true, '-q' => true],
            ['interactive' => true],
        );

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertTrue($this->titleExists());
    }

    public function testRestoreReportsARefusalOnStderrWithExitCodeOne(): void
    {
        $unknown = $this->run_(new BackupRestoreCommand($this->lazyService()), ['id' => '20200101-000000-00000000'], interactive: false);
        $this->assertSame(Command::FAILURE, $unknown->getStatusCode());
        $this->assertStringContainsString('no manifest', $unknown->getErrorOutput());

        $invalid = $this->run_(new BackupRestoreCommand($this->lazyService()), ['id' => '../etc'], interactive: false);
        $this->assertSame(Command::FAILURE, $invalid->getStatusCode());
        $this->assertStringContainsString('Invalid backup id', $invalid->getErrorOutput());
    }

    public function testRestoreWarnsWhenTheSignatureWasNotVerified(): void
    {
        $manifest = $this->service->create(withFiles: false)->manifest;
        unlink($this->root . '/backup.key');

        $tester = $this->run_(
            new BackupRestoreCommand($this->lazyService()),
            ['id' => $manifest->id->value, '--force-version' => true, '--skip-signature' => true],
            interactive: false,
        );

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('signature was not verified', $tester->getDisplay() . $tester->getErrorOutput());
    }

    public function testRestoreSaysBeforeTheQuestionThatTheSignatureWillNotBeVerified(): void
    {
        $manifest = $this->service->create(withFiles: false)->manifest;
        unlink($this->root . '/backup.key');

        $tester = $this->run_(
            new BackupRestoreCommand($this->lazyService()),
            ['id' => $manifest->id->value, '--force-version' => true, '--skip-signature' => true],
            ['no'],
        );

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('signature will not be verified', $tester->getErrorOutput());
        $this->assertStringContainsString('Nothing was restored', $tester->getErrorOutput());
    }

    public function testPruneNeedsALimitAndHonoursDryRun(): void
    {
        $this->service->create(withFiles: false);
        sleep(1);
        $newest = $this->service->create(withFiles: false)->manifest;

        $withoutLimit = $this->run_(new BackupPruneCommand($this->lazyService()));
        $this->assertSame(Command::FAILURE, $withoutLimit->getStatusCode());
        $this->assertStringContainsString('--keep-last', $withoutLimit->getErrorOutput());

        $notANumber = $this->run_(new BackupPruneCommand($this->lazyService()), ['--keep-last' => 'two']);
        $this->assertSame(Command::FAILURE, $notANumber->getStatusCode());

        $dryRun = $this->run_(new BackupPruneCommand($this->lazyService()), ['--keep-last' => '1', '--dry-run' => true]);
        $this->assertSame(Command::SUCCESS, $dryRun->getStatusCode());
        $this->assertCount(2, $this->service->list()->manifests);

        $real = $this->run_(new BackupPruneCommand($this->lazyService()), ['--keep-last' => '1']);
        $this->assertSame(Command::SUCCESS, $real->getStatusCode());
        $remaining = array_map(static fn(BackupManifest $manifest): string => $manifest->id->value, $this->service->list()->manifests);
        $this->assertSame([$newest->id->value], $remaining);
    }

    private function titleExists(): bool
    {
        $db = $this->configuration->getDb();
        $result = $db->query("SELECT config_value FROM faqconfig WHERE config_name = 'main.titleFAQ'");
        $row = $db->fetchArray($result);

        return is_array($row) && $row !== [];
    }

    public function testAKeyThatDisappearsWhileTheQuestionIsOpenFailsTheRestore(): void
    {
        $manifest = $this->service->create(withFiles: false)->manifest;
        $keyFile = $this->root . '/backup.key';
        // The key is there when the command decides to verify, and gone when it restores.
        $output = new class($keyFile) extends BufferedOutput {
            public function __construct(
                private readonly string $keyFile,
            ) {
                parent::__construct();
            }

            protected function doWrite(string $message, bool $newline): void
            {
                if (str_contains($message, 'Replace all data') && is_file($this->keyFile)) {
                    unlink($this->keyFile);
                }

                parent::doWrite($message, $newline);
            }
        };
        $answer = fopen('php://memory', 'rb+');
        fwrite($answer, "yes\n");
        rewind($answer);
        $command = new BackupRestoreCommand($this->lazyService());
        $input = new ArrayInput(
            ['id' => $manifest->id->value, '--force-version' => true, '--skip-signature' => true],
            $command->getDefinition(),
        );
        $input->setStream($answer);

        $this->assertSame(Command::FAILURE, $command->run($input, $output));
        $display = $output->fetch();
        $this->assertStringNotContainsString('signature will not be verified', $display);
        $this->assertStringContainsString('The restore failed', $display);
        $this->assertStringContainsString('backup.key', $display);
    }
}
