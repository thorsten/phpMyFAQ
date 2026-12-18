<?php

declare(strict_types=1);

namespace phpMyFAQ\Functional;

use DateTime;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Container\ContainerRegistry;
use phpMyFAQ\Entity\FaqEntity;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Faq;
use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Plugin\LifecycleOutcome;
use phpMyFAQ\Plugin\PluginCommands;
use phpMyFAQ\Plugin\PluginIntegrity;
use phpMyFAQ\Plugin\PluginLifecycleManager;
use phpMyFAQ\Plugin\PluginLoader;
use phpMyFAQ\Plugin\PluginRepository;
use phpMyFAQ\Plugin\PluginState;
use phpMyFAQ\Scheduler\TaskRegistry;
use phpMyFAQ\Setup\Migration\MigrationTracker;
use phpMyFAQ\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesNamespace;
use Psr\Log\NullLogger;
use ReflectionProperty;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;

/**
 * The bundled EnhancedExample plugin through the real path: a copy of its directory in the
 * worker-private plugin root, installed, activated and uninstalled by the lifecycle manager on a
 * private database copy, loaded by the plugin loader with the integrity check, and requested
 * through the Kernel.
 *
 * Each test runs in its own PHP process: EnhancedExamplePluginTest loads the classes of the plugin
 * from the bundled directory, and the plugin loader refuses to load the same plugin from another
 * directory in a process that already holds its classes (StalePluginCode).
 */
#[CoversClass(PluginLifecycleManager::class)]
#[UsesNamespace('phpMyFAQ')]
#[RunTestsInSeparateProcesses]
final class EnhancedExamplePluginLifecycleTest extends ControllerWebTestCase
{
    private const string PLUGIN = 'EnhancedExample';

    private const string TABLE = 'faqplugin_enhanced_example_notes';

    private const string RIGHT = 'plugin.enhanced-example.manage_notes';

    private const string SETTING = 'plugin.enhanced-example.retentionDays';

    private const string MIGRATION = 'plugin.enhanced-example.2.0.0';

    private const string TASK = 'plugin.enhanced-example.prune_notes';

    private const string NOTES_PAGE = '/plugins/enhanced-example/notes';

    /** The stylesheets and scripts, relative to the plugin directory. */
    private const array ASSETS = [
        'assets/style.css',
        'assets/admin-style.css',
        'assets/script.js',
        'assets/admin-script.js',
    ];

    protected function tearDown(): void
    {
        new Filesystem()->remove(self::copy());
        PluginLoader::reset();

        parent::tearDown();
    }

    public function testInstallingCreatesTheTableTheSettingAndTheRightAndUninstallingRemovesThem(): void
    {
        $configuration = $this->getConfiguration('admin');
        $lifecycle = $this->lifecycle($configuration);

        self::assertDone($lifecycle->install(self::PLUGIN));
        self::assertTrue($this->tableExists($configuration));
        self::assertSame('30', $this->storedSetting($configuration));
        self::assertGreaterThan(0, new BasicPermission($configuration)->getRightId(self::RIGHT));
        self::assertContains(self::MIGRATION, new MigrationTracker($configuration)->getAppliedVersions());

        self::assertDone($lifecycle->activate(self::PLUGIN));
        self::assertSame(PluginState::Active, new PluginRepository($configuration)->find(self::PLUGIN)?->state);

        self::assertDone($lifecycle->uninstall(self::PLUGIN));

        // The down() of the migration dropped the table; the removal deleted setting, right, record and files
        self::assertFalse($this->tableExists($configuration));
        self::assertNull($this->storedSetting($configuration));
        self::assertSame(0, new BasicPermission($configuration)->getRightId(self::RIGHT));
        self::assertNotContains(self::MIGRATION, new MigrationTracker($configuration)->getAppliedVersions());
        self::assertNull(new PluginRepository($configuration)->find(self::PLUGIN));
        self::assertDirectoryDoesNotExist(self::copy());
    }

