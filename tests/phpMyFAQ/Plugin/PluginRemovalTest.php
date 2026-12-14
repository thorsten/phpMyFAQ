<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Configuration;
use phpMyFAQ\Setup\Migration\MigrationExecutor;
use phpMyFAQ\Setup\Migration\MigrationTracker;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(PluginRemoval::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginRemovalTest extends TestCase
{
    use PluginFixtures;
    use SqliteDatabaseType;
    use TestDatabaseTrait;

    public function testASettingThatCannotBeDeletedRefusesTheRemoval(): void
    {
        $database = $this->createTestConfiguration();
        $repository = new PluginRepository($database);
        $repository->add('ReadingTime', '1.0.0', str_repeat('a', 64));
        $tracker = new MigrationTracker($database);
        $settings = $this->createMock(Configuration::class);
        $settings->method('getAll')->willReturn([
            'plugin.reading-time.words' => '200',
            'plugin.reading-time-pro.words' => '300',
        ]);
        $settings->expects($this->once())->method('delete')->with('plugin.reading-time.words')->willReturn(false);
        $rights = $this->createMock(PluginRightsStore::class);
        $rights->expects($this->never())->method('removeAllOf');

        $outcome = new PluginRemoval(
            $settings,
            $repository,
            new PluginMigrations($database, $tracker, new MigrationExecutor($database, $tracker)),
            $rights,
            new PluginDirectory($this->pluginRoot, new Filesystem()),
            new NullLogger(),
        )->removeEverythingStoredFor('ReadingTime');

        $this->assertFalse($outcome->succeeded());
        $this->assertSame(LifecycleStep::Settings, $outcome->refusal()?->step);
        $this->assertInstanceOf(InstalledPlugin::class, $repository->find('ReadingTime'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function throwingConfigurationMethods(): iterable
    {
        yield 'reading the settings' => ['getAll'];
        yield 'deleting a setting' => ['delete'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('throwingConfigurationMethods')]
    public function testASettingsStoreThatThrowsRefusesTheRemoval(string $method): void
    {
        $database = $this->createTestConfiguration();
        $repository = new PluginRepository($database);
        $repository->add('ReadingTime', '1.0.0', str_repeat('a', 64));
        $tracker = new MigrationTracker($database);
        $settings = $this->createStub(Configuration::class);
        $settings->method('getAll')->willReturn(['plugin.reading-time.words' => '200']);
        $settings->method('delete')->willReturn(true);
        $settings->method($method)->willThrowException(new \phpMyFAQ\Core\Exception('SQLSTATE[HY000]: failed'));

        $outcome = new PluginRemoval(
            $settings,
            $repository,
            new PluginMigrations($database, $tracker, new MigrationExecutor($database, $tracker)),
            $this->createStub(PluginRightsStore::class),
            new PluginDirectory($this->pluginRoot, new Filesystem()),
            new NullLogger(),
        )->removeEverythingStoredFor('ReadingTime');

        $this->assertSame(LifecycleStep::Settings, $outcome->refusal()?->step);
        $this->assertInstanceOf(InstalledPlugin::class, $repository->find('ReadingTime'));
    }

    public function testAnEmptySlugRefusesTheRemovalBeforeAnythingIsDeleted(): void
    {
        $database = $this->createTestConfiguration();
        $tracker = new MigrationTracker($database);
        $settings = $this->createMock(Configuration::class);
        $settings->expects($this->never())->method('delete');
        $rights = $this->createMock(PluginRightsStore::class);
        $rights->expects($this->never())->method('removeAllOf');

        $outcome = new PluginRemoval(
            $settings,
            new PluginRepository($database),
            new PluginMigrations($database, $tracker, new MigrationExecutor($database, $tracker)),
            $rights,
            new PluginDirectory($this->pluginRoot, new Filesystem()),
            new NullLogger(),
        )->removeEverythingStoredFor('');

        $this->assertSame(LifecycleStep::Settings, $outcome->refusal()?->step);
    }

    public function testARightsStoreThatThrowsRefusesTheRemovalAtThePermissionsStepAndKeepsTheRegistryEntry(): void
    {
        $database = $this->createTestConfiguration();
        $repository = new PluginRepository($database);
        $repository->add('ReadingTime', '1.0.0', str_repeat('a', 64));
        $tracker = new MigrationTracker($database);
        $settings = $this->createStub(Configuration::class);
        $settings->method('getAll')->willReturn([]);
        $rights = $this->createStub(PluginRightsStore::class);
        $rights->method('removeAllOf')->willThrowException(new \RuntimeException('rights table locked'));

        $outcome = new PluginRemoval(
            $settings,
            $repository,
            new PluginMigrations($database, $tracker, new MigrationExecutor($database, $tracker)),
            $rights,
            new PluginDirectory($this->pluginRoot, new Filesystem()),
            new NullLogger(),
        )->removeEverythingStoredFor('ReadingTime');

        $this->assertSame(LifecycleStep::Permissions, $outcome->refusal()?->step);
        $this->assertStringContainsString('Uninstall it again', (string) $outcome->refusal()?->detail);
        $this->assertInstanceOf(InstalledPlugin::class, $repository->find('ReadingTime'));
    }
}
