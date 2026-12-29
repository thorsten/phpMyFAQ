<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;

#[CoversClass(TransitionGuard::class)]
#[CoversClass(TransitionProgress::class)]
#[UsesNamespace('phpMyFAQ')]
final class TransitionGuardTest extends TestCase
{
    use PluginFixtures;
    use SqliteDatabaseType;
    use TestDatabaseTrait;

    /** @var list<array{string, array<string, mixed>}> */
    private array $logged = [];

    private function guard(): TransitionGuard
    {
        $logged = &$this->logged;
        $logger = new class($logged) extends AbstractLogger {
            /** @param list<array{string, array<string, mixed>}> $logged */
            public function __construct(
                private array &$logged,
            ) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logged[] = [(string) $message, $context];
            }
        };

        return new TransitionGuard(new PluginRepository($this->createTestConfiguration()), $logger);
    }

    private function loadedPluginWithThrowingDestructor(): LoadedPlugin
    {
        $manifest = $this->writePlugin($this->uniquePluginName());
        $plugin = new class implements Plugin {
            public function register(PluginRegistrar $registrar): void {}

            public function __destruct()
            {
                throw new RuntimeException('destructor failed');
            }
        };

        return new LoadedPlugin($manifest, $plugin, new PluginRegistrations($manifest));
    }

    public function testTheOutcomeOfASuccessfulBodyIsReturnedUnchanged(): void
    {
        $outcome = $this->guard()->run('installation', 'Demo', static fn(TransitionProgress $progress): LifecycleOutcome => LifecycleOutcome::done());

        $this->assertTrue($outcome->succeeded());
        $this->assertSame([], $this->logged);
    }

    public function testAnUnreadableRegistryBeforeAnythingWasStoredIsARefusalAtTheStateStep(): void
    {
        $outcome = $this->guard()->run('installation', 'Demo', static function (TransitionProgress $progress): never {
            throw new PluginRegistryUnreadable('SELECT failed');
        });

        $this->assertSame(LifecycleStep::State, $outcome->refusal()?->step);
        $this->assertStringContainsString('so plugin "Demo" was not checked and nothing was changed', (string) $outcome->refusal()?->detail);
        $this->assertSame('The plugin registry could not be read.', $this->logged[0][0]);
        $this->assertSame('SELECT failed', $this->logged[0][1]['error']);
    }

    public function testAnUnreadableRegistryAfterAWriteSaysWhatWasStored(): void
    {
        $outcome = $this->guard()->run('update', 'Demo', static function (TransitionProgress $progress): never {
            $progress->stored('the new version is recorded');
            throw new PluginRegistryUnreadable('SELECT failed');
        });

        $this->assertSame(LifecycleStep::State, $outcome->refusal()?->step);
        $this->assertStringContainsString('after this was stored for plugin "Demo": the new version is recorded', (string) $outcome->refusal()?->detail);
    }

    public function testAnyOtherThrowableBecomesARefusalAtTheHookStepAndIsLogged(): void
    {
        $outcome = $this->guard()->run('activation', 'Demo', static function (TransitionProgress $progress): never {
            throw new RuntimeException('plugin code broke');
        });

        $this->assertSame(LifecycleStep::Hook, $outcome->refusal()?->step);
        $this->assertSame('The activation of plugin "Demo" failed: plugin code broke', $outcome->refusal()?->detail);
        $this->assertSame(RuntimeException::class, $this->logged[0][1]['exception_class']);
        $this->assertSame('activation', $this->logged[0][1]['transition']);
    }

    public function testAThrowableAfterAWriteNamesTheStoredState(): void
    {
        $outcome = $this->guard()->run('activation', 'Demo', static function (TransitionProgress $progress): never {
            $progress->stored('the plugin is switched on');
            throw new RuntimeException('plugin code broke');
        });

        $this->assertSame(LifecycleStep::Hook, $outcome->refusal()?->step);
        $this->assertStringContainsString('was stored (the plugin is switched on), but the plugin\'s code failed afterwards: plugin code broke', (string) $outcome->refusal()?->detail);
    }

    public function testADestructorThatThrowsOnReleaseTurnsASuccessIntoARefusalAndIsLogged(): void
    {
        $loaded = $this->loadedPluginWithThrowingDestructor();

        $outcome = $this->guard()->run('installation', 'Demo', static function (TransitionProgress $progress) use (&$loaded): LifecycleOutcome {
            $progress->hold($loaded);
            $loaded = null;

            return LifecycleOutcome::done();
        });

        $this->assertSame(LifecycleStep::Hook, $outcome->refusal()?->step);
        $this->assertStringContainsString('destructor failed', (string) $outcome->refusal()?->detail);
        $this->assertSame('A plugin failed during a lifecycle transition.', $this->logged[0][0]);
    }

    public function testADestructorThatThrowsOnReleaseKeepsAnEarlierRefusal(): void
    {
        $loaded = $this->loadedPluginWithThrowingDestructor();

        $outcome = $this->guard()->run('installation', 'Demo', static function (TransitionProgress $progress) use (&$loaded): LifecycleOutcome {
            $progress->hold($loaded);
            $loaded = null;

            return LifecycleOutcome::refused(LifecycleStep::Migrations, 'A migration failed.');
        });

        $this->assertSame(LifecycleStep::Migrations, $outcome->refusal()?->step);
        $this->assertSame(
            'A migration failed. The plugin\'s code also failed afterwards: destructor failed',
            $outcome->refusal()?->detail,
        );
    }

    public function testAPluginThatIsNotActiveIsNoLongerAutoloadableAfterwards(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name);
        $loader = new PluginLoader($this->createTestConfiguration(), new \Psr\Log\NullLogger());
        $loader->load($manifest);
        $class = 'phpMyFAQ\\Plugin\\' . $name . '\\' . $name . 'Plugin';
        $this->assertTrue(class_exists($class));

        $this->guard()->run('installation', $name, static fn(TransitionProgress $progress): LifecycleOutcome => LifecycleOutcome::done());

        $registered = new \ReflectionProperty(PluginLoader::class, 'plugins');
        $this->assertArrayNotHasKey('phpMyFAQ\\Plugin\\' . $name . '\\', $registered->getValue());
    }

    public function testProgressRemembersWhatWasStoredAndNothingBefore(): void
    {
        $progress = new TransitionProgress();
        $this->assertNull($progress->whatWasStored());

        $progress->stored('the state is recorded');

        $this->assertSame('the state is recorded', $progress->whatWasStored());
    }
}
