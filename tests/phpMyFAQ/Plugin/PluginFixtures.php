<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Writes plugins into a private temporary plugin directory.
 */
trait PluginFixtures
{
    private string $pluginRoot = '';

    #[Before]
    protected function createPluginRoot(): void
    {
        $this->pluginRoot = sys_get_temp_dir() . '/pmf-plugins-' . bin2hex(random_bytes(6));
        mkdir($this->pluginRoot, 0o777, true);
    }

    #[After]
    protected function removePluginRoot(): void
    {
        new Filesystem()->remove($this->pluginRoot);

        // The plugin autoloader is process-wide; later tests in this worker must not run into it
        PluginLoader::reset();
    }

    /**
     * On a case-insensitive file system (default macOS APFS) two directories whose names differ
     * only in case are one directory.
     */
    private function skipUnlessCaseSensitive(): void
    {
        $probe = $this->pluginRoot . '/case-probe';
        file_put_contents($probe, '');
        $caseInsensitive = file_exists($this->pluginRoot . '/CASE-PROBE');
        unlink($probe);

        if ($caseInsensitive) {
            $this->markTestSkipped('The temporary directory is case-insensitive: two plugin directories whose names differ only in case cannot exist.');
        }
    }

    /**
     * A plugin name no other test of this process uses: its classes can be declared once only.
     */
    private function uniquePluginName(string $base = 'Demo'): string
    {
        return $base . bin2hex(random_bytes(4));
    }

