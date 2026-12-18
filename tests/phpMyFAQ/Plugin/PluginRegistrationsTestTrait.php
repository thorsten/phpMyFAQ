<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Configuration;
use PHPUnit\Framework\Attributes\After;
use ReflectionProperty;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Builds manifests in a temporary plugin directory and a PluginManager that reports given
 * registrations, without loading any plugin from disk or from the database.
 */
trait PluginRegistrationsTestTrait
{
    /** @var list<string> */
    private array $temporaryPluginRoots = [];

    protected function manifest(string $name, PluginCapability ...$capabilities): PluginManifest
    {
        $root = sys_get_temp_dir() . '/pmf-plugin-' . bin2hex(random_bytes(6));
        mkdir($root . '/' . $name, 0o755, true);
        $this->temporaryPluginRoots[] = $root;

        return PluginManifest::fromArray([
            'name' => $name,
            'version' => '1.0.0',
            'description' => 'Fixture plugin',
            'author' => 'phpMyFAQ Team',
            'phpmyfaq' => '>=4.3 <5.0',
            'entry' => 'phpMyFAQ\\Plugin\\' . $name . '\\' . $name . 'Plugin',
            'capabilities' => array_map(
                static fn(PluginCapability $capability): string => $capability->value,
                array_values($capabilities),
            ),
        ], (string) realpath($root . '/' . $name));
    }

    /**
     * The manifest with the "files" block of its directory as it is now: language files and
     * templates are plugin code and served only when plugin.json lists them with their hash.
     */
    protected function withListedFiles(PluginManifest $manifest): PluginManifest
    {
        return PluginManifest::fromArray([
            'name' => $manifest->name,
            'version' => $manifest->version,
            'phpmyfaq' => $manifest->phpMyFaqRange,
            'entry' => $manifest->entry,
            'capabilities' => array_map(
                static fn(PluginCapability $capability): string => $capability->value,
                $manifest->capabilities,
            ),
            'files' => PluginFileHashes::compute($manifest->directory),
        ], $manifest->directory);
    }

    /**
     * A manager that counts as loaded and reports exactly these registrations. It never touches
     * the database. Template extension subscribers are NOT wired on it: wiring happens while
     * loading; tests of triggerEvent() use a real manager and PluginFixtures.
     */
    protected function pluginManagerWith(PluginRegistrations ...$registrations): PluginManager
    {
        $pluginManager = new PluginManager(
            $this->createStub(Configuration::class),
            '/nonexistent-plugin-directory',
            '4.3.0',
            new EventDispatcher(),
        );

        $byName = [];
        foreach ($registrations as $registration) {
            $byName[$registration->manifest->name] = $registration;
        }

        new ReflectionProperty(PluginManager::class, 'registrations')->setValue($pluginManager, $byName);
        new ReflectionProperty(PluginManager::class, 'loaded')->setValue($pluginManager, true);

        return $pluginManager;
    }

    #[After]
    protected function removeTemporaryPluginRoots(): void
    {
        new Filesystem()->remove($this->temporaryPluginRoots);
        $this->temporaryPluginRoots = [];
    }
}
