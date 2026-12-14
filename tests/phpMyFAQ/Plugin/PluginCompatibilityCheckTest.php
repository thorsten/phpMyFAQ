<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database\PdoSqlite;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(PluginCompatibilityCheck::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginCompatibilityCheckTest extends TestCase
{
    use PluginFixtures;
    use TestDatabaseTrait;

    private Configuration $configuration;

    private PluginRepository $repository;

    private TestHandler $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useConfiguration($this->createTestConfiguration());
        $this->log = new TestHandler();
    }

    private function useConfiguration(Configuration $configuration): void
    {
        $this->configuration = $configuration;
        $this->repository = new PluginRepository($configuration);
    }

    private function check(): PluginCompatibilityCheck
    {
        return new PluginCompatibilityCheck($this->repository, $this->pluginRoot, new Logger('test', [$this->log]));
    }

    private function record(PluginManifest $manifest, PluginState $state): void
    {
        $this->repository->add($manifest->name, $manifest->version, $manifest->hash());
        $this->repository->changeState($manifest->name, $state);
    }

    private function blockStateChangesOf(string $name): void
    {
        $this->configuration->getDb()->query(sprintf(
            "CREATE TRIGGER block_state_%s BEFORE UPDATE ON faqplugins WHEN old.name = '%s' BEGIN SELECT RAISE(ABORT, 'blocked by the test'); END",
            bin2hex(random_bytes(4)),
            $name,
        ));
    }

    public function testActivePluginsThatExcludeTheNewVersionAreDeactivatedWithAReason(): void
    {
        $outdated = $this->writePlugin($this->uniquePluginName('Outdated'), ['phpmyfaq' => '>=4.3 <5.0']);
        $current = $this->writePlugin($this->uniquePluginName('Current'), ['phpmyfaq' => '>=4.3']);
        $this->record($outdated, PluginState::Active);
        $this->record($current, PluginState::Active);

        $this->assertSame([$outdated->name], $this->check()->deactivateIncompatible('5.0.0'));

        $installed = $this->repository->find($outdated->name);
        $this->assertSame(PluginState::Deactivated, $installed?->state);
        $this->assertSame(
            'Requires phpMyFAQ >=4.3 <5.0; this installation runs 5.0.0.',
            $installed?->deactivationReason,
        );
        $this->assertSame(PluginState::Active, $this->repository->find($current->name)?->state);
        $this->assertTrue($this->log->hasWarningThatContains('deactivated'));
    }

    public function testItIsBuiltForAConfiguration(): void
    {
        $outdated = $this->writePlugin($this->uniquePluginName('Outdated'), ['phpmyfaq' => '<5.0']);
        $this->record($outdated, PluginState::Active);

        $check = PluginCompatibilityCheck::forConfiguration($this->configuration, $this->pluginRoot);

        $this->assertSame([$outdated->name], $check->deactivateIncompatible('5.0.0'));
        $this->assertSame(PluginState::Deactivated, $this->repository->find($outdated->name)?->state);
    }

    public function testNoPluginCodeRuns(): void
    {
        $outdated = $this->writePlugin(
            $this->uniquePluginName('Outdated'),
            ['phpmyfaq' => '<5.0'],
            hooks: ['deactivate' => "throw new \\RuntimeException('must not run');"],
        );
        $this->record($outdated, PluginState::Active);

        $this->check()->deactivateIncompatible('5.0.0');

        $this->assertFalse(class_exists($outdated->entry, false));
    }

    public function testPluginsThatAreNotActiveAreLeftAlone(): void
    {
        $installed = $this->writePlugin($this->uniquePluginName('Installed'), ['phpmyfaq' => '<5.0']);
        $deactivated = $this->writePlugin($this->uniquePluginName('Deactivated'), ['phpmyfaq' => '<5.0']);
        $this->record($installed, PluginState::Installed);
        $this->repository->add($deactivated->name, $deactivated->version, $deactivated->hash());
        $this->repository->changeState($deactivated->name, PluginState::Deactivated, 'Switched off by hand.');

        $this->assertSame([], $this->check()->deactivateIncompatible('5.0.0'));

        $this->assertSame(PluginState::Installed, $this->repository->find($installed->name)?->state);
        $this->assertSame('Switched off by hand.', $this->repository->find($deactivated->name)?->deactivationReason);
    }

    public function testAnActivePluginWithoutReadableManifestStaysActiveAndIsLogged(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName('Gone'), ['phpmyfaq' => '<5.0']);
        $this->record($manifest, PluginState::Active);
        new Filesystem()->remove($manifest->directory);
        $this->repository->add('../../etc', '1.0.0', str_repeat('a', 64));
        $this->repository->changeState('../../etc', PluginState::Active);

        $this->assertSame([], $this->check()->deactivateIncompatible('5.0.0'));
        $this->assertSame(PluginState::Active, $this->repository->find($manifest->name)?->state);
        $this->assertSame(PluginState::Active, $this->repository->find('../../etc')?->state);
        $this->assertTrue($this->log->hasWarningThatContains('could not be checked'));
    }

    public function testAnActivePluginWithBrokenJsonStaysActive(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName('Broken'), ['phpmyfaq' => '<5.0']);
        $this->record($manifest, PluginState::Active);
        file_put_contents($manifest->directory . '/plugin.json', '{ not json');

        $this->assertSame([], $this->check()->deactivateIncompatible('5.0.0'));
        $this->assertSame(PluginState::Active, $this->repository->find($manifest->name)?->state);
    }

    public function testAMissingPluginDirectoryDeactivatesNothing(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName('Away'), ['phpmyfaq' => '<5.0']);
        $this->record($manifest, PluginState::Active);
        $check = new PluginCompatibilityCheck(
            $this->repository,
            $this->pluginRoot . '/does-not-exist',
            new Logger('test', [$this->log]),
        );

        $this->assertSame([], $check->deactivateIncompatible('5.0.0'));
        $this->assertSame(PluginState::Active, $this->repository->find($manifest->name)?->state);
    }

    public function testADevelopmentVersionCountsAsItsRelease(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName(), ['phpmyfaq' => '>=4.3 <5.0']);
        $this->record($manifest, PluginState::Active);

        $this->assertSame([], $this->check()->deactivateIncompatible('4.3.0-dev'));
        $this->assertSame([$manifest->name], $this->check()->deactivateIncompatible('5.0.0-alpha'));
    }

    public function testAMissingRegistryTableIsAQuietNoOp(): void
    {
        $this->configuration->getDb()->query('DROP TABLE faqplugins');

        $this->assertSame([], $this->check()->deactivateIncompatible('5.0.0'));
    }

    public function testAnEmptyRegistryTouchesNeitherTheFileSystemNorTheLog(): void
    {
        ProbedStream::register();
        $check = new PluginCompatibilityCheck($this->repository, 'pmfprobe://plugins', new Logger('test', [$this->log]));

        try {
            $this->assertSame([], $check->deactivateIncompatible('5.0.0'));
        } finally {
            ProbedStream::unregister();
        }

        $this->assertSame([], ProbedStream::$calls);
        $this->assertSame([], $this->log->getRecords());
        $this->assertSame([], $this->repository->all());
    }

    public function testAFailedWriteIsReportedAndTheOtherPluginsAreStillChecked(): void
    {
        $stuck = $this->writePlugin($this->uniquePluginName('Stuck'), ['phpmyfaq' => '<5.0']);
        $other = $this->writePlugin($this->uniquePluginName('Other'), ['phpmyfaq' => '<5.0']);
        $this->record($stuck, PluginState::Active);
        $this->record($other, PluginState::Active);
        $this->blockStateChangesOf($stuck->name);

        $this->assertSame([$other->name], $this->check()->deactivateIncompatible('5.0.0'));

        $this->assertSame(PluginState::Active, $this->repository->find($stuck->name)?->state);
        $this->assertSame(PluginState::Deactivated, $this->repository->find($other->name)?->state);
        $this->assertTrue($this->log->hasErrorThatContains('could not be deactivated'));
    }

    public function testAFailedWriteOnADriverThatThrowsIsReportedAndDoesNotEscape(): void
    {
        $this->useConfiguration(new Configuration($this->connectToTestDatabaseCopy(new PdoSqlite())));
        $this->configuration->getAll();
        $stuck = $this->writePlugin($this->uniquePluginName('Stuck'), ['phpmyfaq' => '<5.0']);
        $other = $this->writePlugin($this->uniquePluginName('Other'), ['phpmyfaq' => '<5.0']);
        $this->record($stuck, PluginState::Active);
        $this->record($other, PluginState::Active);
        $this->blockStateChangesOf($stuck->name);

        $this->assertSame([$other->name], $this->check()->deactivateIncompatible('5.0.0'));

        $this->assertSame(PluginState::Active, $this->repository->find($stuck->name)?->state);
        $this->assertSame(PluginState::Deactivated, $this->repository->find($other->name)?->state);
        $this->assertTrue($this->log->hasErrorThatContains('could not be deactivated'));
    }

    public function testALoggerThatThrowsDoesNotStopTheCheck(): void
    {
        $logger = new class extends AbstractLogger {
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                throw new \RuntimeException('log file is not writable');
            }
        };
        $outdated = $this->writePlugin($this->uniquePluginName('Outdated'), ['phpmyfaq' => '<5.0']);
        $this->record($outdated, PluginState::Active);
        $previous = ini_set('error_log', $this->pluginRoot . '/php-errors.log');

        try {
            $check = new PluginCompatibilityCheck($this->repository, $this->pluginRoot, $logger);
            $this->assertSame([$outdated->name], $check->deactivateIncompatible('5.0.0'));
        } finally {
            ini_set('error_log', (string) $previous);
        }
    }

    public function testTheUpdateStepNeverThrows(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willThrowException(new \RuntimeException('no database'));
        $configuration->method('getLogger')->willThrowException(new \RuntimeException('no logger'));

        $previous = ini_set('error_log', $this->pluginRoot . '/php-errors.log');

        try {
            $this->assertSame([], PluginCompatibilityCheck::afterUpdate($configuration, $this->pluginRoot, '5.0.0'));
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $this->assertStringContainsString('no logger', (string) file_get_contents($this->pluginRoot . '/php-errors.log'));
    }

    public function testAPluginTheLoadTimeCheckDeactivatedForTheNewVersionIsReportedToo(): void
    {
        $outdated = $this->writePlugin($this->uniquePluginName('Outdated'), ['phpmyfaq' => '<5.0']);
        $this->record($outdated, PluginState::Active);

        // The first request of the new code loads the plugins before the update step runs
        new PluginManager(
            $this->configuration,
            $this->pluginRoot,
            '5.0.0',
            new EventDispatcher(),
            new PluginPresenceCheck(),
        )->registrations();
        $this->assertSame(PluginState::Deactivated, $this->repository->find($outdated->name)?->state);

        $this->assertSame([$outdated->name], $this->check()->deactivateIncompatible('5.0.0'));
    }

    public function testAPluginTheCheckDeactivatedIsReportedAgainAfterTheLoadTimeCheckRan(): void
    {
        $outdated = $this->writePlugin($this->uniquePluginName('Outdated'), ['phpmyfaq' => '<5.0']);
        $this->record($outdated, PluginState::Active);

        $this->assertSame([$outdated->name], $this->check()->deactivateIncompatible('5.0.0'));
        new PluginManager(
            $this->configuration,
            $this->pluginRoot,
            '5.0.0',
            new EventDispatcher(),
            new PluginPresenceCheck(),
        )->registrations();

        $this->assertSame([$outdated->name], $this->check()->deactivateIncompatible('5.0.0'));
    }

    public function testBothListsAreMergedAndSortedByName(): void
    {
        $early = $this->writePlugin('Zulu' . $this->uniquePluginName('Early'), ['phpmyfaq' => '<5.0']);
        $late = $this->writePlugin('Alpha' . $this->uniquePluginName('Late'), ['phpmyfaq' => '<5.0']);
        $this->record($early, PluginState::Active);
        $this->repository->changeState(
            $early->name,
            PluginState::Deactivated,
            IncompatibilityReason::of($early, '5.0.0'),
        );
        $this->record($late, PluginState::Active);

        $this->assertSame([$late->name, $early->name], $this->check()->deactivateIncompatible('5.0.0'));
    }

    public function testAPluginDeactivatedForAnotherVersionOrReasonIsNotReported(): void
    {
        $older = $this->writePlugin($this->uniquePluginName('Older'), ['phpmyfaq' => '<4.3']);
        $failing = $this->writePlugin($this->uniquePluginName('Failing'), ['phpmyfaq' => '<5.0']);
        $this->record($older, PluginState::Active);
        $this->repository->changeState($older->name, PluginState::Deactivated, IncompatibilityReason::of($older, '4.3.0'));
        $this->record($failing, PluginState::Active);
        $this->repository->changeState(
            $failing->name,
            PluginState::Deactivated,
            'Failed to load 3 times in a row: Requires phpMyFAQ <5.0; this installation runs 5.0.0.',
        );

        $this->assertSame([], $this->check()->deactivateIncompatible('5.0.0'));
    }

    public function testTheUpdateStepReturnsTheDeactivatedPlugins(): void
    {
        $outdated = $this->writePlugin($this->uniquePluginName('Outdated'), ['phpmyfaq' => '<5.0']);
        $this->record($outdated, PluginState::Active);

        $this->assertSame(
            [$outdated->name],
            PluginCompatibilityCheck::afterUpdate($this->configuration, $this->pluginRoot, '5.0.0'),
        );
    }
}

/**
 * Stream wrapper that records every access: proves a code path leaves the file system alone.
 */
final class ProbedStream
{
    /** @var list<string> */
    public static array $calls = [];

    /** @var resource|null */
    public $context;

    public static function register(): void
    {
        self::$calls = [];
        stream_wrapper_register('pmfprobe', self::class);
    }

    public static function unregister(): void
    {
        stream_wrapper_unregister('pmfprobe');
    }

    /**
     * @return array<string, mixed>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        self::$calls[] = $path;

        return false;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$calls[] = $path;

        return false;
    }

    public function dir_opendir(string $path, int $options): bool
    {
        self::$calls[] = $path;

        return false;
    }
}
