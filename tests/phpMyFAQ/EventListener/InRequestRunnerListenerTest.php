<?php

namespace phpMyFAQ\EventListener;

use phpMyFAQ\Configuration;
use phpMyFAQ\Queue\RunBudget;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Queue\Runner\PostResponseCapability;
use phpMyFAQ\Queue\Runner\QueueRunner;
use phpMyFAQ\Queue\Runner\RunnerMode;
use phpMyFAQ\Queue\Runner\RunnerType;
use phpMyFAQ\Queue\Runner\RunResult;
use phpMyFAQ\Queue\Runner\RunState;
use phpMyFAQ\Queue\Runner\RunThrottle;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(InRequestRunnerListener::class)]
#[UsesClass(RunBudget::class)]
#[UsesClass(RunnerMode::class)]
#[UsesClass(RunResult::class)]
#[UsesClass(Token::class)]
class InRequestRunnerListenerTest extends TestCase
{
    private function event(): TerminateEvent
    {
        return new TerminateEvent($this->createStub(HttpKernelInterface::class), Request::create('/'), new Response());
    }

    private function listener(
        QueueRunner $runner,
        string $mode = 'in-request',
        bool $capable = true,
        bool $throttlePasses = true,
        bool $otherRunnerSeen = false,
        ?RunState $state = null,
        ?\Monolog\Logger $logger = null,
    ): InRequestRunnerListener {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturnCallback(static fn(string $key): ?string => $key === 'queue.runner'
            ? $mode
            : null);
        $configuration->method('getLogger')->willReturn($logger ?? new \Monolog\Logger('test'));

        if ($state === null) {
            $state = $this->createStub(RunState::class);
            $state->method('hasRecentRunBy')->willReturn($otherRunnerSeen);
        }

        $capability = $this->createStub(PostResponseCapability::class);
        $capability->method('isAvailable')->willReturn($capable);

        $throttle = $this->createStub(RunThrottle::class);
        $throttle->method('tryPass')->willReturn($throttlePasses);

        return new InRequestRunnerListener($configuration, static fn(): QueueRunner => $runner, $state, $capability, $throttle);
    }

    public function testRunsASmallBatchWhenEveryConditionHolds(): void
    {
        $runner = $this->createMock(QueueRunner::class);
        $runner
            ->expects($this->once())
            ->method('run')
            ->with(RunnerType::InRequest, $this->callback(static fn(RunBudget $budget): bool => (
                $budget->maxJobs === 5
                && $budget->maxSeconds === 5
                && $budget->queues === []
            )))
            ->willReturn(RunResult::completed(2, 0));

        $this->listener($runner)->onKernelTerminate($this->event());
    }

    /**
     * @return array<string, array{string, bool, bool, bool}>
     */
    public static function blockingConditions(): array
    {
        return [
            'mode is web-cron' => ['web-cron', true, true, false],
            'mode is worker' => ['worker', true, true, false],
            'connection cannot be closed early' => ['in-request', false, true, false],
            'throttled' => ['in-request', true, false, false],
            'worker or web cron seen recently' => ['in-request', true, true, true],
        ];
    }

    #[DataProvider('blockingConditions')]
    public function testEachConditionBlocksTheRunOnItsOwn(
        string $mode,
        bool $capable,
        bool $throttlePasses,
        bool $otherRunnerSeen,
    ): void {
        $runner = $this->createMock(QueueRunner::class);
        $runner->expects($this->never())->method('run');

        $this->listener($runner, $mode, $capable, $throttlePasses, $otherRunnerSeen)->onKernelTerminate($this->event());
    }

    public function testTheRunnerIsNotBuiltWhenAnyConditionBlocks(): void
    {
        $built = false;
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturn('in-request');
        $capability = $this->createStub(PostResponseCapability::class);
        $capability->method('isAvailable')->willReturn(true);
        $throttle = $this->createStub(RunThrottle::class);
        $throttle->method('tryPass')->willReturn(false);

        new InRequestRunnerListener(
            $configuration,
            static function () use (&$built): QueueRunner {
                $built = true;

                throw new RuntimeException('must not be built');
            },
            $this->createStub(RunState::class),
            $capability,
            $throttle,
        )->onKernelTerminate($this->event());

        $this->assertFalse($built);
    }

    public function testTheStartedSessionIsSavedBeforeTheRunnerIsBuilt(): void
    {
        $order = [];
        $session = $this->createStub(SessionInterface::class);
        $session->method('isStarted')->willReturn(true);
        $session->method('save')->willReturnCallback(static function () use (&$order): void {
            $order[] = 'save';
        });
        $request = Request::create('/');
        $request->setSession($session);

        $runner = $this->createStub(QueueRunner::class);
        $runner->method('run')->willReturnCallback(static function () use (&$order): RunResult {
            $order[] = 'run';

            return RunResult::completed(0, 0);
        });

        $this->listener($runner)->onKernelTerminate(new TerminateEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            new Response(),
        ));

