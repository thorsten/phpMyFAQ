<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

/**
 * A manifest for a plugin directory a test filled by hand, whose "files" block lists what is in
 * the directory right now: plugin language files and templates are served only when listed.
 */
final class ListedPluginManifest
{
    /**
     * @param string $pluginDirectory its base name is the plugin name
     */
    public static function of(string $pluginDirectory): PluginManifest
    {
        $name = basename($pluginDirectory);

        return PluginManifest::fromArray([
            'name' => $name,
            'version' => '1.0.0',
            'phpmyfaq' => '>=4.0',
            'entry' => 'phpMyFAQ\\Plugin\\' . $name . '\\' . $name . 'Plugin',
            'capabilities' => ['translations'],
            'files' => is_dir($pluginDirectory) ? PluginFileHashes::compute($pluginDirectory) : [],
        ], $pluginDirectory);
    }
}