    public function testACreatedFaqBecomesANoteThatThePageTheCommandAndTheTaskSee(): void
    {
        $configuration = $this->activePlugin();

        // The core write dispatches faq.created; the plugin's domain subscriber stores a note
        $faq = new Faq($configuration)->create($this->faqEntity());
        self::assertGreaterThan(0, $faq->getId());
        self::assertSame(1, $this->countNotes($configuration));

        // The admin route: a user with the plugin right is served, one without is refused
        $reader = $this->createUser($configuration, 'enhanced-example-reader', grant: true);
        $this->startNextRequest($configuration);
        $response = $this->requestAdminAs($reader, 'GET', self::NOTES_PAGE);
        self::assertResponseStatusCodeSame(200, $response);
        $content = (string) $response->getContent();
        self::assertStringContainsString('Notes of the Enhanced Example plugin', $content);
        self::assertMatchesRegularExpression('#id="pmf-enhanced-example-total">\s*Stored notes: 1\s*</p>#', $content);
        self::assertStringContainsString('<td>faq.created</td>', $content);
        // The assets of the plugin, at the URLs PluginAssetController serves
        foreach (self::ASSETS as $asset) {
            self::assertStringContainsString('plugin/enhanced-example/assets/' . $asset, $content);
        }

        $stranger = $this->createUser($configuration, 'enhanced-example-stranger', grant: false);
        $this->startNextRequest($configuration);
        self::assertResponseStatusCodeSame(403, $this->requestAdminAs($stranger, 'GET', self::NOTES_PAGE));

        // A user without the right does not get the navigation entry of the plugin
        $this->startNextRequest($configuration);
        $dashboard = $this->requestAdminAs($stranger, 'GET', '/');
        self::assertResponseStatusCodeSame(200, $dashboard);
        self::assertStringNotContainsString('Enhanced Example notes', (string) $dashboard->getContent());
        self::assertStringNotContainsString('plugins/enhanced-example/notes', (string) $dashboard->getContent());

        // The super admin holds every right and finds the page in the admin navigation
        $this->startNextRequest($configuration);
        $superAdmin = (string) $this->requestAdmin('GET', '/')->getContent();
        self::assertStringContainsString('Enhanced Example notes', $superAdmin);
        self::assertStringContainsString('plugins/enhanced-example/notes', $superAdmin);

        // The console command
        self::assertSame("1\n", $this->runCommand($configuration));

        // The scheduled task deletes the notes older than the retention setting
        $old = time() - (31 * 86_400);
        self::assertNotFalse(
            $configuration
                ->getDb()
                ->query(sprintf("INSERT INTO %s (id, note, created) VALUES (%d, 'old', %d)", self::TABLE, 1000, $old)),
        );
        self::assertSame(2, $this->countNotes($configuration));

        $task = new TaskRegistry($configuration)->all()[self::TASK] ?? null;
        self::assertNotNull($task, 'The scheduled task of the plugin is not registered.');
        $result = $task->run();

        self::assertTrue($result->success);
        self::assertSame(['retentionDays' => 30], $result->details);
        self::assertSame(1, $this->countNotes($configuration));
        self::assertSame("1\n", $this->runCommand($configuration));

        // An asset of the plugin, through the public entry point
        $asset = $this->requestPublicAsset('assets/style.css');
        self::assertResponseStatusCodeSame(200, $asset);
        self::assertStringStartsWith('text/css', (string) $asset->headers->get('Content-Type'));
        self::assertSame(
            file_get_contents(PMF_ROOT_DIR . '/content/plugins/' . self::PLUGIN . '/assets/style.css'),
            $asset->getContent(),
        );
    }

    public function testAFailedReadIsAnErrorAndNotAnEmptyList(): void
    {
        $configuration = $this->activePlugin();
        self::assertNotFalse($configuration->getDb()->query('DROP TABLE ' . self::TABLE));
        $reader = $this->createUser($configuration, 'enhanced-example-reader', grant: true);

        $this->startNextRequest($configuration);
        $log = new TestHandler();
        new ReflectionProperty(Configuration::class, 'logger')->setValue($configuration, new Logger('test', [$log]));
        $response = $this->requestAdminAs($reader, 'GET', self::NOTES_PAGE);

        self::assertResponseStatusCodeSame(500, $response);
        $content = (string) $response->getContent();
        self::assertStringContainsString('id="pmf-enhanced-example-unavailable"', $content);
        self::assertStringContainsString('The notes cannot be read at the moment.', $content);
        self::assertStringNotContainsString('No notes yet', $content);
        self::assertStringNotContainsString('Stored notes', $content);
        self::assertStringNotContainsString(self::TABLE, $content, 'The page shows what the database reported.');
        self::assertTrue($log->hasErrorThatContains('the notes page could not read the notes'));

        $application = new Application();
        $application->setAutoExit(false);
        PluginCommands::addTo($application, $configuration->getPluginManager()->registrations(), new NullLogger());
        $tester = new ApplicationTester($application);

        self::assertSame(1, $tester->run(
            ['command' => 'enhanced-example:notes:count'],
            ['capture_stderr_separately' => true],
        ));
        self::assertStringContainsString(
            'Enhanced Example: the notes table "' . self::TABLE . '" could not be read.',
            $tester->getErrorOutput(),
        );
    }

    /**
     * Installs and activates the copy, then starts the next request.
     */
    private function activePlugin(): Configuration
    {
        $configuration = $this->getConfiguration('admin');
        $lifecycle = $this->lifecycle($configuration);
        self::assertDone($lifecycle->install(self::PLUGIN));
        self::assertDone($lifecycle->activate(self::PLUGIN));

        $this->startNextRequest($configuration);

        return $configuration;
    }