        $this->assertSame(['save', 'run'], $order);
    }

    public function testNoSessionIsStartedForARequestWithoutOne(): void
    {
        $request = Request::create('/');
        $runner = $this->createStub(QueueRunner::class);
        $runner->method('run')->willReturn(RunResult::completed(0, 0));

        $this->listener($runner)->onKernelTerminate(new TerminateEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            new Response(),
        ));

        $this->assertFalse($request->hasSession());
    }

    public function testCheapPathDoesNotQueryTheRunState(): void
    {
        $state = $this->createMock(RunState::class);
        $state->expects($this->never())->method('hasRecentRunBy');
        $runner = $this->createMock(QueueRunner::class);
        $runner->expects($this->never())->method('run');

        $this->listener($runner, throttlePasses: false, state: $state)->onKernelTerminate($this->event());
    }

    public function testAnUnavailableLockStoreIsAQuietNoOp(): void
    {
        $runner = $this->createMock(QueueRunner::class);
        $runner->expects($this->once())->method('run')->willReturn(RunResult::unavailable());
        $handler = new \Monolog\Handler\TestHandler();

        $this->listener($runner, logger: new \Monolog\Logger('test', [$handler]))->onKernelTerminate($this->event());

        $this->assertSame([], $handler->getRecords());
    }

    public function testAFailingRunIsSwallowed(): void
    {
        $runner = $this->createMock(QueueRunner::class);
        $runner->expects($this->once())->method('run')->willThrowException(new RuntimeException('database gone'));

        $this->listener($runner)->onKernelTerminate($this->event());
    }

    public function testAFailingStateLookupIsSwallowed(): void
    {
        $state = $this->createStub(RunState::class);
        $state->method('hasRecentRunBy')->willThrowException(new RuntimeException('database gone'));
        $runner = $this->createMock(QueueRunner::class);
        $runner->expects($this->never())->method('run');

        $this->listener($runner, state: $state)->onKernelTerminate($this->event());
    }

    public function testAFailingRunIsLoggedWithItsMessage(): void
    {
        $runner = $this->createStub(QueueRunner::class);
        $runner->method('run')->willThrowException(new RuntimeException('database gone'));
        $handler = new \Monolog\Handler\TestHandler();

        $this->listener($runner, logger: new \Monolog\Logger('test', [$handler]))->onKernelTerminate($this->event());

        $this->assertTrue($handler->hasErrorThatContains('The in-request queue run failed.'));
        $this->assertSame('database gone', $handler->getRecords()[0]->context['message']);
    }

    public function testABrokenLoggerFallsBackToTheErrorLog(): void
    {
        $errorLog = tempnam(sys_get_temp_dir(), 'pmf-error-log-');
        $previous = ini_set('error_log', $errorLog);
        $logger = $this->createStub(\Monolog\Logger::class);
        $logger->method('error')->willThrowException(new RuntimeException('logger gone'));
        $runner = $this->createStub(QueueRunner::class);
        $runner->method('run')->willThrowException(new RuntimeException('database gone'));

        try {
            $this->listener($runner, logger: $logger)->onKernelTerminate($this->event());
            $logged = (string) file_get_contents($errorLog);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            // nosemgrep: php.lang.security.unlink-use.unlink-use - test-created temp file path
            @unlink($errorLog);
        }

        $this->assertStringContainsString('the in-request queue run could not be logged: logger gone', $logged);
    }

    public function testAnActivePhpSessionIsClosedBeforeTheRun(): void
    {
        $savePath = sys_get_temp_dir() . '/pmf-sessions-' . bin2hex(random_bytes(4));
        mkdir($savePath);
        $previousPath = session_save_path($savePath);
        ini_set('session.use_cookies', '0');
        ini_set('session.cache_limiter', '');
        session_id('pmfinrequest' . bin2hex(random_bytes(4)));
        session_start();
        $statusDuringRun = null;

        $runner = $this->createStub(QueueRunner::class);
        $runner->method('run')->willReturnCallback(static function () use (&$statusDuringRun): RunResult {
            $statusDuringRun = session_status();

            return RunResult::completed(0, 0);
        });

        try {
            $this->listener($runner)->onKernelTerminate($this->event());
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            session_save_path($previousPath === false ? '' : $previousPath);
            array_map(unlink(...), glob($savePath . '/*') ?: []);
            rmdir($savePath);
        }

        $this->assertSame(PHP_SESSION_NONE, $statusDuringRun);
    }

    public function testLaterRequestsInTheSameProcessRunAgainWhenTheThrottlePasses(): void
    {
        // FrankenPHP worker mode serves many requests per process; the throttle alone decides.
        $runner = $this->createMock(QueueRunner::class);
        $runner->expects($this->exactly(2))->method('run')->willReturn(RunResult::completed(0, 0));

        $listener = $this->listener($runner);
        $listener->onKernelTerminate($this->event());
        $listener->onKernelTerminate($this->event());
    }
}
