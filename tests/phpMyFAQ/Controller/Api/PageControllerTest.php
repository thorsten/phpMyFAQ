<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use DateTime;
use phpMyFAQ\Configuration;
use phpMyFAQ\CustomPage;
use phpMyFAQ\CustomPage\ExternalLink;
use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\Enums\PageType;
use phpMyFAQ\Language;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(PageController::class)]
#[UsesNamespace('phpMyFAQ')]
class PageControllerTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    protected function setUp(): void
    {
        $this->configuration = $this->createTestConfiguration();
        $language = new Language($this->configuration, $this->createStub(Session::class));
        $language->setLanguageWithDetection('language_en.php');
        $this->configuration->setLanguage($language);
    }

    private function addPage(
        string $title,
        PageType $type = PageType::Page,
        bool $active = true,
        ?DateTime $expires = null,
        string $lang = 'en',
        ?DateTime $published = null,
        ?ExternalLink $link = null,
    ): int {
        $slug = strtolower(str_replace(' ', '-', $title));
        $page = new CustomPageEntity()
            ->setLanguage($lang)
            ->setPageTitle($title)
            ->setSlug($slug)
            ->setContent('<p>Body of ' . $title . '</p>')
            ->setAuthorName('Jane Doe')
            ->setAuthorEmail('jane.doe@corp.example')
            ->setActive($active)
            ->setCreated(new DateTime())
            ->setPageType($type)
            ->setPublished($published)
            ->setExpires($expires)
            ->setExternalLink($link)
            ->setAllowComments(true);

        return new CustomPage($this->configuration)->create($page);
    }

    /**
     * @return array<string, mixed>
     */
    private function call(string $method, string $query = ''): array
    {
        $response = new PageController()->{$method}(Request::create('/api/v4.0/x' . $query, 'GET'));
        $this->assertInstanceOf(JsonResponse::class, $response);

        return ['status' => $response->getStatusCode(), 'response' => $response, 'body' => json_decode(
            (string) $response->getContent(),
            true,
        )];
    }

    public function testPagesListsVisiblePagesOfTheRequestLanguage(): void
    {
        $this->addPage('English Page');
        $this->addPage('German Page', lang: 'de');

        $result = $this->call('list');

        $this->assertSame(Response::HTTP_OK, $result['status']);
        $titles = array_column($result['body']['data'], 'title');
        $this->assertContains('English Page', $titles);
        $this->assertNotContains('German Page', $titles);

        $item = $result['body']['data'][array_search('English Page', $titles, true)];
        $this->assertSame(
            [
                'id',
                'lang',
                'type',
                'title',
                'slug',
                'content',
                'authorName',
                'published',
                'updated',
                'expires',
                'allowComments',
                'link',
                'linkTitle',
                'linkTarget',
                'url',
            ],
            array_keys($item),
        );
        $this->assertSame('page', $item['type']);
        $this->assertSame('en', $item['lang']);
        $this->assertNull($item['updated']);
        $this->assertNull($item['expires']);
        $this->assertTrue($item['allowComments']);
        $this->assertStringEndsWith('page/english-page.html', $item['url']);
    }

    public function testPagesLeavesOutInactiveAndExpiredPages(): void
    {
        $this->addPage('Visible One');
        $this->addPage('Inactive One', active: false);
        $this->addPage('Expired One', expires: new DateTime('-1 day'));
        $this->addPage('Expires Later', expires: new DateTime('+1 day'));

        $titles = array_column($this->call('list')['body']['data'], 'title');

        $this->assertContains('Visible One', $titles);
        $this->assertContains('Expires Later', $titles);
        $this->assertNotContains('Inactive One', $titles);
        $this->assertNotContains('Expired One', $titles);
    }

    public function testPagesFiltersByType(): void
    {
        $this->addPage('Plain Page');
        $this->addPage('News Entry', PageType::News);

        $news = array_column($this->call('list', '?type=news')['body']['data'], 'title');
        $pages = array_column($this->call('list', '?type=page')['body']['data'], 'title');

        $this->assertSame(['News Entry'], $news);
        $this->assertContains('Plain Page', $pages);
        $this->assertNotContains('News Entry', $pages);
    }

    public function testPagesRefusesAnUnknownType(): void
    {
        $result = $this->call('list', '?type=blog');

        $this->assertSame(Response::HTTP_BAD_REQUEST, $result['status']);
        $this->assertFalse($result['body']['success']);
    }

    public function testPagesNeverContainTheAuthorEmail(): void
    {
        $this->addPage('Secret Author');

        $result = $this->call('list');

        $this->assertNotEmpty($result['body']['data']);
        $this->assertStringNotContainsString('corp.example', (string) $result['response']->getContent());
        foreach ($result['body']['data'] as $item) {
            $this->assertArrayNotHasKey('authorEmail', $item);
        }
    }

    public function testPagesArePaginatedAndSortable(): void
    {
        $this->addPage('Bravo');
        $this->addPage('Alpha');
        $this->addPage('Charlie');

        $first = $this->call('list', '?sort=title&order=asc&per_page=1&page=1');
        $second = $this->call('list', '?sort=title&order=asc&per_page=1&page=2');

        $this->assertSame(['Alpha'], array_column($first['body']['data'], 'title'));
        $this->assertSame(['Bravo'], array_column($second['body']['data'], 'title'));
        $this->assertSame(3, $first['body']['meta']['pagination']['total']);
        $this->assertSame('title', $first['body']['meta']['sorting']['field']);
    }

    public function testPagesAreSortedByPublicationDateNewestFirstByDefault(): void
    {
        $this->addPage('Old One', published: new DateTime('2020-01-01'));
        $this->addPage('New One', published: new DateTime('2024-01-01'));

        $titles = array_column($this->call('list')['body']['data'], 'title');

        $this->assertSame(['New One', 'Old One'], $titles);
    }

    public function testPagesWithoutPublicationDateAreSortedByTheirCreationDate(): void
    {
        $this->addPage('Dated Long Ago', published: new DateTime('2020-01-01'));
        $this->addPage('Never Dated');

        $titles = array_column($this->call('list')['body']['data'], 'title');

        $this->assertSame(['Never Dated', 'Dated Long Ago'], $titles);
    }

    public function testNewsReturnsTheOldShapeBuiltFromNewsPages(): void
    {
        $this->addPage('Plain Page');
        $this->addPage('Old Shape', PageType::News, published: new DateTime('2024-05-06 07:08:09'));
        $this->addPage(
            'With Link',
            PageType::News,
            published: new DateTime('2023-01-01'),
            link: ExternalLink::tryFromStrings('https://example.org/x', 'Example', 'blank'),
        );

        $result = $this->call('news');

        $this->assertSame(Response::HTTP_OK, $result['status']);
        $this->assertCount(2, $result['body']['data']);
        $item = $result['body']['data'][0];
        $this->assertSame(
            [
                'id',
                'lang',
                'date',
                'header',
                'content',
                'authorName',
                'active',
                'allowComments',
                'link',
                'linkTitle',
                'target',
                'url',
            ],
            array_keys($item),
        );
        $this->assertSame('Old Shape', $item['header']);
        $this->assertTrue($item['active']);
        $this->assertSame(new DateTime('2024-05-06 07:08:09')->format(DATE_ATOM), $item['date']);
        $this->assertSame('', $item['link']);
        $this->assertSame('', $item['linkTitle']);
        $this->assertSame('', $item['target']);
        $this->assertStringEndsWith('page/old-shape.html', $item['url']);

        $linked = $result['body']['data'][1];
        $this->assertSame('https://example.org/x', $linked['link']);
        $this->assertSame('Example', $linked['linkTitle']);
        $this->assertSame('blank', $linked['target']);
    }

    public function testNewsCarriesTheDeprecationHeader(): void
    {
        $result = $this->call('news');

        $this->assertSame('true', $result['response']->headers->get('Deprecation'));
        $this->assertFalse($result['response']->headers->has('Sunset'));
    }

    public function testNewsMapsTheOldSortFields(): void
    {
        $this->addPage('Bravo News', PageType::News, published: new DateTime('2020-01-01'));
        $this->addPage('Alpha News', PageType::News, published: new DateTime('2021-01-01'));

        $byDate = $this->call('news', '?sort=datum&order=asc');
        $byHeader = $this->call('news', '?sort=header&order=asc');

        $this->assertSame(['Bravo News', 'Alpha News'], array_column($byDate['body']['data'], 'header'));
        $this->assertSame(['Alpha News', 'Bravo News'], array_column($byHeader['body']['data'], 'header'));
        $this->assertSame('datum', $byDate['body']['meta']['sorting']['field']);
    }

    public function testNewsNeverContainsTheAuthorEmail(): void
    {
        $this->addPage('Mail News', PageType::News);

        $result = $this->call('news');

        $this->assertNotEmpty($result['body']['data']);
        $this->assertStringNotContainsString('corp.example', (string) $result['response']->getContent());
    }
}
