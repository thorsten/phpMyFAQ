<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Closure;
use ErrorException;
use phpMyFAQ\Scheduler\ScheduledTaskInterface;
use phpMyFAQ\Scheduler\TaskResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;

#[CoversClass(PluginRegistrar::class)]
#[CoversClass(PluginRegistrations::class)]
#[CoversClass(PluginPaths::class)]
#[CoversClass(RegistrationRefusal::class)]
#[CoversClass(AdminNavigationEntry::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginRegistrarHostileInputTest extends TestCase
{
    use PluginRegistrationsTestTrait;

    private ?PluginManifest $current = null;

    private function registrar(PluginCapability ...$capabilities): PluginRegistrar
    {
        $manifest = $this->manifest('DemoPlugin', ...$capabilities);
        foreach (['Controller', 'templates', 'translations', 'assets'] as $directory) {
            mkdir($manifest->directory . '/' . $directory);
        }

        file_put_contents($manifest->directory . '/assets/demo.css', 'body{}');
        file_put_contents($manifest->directory . '/assets/demo.js', '1;');
        file_put_contents($manifest->directory . '/assets/demo.txt', 'x');
        $this->current = $manifest;

        return new PluginRegistrar($manifest, $this->createStub(PluginContext::class));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostilePaths(): array
    {
        return [
            'empty' => [''],
            'only a dot' => ['.'],
            'only a slash' => ['/'],
            'absolute' => ['/etc'],
            'parent' => ['..'],
            'parent segment' => ['assets/../assets'],
            'parent at the start' => ['../DemoPlugin/assets'],
            'backslash' => ['assets\\x'],
            'nul' => ["assets\0/x"],
            'newline' => ["assets\n"],
            'control character' => ["assets\x1b"],
            'drive letter' => ['C:assets'],
            'stream wrapper' => ['phar://assets'],
            'missing' => ['nothing-here'],
        ];
    }

    #[DataProvider('hostilePaths')]
    public function testDirectoryMethodsRefuseHostilePaths(string $path): void
    {
        $calls = [
            PluginCapability::Routes->value => static fn(PluginRegistrar $r) => $r->addControllers(
                $path,
                RouteContext::Api,
            ),
            PluginCapability::Templates->value => static fn(PluginRegistrar $r) => $r->addTemplatePath($path),
            PluginCapability::Translations->value => static fn(PluginRegistrar $r) => $r->addTranslations($path),
        ];

        foreach ($calls as $capability => $call) {
            $registrar = $this->registrar(PluginCapability::from($capability));
            try {
                $call($registrar);
                self::fail(sprintf('"%s" was accepted by the method for "%s".', addcslashes($path, "\0..\37"), $capability));
            } catch (PluginException) {
                self::assertSame([], $registrar->registrations()->controllerDirectories);
                self::assertSame([], $registrar->registrations()->templatePaths);
                self::assertSame([], $registrar->registrations()->translationDirectories);
            }
        }
    }

    #[DataProvider('hostilePaths')]
    public function testAssetMethodsRefuseHostilePaths(string $path): void
    {
        $registrar = $this->registrar(PluginCapability::Assets);

        foreach ([
            static fn() => $registrar->addStylesheet($path),
            static fn() => $registrar->addScript($path),
        ] as $call) {
            try {
                $call();
                self::fail('The path was accepted.');
            } catch (PluginException) {
            }
        }

        self::assertSame([], $registrar->registrations()->stylesheets);
        self::assertSame([], $registrar->registrations()->scripts);
    }

    public function testTheMessageNamesPluginMethodAndPrintableValue(): void
    {
        $registrar = $this->registrar(PluginCapability::Templates);

        try {
            $registrar->addTemplatePath("evil\x1b[31m\0");
            self::fail('Accepted.');
        } catch (PluginException $exception) {
            self::assertStringContainsString('DemoPlugin', $exception->getMessage());
            self::assertStringContainsString('addTemplatePath', $exception->getMessage());
            self::assertStringContainsString('evil', $exception->getMessage());
            self::assertSame(0, preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $exception->getMessage()));
        }
    }

    public function testAFileIsNotAcceptedAsADirectoryAndTheOtherWayRound(): void
    {
        $registrar = $this->registrar(PluginCapability::Templates, PluginCapability::Assets);

        try {
            $registrar->addTemplatePath('assets/demo.css');
            self::fail('A file was accepted as a directory.');
        } catch (PluginException) {
        }

        $this->expectException(PluginException::class);
        $registrar->addStylesheet('assets');
    }

    public function testAssetsNeedTheirExtension(): void
    {
        $registrar = $this->registrar(PluginCapability::Assets);

        foreach ([
            static fn() => $registrar->addStylesheet('assets/demo.js'),
            static fn() => $registrar->addScript('assets/demo.css'),
            static fn() => $registrar->addScript('assets/demo.txt'),
        ] as $call) {
            try {
                $call();
                self::fail('A wrong extension was accepted.');
            } catch (PluginException $exception) {
                self::assertStringContainsString('.', $exception->getMessage());
            }
        }

        self::assertSame([], $registrar->registrations()->scripts);
    }

    public function testDirectoriesAreStoredAbsoluteAndReal(): void
    {
        $registrar = $this->registrar(PluginCapability::Routes, PluginCapability::Templates);
        $registrar->addControllers('./Controller', RouteContext::AdminApi);
        $registrar->addTemplatePath('templates');

        $recorded = $registrar->registrations();
        self::assertSame(
            [(string) realpath($this->current?->directory . '/Controller')],
            $recorded->controllerDirectories['admin-api'],
        );
        self::assertSame([(string) realpath($this->current?->directory . '/templates')], $recorded->templatePaths);
    }

    public function testASymlinkedDirectoryIsRefusedEvenInsideThePlugin(): void
    {
        $registrar = $this->registrar(PluginCapability::Templates);
        symlink($this->current?->directory . '/templates', $this->current?->directory . '/linked');

        $this->expectException(PluginException::class);
        $registrar->addTemplatePath('linked');
    }

    public function testADirectoryBelowASymlinkIsRefused(): void
    {
        $registrar = $this->registrar(PluginCapability::Templates);
        $outside = sys_get_temp_dir() . '/pmf-outside-' . bin2hex(random_bytes(6));
        mkdir($outside . '/inner', 0o755, true);
        $this->temporaryPluginRoots[] = $outside;
        symlink($outside, $this->current?->directory . '/escape');

        $this->expectException(PluginException::class);
        $registrar->addTemplatePath('escape/inner');
    }

    public function testASymlinkedFileIsRefused(): void
    {
        $registrar = $this->registrar(PluginCapability::Assets);
        $outside = sys_get_temp_dir() . '/pmf-outside-' . bin2hex(random_bytes(6));
        mkdir($outside);
        $this->temporaryPluginRoots[] = $outside;
        file_put_contents($outside . '/x.js', '1;');
        symlink($outside . '/x.js', $this->current?->directory . '/assets/x.js');

        $this->expectException(PluginException::class);
        $registrar->addScript('assets/x.js');
    }

    public function testASiblingDirectoryWithTheSamePrefixIsNotInsideThePlugin(): void
    {
        $registrar = $this->registrar(PluginCapability::Templates);
        $sibling = $this->current?->directory . '-evil';
        mkdir($sibling . '/templates', 0o755, true);
        $this->temporaryPluginRoots[] = $sibling;

        $this->expectException(PluginException::class);
        $registrar->addTemplatePath('../DemoPlugin-evil/templates');
    }

    public function testProbesRunWithoutRaisingWarningsAsExceptions(): void
    {
        $registrar = $this->registrar(PluginCapability::Templates);
        $previous = set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            $registrar->addTemplatePath('missing/deeper');
            self::fail('Accepted.');
        } catch (PluginException) {
            self::assertTrue(true);
        } finally {
            restore_error_handler();
            unset($previous);
        }
    }

    public function testThePluginDirectoryItselfIsRefused(): void
    {
        $registrar = $this->registrar(PluginCapability::Templates);

        $this->expectException(PluginException::class);
        $registrar->addTemplatePath('./');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostileServiceIds(): array
    {
        return [
            'empty' => [''],
            'newline' => ["calc\n"],
            'nul' => ["calc\0"],
            'space' => ['a b'],
            'slash' => ['a/b'],
            'leading digit' => ['1abc'],
            'leading dot' => ['.abc'],
            'too long' => [str_repeat('a', 129)],
        ];
    }

    #[DataProvider('hostileServiceIds')]
    public function testHostileServiceIdsAreRefused(string $id): void
    {
        $registrar = $this->registrar(PluginCapability::Services);

        try {
            $registrar->addService($id, static fn(): object => new \stdClass());
            self::fail('The service id was accepted.');
        } catch (PluginException $exception) {
            self::assertStringContainsString('DemoPlugin', $exception->getMessage());
            self::assertStringContainsString('addService', $exception->getMessage());
        }

        self::assertSame([], $registrar->registrations()->services);
    }

    public function testAServiceCannotLeaveThePluginNamespace(): void
    {
        $registrar = $this->registrar(PluginCapability::Services);
        $registrar->addService('phpmyfaq.configuration', static fn(): object => new \stdClass());
        $registrar->addService('phpMyFAQ\\Plugin\\DemoPlugin\\Calculator', static fn(): object => new \stdClass());

        self::assertSame(
            ['plugin.demo-plugin.phpmyfaq.configuration', 'plugin.demo-plugin.phpMyFAQ\\Plugin\\DemoPlugin\\Calculator'],
            array_keys($registrar->registrations()->services),
        );
    }

    public function testTheFactoryIsStoredAndNeverCalled(): void
    {
        $registrar = $this->registrar(PluginCapability::Services);
        $calls = 0;
        $factory = static function () use (&$calls): object {
            ++$calls;

            return new \stdClass();
        };
        $registrar->addService('calculator', $factory);

        self::assertSame(0, $calls);
        self::assertInstanceOf(Closure::class, $registrar->registrations()->services['plugin.demo-plugin.calculator']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function hostileNavigation(): array
    {
        return [
            'label is text' => ['Plugin menu', 'plugin.demo-plugin.settings'],
            'label of another plugin' => ['plugin.other-plugin.menu', 'plugin.demo-plugin.settings'],
            'label is only the prefix' => ['plugin.demo-plugin.', 'plugin.demo-plugin.settings'],
            'label with newline' => ["plugin.demo-plugin.menu\n", 'plugin.demo-plugin.settings'],
            'route of another plugin' => ['plugin.demo-plugin.menu', 'plugin.other-plugin.settings'],
            'route is only the prefix' => ['plugin.demo-plugin.menu', 'plugin.demo-plugin.'],
            'route with newline' => ['plugin.demo-plugin.menu', "plugin.demo-plugin.settings\n"],
            'route with control character' => ['plugin.demo-plugin.menu', "plugin.demo-plugin.a\x1bb"],
        ];
    }

    #[DataProvider('hostileNavigation')]
    public function testHostileNavigationEntriesAreRefused(string $label, string $route): void
    {
        $registrar = $this->registrar(PluginCapability::AdminNavigation);

        try {
            $registrar->addAdminNavigation(new AdminNavigationEntry(
                $label,
                $route,
                new PluginPermission('demo-plugin', 'manage'),
            ));
            self::fail('The entry was accepted.');
        } catch (PluginException $exception) {
            self::assertStringContainsString('addAdminNavigation', $exception->getMessage());
            self::assertSame(0, preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $exception->getMessage()));
        }

        self::assertSame([], $registrar->registrations()->adminNavigation);
    }

    /**
     * @return array<string, array{Command}>
     */
    public static function hostileCommands(): array
    {
        $aliased = new Command('demo-plugin:ok');
        $aliased->setAliases(['phpmyfaq:update']);

        return [
            'core command' => [new Command('phpmyfaq:update')],
            'other plugin' => [new Command('other-plugin:sync')],
            'no namespace' => [new Command('demo-plugin')],
            'prefix inside the name' => [new Command('x:demo-plugin:sync')],
            'alias in the core namespace' => [$aliased],
            'unnamed' => [new Command()],
        ];
    }

    #[DataProvider('hostileCommands')]
    public function testHostileCommandsAreRefused(Command $command): void
    {
        $registrar = $this->registrar(PluginCapability::Commands);

        try {
            $registrar->addCommand($command);
            self::fail('The command was accepted.');
        } catch (PluginException $exception) {
            self::assertStringContainsString('addCommand', $exception->getMessage());
        }

        self::assertSame([], $registrar->registrations()->commands);
    }

    public function testACommandThatThrowsWhileReadingItsNameIsRefused(): void
    {
        $command = new class extends Command {
            public function __construct()
            {
            }

            public function getName(): ?string
            {
                throw new RuntimeException('plugin logic ran');
            }
        };
        $registrar = $this->registrar(PluginCapability::Commands);

        try {
            $registrar->addCommand($command);
            self::fail('Accepted.');
        } catch (PluginException $exception) {
            self::assertStringContainsString('DemoPlugin', $exception->getMessage());
            self::assertInstanceOf(RuntimeException::class, $exception->getPrevious());
        }
    }

    public function testACommandCannotBeRegisteredTwice(): void
    {
        $registrar = $this->registrar(PluginCapability::Commands);
        $registrar->addCommand(new Command('demo-plugin:sync'));

        $this->expectException(PluginException::class);
        $registrar->addCommand(new Command('demo-plugin:sync'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostileTaskNames(): array
    {
        return [
            'core task' => ['backup'],
            'other plugin' => ['plugin.other-plugin.sync'],
            'only the prefix' => ['plugin.demo-plugin.'],
            'newline' => ["plugin.demo-plugin.sync\n"],
            'empty' => [''],
        ];
    }

    #[DataProvider('hostileTaskNames')]
    public function testHostileScheduledTasksAreRefused(string $name): void
    {
        $registrar = $this->registrar(PluginCapability::ScheduledTasks);

        try {
            $registrar->addScheduledTask($this->task($name));
            self::fail('The task was accepted.');
        } catch (PluginException $exception) {
            self::assertStringContainsString('addScheduledTask', $exception->getMessage());
            self::assertSame(0, preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $exception->getMessage()));
        }

        self::assertSame([], $registrar->registrations()->scheduledTasks);
    }

    public function testATaskThatThrowsWhileReadingItsNameIsRefused(): void
    {
        $task = new class implements ScheduledTaskInterface {
            public function getName(): string
            {
                throw new RuntimeException('plugin logic ran');
            }

            public function getIntervalSeconds(): int
            {
                return 1;
            }

            public function run(): TaskResult
            {
                return new TaskResult(true);
            }
        };
        $registrar = $this->registrar(PluginCapability::ScheduledTasks);

        try {
            $registrar->addScheduledTask($task);
            self::fail('Accepted.');
        } catch (PluginException $exception) {
            self::assertInstanceOf(RuntimeException::class, $exception->getPrevious());
        }
    }

    public function testATaskCannotBeRegisteredTwice(): void
    {
        $registrar = $this->registrar(PluginCapability::ScheduledTasks);
        $registrar->addScheduledTask($this->task('plugin.demo-plugin.sync'));

        $this->expectException(PluginException::class);
        $registrar->addScheduledTask($this->task('plugin.demo-plugin.sync'));
    }

    public function testASnapshotKeepsWhatWasRegisteredBeforeItWasTaken(): void
    {
        $registrar = $this->registrar(PluginCapability::Commands);
        $registrar->addCommand(new Command('demo-plugin:one'));
        $snapshot = $registrar->registrations();

        try {
            $registrar->addCommand(new Command('demo-plugin:two'));
            self::fail('A late registration was accepted.');
        } catch (PluginException) {
            self::assertCount(1, $snapshot->commands);
            self::assertCount(1, $registrar->registrations()->commands);
        }
    }

    public function testAMigrationOrSubscriberIsNeverUsedHere(): void
    {
        $subscriber = new class implements \Symfony\Component\EventDispatcher\EventSubscriberInterface {
            public static int $asked = 0;

            public static function getSubscribedEvents(): array
            {
                ++self::$asked;

                return [];
            }
        };
        $registrar = $this->registrar(PluginCapability::Subscribers);
        $registrar->addSubscriber($subscriber);

        self::assertSame(0, $subscriber::$asked);
        self::assertSame([$subscriber], $registrar->registrations()->subscribers);
    }

    public function testEveryAddMethodFailsAfterTheRegistrationsWereTaken(): void
    {
        $registrar = $this->registrar(
            PluginCapability::Templates,
            PluginCapability::Services,
            PluginCapability::Commands,
        );
        $registrar->registrations();

        foreach ([
            static fn() => $registrar->addTemplatePath('templates'),
            static fn() => $registrar->addService('late', static fn(): object => new \stdClass()),
            static fn() => $registrar->addCommand(new Command('demo-plugin:late')),
        ] as $late) {
            try {
                $late();
                self::fail('A late registration was accepted.');
            } catch (PluginException $exception) {
                self::assertStringContainsString('registrations are closed', $exception->getMessage());
                self::assertStringContainsString('DemoPlugin', $exception->getMessage());
            }
        }

        $again = $registrar->registrations();
        self::assertSame([], $again->templatePaths);
        self::assertSame([], $again->services);
        self::assertSame([], $again->commands);
    }

    public function testRegistrationsCanBeReadRepeatedly(): void
    {
        $registrar = $this->registrar(PluginCapability::Templates);
        $registrar->addTemplatePath('templates');

        self::assertEquals($registrar->registrations(), $registrar->registrations());
    }

    public function testAControllerDirectoryBelongsToOneContext(): void
    {
        $registrar = $this->registrar(PluginCapability::Routes);
        $registrar->addControllers('Controller', RouteContext::Api);

        foreach ([RouteContext::Api, RouteContext::Admin] as $context) {
            try {
                $registrar->addControllers('./Controller', $context);
                self::fail('The directory was registered twice.');
            } catch (PluginException $exception) {
                self::assertStringContainsString('already registered', $exception->getMessage());
            }
        }

        self::assertCount(1, $registrar->registrations()->controllerDirectories['api']);
        self::assertArrayNotHasKey('admin', $registrar->registrations()->controllerDirectories);
    }

    public function testTemplateAndTranslationDirectoriesAreRegisteredOnce(): void
    {
        $registrar = $this->registrar(PluginCapability::Templates, PluginCapability::Translations);
        $registrar->addTemplatePath('templates');
        $registrar->addTranslations('translations');

        foreach ([
            static fn() => $registrar->addTemplatePath('./templates'),
            static fn() => $registrar->addTranslations('./translations'),
        ] as $again) {
            try {
                $again();
                self::fail('Registered twice.');
            } catch (PluginException $exception) {
                self::assertStringContainsString('already registered', $exception->getMessage());
            }
        }

        self::assertCount(1, $registrar->registrations()->templatePaths);
        self::assertCount(1, $registrar->registrations()->translationDirectories);
    }

    public function testAnAssetIsRegisteredOnce(): void
    {
        $registrar = $this->registrar(PluginCapability::Assets);
        $registrar->addStylesheet('assets/demo.css');
        $registrar->addScript('assets/demo.js');

        foreach ([
            static fn() => $registrar->addStylesheet('./assets/demo.css'),
            static fn() => $registrar->addScript('./assets/demo.js'),
        ] as $again) {
            try {
                $again();
                self::fail('Registered twice.');
            } catch (PluginException $exception) {
                self::assertStringContainsString('already registered', $exception->getMessage());
            }
        }

        self::assertSame(['assets/demo.css'], $registrar->registrations()->stylesheets);
        self::assertSame(['assets/demo.js'], $registrar->registrations()->scripts);
    }

    public function testASubscriberInstanceIsRegisteredOnce(): void
    {
        $subscriber = new class implements \Symfony\Component\EventDispatcher\EventSubscriberInterface {
            public static function getSubscribedEvents(): array
            {
                return [];
            }
        };
        $registrar = $this->registrar(PluginCapability::Subscribers);
        $registrar->addSubscriber($subscriber);

        try {
            $registrar->addSubscriber($subscriber);
            self::fail('Registered twice.');
        } catch (PluginException $exception) {
            self::assertStringContainsString('already registered', $exception->getMessage());
        }

        self::assertCount(1, $registrar->registrations()->subscribers);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedAssetPaths(): array
    {
        return [
            'empty segment' => ['assets//demo.js'],
            'trailing slash' => ['assets/demo.js/'],
            'leading slash' => ['/assets/demo.js'],
        ];
    }

    #[DataProvider('malformedAssetPaths')]
    public function testMalformedAssetPathsAreRefused(string $path): void
    {
        $registrar = $this->registrar(PluginCapability::Assets);

        $this->expectException(PluginException::class);
        $registrar->addScript($path);
    }

    public function testTheStoredAssetPathComesFromTheRealFile(): void
    {
        $registrar = $this->registrar(PluginCapability::Assets);
        $registrar->addScript('./assets/./demo.js');

        self::assertSame(['assets/demo.js'], $registrar->registrations()->scripts);
    }

    private function task(string $name): ScheduledTaskInterface
    {
        return new class($name) implements ScheduledTaskInterface {
            public function __construct(
                private readonly string $name,
            ) {
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function getIntervalSeconds(): int
            {
                return 3600;
            }

            public function run(): TaskResult
            {
                return new TaskResult(true);
            }
        };
    }
}
