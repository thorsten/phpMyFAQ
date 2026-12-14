<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Configuration;
use phpMyFAQ\Setup\Migration\MigrationExecutor;
use phpMyFAQ\Setup\Migration\MigrationInterface;
use phpMyFAQ\Setup\Migration\MigrationTracker;
use phpMyFAQ\Setup\Migration\Operations\OperationRecorder;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(PluginMigrations::class)]
#[CoversClass(ScopedPluginMigration::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginMigrationsTest extends TestCase
{
    use SqliteDatabaseType;
    use TestDatabaseTrait;

    private Configuration $configuration;

    private MigrationTracker $tracker;

    private PluginMigrations $migrations;

    private PluginManifest $manifest;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $this->tracker = new MigrationTracker($this->configuration);
        $this->migrations = new PluginMigrations(
            $this->configuration,
            $this->tracker,
            new MigrationExecutor($this->configuration, $this->tracker),
        );
        $this->manifest = PluginManifest::fromArray([
            'name' => 'ReadingTime',
            'version' => '2.0.0',
            'phpmyfaq' => '>=4.3',
            'entry' => 'phpMyFAQ\\Plugin\\ReadingTime\\ReadingTimePlugin',
        ], '/srv/plugins/ReadingTime');
    }

    private function migration(string $version, string $upSql, string $downSql): MigrationInterface
    {
        return new readonly class($version, $upSql, $downSql) implements MigrationInterface {
            public function __construct(
                private string $version,
                private string $upSql,
                private string $downSql,
            ) {
            }

            public function getVersion(): string
            {
                return $this->version;
            }

            public function getDependencies(): array
            {
                return [];
            }

            public function getDescription(): string
            {
                return 'Test migration ' . $this->version;
            }

            public function up(OperationRecorder $recorder): void
            {
                $recorder->addSql($this->upSql, 'up');
            }

            public function down(OperationRecorder $recorder): void
            {
                $recorder->addSql($this->downSql, 'down');
            }

            public function isReversible(): bool
            {
                return true;
            }
        };
    }

    /**
     * A migration of plugin code that throws from the given method.
     */
    private function throwingMigration(string $method): MigrationInterface
    {
        return new readonly class($method) implements MigrationInterface {
            public function __construct(
                private string $method,
            ) {
            }

            public function getVersion(): string
            {
                return $this->fail('getVersion', '1.0.0');
            }

            public function getDependencies(): array
            {
                return [];
            }

            public function getDescription(): string
            {
                return $this->fail('getDescription', 'Throwing migration');
            }

            public function up(OperationRecorder $recorder): void
            {
                $this->fail('up', '');
            }

            public function down(OperationRecorder $recorder): void
            {
                $this->fail('down', '');
            }

            public function isReversible(): bool
            {
                return true;
            }

            private function fail(string $method, string $value): string
            {
                if ($method === $this->method) {
                    throw new RuntimeException($method . '() of the plugin failed');
                }

                return $value;
            }
        };
    }

    private function tableExists(string $table): bool
    {
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '%s'",
            $db->escape($table),
        ));

        return is_object($db->fetchObject($result));
    }

    public function testUpRunsEachMigrationOnceAndTracksItUnderThePluginPrefix(): void
    {
        $first = $this->migration('1.0.0', 'CREATE TABLE faqplugin_rt (id INTEGER)', 'DROP TABLE faqplugin_rt');
        $second = $this->migration(
            '1.1.0',
            'CREATE TABLE faqplugin_rt_two (id INTEGER)',
            'DROP TABLE faqplugin_rt_two',
        );

        $this->assertNull($this->migrations->up($this->manifest, [$first]));
        // The second run would fail with "table already exists" if 1.0.0 ran again
        $this->assertNull($this->migrations->up($this->manifest, [$first, $second]));

        $this->assertTrue($this->tableExists('faqplugin_rt'));
        $this->assertTrue($this->tableExists('faqplugin_rt_two'));
        $this->assertTrue($this->tracker->isApplied('plugin.reading-time.1.0.0'));
        $this->assertTrue($this->tracker->isApplied('plugin.reading-time.1.1.0'));
        $this->assertFalse($this->tracker->isApplied('1.0.0'));
    }

    public function testUpStopsAtAFailingMigrationAndNamesIt(): void
    {
        $broken = $this->migration('1.0.0', 'CREATE TABLE', 'DROP TABLE faqplugin_rt');
        $never = $this->migration(
            '1.1.0',
            'CREATE TABLE faqplugin_rt_two (id INTEGER)',
            'DROP TABLE faqplugin_rt_two',
        );

        $error = $this->migrations->up($this->manifest, [$broken, $never]);

        $this->assertIsString($error);
        $this->assertStringContainsString('plugin.reading-time.1.0.0', $error);
        $this->assertFalse($this->tracker->isApplied('plugin.reading-time.1.0.0'));
        $this->assertFalse($this->tableExists('faqplugin_rt_two'));
    }

    public function testAMigrationKeyLongerThanTheTrackingColumnIsRefused(): void
    {
        $migration = $this->migration(
            str_repeat('9', 40),
            'CREATE TABLE faqplugin_rt (id INTEGER)',
            'DROP TABLE faqplugin_rt',
        );

        $error = $this->migrations->up($this->manifest, [$migration]);

        $this->assertIsString($error);
        $this->assertStringContainsString('50 characters', $error);
        $this->assertFalse($this->tableExists('faqplugin_rt'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidVersions(): iterable
    {
        yield 'empty' => [''];
        yield 'trailing newline' => ["1.0.0\n"];
        yield 'quote' => ["1.0.0'"];
        yield 'percent sign' => ['1.0.%'];
        yield 'leading dot' => ['.1.0.0'];
    }

    #[DataProvider('invalidVersions')]
    public function testAMigrationVersionThatIsNoPlainVersionIsRefused(string $version): void
    {
        $migration = $this->migration($version, 'CREATE TABLE faqplugin_rt (id INTEGER)', 'DROP TABLE faqplugin_rt');

        $error = $this->migrations->up($this->manifest, [$migration]);

        $this->assertIsString($error);
        $this->assertStringContainsString('version', $error);
        $this->assertFalse($this->tableExists('faqplugin_rt'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function throwingMethods(): iterable
    {
        yield 'getVersion' => ['getVersion'];
        yield 'getDescription' => ['getDescription'];
        yield 'up' => ['up'];
    }

    #[DataProvider('throwingMethods')]
    public function testWhatAMigrationThrowsOnTheWayUpBecomesAnError(string $method): void
    {
        $error = $this->migrations->up($this->manifest, [$this->throwingMigration($method)]);

        $this->assertIsString($error);
        $this->assertStringContainsString($method . '() of the plugin failed', $error);
    }

    public function testWhatAMigrationThrowsOnTheWayDownBecomesAnErrorAndKeepsItsRecord(): void
    {
        $migration = $this->throwingMigration('down');
        $this->assertNull($this->migrations->up($this->manifest, [$migration]));

        $error = $this->migrations->down($this->manifest, [$migration]);

        $this->assertIsString($error);
        $this->assertStringContainsString('down() of the plugin failed', $error);
        $this->assertTrue($this->tracker->isApplied('plugin.reading-time.1.0.0'));
    }

    public function testDownRevertsAppliedMigrationsInReverseOrder(): void
    {
        $first = $this->migration('1.0.0', 'CREATE TABLE faqplugin_rt (id INTEGER)', 'DROP TABLE faqplugin_rt');
        $second = $this->migration(
            '1.1.0',
            'CREATE TABLE faqplugin_rt_two (id INTEGER)',
            // Fails unless faqplugin_rt still exists: proves 1.1.0 is reverted before 1.0.0
            'INSERT INTO faqplugin_rt (id) VALUES (1)',
        );
        $notApplied = $this->migration(
            '1.2.0',
            'CREATE TABLE faqplugin_rt_three (id INTEGER)',
            'DROP TABLE faqplugin_rt_three',
        );
        $this->migrations->up($this->manifest, [$first, $second]);

        $this->assertNull($this->migrations->down($this->manifest, [$first, $second, $notApplied]));

        $this->assertFalse($this->tableExists('faqplugin_rt'));
        $this->assertFalse($this->tracker->isApplied('plugin.reading-time.1.0.0'));
        $this->assertFalse($this->tracker->isApplied('plugin.reading-time.1.1.0'));
    }

    public function testDownStopsAtAFailingMigrationAndKeepsItsRecord(): void
    {
        $migration = $this->migration(
            '1.0.0',
            'CREATE TABLE faqplugin_rt (id INTEGER)',
            'DROP TABLE faqplugin_missing',
        );
        $this->migrations->up($this->manifest, [$migration]);

        $error = $this->migrations->down($this->manifest, [$migration]);

        $this->assertIsString($error);
        $this->assertStringContainsString('plugin.reading-time.1.0.0', $error);
        $this->assertTrue($this->tracker->isApplied('plugin.reading-time.1.0.0'));
    }

    public function testForgetRemovesOnlyTheRecordsOfThatPlugin(): void
    {
        $this->migrations->up($this->manifest, [
            $this->migration('1.0.0', 'CREATE TABLE faqplugin_rt (id INTEGER)', 'DROP TABLE faqplugin_rt'),
        ]);
        $this->tracker->recordMigration('plugin.reading-time-pro.1.0.0');
        $this->tracker->recordMigration('plugin.readingtime.1.0.0');
        $this->tracker->recordMigration('plugin.reading_time.1.0.0');
        $this->tracker->recordMigration('4.3.0-dev');

        $this->assertTrue($this->migrations->forget('reading-time'));

        $this->assertFalse($this->tracker->isApplied('plugin.reading-time.1.0.0'));
        $this->assertTrue($this->tracker->isApplied('plugin.reading-time-pro.1.0.0'));
        $this->assertTrue($this->tracker->isApplied('plugin.readingtime.1.0.0'));
        $this->assertTrue($this->tracker->isApplied('plugin.reading_time.1.0.0'));
        $this->assertTrue($this->tracker->isApplied('4.3.0-dev'));
    }

    public function testForgettingNothingSucceedsAndAnEmptySlugForgetsNothing(): void
    {
        $this->tracker->ensureTableExists();
        $this->tracker->recordMigration('4.3.0-dev');

        $this->assertTrue($this->migrations->forget('reading-time'));
        $this->assertFalse($this->migrations->forget(''));
        $this->assertTrue($this->tracker->isApplied('4.3.0-dev'));
    }

    private function throwingConfiguration(): Configuration
    {
        $databaseDriver = $this->createStub(\phpMyFAQ\Database\DatabaseDriver::class);
        $databaseDriver->method('escape')->willReturnArgument(0);
        $databaseDriver->method('query')->willThrowException(new \phpMyFAQ\Core\Exception('SQLSTATE[HY000]: failed'));
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($databaseDriver);

        return $configuration;
    }

    public function testAThrowingDriverMakesEveryOperationReportFailure(): void
    {
        $configuration = $this->throwingConfiguration();
        $tracker = new MigrationTracker($configuration);
        $migrations = new PluginMigrations($configuration, $tracker, new MigrationExecutor($configuration, $tracker));
        $migration = $this->migration('1.0.0', 'CREATE TABLE faqplugin_rt (id INTEGER)', 'DROP TABLE faqplugin_rt');

        $this->assertIsString($migrations->up($this->manifest, [$migration]));
        $this->assertIsString($migrations->down($this->manifest, [$migration]));
        $this->assertFalse($migrations->forget('reading-time'));
    }

    public function testNoMigrationsMeansNothingFailsAndNoTrackingTableIsNeeded(): void
    {
        $this->assertNull($this->migrations->up($this->manifest, []));
        $this->assertFalse($this->tracker->tableExists());
    }

    public function testForgettingRecordsOfADatabaseWithoutTrackingTableSucceeds(): void
    {
        $this->assertFalse($this->tracker->tableExists());

        $this->assertTrue($this->migrations->forget('reading-time'));
    }

    public function testTheScopedMigrationHasNoDependenciesAndTakesItsReversibilityFromTheMigration(): void
    {
        $migration = $this->migration('1.0.0', 'CREATE TABLE faqplugin_rt (id INTEGER)', 'DROP TABLE faqplugin_rt');

        $scoped = new ScopedPluginMigration('reading-time', $migration);

        $this->assertSame([], $scoped->getDependencies());
        $this->assertTrue($scoped->isReversible());
        $this->assertSame('plugin.reading-time.1.0.0', $scoped->getVersion());
    }
}
