<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use DateTime;
use phpMyFAQ\CustomPage;
use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(NewsRedirectController::class)]
#[UsesNamespace('phpMyFAQ')]
final class NewsRedirectControllerTest extends TestCase
{
    use FrontendTestScaffold;
    use TestDatabaseTrait;

    protected function setUp(): void
    {
        $this->prepareConfiguration();
    }

    public function testAnOldNewsUrlRedirectsPermanentlyToThePage(): void
    {
        $response = $this->redirect('7', 'en', $this->newsPage(1, 'Launch')->setSlug('launch'));

        self::assertSame(Response::HTTP_MOVED_PERMANENTLY, $response->getStatusCode());
        self::assertStringEndsWith('page/launch.html', (string) $response->headers->get('Location'));
    }

    public function testAnUnknownNewsIdIsNotFound(): void
    {
        self::assertSame(Response::HTTP_NOT_FOUND, $this->redirect('8', 'en', null)->getStatusCode());
    }

    public function testANewsIdInAnotherLanguageIsNotFound(): void
    {
        $customPage = $this->createMock(CustomPage::class);
        $customPage
            ->expects(self::once())
            ->method('getByLegacyNewsId')
            ->with(7, 'de')
            ->willReturn(null);

        $response = $this->dispatch($customPage, '7', 'de');

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testAnExpiredNewsPageIsNotFound(): void
    {
        $page = $this->newsPage(1, 'Launch')->setExpires(new DateTime('-1 day'));

        self::assertSame(Response::HTTP_NOT_FOUND, $this->redirect('7', 'en', $page)->getStatusCode());
    }

    public function testTheSlugOfTheOldUrlIsIgnored(): void
    {
        $page = $this->newsPage(1, 'Launch')->setSlug('launch');

        $first = $this->redirect('7', 'en', $page, 'any-old-slug');
        $second = $this->redirect('7', 'en', $page, 'something-else');

        self::assertSame($first->headers->get('Location'), $second->headers->get('Location'));
        self::assertStringEndsWith('page/launch.html', (string) $first->headers->get('Location'));
    }

    private function redirect(string $id, string $lang, ?CustomPageEntity $page, string $slug = 'x'): Response
    {
        $customPage = $this->createStub(CustomPage::class);
        $customPage->method('getByLegacyNewsId')->willReturn($page);

        return $this->dispatch($customPage, $id, $lang, $slug);
    }

    private function dispatch(CustomPage $customPage, string $id, string $lang, string $slug = 'x'): Response
    {
        $controller = new NewsRedirectController($customPage);
        $this->wire($controller);

        $request = Request::create(sprintf('/news/%s/%s/%s.html', $id, $lang, $slug));
        $request->attributes->set('newsId', $id);
        $request->attributes->set('newsLang', $lang);
        $request->attributes->set('slug', $slug);

        return $controller->redirectToPage($request);
    }
}
