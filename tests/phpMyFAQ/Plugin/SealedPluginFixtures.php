<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

/**
 * Plugins of PluginFixtures whose plugin.json carries the hashes of their files, as the integrity
 * check requires.
 */
trait SealedPluginFixtures
{
    use PluginFixtures;

    /**
     * @param array<string, string> $files further files, relative path (sub-directories allowed) => contents
     * @param array<string, mixed> $manifest keys that replace the defaults of plugin.json
     * @return string the plugin directory
     */
    private function writeSealedPlugin(string $name, array $files = [], array $manifest = []): string
    {
        $this->writePlugin($name, $manifest);

        $directory = $this->pluginRoot . '/' . $name;
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname($directory . '/' . $path))) {
                mkdir(dirname($directory . '/' . $path), 0o777, true);
            }

            file_put_contents($directory . '/' . $path, $contents);
        }

        $this->seal($name, $manifest);

        return $directory;
    }

    /**
     * Rewrites plugin.json with the hashes of the files that are in the directory right now.
     *
     * @param array<string, mixed> $manifest keys that replace the defaults, "files" included
     */
    private function seal(string $name, array $manifest = []): void
    {
        $this->writeManifest($name, [
            'files' => PluginFileHashes::compute($this->pluginRoot . '/' . $name),
            ...$manifest,
        ]);
    }
}
