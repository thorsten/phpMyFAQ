<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use DateTimeImmutable;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Event\DomainEvent;
use phpMyFAQ\Event\Faq\FaqCreated;
use phpMyFAQ\Plugin\EnhancedExample\Command\NotesCountCommand;
use phpMyFAQ\Plugin\EnhancedExample\Migration\CreateNotesTable;
use phpMyFAQ\Plugin\EnhancedExample\NoteRepository;
use phpMyFAQ\Plugin\EnhancedExample\NotesUnavailable;
use phpMyFAQ\Plugin\EnhancedExample\Subscriber\FaqCreatedSubscriber;
use phpMyFAQ\Plugin\EnhancedExample\Subscriber\GreetingSubscriber;
use phpMyFAQ\Plugin\EnhancedExample\Task\PruneNotesTask;
use phpMyFAQ\Plugin\Testing\PluginTestCase;
use phpMyFAQ\Routing\AttributeRouteLoader;
use phpMyFAQ\Setup\Migration\Operations\OperationRecorder;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Throwable;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The bundled plugins live outside the measured source directory, so they are no coverage target.
 * What the plugin does through the real plugin loader, the Kernel and the lifecycle manager is
 * tested in tests/phpMyFAQ/Functional/EnhancedExamplePluginLifecycleTest.php.
 */
#[CoversNothing]
final class EnhancedExamplePluginTest extends PluginTestCase
{
    use SqliteDatabaseType;
    use TestDatabaseTrait;

    private const string DIRECTORY = PMF_ROOT_DIR . '/content/plugins/EnhancedExample';

    private const string RIGHT = 'plugin.enhanced-example.manage_notes';

    protected function setUp(): void
    {
        parent::setUp();
        // The plugin builds its repository and its migration from the Configuration singleton.
        $this->createTestConfiguration();

        Translation::resetInstance();
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();
    }

    protected function tearDown(): void
    {
        Translation::resetInstance();

        parent::tearDown();
    }

    protected function manifestFile(): string
    {
        return self::DIRECTORY . '/plugin.json';
    }

    public function testTheManifestDeclaresEveryCapability(): void
    {
        $this->assertEqualsCanonicalizing(PluginCapability::cases(), $this->manifest()->capabilities);
        $this->assertTrue($this->manifest()->supports('4.3.0'));
        $this->assertSame('enhanced-example', $this->manifest()->slug());
    }

    public function testItRegistersOneOfEverything(): void
    {
        $registrations = $this->registrations();

        $this->assertCount(2, $registrations->subscribers);
        $this->assertSame(
            [RouteContext::Admin->value => [realpath(self::DIRECTORY . '/Controller')]],
            $registrations->controllerDirectories,
        );
        $this->assertSame(
            [
                'plugin.enhanced-example.notes',
                'plugin.enhanced-example.' . EnhancedExample\Controller\NotesController::class,
            ],
            array_keys($registrations->services),
        );
        $this->assertCount(1, $registrations->migrations);
        $this->assertInstanceOf(CreateNotesTable::class, $registrations->migrations[0]);
        $this->assertSame([realpath(self::DIRECTORY . '/templates')], $registrations->templatePaths);
        $this->assertSame(['assets/style.css', 'assets/admin-style.css'], $registrations->stylesheets);
        $this->assertSame(['assets/script.js', 'assets/admin-script.js'], $registrations->scripts);
        $this->assertSame([realpath(self::DIRECTORY . '/translations')], $registrations->translationDirectories);
        $this->assertCount(1, $registrations->settings);
        $this->assertSame('retentionDays', $registrations->settings[0]->key);
        $this->assertSame('30', $registrations->settings[0]->default);
        $this->assertSame(PluginSettingType::Number, $registrations->settings[0]->type);
        $this->assertSame('plugin.enhanced-example.retentionDays', $registrations->settings[0]->labelKey);
        $this->assertCount(1, $registrations->permissions);
        $this->assertSame(self::RIGHT, $registrations->permissions[0]->rightName());
        $this->assertCount(1, $registrations->adminNavigation);
        $this->assertSame('plugin.enhanced-example.notes', $registrations->adminNavigation[0]->routeName);
        $this->assertSame('plugin.enhanced-example.navigation', $registrations->adminNavigation[0]->labelKey);
        $this->assertSame(self::RIGHT, $registrations->adminNavigation[0]->permission->rightName());
        $this->assertCount(1, $registrations->commands);
        $this->assertInstanceOf(NotesCountCommand::class, $registrations->commands[0]);
        $this->assertSame('enhanced-example:notes:count', $registrations->commands[0]->getName());
        $this->assertCount(1, $registrations->scheduledTasks);
        $this->assertInstanceOf(PruneNotesTask::class, $registrations->scheduledTasks[0]);
    }

