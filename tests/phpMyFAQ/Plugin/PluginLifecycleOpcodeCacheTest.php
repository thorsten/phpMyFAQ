<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Setup\Migration\MigrationExecutor;
use phpMyFAQ\Setup\Migration\MigrationTracker;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The lifecycle manager drops the cached opcodes of a plugin's PHP files after every transition that
 * changes which code runs.
 */
#[CoversClass(PluginLifecycleManager::class)]
#[CoversClass(PluginOpcodeCache::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginLifecycleOpcodeCacheTest extends TestCase
{
    use PluginFixtures;
    use SqliteDatabaseType;
    use TestDatabaseTrait;

    private Configuration $configuration;

    /** @var list<string> */
    private array $invalidated = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
    }

    private function manager(): PluginLifecycleManager
    {
        $tracker = new MigrationTracker($this->configuration);
        $invalidated = &$this->invalidated;

        return new PluginLifecycleManager(
            $this->configuration,
            new PluginRepository($this->configuration),
            new PluginIntegrity(),
            new PluginLoader($this->configuration, new Logger('plugin-test')),
            new PluginMigrations($this->configuration, $tracker, new MigrationExecutor($this->configuration, $tracker)),
            new DatabasePluginRights(new BasicPermission($this->configuration)),
            new Filesystem(),
            new Logger('plugin-test'),
            $this->pluginRoot,
            '4.3.0',
            new PluginOpcodeCache(new Logger('plugin-test'), static function (string $file) use (&$invalidated): bool {
                $invalidated[] = $file;

                return true;
            }),
        );
    }

    /**
     * @return list<string>
     */
    private function phpFilesOf(PluginManifest $manifest): array
    {
        $files = [];
        foreach (array_keys($manifest->files) as $relativePath) {
            if (str_ends_with($relativePath, '.php')) {
                $files[] = $manifest->directory . '/' . $relativePath;
            }
        }

        return $files;
    }

    public function testEveryTransitionThatChangesTheRunningCodeInvalidatesThePhpFiles(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name);
        $files = $this->phpFilesOf($manifest);
        $this->assertNotSame([], $files);

        $this->assertTrue($this->manager()->install($name)->succeeded());
        $this->assertSame($files, $this->invalidated);

        $this->invalidated = [];
        $this->assertTrue($this->manager()->activate($name)->succeeded());
        $this->assertSame($files, $this->invalidated);

        $this->invalidated = [];
        $this->assertTrue($this->manager()->deactivate($name)->succeeded());
        $this->assertSame([], $this->invalidated);

        $this->invalidated = [];
        $this->writeManifest($name, ['version' => '1.1.0']);
        $this->assertTrue($this->manager()->update($name)->succeeded());
        $this->assertSame($this->phpFilesOf(PluginManifest::fromFile($manifest->directory . '/plugin.json')), $this->invalidated);

        $this->invalidated = [];
        $this->assertTrue($this->manager()->uninstall($name)->succeeded());
        $this->assertSame($files, $this->invalidated);
    }

    public function testARefusedTransitionInvalidatesNothing(): void
    {
        $name = $this->uniquePluginName();
        $this->writePlugin($name, ['phpmyfaq' => '>=9.0']);

        $this->assertFalse($this->manager()->install($name)->succeeded());
        $this->assertSame([], $this->invalidated);
    }
}
