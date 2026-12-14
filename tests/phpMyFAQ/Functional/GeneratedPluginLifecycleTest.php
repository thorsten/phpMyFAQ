<?php

declare(strict_types=1);

namespace phpMyFAQ\Functional;

use phpMyFAQ\Command\PluginCreateCommand;
use phpMyFAQ\Configuration;
use phpMyFAQ\Plugin\LifecycleOutcome;
use phpMyFAQ\Plugin\PluginIntegrity;
use phpMyFAQ\Plugin\PluginLifecycleManager;
use phpMyFAQ\Plugin\PluginLoader;
use phpMyFAQ\Plugin\PluginRepository;
use phpMyFAQ\Plugin\PluginState;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesNamespace;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A plugin written by phpmyfaq:plugin:create goes through the real path: the skeleton is generated
 * into the worker-private plugin root, installed, activated, loaded by the plugin loader with the
 * integrity check, rendered through the plugin manager and uninstalled, on a private database copy.
 *
 * Each test runs in its own PHP process: the plugin loader refuses to load a plugin whose classes
 * the process already holds from another directory.
 */
#[CoversClass(PluginCreateCommand::class)]
#[UsesNamespace('phpMyFAQ')]
#[RunTestsInSeparateProcesses]
final class GeneratedPluginLifecycleTest extends ControllerWebTestCase
{
    private const string PLUGIN = 'GeneratedProbe';

    protected function tearDown(): void
    {
        new Filesystem()->remove(PMF_CONTENT_DIR . '/plugins/' . self::PLUGIN);
        PluginLoader::reset();
        Translation::resetInstance();

        parent::tearDown();
    }

    public function testTheGeneratedPluginInstallsActivatesRendersAndUninstalls(): void
    {
        // No other test of this worker may have created the plugin root yet.
        new Filesystem()->mkdir(PMF_CONTENT_DIR . '/plugins');
        $output = new BufferedOutput();
        $exitCode = new PluginCreateCommand(new Filesystem())->run(
            new ArrayInput(['name' => self::PLUGIN, '--dir' => PMF_CONTENT_DIR . '/plugins']),
            $output,
        );
        self::assertSame(Command::SUCCESS, $exitCode, $output->fetch());

        $configuration = $this->getConfiguration('admin');
        $lifecycle = PluginLifecycleManager::forConfiguration(
            $configuration,
            new PluginIntegrity(),
            PMF_CONTENT_DIR . '/plugins',
        );

        self::assertDone($lifecycle->install(self::PLUGIN));
        self::assertDone($lifecycle->activate(self::PLUGIN));
        self::assertSame(PluginState::Active, new PluginRepository($configuration)->find(self::PLUGIN)?->state);

        // As a request does: the translations are ready, then the plugin manager registers the plugin's keys
        Translation::resetInstance();
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en');
        $configuration->setPluginManager();
        $manager = $configuration->getPluginManager();
        self::assertSame('Hello, World!', $manager->triggerEvent('generated-probe.example', 'World'));
        self::assertSame('Hello, &lt;i&gt;x&lt;/i&gt;!', $manager->triggerEvent('generated-probe.example', '<i>x</i>'));
        self::assertSame('', $manager->triggerEvent('generated-probe.example', ['<i>']));
        self::assertSame([], $manager->skipped());

        self::assertDone($lifecycle->uninstall(self::PLUGIN));
        self::assertNull(new PluginRepository($configuration)->find(self::PLUGIN));
        self::assertDirectoryDoesNotExist(PMF_CONTENT_DIR . '/plugins/' . self::PLUGIN);
    }

    private static function assertDone(LifecycleOutcome $outcome): void
    {
        self::assertTrue($outcome->succeeded(), (string) $outcome->refusal()?->detail);
    }
}
