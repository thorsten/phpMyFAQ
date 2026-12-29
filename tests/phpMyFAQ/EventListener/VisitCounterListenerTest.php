<?php

declare(strict_types=1);

namespace phpMyFAQ\EventListener;

use DateTimeImmutable;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Visits\DailyVisits;
use phpMyFAQ\Visits\DailyVisitsRepositoryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[CoversClass(VisitCounterListener::class)]
#[UsesClass(DailyVisits::class)]
final class VisitCounterListenerTest extends TestCase
{
    private const string BOT_IGNORE_LIST = 'nustcrape, GoogleBot,,msnbot , crawler';

    private const string BROWSER = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';

    private DailyVisitsRepositoryInterface&MockObject $repository;

    private Session $session;

    private TestHandler $logHandler;

    private VisitCounterListener $listener;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = $this->createMock(DailyVisitsRepositoryInterface::class);
        // The counter may add a visit to a day and do nothing else with the storage
        $this->repository->expects($this->never())->method('countTotal');
        $this->repository->expects($this->never())->method('getVisitsBetween');
        $this->repository->expects($this->never())->method('deleteAll');

        $this->session = new Session(new MockArraySessionStorage());
        $this->logHandler = new TestHandler();

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturnCallback(static fn(string $item): mixed => $item
            === 'main.botIgnoreList'
                ? self::BOT_IGNORE_LIST
                : null);
        $configuration->method('getLogger')->willReturn(new Logger('test', [$this->logHandler]));

