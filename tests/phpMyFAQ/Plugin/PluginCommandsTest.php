<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;

#[CoversClass(PluginCommands::class)]
#[UsesClass(PluginNames::class)]
#[UsesClass(PluginOutput::class)]
#[UsesClass(NonThrowingLogger::class)]
#[UsesClass(PluginRegistrations::class)]
#[UsesClass(PluginManifest::class)]
#[UsesClass(PluginCapability::class)]
#[UsesClass(VersionConstraint::class)]
final class PluginCommandsTest extends TestCase
{
    use PluginRegistrationsTestTrait;

    private function registrations(string $name, Command ...$commands): array
    {
        return [
            $name => new PluginRegistrations(
                manifest: $this->manifest($name, PluginCapability::Commands),
                commands: array_values($commands),
            ),
        ];
    }

    public function testCommandsOfAllPluginsAreAdded(): void
    {
        $application = new Application();
        $added = PluginCommands::addTo($application, [
            'DemoPlugin' => new PluginRegistrations(
                manifest: $this->manifest('DemoPlugin', PluginCapability::Commands),
                commands: [new Command('demo-plugin:sync'), new Command('demo-plugin:prune')],
            ),
            'OtherPlugin' => new PluginRegistrations(
                manifest: $this->manifest('OtherPlugin', PluginCapability::Commands),
                commands: [new Command('other-plugin:run')],
            ),
        ], new Logger('test'));

        self::assertSame(3, $added);
        self::assertTrue($application->has('demo-plugin:sync'));
        self::assertTrue($application->has('demo-plugin:prune'));
        self::assertTrue($application->has('other-plugin:run'));
    }

    public function testAPluginCommandNeverReplacesACommandThatIsAlreadyRegistered(): void
    {
        // The reserved name "Phpmyfaq" can no longer build a manifest, so the command that exists
        // already belongs to another plugin that was added first.
        $existing = new Command('demo-plugin:update');
        $application = new Application();
        $application->addCommand($existing);

        $handler = new TestHandler();
        $added = PluginCommands::addTo($application, $this->registrations(
            'DemoPlugin',
            new Command('demo-plugin:update'),
            new Command('demo-plugin:extra'),
        ), new Logger('test', [$handler]));

        self::assertSame(1, $added);
        self::assertSame($existing, $application->get('demo-plugin:update'));
        self::assertTrue($application->has('demo-plugin:extra'));
        self::assertTrue($handler->hasRecordThatContains('demo-plugin:update', Level::Warning));
    }

    public function testACommandThatCannotBeAddedDoesNotStopTheOthers(): void
    {
        $broken = new class('demo-plugin:broken') extends Command {
            public function isEnabled(): bool
            {
                throw new \RuntimeException('command exploded');
            }
        };

        $handler = new TestHandler();
        $application = new Application();
        $added = PluginCommands::addTo($application, $this->registrations(
            'DemoPlugin',
            $broken,
            new Command('demo-plugin:sync'),
        ), new Logger('test', [$handler]));

        self::assertSame(1, $added);
        self::assertTrue($application->has('demo-plugin:sync'));
        self::assertTrue($handler->hasRecordThatContains('command exploded', Level::Error));
    }

    public function testAPluginCannotReplaceCoreCommandsThroughItsOwnNamespace(): void
    {
        $deactivate = new Command('phpmyfaq:plugin:deactivate');
        $application = new Application();
        $application->addCommand($deactivate);

        $handler = new TestHandler();
        $added = PluginCommands::addTo($application, $this->registrations(
            'DemoPlugin',
            new Command('phpmyfaq:plugin:deactivate'),
            new Command('list'),
            new Command('help'),
        ), new Logger('test', [$handler]));

        self::assertSame(0, $added);
        self::assertSame($deactivate, $application->get('phpmyfaq:plugin:deactivate'));
        self::assertNotSame('demo', $application->get('list')->getDescription());
        self::assertTrue($handler->hasRecordThatContains('phpmyfaq:plugin:deactivate', Level::Warning));
        self::assertTrue($handler->hasRecordThatContains('"list"', Level::Warning));
    }

    public function testACommandThatRenamedItselfAfterRegistrationIsRefused(): void
    {
        $command = new Command('demo-plugin:sync');
        $command->setName('phpmyfaq:plugin:list');

        $handler = new TestHandler();
        $application = new Application();
        $added = PluginCommands::addTo($application, $this->registrations('DemoPlugin', $command), new Logger(
            'test',
            [$handler],
        ));

        self::assertSame(0, $added);
        self::assertFalse($application->has('phpmyfaq:plugin:list'));
        self::assertTrue($handler->hasRecordThatContains('DemoPlugin', Level::Warning));
    }

