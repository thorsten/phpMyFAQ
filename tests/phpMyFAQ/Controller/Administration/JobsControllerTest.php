<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Administration\AdminMenuBuilder;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Plugin\PluginManager;
use phpMyFAQ\Queue\QueueStatus;
use phpMyFAQ\Queue\Runner\RunLock;
use phpMyFAQ\Queue\Runner\RunnerMode;
use phpMyFAQ\Queue\Runner\RunnerType;
use phpMyFAQ\Queue\Runner\RunState;
use phpMyFAQ\Queue\Runner\WebCronToken;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Queue\Transport\FailedJob;
use phpMyFAQ\Queue\Transport\QueueStatistics;
use phpMyFAQ\Scheduler\ScheduledTaskInterface;
use phpMyFAQ\Scheduler\TaskRegistry;
use phpMyFAQ\Scheduler\TaskResult;
use phpMyFAQ\Scheduler\TaskRunRepository;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(JobsController::class)]
#[UsesNamespace('phpMyFAQ')]
final class JobsControllerTest extends TestCase
{
    use AccessControlTestTrait;
    use TestDatabaseTrait;

    private Configuration $configuration;

    private Session $session;

    /** @var list<PermissionType> */
    private array $heldPermissions = [PermissionType::CONFIGURATION_EDIT];

