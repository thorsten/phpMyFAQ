<?php

namespace phpMyFAQ;

use DateTime;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use phpMyFAQ\CustomPage\CustomPageRepositoryInterface;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\Enums\PageType;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\HttpFoundation\Session\Session;

#[AllowMockObjectsWithoutExpectations]
class CustomPageTest extends TestCase
{
    use TestDatabaseTrait;

    private CustomPage $customPage;
    private Configuration $configuration;
    private CustomPageRepositoryInterface $mockRepository;

    /**
     * @throws Exception|Core\Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $dbHandle = $this->connectToTestDatabaseCopy(new Sqlite3());
        $this->configuration = new Configuration($dbHandle);
        $this->configuration->set('main.language', 'en');
        $this->configuration->set('main.referenceURL', 'https://example.org/');

        Language::$language = 'en';
        $language = new Language($this->configuration, $this->createStub(Session::class));
        $this->configuration->setLanguage($language);

        // Create mock repositories
        $this->mockRepository = $this->createMock(CustomPageRepositoryInterface::class);

        $this->customPage = new CustomPage($this->configuration, $this->mockRepository);
    }

    public function testCreate(): void
    {
        $page = new CustomPageEntity();
        $page
            ->setLanguage('en')
            ->setPageTitle('Test Page')
            ->setSlug('test-page')
            ->setContent('<p>Test content</p>')
            ->setAuthorName('Test Author')
            ->setAuthorEmail('test@example.org')
            ->setActive(true)
            ->setCreated(new DateTime());

        $this->mockRepository->expects($this->once())->method('insert')->with($page)->willReturn(1);

        $this->assertSame(1, $this->customPage->create($page));
    }

    public function testUpdate(): void
    {
        $page = new CustomPageEntity();
        $page
            ->setId(1)
            ->setLanguage('en')
            ->setPageTitle('Updated Page')
            ->setSlug('updated-page')
            ->setContent('<p>Updated content</p>')
            ->setAuthorName('Test Author')
            ->setAuthorEmail('test@example.org')
            ->setActive(true)
            ->setCreated(new DateTime());

        $this->mockRepository->expects($this->once())->method('update')->with($page)->willReturn(true);

        $this->assertTrue($this->customPage->update($page));
        $this->assertNotNull($page->getUpdated());
    }

    public function testGetById(): void
    {
        $mockData = new stdClass();
        $mockData->id = 1;
        $mockData->lang = 'en';
        $mockData->page_title = 'Test Page';
        $mockData->slug = 'test-page';
        $mockData->content = '<p>Test content</p>';
        $mockData->author_name = 'Test Author';
        $mockData->author_email = 'test@example.org';
        $mockData->active = 'y';
        $mockData->created = '2026-01-12 12:00:00';
        $mockData->updated = null;
        $mockData->seo_title = null;
        $mockData->seo_description = null;
        $mockData->seo_robots = 'index,follow';

        $this->mockRepository->expects($this->once())->method('getById')->with(1, 'en')->willReturn($mockData);

        $result = $this->customPage->getById(1);
        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertSame(1, $result->getId());
        $this->assertSame('Test Page', $result->getPageTitle());
    }

    public function testGetByIdReturnsNull(): void
    {
        $this->mockRepository->expects($this->once())->method('getById')->with(999, 'en')->willReturn(null);

        $result = $this->customPage->getById(999);
        $this->assertNull($result);
    }

    public function testGetBySlug(): void
    {
        $mockData = new stdClass();
        $mockData->id = 1;
        $mockData->lang = 'en';
        $mockData->page_title = 'Test Page';
        $mockData->slug = 'test-slug';
        $mockData->content = '<p>Test content</p>';
        $mockData->author_name = 'Test Author';
        $mockData->author_email = 'test@example.org';
        $mockData->active = 'y';
        $mockData->created = '2026-01-12 12:00:00';
        $mockData->updated = null;
        $mockData->seo_title = null;
        $mockData->seo_description = null;
        $mockData->seo_robots = 'index,follow';

        $this->mockRepository
            ->expects($this->once())
            ->method('getBySlug')
            ->with('test-slug', 'en')
            ->willReturn($mockData);

        $result = $this->customPage->getBySlug('test-slug');
        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertSame('test-slug', $result->getSlug());
    }

    public function testDelete(): void
    {
        $this->mockRepository->expects($this->once())->method('delete')->with(1, 'en')->willReturn(true);
        $this->mockRepository->method('deleteComments')->willReturn(true);

        $this->assertTrue($this->customPage->delete(1));
    }

    public function testDeletingTheLastLanguageOfAPageDeletesItsCommentsSoANewPageWithTheSameIdHasNone(): void
    {
        $customPage = new CustomPage($this->configuration);
        $this->configuration->getDb()->query('DELETE FROM faqcustompages');
        $pageId = $customPage->create($this->storedPage('launch', 'en')->setPageType(PageType::News));
        $this->storeComment(9101, $pageId);

        $this->assertTrue($customPage->delete($pageId, 'en'));

        $newPageId = $customPage->create($this->storedPage('next', 'en'));
        $this->assertSame($pageId, $newPageId);
        $this->assertSame(0, $this->numberOfPageComments($newPageId));
    }

    public function testDeletingOneOfTwoLanguagesKeepsTheComments(): void
    {
        $customPage = new CustomPage($this->configuration);
        $this->configuration->getDb()->query('DELETE FROM faqcustompages');
        $pageId = $customPage->create($this->storedPage('launch', 'en')->setPageType(PageType::News));
        $this->assertTrue($customPage->createTranslation($this->storedPage('start', 'de'), $pageId));
        $this->storeComment(9102, $pageId);

        $this->assertTrue($customPage->delete($pageId, 'de'));

        $this->assertSame(1, $this->numberOfPageComments($pageId));
    }

    public function testAFailedDeleteOfTheCommentsIsLogged(): void
    {
        $log = new TestHandler();
        $this->configuration->getLogger()->pushHandler($log);
        $this->mockRepository->method('delete')->willReturn(true);
        $this->mockRepository->method('getExistingLanguages')->willReturn([]);
        $this->mockRepository->expects($this->once())->method('deleteComments')->with(7)->willReturn(false);

        $this->assertTrue($this->customPage->delete(7, 'en'));
        $this->assertTrue($log->hasRecordThatPasses(
            static fn($record): bool => ($record->context['page_id'] ?? null) === 7,
            Level::Error,
        ));
    }

    public function testAFailedDeleteOfThePageLeavesTheComments(): void
    {
        $this->mockRepository->method('delete')->willReturn(false);
        $this->mockRepository->expects($this->never())->method('deleteComments');

        $this->assertFalse($this->customPage->delete(7, 'en'));
    }

    private function storedPage(string $slug, string $language): CustomPageEntity
    {
        return new CustomPageEntity()
            ->setLanguage($language)
            ->setPageTitle('Title ' . $slug)
            ->setSlug($slug)
            ->setContent('<p>' . $slug . '</p>')
            ->setAuthorName('Author')
            ->setAuthorEmail('author@example.org')
            ->setActive(true)
            ->setCreated(new DateTime('2026-01-01 10:00:00'));
    }

    private function storeComment(int $commentId, int $pageId): void
    {
        $this->configuration->getDb()->query(sprintf(
            "INSERT INTO faqcomments (id_comment, id, type, usr, email, comment, datum, helped) VALUES (%d, %d, 'page', 'u', 'u@example.org', 'Hi', '1', '')",
            $commentId,
            $pageId,
        ));
    }

    private function numberOfPageComments(int $pageId): int
    {
        $db = $this->configuration->getDb();

        return $db->numRows($db->query(sprintf("SELECT 1 FROM faqcomments WHERE type = 'page' AND id = %d", $pageId)));
    }

    public function testActivate(): void
    {
        $this->mockRepository->expects($this->once())->method('activate')->with(1, true)->willReturn(true);

        $this->assertTrue($this->customPage->activate(1, true));
    }

    public function testGetAllPages(): void
    {
        $mockData1 = new stdClass();
        $mockData1->id = 1;
        $mockData1->lang = 'en';
        $mockData1->page_title = 'Page 1';
        $mockData1->slug = 'page-1';
        $mockData1->content = '<p>Content 1</p>';
        $mockData1->author_name = 'Author 1';
        $mockData1->author_email = 'author1@example.org';
        $mockData1->active = 'y';
        $mockData1->created = '2026-01-12 12:00:00';
        $mockData1->updated = null;
        $mockData1->seo_title = null;
        $mockData1->seo_description = null;
        $mockData1->seo_robots = 'index,follow';

        $mockData2 = new stdClass();
        $mockData2->id = 2;
        $mockData2->lang = 'en';
        $mockData2->page_title = 'Page 2';
        $mockData2->slug = 'page-2';
        $mockData2->content = '<p>Content 2</p>';
        $mockData2->author_name = 'Author 2';
        $mockData2->author_email = 'author2@example.org';
        $mockData2->active = 'n';
        $mockData2->created = '2026-01-12 13:00:00';
        $mockData2->updated = null;
        $mockData2->seo_title = null;
        $mockData2->seo_description = null;
        $mockData2->seo_robots = 'index,follow';

        $this->mockRepository
            ->expects($this->once())
            ->method('getAll')
            ->with('en', false)
            ->willReturn([$mockData1, $mockData2]);

        $result = $this->customPage->getAllPages(false);
        $this->assertIsArray($result);
        $this->assertCount(2, $result);
        $this->assertEquals('Page 1', $result[0]['page_title']);
        $this->assertEquals('Page 2', $result[1]['page_title']);
    }

    public function testGetPagesPaginated(): void
    {
        $mockData = new stdClass();
        $mockData->id = 1;
        $mockData->lang = 'en';
        $mockData->page_title = 'Paginated Page';
        $mockData->slug = 'paginated-page';
        $mockData->content = '<p>Paginated content</p>';
        $mockData->author_name = 'Author';
        $mockData->author_email = 'author@example.org';
        $mockData->active = 'y';
        $mockData->created = '2026-01-12 12:00:00';
        $mockData->updated = null;
        $mockData->seo_title = null;
        $mockData->seo_description = null;
        $mockData->seo_robots = 'index,follow';

        $this->mockRepository
            ->expects($this->once())
            ->method('getAllPaginated')
            ->with('en', false, 10, 0, 'created', 'DESC')
            ->willReturn([$mockData]);

        $result = $this->customPage->getPagesPaginated(false, 10, 0, 'created', 'DESC');
        $this->assertIsArray($result);
        $this->assertCount(1, $result);
    }

    public function testCountPages(): void
    {
        $this->mockRepository->expects($this->once())->method('countAll')->with('en', false)->willReturn(5);

        $count = $this->customPage->countPages(false);
        $this->assertSame(5, $count);
    }

    public function testGetAllLanguagesPaginated(): void
    {
        $mockData = new stdClass();
        $mockData->id = 10;
        $mockData->lang = 'de';
        $mockData->page_title = 'All Languages Page';
        $mockData->slug = 'all-languages-page';
        $mockData->content = '<p>Paginated content</p>';
        $mockData->author_name = 'Author';
        $mockData->author_email = 'author@example.org';
        $mockData->active = 'y';
        $mockData->created = '2026-01-12 12:00:00';
        $mockData->updated = null;
        $mockData->seo_title = null;
        $mockData->seo_description = null;
        $mockData->seo_robots = 'index,follow';

        $this->mockRepository
            ->expects($this->once())
            ->method('getAllLanguagesPaginated')
            ->with(false, 25, 0, 'created', 'DESC')
            ->willReturn([$mockData]);

        $result = $this->customPage->getAllLanguagesPaginated();

        $this->assertCount(1, $result);
        $this->assertSame('All Languages Page', $result[0]['page_title']);
        $this->assertSame('de', $result[0]['lang']);
    }

    public function testCountAllLanguages(): void
    {
        $this->mockRepository->expects($this->once())->method('countAllLanguages')->with(true)->willReturn(3);

        $this->assertSame(3, $this->customPage->countAllLanguages(true));
    }

    public function testGetExistingLanguages(): void
    {
        $this->mockRepository
            ->expects($this->once())
            ->method('getExistingLanguages')
            ->with(23)
            ->willReturn(['de', 'en', 'fr']);

        $this->assertSame(['de', 'en', 'fr'], $this->customPage->getExistingLanguages(23));
    }

    public function testSlugExists(): void
    {
        $this->mockRepository
            ->expects($this->exactly(2))
            ->method('slugExists')
            ->willReturnMap([
                ['existing-slug', 'en', null, true],
                ['new-slug',      'en', null, false],
            ]);

        $this->assertTrue($this->customPage->slugExists('existing-slug'));
        $this->assertFalse($this->customPage->slugExists('new-slug'));
    }

    public function testGenerateUniqueSlug(): void
    {
        $this->mockRepository
            ->expects($this->exactly(3))
            ->method('slugExists')
            ->willReturnMap([
                ['test-slug',   'en', null, true],
                ['test-slug-1', 'en', null, true],
                ['test-slug-2', 'en', null, false],
            ]);

        $uniqueSlug = $this->customPage->generateUniqueSlug('test-slug');
        $this->assertSame('test-slug-2', $uniqueSlug);
    }

    public function testGenerateUniqueSlugWhenNotExists(): void
    {
        $this->mockRepository
            ->expects($this->once())
            ->method('slugExists')
            ->with('unique-slug', 'en', null)
            ->willReturn(false);

        $uniqueSlug = $this->customPage->generateUniqueSlug('unique-slug');
        $this->assertSame('unique-slug', $uniqueSlug);
    }

    public function testGenerateUniqueSlugWithExcludeId(): void
    {
        $this->mockRepository
            ->expects($this->once())
            ->method('slugExists')
            ->with('test-slug', 'en', 123)
            ->willReturn(false);

        $uniqueSlug = $this->customPage->generateUniqueSlug('test-slug', null, 123);
        $this->assertSame('test-slug', $uniqueSlug);
    }

    public function testCreateTranslation(): void
    {
        $page = new CustomPageEntity();
        $page
            ->setLanguage('de')
            ->setPageTitle('Translated Page')
            ->setSlug('translated-page')
            ->setContent('<p>Translated content</p>')
            ->setAuthorName('Test Author')
            ->setAuthorEmail('test@example.org')
            ->setActive(true)
            ->setCreated(new DateTime());

        $this->mockRepository->expects($this->once())->method('insertTranslation')->with($page, 11)->willReturn(true);

        $this->assertTrue($this->customPage->createTranslation($page, 11));
    }

    public function testGetByIdWithSeoFields(): void
    {
        $mockData = new stdClass();
        $mockData->id = 1;
        $mockData->lang = 'en';
        $mockData->page_title = 'Test Page';
        $mockData->slug = 'test-page';
        $mockData->content = '<p>Test content</p>';
        $mockData->author_name = 'Test Author';
        $mockData->author_email = 'test@example.org';
        $mockData->active = 'y';
        $mockData->created = '2026-01-12 12:00:00';
        $mockData->updated = null;
        $mockData->seo_title = 'SEO Test Title';
        $mockData->seo_description = 'SEO Test Description';
        $mockData->seo_robots = 'noindex,nofollow';

        $this->mockRepository->expects($this->once())->method('getById')->with(1, 'en')->willReturn($mockData);

        $result = $this->customPage->getById(1);
        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertSame('SEO Test Title', $result->getSeoTitle());
        $this->assertSame('SEO Test Description', $result->getSeoDescription());
        $this->assertSame('noindex,nofollow', $result->getSeoRobots());
    }

    public function testGetByIdMapsUpdatedTimestamp(): void
    {
        $mockData = new stdClass();
        $mockData->id = 2;
        $mockData->lang = 'en';
        $mockData->page_title = 'Updated Page';
        $mockData->slug = 'updated-page';
        $mockData->content = '<p>Updated content</p>';
        $mockData->author_name = 'Test Author';
        $mockData->author_email = 'test@example.org';
        $mockData->active = 'y';
        $mockData->created = '2026-01-12 12:00:00';
        $mockData->updated = '2026-01-13 09:30:00';
        $mockData->seo_title = null;
        $mockData->seo_description = null;
        $mockData->seo_robots = 'index,follow';

        $this->mockRepository->expects($this->once())->method('getById')->with(2, 'en')->willReturn($mockData);

        $result = $this->customPage->getById(2);

        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertNotNull($result->getUpdated());
        $this->assertSame('2026-01-13 09:30:00', $result->getUpdated()?->format('Y-m-d H:i:s'));
    }

    private function newsRow(string $type, ?string $link = null): stdClass
    {
        $row = new stdClass();
        $row->id = 1;
        $row->lang = 'en';
        $row->page_title = 'Title';
        $row->slug = 'title';
        $row->content = 'Body';
        $row->author_name = 'Author';
        $row->author_email = 'author@example.org';
        $row->active = 'y';
        $row->created = '2026-01-12 12:00:00';
        $row->page_type = $type;
        $row->published = '2026-02-01 08:00:00';
        $row->expires = null;
        $row->link = $link;
        $row->link_title = null;
        $row->link_target = null;
        $row->allow_comments = 1;

        return $row;
    }

    private function changedPage(PageType $type): CustomPageEntity
    {
        return new CustomPageEntity()
            ->setId(1)
            ->setLanguage('en')
            ->setPageTitle('Title')
            ->setSlug('title')
            ->setContent('Body')
            ->setAuthorName('Author')
            ->setAuthorEmail('author@example.org')
            ->setActive(true)
            ->setCreated(new DateTime())
            ->setPageType($type);
    }

    public function testUpdateChangesTheTypeWhenItDiffers(): void
    {
        $this->mockRepository->method('getById')->willReturn($this->newsRow('page'));
        $this->mockRepository->method('update')->willReturn(true);
        $this->mockRepository->expects($this->once())->method('changeType')->with(1, PageType::News)->willReturn(true);

        $this->assertTrue($this->customPage->update($this->changedPage(PageType::News)));
    }

    public function testUpdateFailsAndAnnouncesNothingWhenTheTypeChangeFails(): void
    {
        $events = new \phpMyFAQ\Event\EventRecorder();
        $events->attachTo($this->configuration);
        $this->mockRepository->method('getById')->willReturn($this->newsRow('page'));
        $this->mockRepository->method('update')->willReturn(true);
        $this->mockRepository->expects($this->once())->method('changeType')->willReturn(false);

        $this->assertFalse($this->customPage->update($this->changedPage(PageType::News)));
        $this->assertSame([], $events->all());
    }

    public function testUpdateKeepsTheTypeWhenItIsTheSame(): void
    {
        $this->mockRepository->method('getById')->willReturn($this->newsRow('news'));
        $this->mockRepository->method('update')->willReturn(true);
        $this->mockRepository->expects($this->never())->method('changeType');

        $this->assertTrue($this->customPage->update($this->changedPage(PageType::News)));
    }

    public function testAnUnsafeStoredLinkReadsAsNoLink(): void
    {
        $this->mockRepository->method('getById')->willReturn($this->newsRow('news', 'javascript:alert(1)'));

        $page = $this->customPage->getById(1);
        $this->assertInstanceOf(CustomPageEntity::class, $page);

        $this->assertNull($page->getExternalLink());
        $this->assertSame(PageType::News, $page->getPageType());
        $this->assertTrue($page->allowsComments());
    }

    public function testGetVisibleNewsMapsTheRows(): void
    {
        $this->mockRepository
            ->expects($this->once())
            ->method('getVisibleNews')
            ->with('en', $this->anything(), 5, 10)
            ->willReturn([$this->newsRow('news')]);

        $news = $this->customPage->getVisibleNews(5, 10);

        $this->assertCount(1, $news);
        $this->assertSame(PageType::News, $news[0]->getPageType());
    }

    public function testCountVisibleNewsAsksTheRepository(): void
    {
        $this->mockRepository->expects($this->once())->method('countVisibleNews')->willReturn(4);

        $this->assertSame(4, $this->customPage->countVisibleNews());
    }

    public function testGetByLegacyNewsIdMapsTheRow(): void
    {
        $this->mockRepository
            ->expects($this->once())
            ->method('getByLegacyNewsId')
            ->with(7, 'en')
            ->willReturn($this->newsRow('news'));

        $this->assertSame('title', $this->customPage->getByLegacyNewsId(7, 'en')->getSlug());
    }

    public function testTheTypeFilterIsPassedToTheRepository(): void
    {
        $this->mockRepository
            ->expects($this->once())
            ->method('countAll')
            ->with('en', false, null, PageType::News)
            ->willReturn(2);

        $this->assertSame(2, $this->customPage->countPages(false, PageType::News));
    }

    public function testRowsToArrayCarryTheNewsFields(): void
    {
        $this->mockRepository->method('getAll')->willReturn([$this->newsRow('news', 'https://example.org')]);

        $row = $this->customPage->getAllPages()[0];

        $this->assertSame('news', $row['page_type']);
        $this->assertSame('https://example.org', $row['link']);
        $this->assertTrue($row['allow_comments']);
    }

    public function testTheTitlesOfNewsComeFromTheRepositoryInTheCurrentLanguage(): void
    {
        $this->mockRepository
            ->expects($this->once())
            ->method('getNewsTitles')
            ->with('en')
            ->willReturn([4 => 'Release notes']);

        $this->assertSame([4 => 'Release notes'], $this->customPage->getTitlesOfNews());
    }
}