    /**
     * @param array<string, mixed> $manifest keys that replace the defaults of plugin.json
     */
    private function writeManifest(string $name, array $manifest = []): void
    {
        file_put_contents($this->pluginRoot . '/' . $name . '/plugin.json', json_encode([
            'name' => $name,
            'version' => '1.0.0',
            'description' => 'A test plugin.',
            'author' => 'Tests',
            'phpmyfaq' => '>=4.0',
            'entry' => 'phpMyFAQ\\Plugin\\' . $name . '\\' . $name . 'Plugin',
            'capabilities' => ['migrations', 'permissions', 'settings'],
            ...$manifest,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }

    /**
     * The "files" block of plugin.json for the given files of a plugin, as the integrity check
     * expects it: relative path => 'sha256:<hex>'.
     *
     * @param list<string> $relativePaths
     * @return array<string, string>
     */
    private function fileHashes(string $name, array $relativePaths): array
    {
        $hashes = [];
        foreach ($relativePaths as $relativePath) {
            $hashes[$relativePath] =
                'sha256:' . hash_file('sha256', $this->pluginRoot . '/' . $name . '/' . $relativePath);
        }

        return $hashes;
    }

    /**
     * Writes a plugin whose entry class implements Plugin and PluginLifecycle. Unless a hook body
     * is given, each hook appends its name to the plugin setting "trace" ("install,activate,").
     *
     * @param array<string, mixed> $manifest keys that replace the defaults of plugin.json
     * @param string $register PHP statements of register(PluginRegistrar $registrar)
     * @param array<string, string> $hooks hook name => PHP statements; $context and $fromVersion are in scope
     * @param array<string, string> $files further files, relative path => contents
     */
    private function writePlugin(
        string $name,
        array $manifest = [],
        string $register = '',
        array $hooks = [],
        array $files = [],
    ): PluginManifest {
        $directory = $this->pluginRoot . '/' . $name;
        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }

        foreach ($files as $path => $contents) {
            file_put_contents($directory . '/' . $path, $contents);
        }

        $trace = static fn(string $entry): string => sprintf(
            '$context->saveSetting(\'trace\', ($context->setting(\'trace\') ?? \'\') . %s);',
            $entry,
        );
        $install = $hooks['install'] ?? $trace("'install,'");
        $activate = $hooks['activate'] ?? $trace("'activate,'");
        $deactivate = $hooks['deactivate'] ?? $trace("'deactivate,'");
        $update = $hooks['update'] ?? $trace("'update:' . \$fromVersion . ','");
        $uninstall = $hooks['uninstall'] ?? $trace("'uninstall,'");

        file_put_contents($directory . '/' . $name . 'Plugin.php', <<<PHP
            <?php

            declare(strict_types=1);

            namespace phpMyFAQ\\Plugin\\{$name};

            use phpMyFAQ\\Plugin\\Plugin;
            use phpMyFAQ\\Plugin\\PluginContext;
            use phpMyFAQ\\Plugin\\PluginLifecycle;
            use phpMyFAQ\\Plugin\\PluginRegistrar;

            final class {$name}Plugin implements Plugin, PluginLifecycle
            {
                public function register(PluginRegistrar \$registrar): void
                {
                    {$register}
                }

                public function install(PluginContext \$context): void
                {
                    {$install}
                }

                public function activate(PluginContext \$context): void
                {
                    {$activate}
                }

                public function deactivate(PluginContext \$context): void
                {
                    {$deactivate}
                }

                public function update(PluginContext \$context, string \$fromVersion): void
                {
                    {$update}
                }

                public function uninstall(PluginContext \$context): void
                {
                    {$uninstall}
                }
            }
            PHP);

        $this->writeManifest($name, $manifest);

        return PluginManifest::fromFile($directory . '/plugin.json');
    }

    /**
     * Source of a migration class in the namespace of the plugin. up() creates the table (or runs
     * $upSql), down() drops it. The SQL must not contain single quotes.
     */
    private function migrationSource(
        string $pluginName,
        string $class,
        string $version,
        string $table,
        string $upSql = '',
    ): string {
        $up = $upSql !== '' ? $upSql : sprintf('CREATE TABLE %s (id INTEGER NOT NULL, PRIMARY KEY (id))', $table);

        return <<<PHP
            <?php

            declare(strict_types=1);

            namespace phpMyFAQ\\Plugin\\{$pluginName};

            use phpMyFAQ\\Setup\\Migration\\MigrationInterface;
            use phpMyFAQ\\Setup\\Migration\\Operations\\OperationRecorder;

            final class {$class} implements MigrationInterface
            {
                public function getVersion(): string
                {
                    return '{$version}';
                }

                public function getDependencies(): array
                {
                    return [];
                }

                public function getDescription(): string
                {
                    return 'Creates {$table}';
                }

                public function up(OperationRecorder \$recorder): void
                {
                    \$recorder->addSql('{$up}', 'Create {$table}');
                }

                public function down(OperationRecorder \$recorder): void
                {
                    \$recorder->addSql('DROP TABLE {$table}', 'Drop {$table}');
                }

                public function isReversible(): bool
                {
                    return true;
                }
            }
            PHP;
    }

    /**
     * The plugin most lifecycle tests use: the migration CreateTable (version 1.0.0, table
     * "faqplugin_<lower-case name>"), the right "plugin.<slug>.manage", and a second migration
     * SecondTable (version 1.1.0, table "faqplugin_<lower-case name>_two") that is registered
     * only once the file "second.flag" exists in the plugin directory.
     *
     * @param array<string, mixed> $manifest
     * @param array<string, string> $hooks
     */
    private function writeStandardPlugin(
        string $name,
        array $manifest = [],
        array $hooks = [],
        string $upSql = '',
    ): PluginManifest {
        $table = 'faqplugin_' . strtolower($name);
        $slug = PluginManifest::slugOf($name);

        return $this->writePlugin(
            $name,
            $manifest,
            register: <<<PHP
                \$registrar->addMigration(new CreateTable());
                \$registrar->addPermission(new \\phpMyFAQ\\Plugin\\PluginPermission('{$slug}', 'manage', 'Manage the test plugin'));
                if (is_file(__DIR__ . '/second.flag')) {
                    \$registrar->addMigration(new SecondTable());
                }
                PHP,
            hooks: $hooks,
            files: [
                'CreateTable.php' => $this->migrationSource($name, 'CreateTable', '1.0.0', $table, $upSql),
                'SecondTable.php' => $this->migrationSource($name, 'SecondTable', '1.1.0', $table . '_two'),
            ],
        );
    }
}
