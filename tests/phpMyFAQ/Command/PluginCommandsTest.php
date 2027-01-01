<?php

declare(strict_types=1);

namespace phpMyFAQ\Command;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use phpMyFAQ\Configuration;
use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Plugin\DatabasePluginRights;
use phpMyFAQ\Plugin\InstalledPlugin;
use phpMyFAQ\Plugin\PluginIntegrity;
use phpMyFAQ\Plugin\PluginCatalogue;
use phpMyFAQ\Plugin\PluginDiscovery;
use phpMyFAQ\Plugin\PluginFixtures;
use phpMyFAQ\Plugin\PluginLifecycleManager;
use phpMyFAQ\Plugin\PluginLoader;
use phpMyFAQ\Plugin\PluginMigrations;
use phpMyFAQ\Plugin\PluginRepository;
use phpMyFAQ\Plugin\PluginState;
use phpMyFAQ\Plugin\PluginTransition;
use phpMyFAQ\Plugin\SqliteDatabaseType;
use phpMyFAQ\Setup\Migration\MigrationExecutor;
use phpMyFAQ\Setup\Migration\MigrationTracker;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(PluginTransitionCommand::class)]
#[CoversClass(PluginListCommand::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginCommandsTest extends TestCase
{
    use PluginFixtures;
    use SqliteDatabaseType;
    use TestDatabaseTrait;

    private Configuration $configuration;

    private PluginRepository $repository;

    private TestHandler $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $this->repository = new PluginRepository($this->configuration);
        $this->log = new TestHandler();
        $this->configuration->getLogger()->pushHandler($this->log);
    }

    private function command(PluginTransition $transition): PluginTransitionCommand
    {
        return new PluginTransitionCommand(
            $transition,
            fn(): PluginLifecycleManager => $this->lifecycleManager(),
            fn(): Configuration => $this->configuration,
        );
    }

    /**
     * @return list<array<string, mixed>> the context of every transition the commands logged
     */
    private function loggedTransitions(): array
    {
        return array_values(array_map(
            static fn(LogRecord $record): array => $record->context,
            array_filter(
                $this->log->getRecords(),
                static fn(LogRecord $record): bool => (
                    $record->message === 'Plugin transition on the console.' && $record->level->getName() === 'NOTICE'
                ),
            ),
        ));
    }

    private function lifecycleManager(): PluginLifecycleManager
    {
        $tracker = new MigrationTracker($this->configuration);

        return new PluginLifecycleManager(
            $this->configuration,
            $this->repository,
            new PluginIntegrity(),
            new PluginLoader($this->configuration, new Logger('plugin-test')),
            new PluginMigrations($this->configuration, $tracker, new MigrationExecutor($this->configuration, $tracker)),
            new DatabasePluginRights(new BasicPermission($this->configuration)),
            new Filesystem(),
            new Logger('plugin-test'),
            $this->pluginRoot,
            '4.3.0',
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private function transition(PluginTransition $transition, array $input, bool $interactive = false): CommandTester
    {
        $tester = new CommandTester($this->command($transition));
        $tester->execute($input, ['interactive' => $interactive, 'capture_stderr_separately' => true]);

        return $tester;
    }

    /**
     * The error block wraps long messages at the console width: compare without whitespace.
     */
    private function flat(string $text): string
    {
        return (string) preg_replace('/\s+/', '', $text);
    }

    private function list(): CommandTester
    {
        $tester = new CommandTester(new PluginListCommand(fn(): PluginCatalogue => new PluginCatalogue(
            new PluginDiscovery($this->pluginRoot),
            $this->repository,
        )));
        $tester->execute([], ['capture_stderr_separately' => true]);

        return $tester;
    }

    public function testEachCommandHasItsNameAndDescription(): void
    {
        foreach (PluginTransition::cases() as $transition) {
            $command = $this->command($transition);

            $this->assertSame('phpmyfaq:plugin:' . $transition->value, $command->getName());
            $this->assertSame($transition->description(), $command->getDescription());
            $this->assertTrue($command->getDefinition()->hasArgument('name'));
            $this->assertSame($transition === PluginTransition::Uninstall, $command->getDefinition()->hasOption('force'));
        }

        $this->assertSame(
            'phpmyfaq:plugin:list',
            new PluginListCommand(static fn(): never => throw new RuntimeException('not needed'))->getName(),
        );
    }

    public function testAPluginGoesThroughItsLifecycleOnTheCommandLine(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);

        $install = $this->transition(PluginTransition::Install, ['name' => $name]);
        $this->assertSame(Command::SUCCESS, $install->getStatusCode(), $install->getErrorOutput());
        $this->assertStringContainsString($name, $install->getDisplay());
        $this->assertSame(PluginState::Installed, $this->repository->find($name)?->state);

        $this->assertSame(Command::SUCCESS, $this->transition(PluginTransition::Activate, ['name' => $name])->getStatusCode());
        $this->assertSame(PluginState::Active, $this->repository->find($name)?->state);

        $this->assertSame(Command::SUCCESS, $this->transition(PluginTransition::Deactivate, ['name' => $name])->getStatusCode());
        $deactivated = $this->repository->find($name);
        $this->assertSame(PluginState::Deactivated, $deactivated?->state);
        $this->assertNotSame('', $deactivated?->deactivationReason);

        $this->writeManifest($name, ['version' => '1.0.1']);
        $this->assertSame(Command::SUCCESS, $this->transition(PluginTransition::Update, ['name' => $name])->getStatusCode());
        $this->assertSame('1.0.1', $this->repository->find($name)?->version);

        $uninstall = $this->transition(PluginTransition::Uninstall, ['name' => $name, '--force' => true]);
        $this->assertSame(Command::SUCCESS, $uninstall->getStatusCode(), $uninstall->getErrorOutput());
        $this->assertNull($this->repository->find($name));
        $this->assertDirectoryDoesNotExist($manifest->directory);
    }

    public function testEveryAttemptedTransitionIsWrittenToTheApplicationLog(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name, ['version' => '1.2.0']);

        $this->transition(PluginTransition::Install, ['name' => $name]);
        $this->transition(PluginTransition::Install, ['name' => $name]);
        $this->transition(PluginTransition::Uninstall, ['name' => $name, '--force' => true]);

        $logged = $this->loggedTransitions();
        $this->assertCount(3, $logged);
        $this->assertSame(
            [
                'plugin' => $name,
                'transition' => 'install',
                'versionBefore' => null,
                'versionAfter' => '1.2.0',
                'outcome' => 'done',
                'step' => null,
                'detail' => null,
            ],
            $logged[0],
        );
        $this->assertSame('refused', $logged[1]['outcome']);
        $this->assertSame('state', $logged[1]['step']);
        $this->assertNotSame('', $logged[1]['detail']);
        $this->assertSame('1.2.0', $logged[1]['versionBefore']);
        $this->assertSame('uninstall', $logged[2]['transition']);
        $this->assertSame('1.2.0', $logged[2]['versionBefore']);
        $this->assertNull($logged[2]['versionAfter']);
    }

    public function testAnUninstallThatWasNotConfirmedIsNotLogged(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);

        $this->transition(PluginTransition::Uninstall, ['name' => $name]);

        $this->assertSame([], $this->loggedTransitions());
    }

    public function testARefusedTransitionFailsAndNamesTheStep(): void
    {
        $tester = $this->transition(PluginTransition::Install, ['name' => 'Missing']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('unknown-plugin', $tester->getErrorOutput());
        $this->assertStringContainsString('not found', $tester->getErrorOutput());
    }

    public function testUninstallNeedsForceWhenNobodyCanConfirm(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->transition(PluginTransition::Install, ['name' => $name]);

        $tester = $this->transition(PluginTransition::Uninstall, ['name' => $name]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('--force', $tester->getErrorOutput());
        $this->assertSame(PluginState::Installed, $this->repository->find($name)?->state);
        $this->assertDirectoryExists($manifest->directory);
    }

    public function testUninstallAsksAndKeepsThePluginOnNo(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->transition(PluginTransition::Install, ['name' => $name]);

        $command = $this->command(PluginTransition::Uninstall);
        $no = new CommandTester($command);
        $no->setInputs(['no']);
        $no->execute(['name' => $name], ['interactive' => true, 'capture_stderr_separately' => true]);

        $this->assertSame(Command::FAILURE, $no->getStatusCode());
        $this->assertInstanceOf(InstalledPlugin::class, $this->repository->find($name));

        $yes = new CommandTester($command);
        $yes->setInputs(['yes']);
        $yes->execute(['name' => $name], ['interactive' => true, 'capture_stderr_separately' => true]);

        $this->assertSame(Command::SUCCESS, $yes->getStatusCode(), $yes->getErrorOutput());
        $this->assertNull($this->repository->find($name));
    }

    public function testALifecycleManagerThatCannotBeBuiltOnlyFailsTheCommand(): void
    {
        $command = new PluginTransitionCommand(
            PluginTransition::Activate,
            static fn(): never => throw new RuntimeException('no database'),
            fn(): Configuration => $this->configuration,
        );
        $tester = new CommandTester($command);
        $tester->execute(['name' => 'Demo'], ['capture_stderr_separately' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('no database', $tester->getErrorOutput());
    }

    public function testListShowsEveryPluginWithItsStatus(): void
    {
        $this->assertStringContainsString('No plugins', $this->list()->getDisplay());

        $active = $this->uniquePluginName('Active');
        $available = $this->uniquePluginName('Available');
        $this->writeStandardPlugin($active, ['version' => '3.2.1']);
        $this->writePlugin($available);
        mkdir($this->pluginRoot . '/HelloWorld');
        $this->transition(PluginTransition::Install, ['name' => $active]);
        $this->transition(PluginTransition::Activate, ['name' => $active]);
        $this->repository->add('Vanished', '0.9.0', str_repeat('a', 64));

        $tester = $this->list();
        $display = $tester->getDisplay();

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertMatchesRegularExpression('/' . $active . '\s+3\.2\.1\s+active/', $display);
        $this->assertMatchesRegularExpression('/' . $available . '\s+1\.0\.0\s+available/', $display);
        $this->assertMatchesRegularExpression('/HelloWorld\s+needs-migration/', $display);
        $this->assertMatchesRegularExpression('/Vanished\s+0\.9\.0\s+missing-files/', $display);
    }

    public function testListShowsTheStoredStateOfAPluginWhoseFilesAreRefused(): void
    {
        $name = $this->uniquePluginName('Damaged');
        $manifest = $this->writeStandardPlugin($name);
        $this->transition(PluginTransition::Install, ['name' => $name]);
        file_put_contents($manifest->directory . '/plugin.json', '{ not json');

        $display = $this->list()->getDisplay();

        $this->assertMatchesRegularExpression('/' . $name . '\s+1\.0\.0\s+invalid \(stored: installed\)/', $display);
    }

    public function testListFailsWhenTheCatalogueCannotBeBuilt(): void
    {
        $tester = new CommandTester(new PluginListCommand(static fn(): never => throw new RuntimeException('no database')));
        $tester->execute([], ['capture_stderr_separately' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('no database', $tester->getErrorOutput());
    }

    /**
     * @return array<string, list<string>>
     */
    public static function invalidNames(): array
    {
        return [
            'parent directory' => ['../x'],
            'empty' => [''],
            'slash' => ['Demo/Other'],
            'lower case' => ['demo'],
            'trailing newline' => ["Demo\n"],
        ];
    }

    #[DataProvider('invalidNames')]
    public function testAnInvalidNameIsRefusedBeforeAnythingIsTouched(string $name): void
    {
        foreach (PluginTransition::cases() as $transition) {
            $command = new PluginTransitionCommand(
                $transition,
                static fn(): never => throw new RuntimeException('the lifecycle manager must not be built'),
                static fn(): never => throw new RuntimeException('the configuration must not be read'),
            );
            $tester = new CommandTester($command);
            $tester->execute(['name' => $name, ...($transition === PluginTransition::Uninstall ? ['--force' => true] : [])], [
                'capture_stderr_separately' => true,
            ]);

            $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $transition->value);
            $this->assertStringContainsString($this->flat('not a valid plugin name'), $this->flat($tester->getErrorOutput()));
            $this->assertStringNotContainsString('must not be', $tester->getErrorOutput());
        }
    }

    public function testDeactivateSwitchesOffAPluginWhoseEntryFileThrowsWhenIncluded(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->transition(PluginTransition::Install, ['name' => $name]);
        $this->transition(PluginTransition::Activate, ['name' => $name]);
        file_put_contents($manifest->entryFile(), "<?php\nthrow new \\RuntimeException('boom at include');\n");

        $tester = $this->transition(PluginTransition::Deactivate, ['name' => $name]);

        $this->assertSame(PluginState::Deactivated, $this->repository->find($name)?->state);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString($this->flat('deactivated'), $this->flat($tester->getErrorOutput()));
        $this->assertStringContainsString($this->flat('not run'), $this->flat($tester->getErrorOutput()));
    }

    public function testDeactivateSwitchesOffAPluginWhoseDeactivateHookThrows(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name, hooks: ['deactivate' => "throw new \\RuntimeException('hook failed');"]);
        $this->transition(PluginTransition::Install, ['name' => $name]);
        $this->transition(PluginTransition::Activate, ['name' => $name]);

        $tester = $this->transition(PluginTransition::Deactivate, ['name' => $name]);

        $this->assertSame(PluginState::Deactivated, $this->repository->find($name)?->state);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString($this->flat('deactivated, but'), $this->flat($tester->getErrorOutput()));
        $this->assertStringContainsString($this->flat('hook failed'), $this->flat($tester->getErrorOutput()));
    }

    public function testDeactivateSwitchesOffAPluginWhoseFilesAreMissing(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->transition(PluginTransition::Install, ['name' => $name]);
        $this->transition(PluginTransition::Activate, ['name' => $name]);
        new Filesystem()->remove($manifest->directory);

        $tester = $this->transition(PluginTransition::Deactivate, ['name' => $name]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getErrorOutput());
        $this->assertSame(PluginState::Deactivated, $this->repository->find($name)?->state);
    }

    public function testDeactivateSwitchesOffAPluginWhoseManifestIsInvalid(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->transition(PluginTransition::Install, ['name' => $name]);
        $this->transition(PluginTransition::Activate, ['name' => $name]);
        file_put_contents($manifest->directory . '/plugin.json', '{ not json');

        $tester = $this->transition(PluginTransition::Deactivate, ['name' => $name]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getErrorOutput());
        $this->assertSame(PluginState::Deactivated, $this->repository->find($name)?->state);
    }

    public function testDeactivateSwitchesOffAPluginWhoseFilesWereTamperedWith(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->transition(PluginTransition::Install, ['name' => $name]);
        $this->transition(PluginTransition::Activate, ['name' => $name]);
        file_put_contents($manifest->entryFile(), "\n// tampered\n", FILE_APPEND);

        $tester = $this->transition(PluginTransition::Deactivate, ['name' => $name]);

        $this->assertSame(PluginState::Deactivated, $this->repository->find($name)?->state);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString($this->flat('deactivated, but'), $this->flat($tester->getErrorOutput()));
        $this->assertStringContainsString($this->flat('not run'), $this->flat($tester->getErrorOutput()));
    }

    public function testADeactivationThatChangedNothingIsReportedAsStillActive(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->transition(PluginTransition::Install, ['name' => $name]);

        $tester = $this->transition(PluginTransition::Deactivate, ['name' => $name]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringNotContainsString('deactivated, but', $tester->getErrorOutput());
        $this->assertSame(PluginState::Installed, $this->repository->find($name)?->state);
    }

    public function testARefusedUpdateThatSwitchedThePluginOffSaysSo(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name, hooks: [
            'update' => "if (is_file(__DIR__ . '/fail.flag')) { throw new \\RuntimeException('update failed'); }",
        ]);
        $this->transition(PluginTransition::Install, ['name' => $name]);
        $this->transition(PluginTransition::Activate, ['name' => $name]);
        // Only plugin.json changes, so the plugin code already loaded stays valid
        file_put_contents($manifest->directory . '/fail.flag', '');
        $this->writeManifest($name, ['version' => '1.0.1']);

        $tester = $this->transition(PluginTransition::Update, ['name' => $name]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertSame(PluginState::Deactivated, $this->repository->find($name)?->state);
        $this->assertStringContainsString($this->flat('now deactivated'), $this->flat($tester->getErrorOutput()));
    }

    public function testAnUnreadableRegistryIsReportedWithoutAStackTrace(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->configuration->getDb()->query('DROP TABLE faqplugins');

        $list = $this->list();
        $this->assertSame(Command::FAILURE, $list->getStatusCode());
        $this->assertStringContainsString(
            $this->flat('the plugin registry (table faqplugins) could not be read'),
            $this->flat($list->getErrorOutput()),
        );
        $this->assertStringNotContainsString('PluginRegistryUnreadable', $list->getErrorOutput());
        $this->assertStringNotContainsString('#0', $list->getErrorOutput());

        foreach ([PluginTransition::Install, PluginTransition::Deactivate] as $transition) {
            $tester = $this->transition($transition, ['name' => $name]);
            $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $transition->value);
            $this->assertStringContainsString($this->flat('could not be read'), $this->flat($tester->getErrorOutput()));
            $this->assertStringNotContainsString('#0', $tester->getErrorOutput());
        }
    }

    public function testNoActivePluginIsIncludedBeforeOrByTheListCommand(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $marker = $this->pluginRoot . '/included.flag';
        $this->transition(PluginTransition::Install, ['name' => $name]);
        $this->transition(PluginTransition::Activate, ['name' => $name]);
        file_put_contents($manifest->entryFile(), "<?php\nfile_put_contents('" . $marker . "', 'x');\n", FILE_APPEND);

        $list = $this->list();

        $this->assertSame(Command::SUCCESS, $list->getStatusCode());
        $this->assertFileDoesNotExist($marker);
    }

    public function testManifestControlledStringsCannotInjectConsoleFormatting(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->transition(PluginTransition::Install, ['name' => $name]);
        $this->repository->changeState($name, PluginState::Deactivated, '<fg=red>injected</><info>x</info>');

        $display = $this->list()->getDisplay();

        $this->assertStringContainsString('<fg=red>injected</><info>x</info>', $display);
    }

    public function testARefusalMessageCannotInjectConsoleFormatting(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name, hooks: ['deactivate' => "throw new \\RuntimeException('<fg=red>x</><info>y</info>');"]);
        $this->transition(PluginTransition::Install, ['name' => $name]);
        $this->transition(PluginTransition::Activate, ['name' => $name]);

        $tester = $this->transition(PluginTransition::Deactivate, ['name' => $name]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString($this->flat('<fg=red>x</><info>y</info>'), $this->flat($tester->getErrorOutput()));
    }

    public function testListShowsTheProblemOfAnInvalidPlugin(): void
    {
        $name = $this->uniquePluginName('Broken');
        mkdir($this->pluginRoot . '/' . $name);
        file_put_contents($this->pluginRoot . '/' . $name . '/plugin.json', '{ not json');

        $display = $this->list()->getDisplay();

        $this->assertMatchesRegularExpression('/' . $name . '\s+.*invalid/', $display);
    }

    public function testUninstallNamesWhatItDeletesAndDefaultsToNo(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->transition(PluginTransition::Install, ['name' => $name]);

        $tester = new CommandTester($this->command(PluginTransition::Uninstall));
        $tester->setInputs(['']);
        $tester->execute(['name' => $name], ['interactive' => true, 'capture_stderr_separately' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('migrations', $tester->getDisplay());
        $this->assertStringContainsString('settings', $tester->getDisplay());
        $this->assertStringContainsString('permissions', $tester->getDisplay());
        $this->assertStringContainsString('directory', $tester->getDisplay());
        $this->assertInstanceOf(InstalledPlugin::class, $this->repository->find($name));
    }

    public function testTheConsoleContainerBuildsTheLifecycleManagerWithoutLoadingPlugins(): void
    {
        $container = new ContainerBuilder();
        new PhpFileLoader($container, new FileLocator(__DIR__))->load(dirname(__DIR__, 3) . '/phpmyfaq/src/services.php');

        $this->assertInstanceOf(PluginLifecycleManager::class, $container->get('phpmyfaq.plugin.lifecycle-manager'));
        $this->assertInstanceOf(PluginCatalogue::class, $container->get('phpmyfaq.plugin.catalogue'));
        $this->assertInstanceOf(PluginIntegrity::class, $container->get('phpmyfaq.plugin.integrity-check'));
    }
}
