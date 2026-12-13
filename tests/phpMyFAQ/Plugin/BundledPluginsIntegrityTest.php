<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The hashes in the plugin.json of a bundled plugin are the gate of the plugin loader: after any
 * edit of a plugin file they must be computed again, otherwise the plugin can no longer be
 * installed. This test runs the real integrity check over every bundled plugin.
 */
#[CoversNothing]
final class BundledPluginsIntegrityTest extends TestCase
{
    /** Bundled plugins that already use the plugin API v2; a plugin missing here would go unguarded. */
    private const array MIGRATED = ['EnhancedExample', 'HelloWorld', 'ReadingTime'];

    /**
     * @return iterable<string, array{string}>
     */
    public static function bundledPlugins(): iterable
    {
        foreach (glob(PMF_ROOT_DIR . '/content/plugins/*', GLOB_ONLYDIR) ?: [] as $directory) {
            yield basename($directory) => [basename($directory)];
        }
    }

    #[DataProvider('bundledPlugins')]
    public function testTheCommittedHashesMatchTheFilesOfTheBundledPlugin(string $name): void
    {
        $directory = PMF_ROOT_DIR . '/content/plugins/' . $name;
        if (!is_file($directory . '/' . PluginManifest::FILE_NAME)) {
            $this->markTestSkipped(sprintf('Plugin "%s" has no plugin.json: it still uses the plugin API v1.', $name));
        }

        $result = new PluginIntegrity()->verify(PluginManifest::fromFile($directory . '/' . PluginManifest::FILE_NAME));

        $this->assertTrue(
            $result->passed(),
            sprintf(
                'The bundled plugin "%s" does not match the hashes in its plugin.json: %s Compute them again with '
                . '"php bin/console phpmyfaq:plugin:hash %s".',
                $name,
                implode(' ', $result->violations()),
                $directory,
            ),
        );
    }

    public function testEveryMigratedPluginIsGuarded(): void
    {
        foreach (self::MIGRATED as $name) {
            $this->assertFileExists(
                PMF_ROOT_DIR . '/content/plugins/' . $name . '/' . PluginManifest::FILE_NAME,
                sprintf('"%s" is listed as migrated but has no plugin.json.', $name),
            );
        }
    }
}