    protected function setUp(): void
    {
        parent::setUp();

        Strings::init();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $this->configuration = $this->createTestConfiguration();
        $this->session = new Session(new MockArraySessionStorage());

        $language = new Language($this->configuration, $this->session);
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);
    }

    protected function tearDown(): void
    {
        Token::resetInstanceForTests();

        parent::tearDown();
    }

    public function testIndexShowsModeCountsFailedJobsAndTheCronUrl(): void
    {
        $status = $this->createStub(QueueStatus::class);
        $status->method('mode')->willReturn(RunnerMode::WebCron);
        $status->method('statistics')->willReturn([new QueueStatistics('mail', 4, 1, '2026-12-06 09:00:00')]);
        $status->method('inRequestUnavailable')->willReturn(false);

        $transport = $this->createStub(DatabaseTransport::class);
        $transport
            ->method('findFailed')
            ->willReturn([
                new FailedJob(
                    17,
                    'mail',
                    'phpMyFAQ\\Queue\\Message\\SendMailMessage',
                    3,
                    '2026-12-06 09:30:00',
                    'RuntimeException: <b>smtp</b> down',
                ),
            ]);

        $token = $this->createStub(WebCronToken::class);
        $token->method('current')->willReturn(str_repeat('ab', 32));

        $content = $this->content($this->controller($status, $transport, $token));

        $this->assertStringContainsString('Web cron (recommended)', $content);
        $this->assertStringContainsString('SendMailMessage', $content);
        $this->assertStringContainsString('data-pmf-job-id="17"', $content);
        $this->assertStringContainsString('api/cron/run?token=' . str_repeat('ab', 32), $content);
        $this->assertStringContainsString('X-Cron-Token', $content);
        // The error text comes from exceptions and may contain markup: it must be escaped.
        $this->assertStringContainsString('&lt;b&gt;smtp&lt;/b&gt;', $content);
        $this->assertStringNotContainsString('<b>smtp</b>', $content);
    }

    public function testIndexTruncatesLongErrorText(): void
    {
        $transport = $this->createStub(DatabaseTransport::class);
        $transport
            ->method('findFailed')
            ->willReturn([new FailedJob(5, 'mail', 'A\\B', 3, '2026-12-06 09:30:00', str_repeat('x', 2000))]);

        $content = $this->content($this->controller(transport: $transport));

        $this->assertStringContainsString(str_repeat('x', 290), $content);
        $this->assertStringNotContainsString(str_repeat('x', 400), $content);
    }

    public function testIndexIsNotCacheable(): void
    {
        $response = $this->controller()->index(Request::create('/admin/jobs'));

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testIndexWarnsWhenInRequestModeCannotWorkOnThisServer(): void
    {
        $status = $this->createStub(QueueStatus::class);
        $status->method('mode')->willReturn(RunnerMode::InRequest);
        $status->method('statistics')->willReturn([]);
        $status->method('inRequestUnavailable')->willReturn(true);

        $content = $this->content($this->controller($status));

        $this->assertStringContainsString('cannot finish a response before the script ends', $content);
        $this->assertStringContainsString('No jobs are queued.', $content);
        $this->assertStringContainsString('No failed jobs.', $content);
    }

    public function testIndexWarnsWhenTheLockDirectoryIsUnusableWithoutTheServerPath(): void
    {
        $content = $this->content($this->controller(lockUsable: false));

        $this->assertStringContainsString('The directory content/core/locks does not exist', $content);
        $this->assertStringNotContainsString(PMF_ROOT_DIR, $content);
    }

    public function testIndexShowsNoLockWarningWhenTheLockDirectoryIsUsable(): void
    {
        $content = $this->content($this->controller());

        $this->assertStringNotContainsString('content/core/locks', $content);
    }

    public function testIndexShowsANoticeInsteadOfFailingWhenTheQueueCannotBeRead(): void
    {
        $status = $this->createStub(QueueStatus::class);
        $status->method('mode')->willReturn(RunnerMode::Worker);
        $status->method('statistics')->willThrowException(new RuntimeException('no such table'));

        $response = $this->controller($status)->index(Request::create('/admin/jobs'));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertStringContainsString('The job queue cannot be read right now.', (string) $response->getContent());
        $this->assertStringNotContainsString('no such table', (string) $response->getContent());
    }

    public function testIndexShowsLastRunAndEveryTaskStatus(): void
    {
        $state = $this->createStub(RunState::class);
        $state->method('lastRunAt')->willReturn(1_796_000_000);
        $state->method('lastRunBy')->willReturn(RunnerType::Worker);

        $runs = $this->createStub(TaskRunRepository::class);
        $runs
            ->method('all')
            ->willReturn([
                't_ok' => ['lastRunAt' => 1_796_000_000, 'lastStatus' => 'ok'],
                't_running' => ['lastRunAt' => 1_796_000_000, 'lastStatus' => 'running'],
                't_failed' => ['lastRunAt' => null, 'lastStatus' => 'failed'],
                't_skipped' => ['lastRunAt' => null, 'lastStatus' => 'skipped'],
                't_odd' => ['lastRunAt' => null, 'lastStatus' => '<i>weird</i>'],
            ]);

        $registry = new TaskRegistry($this->configuration);
        foreach (['t_ok', 't_running', 't_failed', 't_skipped', 't_odd', 't_never'] as $name) {
            $registry->register($this->task($name));
        }

        $content = $this->content($this->controller(runState: $state, taskRuns: $runs, registry: $registry));

        $this->assertStringContainsString(' by worker', $content);
        foreach (['Succeeded', 'Running', 'Failed', 'Skipped', 'Unknown', 'Never run'] as $label) {
            $this->assertStringContainsString($label, $content);
        }
        $this->assertStringNotContainsString('weird', $content);
    }

    public function testIndexNeedsTheConfigurationPermission(): void
    {
        $this->heldPermissions = [PermissionType::FAQ_ADD];

        $this->expectException(ForbiddenException::class);

        $this->callWithAccessControl(
            $this->controller(),
            'index',
            $this->container(),
            Request::create('/admin/jobs'),
        );
    }

    private function content(JobsController $controller): string
    {
        return (string) $controller->index(Request::create('/admin/jobs'))->getContent();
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

    private function controller(
        ?QueueStatus $status = null,
        ?DatabaseTransport $transport = null,
        ?WebCronToken $token = null,
        ?RunState $runState = null,
        ?TaskRunRepository $taskRuns = null,
        ?TaskRegistry $registry = null,
        bool $lockUsable = true,
    ): JobsController {
        if ($status === null) {
            $status = $this->createStub(QueueStatus::class);
            $status->method('mode')->willReturn(RunnerMode::InRequest);
            $status->method('statistics')->willReturn([]);
        }

        if ($runState === null) {
            $runState = $this->createStub(RunState::class);
            $runState->method('lastRunAt')->willReturn(null);
        }

        if ($taskRuns === null) {
            $taskRuns = $this->createStub(TaskRunRepository::class);
            $taskRuns->method('all')->willReturn([]);
        }

        if ($transport === null) {
            $transport = $this->createStub(DatabaseTransport::class);
            $transport->method('findFailed')->willReturn([]);
        }

        if ($token === null) {
            $token = $this->createStub(WebCronToken::class);
            $token->method('current')->willReturn('');
        }

        $controller = new JobsController(
            $status,
            $runState,
            $transport,
            $token,
            $registry ?? new TaskRegistry($this->configuration),
            $taskRuns,
            $this->lock($lockUsable),
        );
        $controller->setContainer($this->container());

        return $controller;
    }

    private function lock(bool $usable): RunLock
    {
        $lock = $this->createStub(RunLock::class);
        $lock->method('isUsable')->willReturn($usable);

        return $lock;
    }

    private function container(): ContainerInterface
    {
        $held = array_map(static fn(PermissionType $permission): string => $permission->value, $this->heldPermissions);

        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(static fn(int $userId, mixed $right): bool => in_array($right, $held, strict: true));

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('isSuperAdmin')->willReturn(false);
        $currentUser->method('getUserId')->willReturn(42);
        $currentUser
            ->method('getUserData')
            ->willReturnMap([
                ['display_name', 'Admin User'],
                ['email',        'admin@example.com'],
            ]);

        $adminLog = $this->createStub(AdminLog::class);
        $adminHelper = $this->createStub(AdminMenuBuilder::class);
        $adminHelper->method('canAccessContent')->willReturn(true);
        $adminHelper->method('addMenuEntry')->willReturn('');
        $adminHelper->method('setUser')->willReturnSelf();

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(fn(string $id): ?object => match ($id) {
                'phpmyfaq.configuration' => $this->configuration,
                'phpmyfaq.user.current_user' => $currentUser,
                'session' => $this->session,
                'phpmyfaq.admin.admin-log' => $adminLog,
                'phpmyfaq.admin.helper' => $adminHelper,
                default => null,
            });

        return $container;
    }
}