    public function testTheServiceFactoryBuildsTheRepository(): void
    {
        $factory = $this->registrations()->services['plugin.enhanced-example.notes'];

        $this->assertInstanceOf(NoteRepository::class, $factory());
    }

    public function testTheRouteFollowsThePluginRouteRules(): void
    {
        $log = new TestHandler();
        $registrations = $this->registrations();

        $routes = new PluginRoutes(new AttributeRouteLoader(), new Logger('test', [$log]))->collect([
            'EnhancedExample' => $registrations,
        ], RouteContext::Admin);

        $this->assertSame([], $log->getRecords(), 'A route of the plugin was refused.');
        $this->assertSame(['plugin.enhanced-example.notes'], array_keys($routes->all()));
        $route = $routes->get('plugin.enhanced-example.notes');
        $this->assertNotNull($route);
        $this->assertSame('/plugins/enhanced-example/notes', $route->getPath());
        $this->assertSame(['GET'], $route->getMethods());
    }

    public function testTheRightNameFitsTheRightColumn(): void
    {
        $this->assertLessThanOrEqual(50, strlen($this->registrations()->permissions[0]->rightName()));
    }

    public function testTheMigrationCreatesAndDropsTheTable(): void
    {
        $migration = $this->registrations()->migrations[0];
        $this->assertSame('2.0.0', $migration->getVersion());
        $this->assertSame(
            'plugin.enhanced-example.2.0.0',
            new ScopedPluginMigration('enhanced-example', $migration)->getVersion(),
        );

        $up = new OperationRecorder(Configuration::getConfigurationInstance());
        $migration->up($up);
        $this->assertCount(1, $up->getSqlQueries());
        $this->assertStringContainsString('CREATE TABLE faqplugin_enhanced_example_notes', $up->getSqlQueries()[0]);

        $this->assertTrue($migration->isReversible());
        $down = new OperationRecorder(Configuration::getConfigurationInstance());
        $migration->down($down);
        $this->assertSame(['DROP TABLE IF EXISTS faqplugin_enhanced_example_notes'], $down->getSqlQueries());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function createdColumnTypes(): iterable
    {
        yield 'MySQL' => ['mysqli', 'created BIGINT NOT NULL'];
        yield 'PostgreSQL' => ['pgsql', 'created BIGINT NOT NULL'];
        yield 'SQL Server' => ['sqlsrv', 'created BIGINT NOT NULL'];
        // An INTEGER column of SQLite holds 64 bits
        yield 'SQLite' => ['sqlite3', 'created INTEGER NOT NULL'];
    }

    #[DataProvider('createdColumnTypes')]
    public function testTheTimestampColumnHoldsSixtyFourBits(string $databaseType, string $column): void
    {
        $this->registrations();
        new ReflectionProperty(Database::class, 'dbType')->setValue(null, $databaseType);
        $recorder = new OperationRecorder(Configuration::getConfigurationInstance());

        new CreateNotesTable(Configuration::getConfigurationInstance())->up($recorder);

        $this->assertStringContainsString($column, $recorder->getSqlQueries()[0]);
    }

    public function testTheMigrationIsSafeToRunTwice(): void
    {
        $configuration = Configuration::getConfigurationInstance();
        $migration = $this->registrations()->migrations[0];

        $first = new OperationRecorder($configuration);
        $migration->up($first);
        $this->assertNotFalse($configuration->getDb()->query($first->getSqlQueries()[0]));

        $second = new OperationRecorder($configuration);
        $migration->up($second);
        $this->assertSame([], $second->getSqlQueries());
    }

    public function testANoteIsStoredCountedAndPruned(): void
    {
        $this->createNotesTable();
        $repository = $this->repository();

        $this->assertSame(0, $repository->count());
        $this->assertSame([], $repository->latest(10));
        $this->assertTrue($repository->add("It's new", 1_000));
        $this->assertTrue($repository->add('Second', 5_000));
        $this->assertSame(2, $repository->count());
        $this->assertSame(['Second', "It's new"], array_column($repository->latest(10), 'note'));
        $this->assertSame([['note' => 'Second', 'created' => 5_000]], $repository->latest(1));

        $this->assertTrue($repository->deleteOlderThan(2_000));
        $this->assertSame(1, $repository->count());
    }

    public function testTheFaqCreatedSubscriberWritesANote(): void
    {
        $this->createNotesTable();
        $repository = $this->repository();
        $subscriber = new FaqCreatedSubscriber($repository, new Logger('test', [new TestHandler()]));

        $this->assertSame([FaqCreated::NAME => 'onFaqCreated'], $subscriber::getSubscribedEvents());

        $event = $this->createStub(DomainEvent::class);
        $event->method('name')->willReturn('faq.created');
        $event->method('occurredAt')->willReturn(new DateTimeImmutable('2026-12-13T10:00:00+00:00'));
        $subscriber->onFaqCreated($event);

        $this->assertSame([['note' => 'faq.created', 'created' => 1_797_156_000]], $repository->latest(10));
    }

    public function testTheRegisteredSubscriberReceivesFaqCreated(): void
    {
        $this->createNotesTable();

        $this->deliver(
            new FaqCreated(42, 'en', 1042, FaqStatus::Published, new DateTimeImmutable('2026-12-13T10:00:00+00:00')),
        );

        $notes = $this->repository()->latest(10);
        $this->assertSame([['note' => 'faq.created', 'created' => 1_797_156_000]], $notes);
    }

    public function testAFailedWriteIsLoggedAndNeverThrownIntoTheCoreWrite(): void
    {
        // No notes table
        $log = new TestHandler();
        $repository = $this->repository();
        new FaqCreatedSubscriber($repository, new Logger('test', [$log]))->onFaqCreated($this->faqCreated());

        $this->assertTrue($log->hasRecordThatContains('could not store a note', Level::Warning));

        // Every other driver throws
        $driver = $this->createStub(DatabaseDriver::class);
        $driver->method('nextId')->willThrowException(new RuntimeException('connection lost'));
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($driver);
        $throwing = new TestHandler();
        new FaqCreatedSubscriber(new NoteRepository($configuration), new Logger('test', [$throwing]))->onFaqCreated(
            $this->faqCreated(),
        );

        $this->assertTrue($throwing->hasRecordThatContains('connection lost', Level::Warning));
        $exception = $throwing->getRecords()[0]->context['exception'] ?? null;
        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertSame('connection lost', $exception->getMessage());
    }

    public function testThePruneTaskUsesTheRetentionSetting(): void
    {
        $this->createNotesTable();
        $repository = $this->repository();
        $repository->add('old', time() - (10 * 86_400));
        $repository->add('fresh', time());
        $this->context()->saveSetting('retentionDays', '5');

        $task = new PruneNotesTask($repository, $this->context());
        $result = $task->run();

        $this->assertSame('plugin.enhanced-example.prune_notes', $task->getName());
        $this->assertSame(86_400, $task->getIntervalSeconds());
        $this->assertTrue($result->success);
        $this->assertSame(5, $result->details['retentionDays']);
        $this->assertSame(['fresh'], array_column($repository->latest(10), 'note'));
    }

    public function testThePruneTaskFallsBackToTheDefaultForAnInvalidSetting(): void
    {
        $this->createNotesTable();
        $repository = $this->repository();
        $repository->add('older than the default', time() - (31 * 86_400));
        $repository->add('younger than the default', time() - (29 * 86_400));
        $this->context()->saveSetting('retentionDays', '0');

        $result = new PruneNotesTask($repository, $this->context())->run();

        $this->assertSame(30, $result->details['retentionDays']);
        $this->assertSame(['younger than the default'], array_column($repository->latest(10), 'note'));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function retentionSettings(): iterable
    {
        yield 'negative' => ['-5', 30];
        yield 'not a number' => ['forever', 30];
        yield 'empty' => ['', 30];
        yield 'eighteen digits' => ['999999999999999999', 36_500];
        yield 'one day over the limit' => ['36501', 36_500];
        yield 'the limit' => ['36500', 36_500];
    }

    #[DataProvider('retentionSettings')]
    public function testThePruneTaskKeepsTheRetentionWithinItsBounds(string $setting, int $days): void
    {
        $this->createNotesTable();
        $repository = $this->repository();
        $repository->add('fresh', time());
        $this->context()->saveSetting('retentionDays', $setting);

        $result = new PruneNotesTask($repository, $this->context())->run();

        $this->assertTrue($result->success);
        $this->assertSame($days, $result->details['retentionDays']);
        $this->assertSame(1, $repository->count());
    }

    public function testThePruneTaskReportsAFailedDelete(): void
    {
        // No notes table: SQLite3 returns false
        $repository = $this->repository();

        $result = new PruneNotesTask($repository, $this->context())->run();

        $this->assertFalse($result->success);
    }

    public function testTheCommandPrintsTheNumberOfNotes(): void
    {
        $this->createNotesTable();
        $command = $this->registrations()->commands[0];
        $tester = new CommandTester($command);

        $this->assertSame(0, $tester->execute([]));
        $this->assertSame("0\n", $tester->getDisplay());

        $this->repository()->add('one', time());
        $tester->execute([]);
        $this->assertSame("1\n", $tester->getDisplay());
    }

    public function testTheCommandFailsWhenTheNotesCannotBeRead(): void
    {
        // No notes table
        $tester = new CommandTester($this->registrations()->commands[0]);

        $this->assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        $this->assertSame('', $tester->getDisplay());
        $this->assertStringContainsString(
            'Enhanced Example: the notes table "faqplugin_enhanced_example_notes" could not be read.',
            $tester->getErrorOutput(),
        );
    }

    public function testAFailedReadThrowsInsteadOfLookingEmpty(): void
    {
        // No notes table: SQLite3 returns false
        $repository = $this->repository();

        foreach ([static fn(): int => $repository->count(), static fn(): array => $repository->latest(10)] as $read) {
            try {
                $read();
                $this->fail('A failed read returned a result.');
            } catch (NotesUnavailable $notesUnavailable) {
                $this->assertSame(
                    'Enhanced Example: the notes table "faqplugin_enhanced_example_notes" could not be read.',
                    $notesUnavailable->getMessage(),
                );
            }
        }
    }

    public function testAFailedWriteIsReportedAsFailed(): void
    {
        // No notes table: depending on the driver and the statement, the write returns false or throws
        $repository = $this->repository();
        $succeeded = static function (callable $write): bool {
            try {
                return $write();
            } catch (Throwable) {
                return false;
            }
        };

        $this->assertFalse($succeeded(static fn(): bool => $repository->add('lost', time())));
        $this->assertFalse($succeeded(static fn(): bool => $repository->deleteOlderThan(time())));
    }

    public function testOnlyTheGreetingSubscriberIsATemplateExtensionSubscriber(): void
    {
        $template = array_values(array_filter(
            $this->registrations()->subscribers,
            static fn(object $subscriber): bool => $subscriber instanceof TemplateExtensionSubscriber,
        ));

        $this->assertCount(1, $template);
        $this->assertInstanceOf(GreetingSubscriber::class, $template[0]);
    }

    public function testTheGreetingTemplatePointRendersTheTranslatedGreeting(): void
    {
        $this->registerTranslations();

        $this->assertSame('<div class="pmf-plugin-enhanced-greeting"><h3>Hello, John!</h3>'
        . '<p>Welcome to the Enhanced Example Plugin with translation support!</p></div>', $this->triggerTemplatePoint(
            'enhanced.greeting',
            'John',
        ));
    }

    public function testMarkupInTheGreetingDataIsEscaped(): void
    {
        $output = $this->triggerTemplatePoint('enhanced.greeting', '<script>alert("x")</script> & \'y\'');

        $this->assertStringContainsString(
            '&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; &amp; &apos;y&apos;',
            $output,
        );
        $this->assertStringNotContainsString('<script>', $output);
    }

    public function testGreetingDataThatIsNoScalarRendersNothing(): void
    {
        $this->assertSame('', $this->triggerTemplatePoint('enhanced.greeting', ['<b>']));
        $this->assertSame('', $this->triggerTemplatePoint('enhanced.greeting', new stdClass()));
        $this->assertSame('', $this->triggerTemplatePoint('enhanced.greeting', null));
    }

    public function testEveryLanguageTranslatesTheKeysOfTheEnglishFile(): void
    {
        $keys = [];
        foreach (['en', 'de', 'fr'] as $language) {
            $PMF_LANG = [];
            require self::DIRECTORY . '/translations/language_' . $language . '.php';
            $keys[$language] = array_keys($PMF_LANG);
        }

        $this->assertContains('navigation', $keys['en']);
        $this->assertContains('notesHeadline', $keys['en']);
        $this->assertSame($keys['en'], $keys['de']);
        $this->assertSame($keys['en'], $keys['fr']);
    }

    public function testEveryFileOfThePluginIsListedInTheManifest(): void
    {
        $listed = array_keys($this->manifest()->files);
        sort($listed);

        $this->assertSame(
            [
                'Command/NotesCountCommand.php',
                'Controller/NotesController.php',
                'EnhancedExamplePlugin.php',
                'Migration/CreateNotesTable.php',
                'NoteRepository.php',
                'NotesUnavailable.php',
                'Subscriber/FaqCreatedSubscriber.php',
                'Subscriber/GreetingSubscriber.php',
                'Task/PruneNotesTask.php',
                'assets/admin-script.js',
                'assets/admin-style.css',
                'assets/script.js',
                'assets/style.css',
                'templates/notes.twig',
                'translations/language_de.php',
                'translations/language_en.php',
                'translations/language_fr.php',
            ],
            $listed,
        );
    }

    private function createNotesTable(): void
    {
        $configuration = Configuration::getConfigurationInstance();
        $recorder = new OperationRecorder($configuration);
        $this->registrations()->migrations[0]->up($recorder);
        foreach ($recorder->getSqlQueries() as $query) {
            $this->assertNotFalse($configuration->getDb()->query($query));
        }
    }

    /** The plugin's classes are autoloaded once the plugin has registered. */
    private function repository(): NoteRepository
    {
        $this->registrations();

        return new NoteRepository(Configuration::getConfigurationInstance());
    }

    private function registerTranslations(): void
    {
        Translation::getInstance()->registerPluginTranslations(
            $this->manifest()->slug(),
            self::DIRECTORY . '/translations',
            $this->manifest(),
        );
    }

    private function faqCreated(): FaqCreated
    {
        return new FaqCreated(1, 'en', 1001, FaqStatus::Published);
    }
}
