<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use phpMyFAQ\CustomPage\NewsList;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(NewsArchiveController::class)]
#[UsesNamespace('phpMyFAQ')]
final class NewsArchiveControllerTest extends TestCase
{
    use FrontendTestScaffold;
    use TestDatabaseTrait;

    protected function setUp(): void
    {
        $this->prepareConfiguration();
    }

    public function testTheArchiveListsVisibleNewsNewestFirst(): void
    {
        $content = $this->archive([
            $this->newsPage(2, 'Second release', '2026-04-01 12:00:00'),
            $this->newsPage(1, 'First release', '2026-03-01 12:00:00'),
        ]);

        self::assertStringContainsString('Second release', $content);
        self::assertStringContainsString('First release', $content);
        self::assertLessThan(strpos($content, 'First release'), strpos($content, 'Second release'));
        self::assertStringContainsString('page/news-2.html', $content);
    }

    public function testTheArchiveIsPaged(): void
    {
        $news = [];
        for ($i = 11; $i >= 1; --$i) {
            $news[] = $this->newsPage($i, sprintf('Entry %02d', $i));
        }

        $firstPage = $this->archive($news);
        self::assertSame(10, substr_count($firstPage, 'pmf-news-item'));
        self::assertStringContainsString('Entry 11', $firstPage);
        self::assertStringNotContainsString('Entry 01', $firstPage);

        $secondPage = $this->archive($news, '2');
        self::assertSame(1, substr_count($secondPage, 'pmf-news-item'));
        self::assertStringContainsString('Entry 01', $secondPage);
    }

    public function testAPageNumberBelowOneShowsTheFirstPage(): void
    {
        $news = [$this->newsPage(1, 'Only entry')];

        self::assertStringContainsString('Only entry', $this->archive($news, '0'));
        self::assertStringContainsString('Only entry', $this->archive($news, '-3'));
    }

    public function testTheTitleIsEscapedExactlyOnce(): void
    {
        $content = $this->archive([$this->newsPage(1, 'It&apos;s &quot;new&quot; & <script>alert(1)</script>')]);

        self::assertStringContainsString('It&#039;s &quot;new&quot; &amp; &lt;script&gt;alert(1)&lt;/script&gt;</a>', $content);
        self::assertStringNotContainsString('<script>alert', $content);
        self::assertStringNotContainsString('&amp;apos;', $content);
    }

    public function testAnEmptyArchiveSaysSo(): void
    {
        $content = $this->archive([]);

        self::assertStringContainsString('There is no news yet.', $content);
        self::assertStringNotContainsString('pmf-news-item', $content);
    }

    /**
     * @param list<\phpMyFAQ\Entity\CustomPageEntity> $news
     */
    private function archive(array $news, ?string $page = null): string
    {
        $controller = new NewsArchiveController(new NewsList($this->configuration, $this->customPageServing($news)));
        $this->wire($controller);

        $query = $page === null ? [] : ['page' => $page];
        $response = $controller->index(Request::create('/news.html', 'GET', $query));

        self::assertSame(200, $response->getStatusCode());

        return (string) $response->getContent();
    }
}
