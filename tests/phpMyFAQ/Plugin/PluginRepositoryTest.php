<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

#[CoversClass(PluginRepository::class)]
#[CoversClass(InstalledPlugin::class)]
#[CoversClass(PluginTimestamps::class)]
#[CoversClass(PluginState::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginRepositoryTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    private PluginRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $this->repository = new PluginRepository($this->configuration);
    }

    public function testANewPluginIsStoredAsInstalled(): void
    {
        $this->assertTrue($this->repository->add('ReadingTime', '2.0.0', str_repeat('a', 64)));

        $installed = $this->repository->find('ReadingTime');

        $this->assertInstanceOf(InstalledPlugin::class, $installed);
        $this->assertSame('ReadingTime', $installed->name);
        $this->assertSame('2.0.0', $installed->version);
        $this->assertSame(PluginState::Installed, $installed->state);
        $this->assertSame(str_repeat('a', 64), $installed->manifestHash);
        $this->assertSame('', $installed->deactivationReason);
        $this->assertSame(0, $installed->loadFailures);
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(DATE_ATOM, $installed->timestamps->installedAt));
        $this->assertSame($installed->timestamps->installedAt, $installed->timestamps->updatedAt);
    }

    public function testAnUnknownPluginIsNotFound(): void
    {
        $this->assertNull($this->repository->find('Missing'));
    }

    public function testTheSameNameCannotBeAddedTwice(): void
    {
        $this->assertTrue($this->repository->add('ReadingTime', '2.0.0', str_repeat('a', 64)));
        $this->assertFalse($this->repository->add('ReadingTime', '2.1.0', str_repeat('b', 64)));
        $this->assertSame('2.0.0', $this->repository->find('ReadingTime')?->version);
    }

    public function testPluginsAreListedByNameAndActiveOnesSeparately(): void
    {
        $this->repository->add('Zeta', '1.0.0', str_repeat('a', 64));
        $this->repository->add('Alpha', '1.0.0', str_repeat('b', 64));
        $this->repository->add('Beta', '1.0.0', str_repeat('c', 64));
        $this->repository->changeState('Zeta', PluginState::Active);
        $this->repository->changeState('Beta', PluginState::Deactivated, 'Requires phpMyFAQ >=9.0');

        $names = static fn(array $plugins): array => array_map(
            static fn(InstalledPlugin $plugin): string => $plugin->name,
            $plugins,
        );

        $this->assertSame(['Alpha', 'Beta', 'Zeta'], $names($this->repository->all()));
        $this->assertSame(['Zeta'], $names($this->repository->active()));
    }

    public function testAStateChangeStoresTheReason(): void
    {
        $this->repository->add('ReadingTime', '2.0.0', str_repeat('a', 64));

        $this->assertTrue($this->repository->changeState('ReadingTime', PluginState::Deactivated, "It's broken"));

        $installed = $this->repository->find('ReadingTime');
        $this->assertSame(PluginState::Deactivated, $installed?->state);
        $this->assertSame("It's broken", $installed?->deactivationReason);

        $this->assertTrue($this->repository->changeState('ReadingTime', PluginState::Active));
        $this->assertSame('', $this->repository->find('ReadingTime')?->deactivationReason);
    }

    public function testAVeryLongReasonIsCutToTheColumnLength(): void
    {
        $this->repository->add('ReadingTime', '2.0.0', str_repeat('a', 64));

        $this->repository->changeState('ReadingTime', PluginState::Deactivated, str_repeat('x', 400));

        $this->assertSame(255, strlen((string) $this->repository->find('ReadingTime')?->deactivationReason));
    }

    public function testAReasonIsNotCutInsideAMultiByteCharacter(): void
    {
        $this->repository->add('ReadingTime', '2.0.0', str_repeat('a', 64));
        // 253 bytes, then a 4-byte character across the cut at 255 bytes
        $reason = str_repeat('x', 253) . "\u{1F600}" . 'tail';

        $this->repository->changeState('ReadingTime', PluginState::Deactivated, $reason);

        $stored = (string) $this->repository->find('ReadingTime')?->deactivationReason;
        $this->assertTrue(mb_check_encoding($stored, 'UTF-8'));
        $this->assertSame(str_repeat('x', 253), $stored);
    }

    public function testAReasonWithInvalidUtf8IsStoredAsValidUtf8(): void
    {
        $this->repository->add('ReadingTime', '2.0.0', str_repeat('a', 64));

        $this->repository->changeState('ReadingTime', PluginState::Deactivated, "Broken \xC3\x28 byte in /tmp/\xFF.php");

        $stored = (string) $this->repository->find('ReadingTime')?->deactivationReason;
        $this->assertTrue(mb_check_encoding($stored, 'UTF-8'));
        $this->assertSame("Broken \u{FFFD}( byte in /tmp/\u{FFFD}.php", $stored);
    }

    public function testAVersionChangeStoresTheNewHash(): void
    {
        $this->repository->add('ReadingTime', '2.0.0', str_repeat('a', 64));

        $this->assertTrue($this->repository->changeVersion('ReadingTime', '2.1.0', str_repeat('b', 64)));

        $installed = $this->repository->find('ReadingTime');
        $this->assertSame('2.1.0', $installed?->version);
        $this->assertSame(str_repeat('b', 64), $installed?->manifestHash);
        $this->assertSame(PluginState::Installed, $installed?->state);
    }

    public function testLoadFailuresAreCountedAndReset(): void
    {
        $this->repository->add('ReadingTime', '2.0.0', str_repeat('a', 64));

        $this->assertSame(1, $this->repository->recordLoadFailure('ReadingTime'));
        $this->assertSame(2, $this->repository->recordLoadFailure('ReadingTime'));
        $this->assertTrue($this->repository->resetLoadFailures('ReadingTime'));
        $this->assertSame(0, $this->repository->find('ReadingTime')?->loadFailures);
    }

    public function testAFailureOfAnUnknownPluginCountsAsZero(): void
    {
        $this->assertSame(0, $this->repository->recordLoadFailure('Missing'));
    }

    public function testAPluginIsRemoved(): void
    {
        $this->repository->add('ReadingTime', '2.0.0', str_repeat('a', 64));

        $this->assertTrue($this->repository->remove('ReadingTime'));
        $this->assertNull($this->repository->find('ReadingTime'));
    }

    /**
     * Contract change (Task 2.4, fix round 3): a lookup that cannot read the table throws instead of
     * answering "no plugins", so a lifecycle transition never mistakes it for "not installed". Only
     * active(), which the bootstrap calls before the 4.3 migration may have run, stays lenient.
     */
    public function testAMissingTableMakesLookupsThrowWhileActiveStaysLenient(): void
    {
        $this->configuration->getDb()->query('DROP TABLE faqplugins');

        $this->assertReadFails(fn(): array => $this->repository->all());
        $this->assertReadFails(fn(): ?InstalledPlugin => $this->repository->find('ReadingTime'));
        $this->assertReadFails(fn(): ?InstalledPlugin => $this->repository->findBySlug('reading-time'));
        $this->assertSame([], $this->repository->active());
        $this->assertFalse($this->repository->add('ReadingTime', '2.0.0', str_repeat('a', 64)));
        $this->assertSame(0, $this->repository->recordLoadFailure('ReadingTime'));
    }

    private function assertReadFails(callable $read): void
    {
        try {
            $read();
            $this->fail('The failed read was answered.');
        } catch (PluginRegistryUnreadable $pluginRegistryUnreadable) {
            $this->assertStringContainsString('faqplugins', $pluginRegistryUnreadable->getMessage());
        }
    }

    public function testARowWithAnUnknownStateIsSkipped(): void
    {
        $this->repository->add('ReadingTime', '2.0.0', str_repeat('a', 64));
        $this->configuration->getDb()->query("UPDATE faqplugins SET state = 'exploded' WHERE name = 'ReadingTime'");

        $this->assertSame([], $this->repository->all());
        $this->assertNull($this->repository->find('ReadingTime'));
    }

    public function testASecondNameWithTheSameSlugIsRefused(): void
    {
        $this->assertTrue($this->repository->add('ABc', '1.0.0', str_repeat('a', 64)));
        $this->assertFalse($this->repository->add('Abc', '1.0.0', str_repeat('b', 64)));

        $this->assertNull($this->repository->find('Abc'));
        $this->assertCount(1, $this->repository->all());
    }

    public function testAPluginIsFoundBySlug(): void
    {
        $this->repository->add('ReadingTime', '2.0.0', str_repeat('a', 64));

        $this->assertSame('ReadingTime', $this->repository->findBySlug('reading-time')?->name);
        $this->assertNull($this->repository->findBySlug('missing'));
    }

    public function testASlugOfAnUnreadableRowStillBlocksTheName(): void
    {
        $this->repository->add('ABc', '1.0.0', str_repeat('a', 64));
        $this->configuration->getDb()->query("UPDATE faqplugins SET state = 'exploded' WHERE name = 'ABc'");

        $this->assertFalse($this->repository->add('Abc', '1.0.0', str_repeat('b', 64)));
    }

    public function testASkippedRowIsLogged(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ($level === 'warning') {
                    $this->warnings[] = (string) $message;
                }
            }
        };
        $repository = new PluginRepository($this->configuration, $logger);
        $repository->add('ReadingTime', '2.0.0', str_repeat('a', 64));
        $this->configuration->getDb()->query("UPDATE faqplugins SET state = 'exploded' WHERE name = 'ReadingTime'");

        $this->assertSame([], $repository->all());
        $this->assertCount(1, $logger->warnings);
    }

    public function testAnInjectionAttemptInANameIsStoredAsText(): void
    {
        $name = "x'; DROP TABLE faqplugins; --";

        $this->assertTrue($this->repository->add($name, '1.0.0', str_repeat('a', 64)));
        $this->assertSame($name, $this->repository->find($name)?->name);
    }

    public function testAddFailsClosedWhenTheStoredNamesCannotBeRead(): void
    {
        $statements = [];
        $databaseDriver = $this->createStub(DatabaseDriver::class);
        $databaseDriver->method('escape')->willReturnArgument(0);
        $databaseDriver
            ->method('query')
            ->willReturnCallback(static function (string $query) use (&$statements): bool {
                $statements[] = $query;

                return !str_starts_with($query, 'SELECT');
            });
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($databaseDriver);

        $this->assertFalse(new PluginRepository($configuration)->add('ReadingTime', '2.0.0', str_repeat('a', 64)));
        $this->assertSame([], array_filter($statements, static fn(string $query): bool => str_starts_with($query, 'INSERT')));
    }

    public function testWritesReportFailureWhenTheTableIsMissing(): void
    {
        $this->configuration->getDb()->query('DROP TABLE faqplugins');

        $this->assertFalse($this->repository->changeState('ReadingTime', PluginState::Active));
        $this->assertFalse($this->repository->changeVersion('ReadingTime', '2.1.0', str_repeat('b', 64)));
        $this->assertFalse($this->repository->resetLoadFailures('ReadingTime'));
        $this->assertSame(0, $this->repository->recordLoadFailure('ReadingTime'));
        $this->assertFalse($this->repository->remove('ReadingTime'));
    }

    public function testWritesToAnUnknownPluginReportTheStatementAsRun(): void
    {
        $this->assertTrue($this->repository->changeState('Missing', PluginState::Active));
        $this->assertTrue($this->repository->remove('Missing'));
        $this->assertNull($this->repository->find('Missing'));
    }

    public function testAStateChangeUpdatesOnlyTheUpdateTime(): void
    {
        $this->repository->add('ReadingTime', '2.0.0', str_repeat('a', 64));
        $this->configuration->getDb()->query(
            "UPDATE faqplugins SET installed_at = '2020-01-01T00:00:00+00:00', updated_at = '2020-01-01T00:00:00+00:00'",
        );

        $this->repository->changeState('ReadingTime', PluginState::Active);

        $installed = $this->repository->find('ReadingTime');
        $this->assertSame('2020-01-01T00:00:00+00:00', $installed?->timestamps->installedAt);
        $this->assertNotSame('2020-01-01T00:00:00+00:00', $installed?->timestamps->updatedAt);
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(DATE_ATOM, (string) $installed?->timestamps->updatedAt));
    }

    public function testFindBySlugSkipsARowWithAnUnknownState(): void
    {
        $this->repository->add('ReadingTime', '2.0.0', str_repeat('a', 64));
        $this->configuration->getDb()->query("UPDATE faqplugins SET state = 'exploded'");

        $this->assertNull($this->repository->findBySlug('reading-time'));
    }

    // ---- throwing drivers (fix round 2) ----------------------------------------------------

    private function throwingRepository(\Monolog\Handler\TestHandler $handler): PluginRepository
    {
        $databaseDriver = $this->createStub(DatabaseDriver::class);
        $databaseDriver->method('escape')->willReturnArgument(0);
        $databaseDriver
            ->method('query')
            ->willThrowException(new \phpMyFAQ\Core\Exception('SQLSTATE[HY000]: database is locked'));
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($databaseDriver);

        return new PluginRepository($configuration, new \Monolog\Logger('repository', [$handler]));
    }

    /**
     * Every driver but Sqlite3 throws on a failed statement. Lookups throw PluginRegistryUnreadable
     * with the driver's exception as previous; active() and the writes keep their failure values.
     */
    public function testLookupsThrowAndTheRestKeepsItsFailureValueOnAThrowingDriver(): void
    {
        $handler = new \Monolog\Handler\TestHandler();
        $repository = $this->throwingRepository($handler);
        $hash = str_repeat('c', 64);

        $this->assertReadFails(fn(): array => $repository->all());
        $this->assertReadFails(fn(): ?InstalledPlugin => $repository->find('ReadingTime'));
        $this->assertReadFails(fn(): ?InstalledPlugin => $repository->findBySlug('reading-time'));
        try {
            $repository->find('ReadingTime');
        } catch (PluginRegistryUnreadable $pluginRegistryUnreadable) {
            $this->assertInstanceOf(\phpMyFAQ\Core\Exception::class, $pluginRegistryUnreadable->getPrevious());
        }
        $this->assertSame([], $repository->active());
        $this->assertFalse($repository->add('ReadingTime', '2.0.0', $hash));
        $this->assertFalse($repository->changeState('ReadingTime', PluginState::Active));
        $this->assertFalse($repository->changeVersion('ReadingTime', '2.1.0', $hash));
        $this->assertSame(0, $repository->recordLoadFailure('ReadingTime'));
        $this->assertFalse($repository->resetLoadFailures('ReadingTime'));
        $this->assertFalse($repository->remove('ReadingTime'));

        $this->assertTrue($handler->hasWarningThatContains('faqplugins'));
        foreach ($handler->getRecords() as $record) {
            $this->assertStringNotContainsString($hash, json_encode($record->context, JSON_THROW_ON_ERROR));
        }
    }

    public function testAFailedWriteOnThePdoSqliteDriverReturnsFalse(): void
    {
        $configuration = new Configuration($this->connectToTestDatabaseCopy(new \phpMyFAQ\Database\PdoSqlite()));
        $repository = new PluginRepository($configuration);
        $this->assertTrue($repository->add('ReadingTime', '2.0.0', str_repeat('a', 64)));
        $configuration->getDb()->query(
            "CREATE TRIGGER block_update BEFORE UPDATE ON faqplugins BEGIN SELECT RAISE(ABORT, 'blocked'); END",
        );

        $this->assertFalse($repository->changeState('ReadingTime', PluginState::Active));
        $this->assertSame(PluginState::Installed, $repository->find('ReadingTime')?->state);
    }
}