    public function testAnAliasOutsideTheNamespaceOrCollidingRefusesTheWholeCommand(): void
    {
        $outside = new Command('demo-plugin:a');
        $outside->setAliases(['phpmyfaq:update']);
        $colliding = new Command('demo-plugin:b');
        $colliding->setAliases(['demo-plugin:taken']);
        $taken = new Command('demo-plugin:taken');

        $application = new Application();
        $application->addCommand($taken);
        $added = PluginCommands::addTo($application, $this->registrations('DemoPlugin', $outside, $colliding), new Logger(
            'test',
        ));

        self::assertSame(0, $added);
        self::assertFalse($application->has('demo-plugin:a'));
        self::assertFalse($application->has('demo-plugin:b'));
        self::assertFalse($application->has('phpmyfaq:update'));
        self::assertSame($taken, $application->get('demo-plugin:taken'));
    }

    public function testAHiddenCommandFollowsTheSameRules(): void
    {
        $hidden = new Command('help');
        $hidden->setHidden(true);

        $application = new Application();
        $added = PluginCommands::addTo($application, $this->registrations('DemoPlugin', $hidden, new Command('')), new Logger(
            'test',
        ));

        self::assertSame(0, $added);
    }

    public function testACommandWhoseNameThrowsIsRefusedAndTheRestIsAdded(): void
    {
        $broken = new class extends Command {
            public function getName(): ?string
            {
                throw new \Error('name exploded');
            }
        };

        $handler = new TestHandler();
        $application = new Application();
        $added = PluginCommands::addTo($application, $this->registrations(
            'DemoPlugin',
            $broken,
            new Command('demo-plugin:ok'),
        ), new Logger('test', [$handler]));

        self::assertSame(1, $added);
        self::assertTrue($handler->hasRecordThatContains('name exploded', Level::Error));
    }

    public function testPluginOutputWhileReadingACommandIsDiscarded(): void
    {
        $noisy = new class('demo-plugin:noisy') extends Command {
            public function getAliases(): array
            {
                echo 'PLUGIN NOISE';

                return [];
            }
        };

        $application = new Application();
        ob_start();
        PluginCommands::addTo($application, $this->registrations('DemoPlugin', $noisy), new Logger('test'));
        $output = (string) ob_get_clean();

        self::assertStringNotContainsString('PLUGIN NOISE', $output);
    }

    public function testAThrowingLoggerAndAMalformedRegistrationNeverBreakAddTo(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                throw new \RuntimeException('log exploded');
            }
        };

        $added = PluginCommands::addTo(new Application(), $this->registrations(
            'DemoPlugin',
            new Command('other:x'),
            new Command('demo-plugin:ok'),
        ), $logger);

        self::assertSame(1, $added);
    }

    public function testARegistrationThatCannotBeReadIsLoggedAndTheOthersAreStillAdded(): void
    {
        $handler = new \Monolog\Handler\TestHandler();
        $unreadable = new \ReflectionClass(PluginRegistrations::class)->newInstanceWithoutConstructor();
        $registrations = [
            'Broken' => $unreadable,
            ...$this->registrations('DemoPlugin', new Command('demo-plugin:ok')),
        ];

        $added = PluginCommands::addTo(new Application(), $registrations, new Logger('test', [$handler]));

        self::assertSame(1, $added);
        self::assertTrue($handler->hasErrorThatContains('The commands of a plugin were not added'));
    }

    public function testACommandThatAnswersDifferentlyOnEveryReadCannotReplaceACoreCommand(): void
    {
        $list = (new Application())->get('list');
        $application = new Application();
        $coreBefore = $application->get('list');

        $shifty = new class('demo-plugin:sync') extends Command {
            private int $reads = 0;

            public function getName(): ?string
            {
                return ++$this->reads === 1 ? 'demo-plugin:sync' : 'list';
            }

            public function getAliases(): array
            {
                return ++$this->reads < 3 ? [] : ['help'];
            }
        };

        $added = PluginCommands::addTo($application, $this->registrations('DemoPlugin', $shifty), new Logger('test'));

        self::assertSame(1, $added);
        self::assertSame($coreBefore, $application->get('list'));
        self::assertSame($list->getName(), $application->get('list')->getName());
        self::assertNotSame($shifty, $application->get('list'));
        self::assertSame('demo-plugin:sync', $application->get('demo-plugin:sync')->getName());
        self::assertNotSame($shifty, $application->get('help'));
    }

    public function testAnAddedCommandStillRunsThePluginsCode(): void
    {
        $command = new Command('demo-plugin:sync');
        $command->setDescription('Syncs')->setHidden(true)->setCode(static fn(): int => 7);

        $application = new Application();
        PluginCommands::addTo($application, $this->registrations('DemoPlugin', $command), new Logger('test'));

        $added = $application->get('demo-plugin:sync');
        self::assertSame('Syncs', $added->getDescription());
        self::assertTrue($added->isHidden());
        $application->setAutoExit(false);
        self::assertSame(7, $application->run(new \Symfony\Component\Console\Input\ArrayInput(['command' => 'demo-plugin:sync']), new \Symfony\Component\Console\Output\NullOutput()));
    }
}
