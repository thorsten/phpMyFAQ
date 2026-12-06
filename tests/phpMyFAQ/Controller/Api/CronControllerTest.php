<?php

namespace phpMyFAQ\Controller\Api;

use phpMyFAQ\Http\RateLimiter;
use phpMyFAQ\Queue\RunBudget;
use phpMyFAQ\Queue\Runner\QueueRunner;
use phpMyFAQ\Queue\Runner\RunnerType;
use phpMyFAQ\Queue\Runner\RunResult;
use phpMyFAQ\Queue\Runner\WebCronToken;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\HttpFoundation\Request;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(CronController::class)]
#[UsesNamespace('phpMyFAQ')]
class CronControllerTest extends TestCase
{
    use TestDatabaseTrait;

    private const string TOKEN = 'a3f1c2d4e5b60718293a4b5c6d7e8f90a3f1c2d4e5b60718293a4b5c6d7e8f90';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestConfiguration();
    }

    private function controller(
        ?RunResult $result = null,
        bool $rateLimited = false,
        ?\Throwable $throws = null,
        ?QueueRunner $runner = null,
        bool $tokenMustNotBeChecked = false,
    ): CronController {
        if ($runner === null) {
            $runner = $this->createStub(QueueRunner::class);
            if ($throws !== null) {
                $runner->method('run')->willThrowException($throws);
            } else {
                $runner->method('run')->willReturn($result ?? RunResult::completed(7, 2));
            }
        }

        if ($tokenMustNotBeChecked) {
            $token = $this->createMock(WebCronToken::class);
            $token->expects($this->never())->method('matches');
        } else {
            $token = $this->createStub(WebCronToken::class);
            $token
                ->method('matches')
                ->willReturnCallback(static fn(string $candidate): bool => $candidate === self::TOKEN);
        }

        // RateLimiter is final: use a real one on in-memory storage and exhaust the client's budget.
        $rateLimiter = new RateLimiter(storage: new InMemoryStorage());
        if ($rateLimited) {
            for ($i = 0; $i < 6; ++$i) {
                $rateLimiter->check('web-cron:127.0.0.1', 6, 60);
            }
        }

        return new CronController($runner, $token, $rateLimiter);
    }

    private function request(?string $queryToken = null, ?string $headerToken = null): Request
    {
        $request = Request::create('/api/cron/run', 'GET', $queryToken === null ? [] : ['token' => $queryToken]);
        if ($headerToken !== null) {
            $request->headers->set('X-Cron-Token', $headerToken);
        }

        return $request;
    }

    public function testAValidQueryTokenRunsTheQueue(): void
    {
        $runner = $this->createMock(QueueRunner::class);
        $runner
            ->expects($this->once())
            ->method('run')
            ->with(RunnerType::WebCron, $this->callback(static fn(RunBudget $budget): bool => (
                $budget->maxJobs === 50
                && $budget->maxSeconds === 20
                && $budget->queues === []
            )))
            ->willReturn(RunResult::completed(7, 2));

        $response = $this->controller(runner: $runner)->run($this->request(self::TOKEN));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['status' => 'ok'], json_decode((string) $response->getContent(), true));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testAValidHeaderTokenRunsTheQueue(): void
    {
        $response = $this->controller()->run($this->request(headerToken: self::TOKEN));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testAnArrayValuedTokenIsForbiddenLikeAWrongToken(): void
    {
        $request = Request::create('/api/cron/run', 'GET', ['token' => ['x']]);

        $response = $this->controller()->run($request);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(['status' => 'forbidden'], json_decode((string) $response->getContent(), true));
    }

    public function testAnEmptyHeaderFallsBackToTheQueryToken(): void
    {
        $response = $this->controller()->run($this->request(self::TOKEN, ''));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testANonEmptyHeaderWinsOverTheQueryToken(): void
    {
        $response = $this->controller()->run($this->request(self::TOKEN, 'wrong'));

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testTheResponseCarriesNoJobDetails(): void
    {
        $response = $this->controller(RunResult::completed(7, 2))->run($this->request(self::TOKEN));

        $this->assertSame(['status'], array_keys(json_decode((string) $response->getContent(), true)));
    }

    public function testALockedRunIsReportedAsLocked(): void
    {
        $response = $this->controller(RunResult::locked())->run($this->request(self::TOKEN));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['status' => 'locked'], json_decode((string) $response->getContent(), true));
    }

    public function testAnUnusableLockStoreAnswers500WithoutDetails(): void
    {
        $response = $this->controller(RunResult::unavailable())->run($this->request(self::TOKEN));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(['status' => 'error'], json_decode((string) $response->getContent(), true));
    }

    public function testAWrongOrMissingTokenIsForbiddenAndNothingRuns(): void
    {
        $runner = $this->createMock(QueueRunner::class);
        $runner->expects($this->never())->method('run');

        foreach ([$this->request('wrong'), $this->request(), $this->request('')] as $request) {
            $response = $this->controller(runner: $runner)->run($request);

            $this->assertSame(403, $response->getStatusCode());
            $this->assertSame(['status' => 'forbidden'], json_decode((string) $response->getContent(), true));
        }
    }

    public function testRateLimitedRequestsGet429BeforeTheTokenIsChecked(): void
    {
        $response = $this->controller(rateLimited: true, tokenMustNotBeChecked: true)->run($this->request(self::TOKEN));

        $this->assertSame(429, $response->getStatusCode());
        $this->assertGreaterThanOrEqual(1, (int) $response->headers->get('Retry-After'));
    }

    public function testAFailingRunReturns500WithoutDetails(): void
    {
        $response = $this->controller(throws: new RuntimeException('SQLSTATE secret'))->run($this->request(self::TOKEN));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(['status' => 'error'], json_decode((string) $response->getContent(), true));
        $this->assertStringNotContainsString('secret', (string) $response->getContent());
    }

    public function testTheBudgetComesFromConfiguration(): void
    {
        $configuration = \phpMyFAQ\Configuration::getConfigurationInstance();
        $configuration->set('queue.webCronMaxJobs', '5');
        $configuration->set('queue.webCronMaxSeconds', '0');

        $runner = $this->createMock(QueueRunner::class);
        $runner
            ->expects($this->once())
            ->method('run')
            // 0 seconds would mean "no limit" for a web request; the controller falls back to 20.
            ->with(RunnerType::WebCron, $this->callback(static fn(RunBudget $budget): bool => (
                $budget->maxJobs === 5
                && $budget->maxSeconds === 20
            )))
            ->willReturn(RunResult::completed(0, 0));

        $this->controller(runner: $runner)->run($this->request(self::TOKEN));
    }

    public function testAStoredRunTimeAboveFiveMinutesIsClampedToFiveMinutes(): void
    {
        $configuration = \phpMyFAQ\Configuration::getConfigurationInstance();
        $configuration->set('queue.webCronMaxSeconds', '3600');

        $runner = $this->createMock(QueueRunner::class);
        $runner
            ->expects($this->once())
            ->method('run')
            ->with(RunnerType::WebCron, $this->callback(static fn(RunBudget $budget): bool => (
                $budget->maxSeconds === 300
            )))
            ->willReturn(RunResult::completed(0, 0));

        $this->controller(runner: $runner)->run($this->request(self::TOKEN));
    }
}