    /**
     * Each request of phpMyFAQ runs with a new container, a new plugin manager and a new domain
     * event dispatcher. The Kernel loads the plugins while it boots (for the routes), and the test
     * client resets the translations before the request: the plugin manager is replaced after the
     * boot, so the request loads the plugin again and registers its translations, as a request of
     * phpMyFAQ does.
     */
    private function startNextRequest(Configuration $configuration): void
    {
        ContainerRegistry::reset();
        static::$kernel = new PhpMyFaqTestKernel('admin');
        static::$kernel->boot();
        static::$client = new HttpKernelBrowser(static::$kernel);

        $configuration->setPluginManager();
        $config = new ReflectionProperty(Configuration::class, 'config');
        $values = $config->getValue($configuration);
        self::assertIsArray($values);
        unset($values['core.domainEventDispatcher']);
        $config->setValue($configuration, $values);
    }

    private function lifecycle(Configuration $configuration): PluginLifecycleManager
    {
        $filesystem = new Filesystem();
        $filesystem->remove(self::copy());
        $filesystem->mirror(PMF_ROOT_DIR . '/content/plugins/' . self::PLUGIN, self::copy());

        return PluginLifecycleManager::forConfiguration(
            $configuration,
            new PluginIntegrity(),
            PMF_CONTENT_DIR . '/plugins',
        );
    }

    private static function copy(): string
    {
        return PMF_CONTENT_DIR . '/plugins/' . self::PLUGIN;
    }

    private static function assertDone(LifecycleOutcome $outcome): void
    {
        self::assertTrue($outcome->succeeded(), (string) $outcome->refusal()?->detail);
    }

    private function tableExists(Configuration $configuration): bool
    {
        $db = $configuration->getDb();
        $result = $db->query(sprintf(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '%s'",
            self::TABLE,
        ));

        return is_object($db->fetchObject($result));
    }

    private function storedSetting(Configuration $configuration): ?string
    {
        $db = $configuration->getDb();
        $result = $db->query(sprintf(
            "SELECT config_value FROM faqconfig WHERE config_name = '%s'",
            $db->escape(self::SETTING),
        ));
        $row = $db->fetchObject($result);

        return is_object($row) ? (string) $row->config_value : null;
    }

    private function countNotes(Configuration $configuration): int
    {
        $db = $configuration->getDb();
        $row = $db->fetchObject($db->query(sprintf('SELECT COUNT(*) AS amount FROM %s', self::TABLE)));

        return is_object($row) ? (int) $row->amount : -1;
    }

    private function createUser(Configuration $configuration, string $login, bool $grant): int
    {
        $user = new User($configuration);
        self::assertTrue($user->createUser($login, 'a-long-enough-password'));
        self::assertTrue($user->setStatus('active'));

        if ($grant) {
            $permission = new BasicPermission($configuration);
            self::assertTrue($permission->grantUserRight($user->getUserId(), $permission->getRightId(self::RIGHT)));
        }

        return $user->getUserId();
    }

    /**
     * A request to the public entry point, on the same database: a Kernel of the public context
     * next to the admin client of the test.
     */
    private function requestPublicAsset(string $path): Response
    {
        ContainerRegistry::reset();
        $kernel = new PhpMyFaqTestKernel('public');
        $kernel->boot();
        $client = new HttpKernelBrowser($kernel);
        $uri = '/plugin/enhanced-example/assets/' . $path;
        $client->request('GET', $uri, [], [], [
            'HTTP_HOST' => 'localhost',
            'SERVER_NAME' => 'localhost',
            'HTTPS' => 'on',
            'SCRIPT_NAME' => '/index.php',
            'SCRIPT_FILENAME' => PMF_ROOT_DIR . '/index.php',
            'REQUEST_URI' => $uri,
        ]);

        $response = $client->getResponse();
        self::assertInstanceOf(Response::class, $response);

        return $response;
    }

    private function runCommand(Configuration $configuration): string
    {
        $application = new Application();
        $application->setAutoExit(false);
        PluginCommands::addTo($application, $configuration->getPluginManager()->registrations(), new NullLogger());

        $tester = new ApplicationTester($application);
        self::assertSame(0, $tester->run(['command' => 'enhanced-example:notes:count']));

        return $tester->getDisplay();
    }

    private function faqEntity(): FaqEntity
    {
        return new FaqEntity()
            ->setLanguage('en')
            ->setStatus(FaqStatus::Published)
            ->setSticky(false)
            ->setKeywords('')
            ->setQuestion('Does the Enhanced Example plugin see this FAQ?')
            ->setAnswer('It stores a note, not the FAQ.')
            ->setAuthor('Author')
            ->setEmail('author@example.org')
            ->setComment(false)
            ->setNotes('')
            ->setUpdatedDate(new DateTime());
    }
}