        $this->listener = new VisitCounterListener($configuration, new DailyVisits($this->repository), $this->session);
    }

    public function testTheFirstPageViewOfASessionIsCountedAsAVisitOfToday(): void
    {
        $requestTime = (int) strtotime('2026-12-07 10:15:00');
        $this->repository
            ->expects($this->once())
            ->method('increment')
            ->with($this->callback(static function (DateTimeImmutable $day): bool {
                self::assertSame('2026-12-07 00:00:00', $day->format('Y-m-d H:i:s'));
                return true;
            }))
            ->willReturn(true);

        $response = new Response('<html></html>');
        $this->listener->onKernelResponse($this->createEvent($this->createRequest($requestTime), $response));

        $this->assertSame('2026-12-07', $this->session->get(VisitCounterListener::SESSION_KEY_COUNTED_DAY));
        $this->assertSame('<html></html>', $response->getContent());
    }

    public function testFurtherPageViewsOfTheSessionOnTheSameDayAreNotCountedAgain(): void
    {
        $this->repository->expects($this->once())->method('increment')->willReturn(true);

        foreach (['2026-12-07 10:15:00', '2026-12-07 10:16:00', '2026-12-07 23:59:59'] as $time) {
            $this->listener->onKernelResponse($this->createEvent($this->createRequest((int) strtotime($time))));
        }
    }

    public function testASessionThatLastsUntilTheNextDayIsCountedOnThatDayAsWell(): void
    {
        $countedDays = [];
        $this->repository
            ->expects($this->exactly(2))
            ->method('increment')
            ->willReturnCallback(static function (DateTimeImmutable $day) use (&$countedDays): bool {
                $countedDays[] = $day->format('Y-m-d');

                return true;
            });

        $this->listener->onKernelResponse($this->createEvent($this->createRequest((int) strtotime(
            '2026-12-07 23:50:00',
        ))));
        $this->listener->onKernelResponse($this->createEvent($this->createRequest((int) strtotime(
            '2026-12-08 00:10:00',
        ))));

        $this->assertSame(['2026-12-07', '2026-12-08'], $countedDays);
        $this->assertSame('2026-12-08', $this->session->get(VisitCounterListener::SESSION_KEY_COUNTED_DAY));
    }

    public function testAnotherSessionOnTheSameDayIsAnotherVisit(): void
    {
        $this->repository->expects($this->exactly(2))->method('increment')->willReturn(true);
        $requestTime = (int) strtotime('2026-12-07 10:15:00');

        $this->listener->onKernelResponse($this->createEvent($this->createRequest($requestTime)));
        $this->session->clear();
        $this->listener->onKernelResponse($this->createEvent($this->createRequest($requestTime)));
    }

    public function testARequestWithoutARequestTimeIsCountedOnTheCurrentDay(): void
    {
        $this->repository->expects($this->once())->method('increment')->willReturn(true);

        $request = Request::create('/', server: ['HTTP_USER_AGENT' => self::BROWSER]);
        $request->server->remove('REQUEST_TIME');
        $this->listener->onKernelResponse($this->createEvent($request));

        $this->assertContains(
            $this->session->get(VisitCounterListener::SESSION_KEY_COUNTED_DAY),
            [date('Y-m-d', time() - 1), date('Y-m-d')],
        );
    }

    public function testAnHtmlResponseWithAnExplicitContentTypeIsAPageView(): void
    {
        $this->repository->expects($this->once())->method('increment')->willReturn(true);

        $response = new Response('<html></html>', Response::HTTP_OK, ['Content-Type' => 'Text/HTML; charset=UTF-8']);
        $this->listener->onKernelResponse($this->createEvent($this->createRequest(), $response));
    }

    public function testSubRequestsAreNotCounted(): void
    {
        $this->repository->expects($this->never())->method('increment');

        $this->listener->onKernelResponse($this->createEvent(
            $this->createRequest(),
            new Response('<html></html>'),
            HttpKernelInterface::SUB_REQUEST,
        ));

        $this->assertFalse($this->session->has(VisitCounterListener::SESSION_KEY_COUNTED_DAY));
    }

    /**
     * @return iterable<string, array{string, Response}>
     */
    public static function noPageViewProvider(): iterable
    {
        yield 'a submitted form' => ['POST', new Response('<html></html>')];
        yield 'a HEAD request' => ['HEAD', new Response('')];
        yield 'a redirect' => ['GET', new RedirectResponse('/index.html')];
        yield 'a page that was not found' => ['GET', new Response('<html></html>', Response::HTTP_NOT_FOUND)];
        yield 'a server error' => ['GET', new Response('<html></html>', Response::HTTP_INTERNAL_SERVER_ERROR)];
        yield 'a JSON response' => ['GET', new JsonResponse(['visits' => 1])];
        yield 'a feed' => ['GET', new Response('<rss/>', Response::HTTP_OK, ['Content-Type' => 'application/rss+xml'])];
    }

    #[DataProvider('noPageViewProvider')]
    public function testOnlySuccessfullyDeliveredHtmlPagesAreCounted(string $method, Response $response): void
    {
        $this->repository->expects($this->never())->method('increment');

        $this->listener->onKernelResponse($this->createEvent($this->createRequest(method: $method), $response));

        $this->assertFalse($this->session->has(VisitCounterListener::SESSION_KEY_COUNTED_DAY));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function botProvider(): iterable
    {
        yield 'listed as written' => ['Mozilla/5.0 (compatible; GoogleBot/2.1; +http://www.google.com/bot.html)'];
        yield 'listed in another case' => ['Mozilla/5.0 (compatible; googlebot/2.1)'];
        yield 'listed with surrounding spaces' => ['MSNBOT/2.0b (+http://search.msn.com/msnbot.htm)'];
        yield 'last entry of the list' => ['SomeCrawler/1.0'];
    }

    #[DataProvider('botProvider')]
    public function testBotsOfTheIgnoreListAreNotCounted(string $userAgent): void
    {
        $this->repository->expects($this->never())->method('increment');

        $this->listener->onKernelResponse($this->createEvent($this->createRequest(userAgent: $userAgent)));

        $this->assertFalse($this->session->has(VisitCounterListener::SESSION_KEY_COUNTED_DAY));
    }

    /**
     * The empty entry of the list would match every user agent, the one without a user agent included.
     */
    public function testAnEmptyEntryOfTheIgnoreListDoesNotTurnEveryVisitorIntoABot(): void
    {
        $this->repository->expects($this->exactly(2))->method('increment')->willReturn(true);

        $this->listener->onKernelResponse($this->createEvent($this->createRequest()));
        $this->session->clear();

        $withoutUserAgent = Request::create('/');
        $withoutUserAgent->headers->remove('User-Agent');
        $this->listener->onKernelResponse($this->createEvent($withoutUserAgent));
    }

    public function testAFailingStorageIsLoggedAndDoesNotBreakThePage(): void
    {
        $this->repository
            ->expects($this->once())
            ->method('increment')
            ->willThrowException(new RuntimeException('no such table: faqvisitsdaily'));

        $response = new Response('<html></html>');
        $this->listener->onKernelResponse($this->createEvent($this->createRequest(), $response));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame('<html></html>', $response->getContent());
        $this->assertTrue($this->logHandler->hasErrorThatContains('The visit could not be counted.'));
        $this->assertSame('no such table: faqvisitsdaily', $this->logHandler->getRecords()[0]->context['message']);
        $this->assertFalse($this->session->has(VisitCounterListener::SESSION_KEY_COUNTED_DAY));
    }

    public function testAnUnreadableConfigurationIsLoggedAndDoesNotBreakThePage(): void
    {
        // E.g. the pages of the setup, which are delivered before the database exists
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willThrowException(new RuntimeException('no such table: faqconfig'));
        $configuration->method('getLogger')->willReturn(new Logger('test', [$this->logHandler]));
        $this->repository->expects($this->never())->method('increment');

        $listener = new VisitCounterListener($configuration, new DailyVisits($this->repository), $this->session);
        $response = new Response('<html></html>');
        $listener->onKernelResponse($this->createEvent($this->createRequest(), $response));

        $this->assertSame('<html></html>', $response->getContent());
        $this->assertTrue($this->logHandler->hasErrorThatContains('The visit could not be counted.'));
        $this->assertFalse($this->session->has(VisitCounterListener::SESSION_KEY_COUNTED_DAY));
    }

    public function testAVisitThatWasNotStoredIsTriedAgainOnTheNextPageView(): void
    {
        $this->repository->expects($this->exactly(2))->method('increment')->willReturn(false, true);
        $requestTime = (int) strtotime('2026-12-07 10:15:00');

        $this->listener->onKernelResponse($this->createEvent($this->createRequest($requestTime)));
        $this->assertFalse($this->session->has(VisitCounterListener::SESSION_KEY_COUNTED_DAY));

        $this->listener->onKernelResponse($this->createEvent($this->createRequest($requestTime)));
        $this->assertSame('2026-12-07', $this->session->get(VisitCounterListener::SESSION_KEY_COUNTED_DAY));
    }

    /**
     * Nothing that identifies the visitor may reach the storage or the session: not the address,
     * not the user agent, not the page or the referrer.
     */
    public function testNothingAboutTheVisitorIsStored(): void
    {
        $arguments = [];
        $this->repository
            ->expects($this->once())
            ->method('increment')
            ->willReturnCallback(static function (mixed ...$received) use (&$arguments): bool {
                $arguments = $received;

                return true;
            });

        $request = Request::create('/content/1/42/en/secret-question.html?token=abc', server: [
            'REQUEST_TIME' => (int) strtotime('2026-12-07 10:15:00'),
            'REMOTE_ADDR' => '203.0.113.77',
            'HTTP_USER_AGENT' => self::BROWSER,
            'HTTP_REFERER' => 'https://search.example.org/?q=private',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.9',
        ]);
        $this->listener->onKernelResponse($this->createEvent($request));

        $this->assertCount(1, $arguments);
        $this->assertInstanceOf(DateTimeImmutable::class, $arguments[0]);
        $this->assertSame('2026-12-07 00:00:00.000000', $arguments[0]->format('Y-m-d H:i:s.u'));
        $this->assertSame([VisitCounterListener::SESSION_KEY_COUNTED_DAY => '2026-12-07'], $this->session->all());
        $this->assertSame([], $this->logHandler->getRecords());
    }

    private function createRequest(
        ?int $requestTime = null,
        string $method = 'GET',
        string $userAgent = self::BROWSER,
    ): Request {
        return Request::create('/index.html', $method, server: [
            'REQUEST_TIME' => $requestTime ?? (int) strtotime('2026-12-07 10:15:00'),
            'HTTP_USER_AGENT' => $userAgent,
        ]);
    }

    private function createEvent(
        Request $request,
        ?Response $response = null,
        int $type = HttpKernelInterface::MAIN_REQUEST,
    ): ResponseEvent {
        return new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            $type,
            $response ?? new Response('<html></html>'),
        );
    }
}
