<?php

declare(strict_types=1);

namespace phpMyFAQ\CustomPage\Test;

use DateTime;
use phpMyFAQ\Configuration;
use phpMyFAQ\CustomPage\CustomPageRepository;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\CustomPage\ExternalLink;
use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\Enums\PageType;
use phpMyFAQ\Strings;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class CustomPageRepositoryTest extends TestCase
{
    private Configuration $configuration;
    private CustomPageRepository $repository;
    private string $databaseFile;

    protected function setUp(): void
    {
        Strings::init();
        $this->databaseFile = tempnam(sys_get_temp_dir(), 'phpmyfaq-custom-page-test-');
        copy(PMF_TEST_DIR . '/test.db', $this->databaseFile);
        $db = new Sqlite3();
        $db->connect($this->databaseFile, '', '');
        $this->configuration = new Configuration($db);
        $this->repository = new CustomPageRepository($this->configuration);
        $this->configuration->getDb()->query('DELETE FROM faqcustompages');
    }

    protected function tearDown(): void
    {
        if (isset($this->databaseFile) && file_exists($this->databaseFile)) {
            @unlink($this->databaseFile);
        }
    }

    private function page(string $slug, string $language = 'en'): CustomPageEntity
    {
        return (new CustomPageEntity())
            ->setLanguage($language)
            ->setPageTitle('Title ' . $slug)
            ->setSlug($slug)
            ->setContent('<p>' . $slug . '</p>')
            ->setAuthorName('Author')
            ->setAuthorEmail('author@example.com')
            ->setActive(true)
            ->setCreated(new DateTime('2026-01-01 10:00:00'));
    }

    public function testANewsPageKeepsItsFields(): void
    {
        $page = $this->page('launch')
            ->setPageType(PageType::News)
            ->setPublished(new DateTime('2026-02-03 04:05:06'))
            ->setExpires(new DateTime('2027-01-01 00:00:00'))
            ->setExternalLink(ExternalLink::fromStrings('https://example.org', 'More', 'blank'))
            ->setAllowComments(true);

        $id = $this->repository->insert($page);
        $row = $this->repository->getById($id, 'en');

        $this->assertSame('news', $row->page_type);
        $this->assertSame('2026-02-03 04:05:06', $row->published);
        $this->assertSame('2027-01-01 00:00:00', $row->expires);
        $this->assertSame('https://example.org', $row->link);
        $this->assertSame('More', $row->link_title);
        $this->assertSame('blank', $row->link_target);
        $this->assertSame(1, (int) $row->allow_comments);
    }

    public function testAPlainPageHasTheDefaults(): void
    {
        $row = $this->repository->getById($this->repository->insert($this->page('imprint')), 'en');

        $this->assertSame('page', $row->page_type);
        $this->assertNull($row->published);
        $this->assertNull($row->expires);
        $this->assertNull($row->link);
        $this->assertSame(0, (int) $row->allow_comments);
    }

    public function testUpdateWritesTheNewsFieldsButNotTheType(): void
    {
        $page = $this->page('upd')->setPageType(PageType::News);
        $id = $this->repository->insert($page);
        $page
            ->setPageType(PageType::Page)
            ->setExpires(new DateTime('2030-01-01 00:00:00'))
            ->setAllowComments(true)
            ->setExternalLink(ExternalLink::fromStrings('https://example.org', 'T', 'self'));

        $this->assertTrue($this->repository->update($page));
        $row = $this->repository->getById($id, 'en');

        $this->assertSame('news', $row->page_type);
        $this->assertSame('2030-01-01 00:00:00', $row->expires);
        $this->assertSame('self', $row->link_target);
        $this->assertSame(1, (int) $row->allow_comments);
    }

    public function testVisibleNewsLeavesOutInactiveExpiredAndPlainPages(): void
    {
        $now = '2026-06-01 12:00:00';
        $this->repository->insert($this->page('plain'));
        $this->repository->insert($this->page('inactive')->setPageType(PageType::News)->setActive(false));
        $this->repository->insert(
            $this->page('expired')->setPageType(PageType::News)->setExpires(new DateTime('2026-06-01 12:00:00')),
        );
        $this->repository->insert(
            $this->page('expires-later')->setPageType(PageType::News)->setExpires(new DateTime('2026-06-01 12:00:01')),
        );
        $this->repository->insert($this->page('never-expires')->setPageType(PageType::News));
        $this->repository->insert($this->page('german', 'de')->setPageType(PageType::News));

        $slugs = array_map(
            static fn(\stdClass $row): string => $row->slug,
            iterator_to_array($this->repository->getVisibleNews('en', $now, 10, 0), false),
        );
        sort($slugs);

        $this->assertSame(['expires-later', 'never-expires'], $slugs);
        $this->assertSame(2, $this->repository->countVisibleNews('en', $now));
    }

    public function testVisibleNewsIsOrderedByPublicationDateNewestFirstAndPaged(): void
    {
        foreach (['2026-01-01', '2026-03-01', '2026-02-01'] as $index => $day) {
            $this->repository->insert(
                $this->page('n' . $index)->setPageType(PageType::News)->setPublished(new DateTime($day)),
            );
        }

        $slugs = static fn(iterable $rows): array => array_map(
            static fn(\stdClass $row): string => $row->slug,
            iterator_to_array($rows, false),
        );

        $this->assertSame(['n1', 'n2'], $slugs($this->repository->getVisibleNews('en', '2026-06-01 00:00:00', 2, 0)));
        $this->assertSame(['n0'], $slugs($this->repository->getVisibleNews('en', '2026-06-01 00:00:00', 2, 2)));
        $this->assertSame([], $slugs($this->repository->getVisibleNews('en', '2026-06-01 00:00:00', 0, 0)));
    }

    public function testActiveOnlyHidesAnExpiredPageEverywhere(): void
    {
        $this->repository->insert($this->page('old')->setExpires(new DateTime('2026-01-01 00:00:00')));
        $this->repository->insert($this->page('current'));

        $this->assertSame(1, $this->repository->countAll('en', true, '2026-06-01 00:00:00'));
        $this->assertSame(2, $this->repository->countAll('en', false));
        $this->assertCount(1, iterator_to_array($this->repository->getAll('en', true, '2026-06-01 00:00:00'), false));
    }

    public function testTheTypeFilterNarrowsTheList(): void
    {
        $this->repository->insert($this->page('plain'));
        $this->repository->insert($this->page('news')->setPageType(PageType::News));

        $this->assertSame(1, $this->repository->countAll('en', false, null, PageType::News));
        $rows = iterator_to_array(
            $this->repository->getAllPaginated('en', false, 10, 0, 'created', 'DESC', null, PageType::Page),
            false,
        );
        $this->assertSame(['plain'], array_column($rows, 'slug'));
    }

    public function testTheTypeFilterAlsoNarrowsTheListOfAllLanguages(): void
    {
        $this->repository->insert($this->page('plain'));
        $this->repository->insert($this->page('news')->setPageType(PageType::News));

        $this->assertSame(1, $this->repository->countAllLanguages(false, null, PageType::News));
        $rows = iterator_to_array(
            $this->repository->getAllLanguagesPaginated(false, 10, 0, 'published', 'DESC', null, PageType::News),
            false,
        );
        $this->assertSame(['news'], array_column($rows, 'slug'));
    }

    public function testATranslationSharesTheTypeAndChangingItChangesEveryLanguage(): void
    {
        $id = $this->repository->insert($this->page('news-en')->setPageType(PageType::News));
        // The translation is handed in as a plain page on purpose
        $this->repository->insertTranslation($this->page('news-de', 'de'), $id);

        $this->assertSame('news', $this->repository->getById($id, 'de')->page_type);
        $this->assertSame(1, $this->repository->countVisibleNews('de', '2026-06-01 00:00:00'));

        $this->assertTrue($this->repository->changeType($id, PageType::Page));
        $this->assertSame('page', $this->repository->getById($id, 'en')->page_type);
        $this->assertSame('page', $this->repository->getById($id, 'de')->page_type);
    }

    public function testAPageIsFoundByItsLegacyNewsId(): void
    {
        $id = $this->repository->insert($this->page('legacy')->setPageType(PageType::News));
        $this->configuration->getDb()->query(sprintf('UPDATE faqcustompages SET legacy_news_id = 7 WHERE id = %d', $id));

        $this->assertSame('legacy', $this->repository->getByLegacyNewsId(7, 'en')->slug);
        $this->assertNull($this->repository->getByLegacyNewsId(7, 'de'));
        $this->assertNull($this->repository->getByLegacyNewsId(8, 'en'));
    }

    public function testInsertAndFetchById(): void
    {
        $page = new CustomPageEntity();
        $page
            ->setLanguage('en')
            ->setPageTitle('Unit Test Page')
            ->setSlug('unit-test-page')
            ->setContent('<p>Unit test content</p>')
            ->setAuthorName('Test Author')
            ->setAuthorEmail('test@example.com')
            ->setActive(true)
            ->setCreated(new DateTime());

        $pageId = $this->repository->insert($page);
        $this->assertGreaterThan(0, $pageId);
        $this->assertEquals($pageId, $page->getId());

        $fetched = $this->repository->getById($pageId, 'en');
        $this->assertNotNull($fetched);
        $this->assertEquals('Unit Test Page', $fetched->page_title);
        $this->assertEquals('unit-test-page', $fetched->slug);
        $this->assertEquals('<p>Unit test content</p>', $fetched->content);
    }

    public function testFetchBySlug(): void
    {
        $page = new CustomPageEntity();
        $page
            ->setLanguage('en')
            ->setPageTitle('Test Slug Page')
            ->setSlug('test-slug-page')
            ->setContent('<p>Content for slug test</p>')
            ->setAuthorName('Slug Tester')
            ->setAuthorEmail('slug@example.com')
            ->setActive(true)
            ->setCreated(new DateTime());

        $this->repository->insert($page);

        $fetched = $this->repository->getBySlug('test-slug-page', 'en');
        $this->assertNotNull($fetched);
        $this->assertEquals('Test Slug Page', $fetched->page_title);
    }

    public function testUpdate(): void
    {
        $page = new CustomPageEntity();
        $page
            ->setLanguage('en')
            ->setPageTitle('Original Title')
            ->setSlug('original-slug')
            ->setContent('<p>Original content</p>')
            ->setAuthorName('Original Author')
            ->setAuthorEmail('original@example.com')
            ->setActive(false)
            ->setCreated(new DateTime());

        $pageId = $this->repository->insert($page);

        $page
            ->setId($pageId)
            ->setPageTitle('Updated Title')
            ->setContent('<p>Updated content</p>')
            ->setActive(true)
            ->setUpdated(new DateTime());

        $this->assertTrue($this->repository->update($page));

        $fetched = $this->repository->getById($pageId, 'en');
        $this->assertEquals('Updated Title', $fetched->page_title);
        $this->assertEquals('<p>Updated content</p>', $fetched->content);
        $this->assertEquals('y', $fetched->active);
        $this->assertNotNull($fetched->updated);
    }

    public function testActivate(): void
    {
        $page = new CustomPageEntity();
        $page
            ->setLanguage('en')
            ->setPageTitle('Activation Test')
            ->setSlug('activation-test')
            ->setContent('<p>Test content</p>')
            ->setAuthorName('Test')
            ->setAuthorEmail('test@example.com')
            ->setActive(false)
            ->setCreated(new DateTime());

        $pageId = $this->repository->insert($page);

        $this->assertTrue($this->repository->activate($pageId, true));
        $fetched = $this->repository->getById($pageId, 'en');
        $this->assertEquals('y', $fetched->active);

        $this->assertTrue($this->repository->activate($pageId, false));
        $fetched = $this->repository->getById($pageId, 'en');
        $this->assertEquals('n', $fetched->active);
    }

    public function testDelete(): void
    {
        $page = new CustomPageEntity();
        $page
            ->setLanguage('en')
            ->setPageTitle('Delete Test')
            ->setSlug('delete-test')
            ->setContent('<p>Will be deleted</p>')
            ->setAuthorName('Test')
            ->setAuthorEmail('test@example.com')
            ->setActive(true)
            ->setCreated(new DateTime());

        $pageId = $this->repository->insert($page);
        $this->assertNotNull($this->repository->getById($pageId, 'en'));

        $this->assertTrue($this->repository->delete($pageId, 'en'));
        $this->assertNull($this->repository->getById($pageId, 'en'));
    }

    public function testGetAll(): void
    {
        // Insert test pages
        for ($i = 1; $i <= 3; $i++) {
            $page = new CustomPageEntity();
            $page
                ->setLanguage('en')
                ->setPageTitle("Page $i")
                ->setSlug("page-$i")
                ->setContent("<p>Content $i</p>")
                ->setAuthorName('Test')
                ->setAuthorEmail('test@example.com')
                ->setActive(($i % 2) === 1)
                ->setCreated(new DateTime());

            $this->repository->insert($page);
        }

        $allPages = iterator_to_array($this->repository->getAll('en', false));
        $this->assertGreaterThanOrEqual(3, count($allPages));

        $activePages = iterator_to_array($this->repository->getAll('en', true));
        foreach ($activePages as $page) {
            $this->assertEquals('y', $page->active);
        }
    }

    public function testGetAllPaginated(): void
    {
        $pages = iterator_to_array($this->repository->getAllPaginated('en', false, 2, 0, 'page_title', 'ASC'));

        $this->assertLessThanOrEqual(2, count($pages));
    }

    public function testGetAllPaginatedYieldsOnlyTheRequestedSlice(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $page = new CustomPageEntity();
            $page
                ->setLanguage('en')
                ->setPageTitle("Page $i")
                ->setSlug("page-$i")
                ->setContent("<p>Content $i</p>")
                ->setAuthorName('Test')
                ->setAuthorEmail('test@example.com')
                ->setActive(true)
                ->setCreated(new DateTime());

            $this->repository->insert($page);
        }

        $pages = iterator_to_array($this->repository->getAllPaginated('en', false, 2, 0, 'page_title', 'ASC'));

        $this->assertCount(2, $pages);
        $this->assertSame('Page 1', $pages[0]->page_title);
        $this->assertSame('Page 2', $pages[1]->page_title);
    }

    public function testCountAll(): void
    {
        $count = $this->repository->countAll('en', false);
        $this->assertGreaterThanOrEqual(0, $count);

        $activeCount = $this->repository->countAll('en', true);
        $this->assertGreaterThanOrEqual(0, $activeCount);
        $this->assertLessThanOrEqual($count, $activeCount);
    }

    public function testSlugExists(): void
    {
        $slug = 'unique-slug-test-' . bin2hex(random_bytes(4));
        $page = new CustomPageEntity();
        $page
            ->setLanguage('en')
            ->setPageTitle('Slug Exists Test')
            ->setSlug($slug)
            ->setContent('<p>Test content</p>')
            ->setAuthorName('Test')
            ->setAuthorEmail('test@example.com')
            ->setActive(true)
            ->setCreated(new DateTime());

        $pageId = $this->repository->insert($page);

        $this->assertTrue($this->repository->slugExists($slug, 'en'));
        $this->assertFalse($this->repository->slugExists('non-existent-slug', 'en'));

        // Test with excludeId
        $this->assertFalse($this->repository->slugExists($slug, 'en', $pageId));
    }

    public function testMultiLanguageSupport(): void
    {
        // Test that same slug can exist in different languages
        $pageEn = new CustomPageEntity();
        $pageEn
            ->setLanguage('en')
            ->setPageTitle('English Page')
            ->setSlug('multilang-page')
            ->setContent('<p>English content</p>')
            ->setAuthorName('Test')
            ->setAuthorEmail('test@example.com')
            ->setActive(true)
            ->setCreated(new DateTime());

        $pageIdEn = $this->repository->insert($pageEn);
        $this->assertGreaterThan(0, $pageIdEn);

        $pageDe = new CustomPageEntity();
        $pageDe
            ->setLanguage('de')
            ->setPageTitle('German Page')
            ->setSlug('multilang-page')
            ->setContent('<p>German content</p>')
            ->setAuthorName('Test')
            ->setAuthorEmail('test@example.com')
            ->setActive(true)
            ->setCreated(new DateTime()); // Same slug, different language

        $pageIdDe = $this->repository->insert($pageDe);
        $this->assertGreaterThan(0, $pageIdDe);

        // Fetch both language versions
        $fetchedEn = $this->repository->getBySlug('multilang-page', 'en');
        $fetchedDe = $this->repository->getBySlug('multilang-page', 'de');

        $this->assertNotNull($fetchedEn);
        $this->assertNotNull($fetchedDe);
        $this->assertEquals('English Page', $fetchedEn->page_title);
        $this->assertEquals('German Page', $fetchedDe->page_title);

        // Test slug uniqueness per language
        $this->assertTrue($this->repository->slugExists('multilang-page', 'en'));
        $this->assertTrue($this->repository->slugExists('multilang-page', 'de'));

        // Same slug should not exist in French
        $this->assertFalse($this->repository->slugExists('multilang-page', 'fr'));
    }

    public function testSortFieldWhitelist(): void
    {
        // Valid sort fields should work
        $pages = iterator_to_array($this->repository->getAllPaginated('en', false, 10, 0, 'page_title', 'ASC'));
        $this->assertIsArray($pages);

        // Invalid sort field should default to 'created'
        $pages = iterator_to_array($this->repository->getAllPaginated('en', false, 10, 0, 'invalid_field', 'ASC'));
        $this->assertIsArray($pages);
    }

    public function testSortOrderValidation(): void
    {
        // Valid sort orders
        $pagesAsc = iterator_to_array($this->repository->getAllPaginated('en', false, 10, 0, 'page_title', 'ASC'));
        $this->assertIsArray($pagesAsc);

        $pagesDesc = iterator_to_array($this->repository->getAllPaginated('en', false, 10, 0, 'page_title', 'DESC'));
        $this->assertIsArray($pagesDesc);

        // Invalid sort order should default to 'DESC'
        $pages = iterator_to_array($this->repository->getAllPaginated('en', false, 10, 0, 'page_title', 'INVALID'));
        $this->assertIsArray($pages);
    }

    public function testGetAllLanguagesPaginated(): void
    {
        $this->createPage(title: 'Zulu Page', slug: 'zulu-page', language: 'en', active: true);
        $this->createPage(title: 'Alpha Seite', slug: 'alpha-seite', language: 'de', active: true);
        $this->createPage(title: 'Inactive French Page', slug: 'inactive-french-page', language: 'fr', active: false);

        $pages = iterator_to_array($this->repository->getAllLanguagesPaginated(false, 2, 0, 'lang', 'ASC'));
        $this->assertCount(2, $pages);
        $this->assertSame('de', $pages[0]->lang);
        $this->assertSame('en', $pages[1]->lang);

        $offsetPages = iterator_to_array($this->repository->getAllLanguagesPaginated(false, 2, 2, 'lang', 'ASC'));
        $this->assertNotEmpty($offsetPages);
        $this->assertSame('fr', $offsetPages[0]->lang);

        $activePages = iterator_to_array($this->repository->getAllLanguagesPaginated(
            true,
            10,
            0,
            'invalid',
            'invalid',
        ));
        $this->assertNotEmpty($activePages);
        foreach ($activePages as $page) {
            $this->assertSame('y', $page->active);
        }
    }

    public function testInsertAndFetchWithSeoFields(): void
    {
        $page = new CustomPageEntity();
        $page
            ->setLanguage('en')
            ->setPageTitle('SEO Test Page')
            ->setSlug('seo-test-page')
            ->setContent('<p>Content with SEO</p>')
            ->setAuthorName('SEO Author')
            ->setAuthorEmail('seo@example.com')
            ->setActive(true)
            ->setSeoTitle('Custom SEO Title')
            ->setSeoDescription('Custom SEO Description for testing')
            ->setSeoRobots('noindex,follow')
            ->setCreated(new DateTime());

        $pageId = $this->repository->insert($page);
        $this->assertGreaterThan(0, $pageId);

        $fetched = $this->repository->getById($pageId, 'en');
        $this->assertNotNull($fetched);
        $this->assertEquals('Custom SEO Title', $fetched->seo_title);
        $this->assertEquals('Custom SEO Description for testing', $fetched->seo_description);
        $this->assertEquals('noindex,follow', $fetched->seo_robots);
    }

    public function testUpdateWithSeoFields(): void
    {
        $page = new CustomPageEntity();
        $page
            ->setLanguage('en')
            ->setPageTitle('Update SEO Test')
            ->setSlug('update-seo-test')
            ->setContent('<p>Content</p>')
            ->setAuthorName('Author')
            ->setAuthorEmail('author@example.com')
            ->setActive(true)
            ->setCreated(new DateTime());

        $pageId = $this->repository->insert($page);

        $page
            ->setId($pageId)
            ->setSeoTitle('Updated SEO Title')
            ->setSeoDescription('Updated SEO Description')
            ->setSeoRobots('index,nofollow')
            ->setUpdated(new DateTime());

        $this->assertTrue($this->repository->update($page));

        $fetched = $this->repository->getById($pageId, 'en');
        $this->assertEquals('Updated SEO Title', $fetched->seo_title);
        $this->assertEquals('Updated SEO Description', $fetched->seo_description);
        $this->assertEquals('index,nofollow', $fetched->seo_robots);
    }

    public function testCountAllLanguages(): void
    {
        $beforeTotal = $this->repository->countAllLanguages();
        $beforeActive = $this->repository->countAllLanguages(true);

        $this->createPage(title: 'Count EN', slug: 'count-en', language: 'en', active: true);
        $this->createPage(title: 'Count DE', slug: 'count-de', language: 'de', active: false);

        $this->assertSame($beforeTotal + 2, $this->repository->countAllLanguages());
        $this->assertSame($beforeActive + 1, $this->repository->countAllLanguages(true));
    }

    public function testGetExistingLanguagesReturnsSortedLanguageCodes(): void
    {
        $pageId = $this->createPage(title: 'Base Page', slug: 'base-page', language: 'en', active: true);

        $deTranslation = $this->createEntity(title: 'Deutsche Seite', slug: 'base-page', language: 'de', active: true);
        $frTranslation = $this->createEntity(title: 'Page Francaise', slug: 'base-page', language: 'fr', active: false);

        $this->assertTrue($this->repository->insertTranslation($deTranslation, $pageId));
        $this->assertTrue($this->repository->insertTranslation($frTranslation, $pageId));

        $this->assertSame(['de', 'en', 'fr'], $this->repository->getExistingLanguages($pageId));
    }

    public function testInsertTranslationStoresTranslationWithSharedId(): void
    {
        $pageId = $this->createPage(title: 'Original Page', slug: 'shared-page', language: 'en', active: true);

        $translation = $this->createEntity(
            title: 'Gemeinsame Seite',
            slug: 'shared-page',
            language: 'de',
            active: false,
        );
        $translation->setSeoTitle('SEO DE')->setSeoDescription('SEO Beschreibung')->setSeoRobots('noindex,nofollow');

        $this->assertTrue($this->repository->insertTranslation($translation, $pageId));
        $this->assertSame($pageId, $translation->getId());

        $fetched = $this->repository->getById($pageId, 'de');
        $this->assertNotNull($fetched);
        $this->assertSame('Gemeinsame Seite', $fetched->page_title);
        $this->assertSame('shared-page', $fetched->slug);
        $this->assertSame('n', $fetched->active);
        $this->assertSame('SEO DE', $fetched->seo_title);
        $this->assertSame('SEO Beschreibung', $fetched->seo_description);
        $this->assertSame('noindex,nofollow', $fetched->seo_robots);
    }

    private function createPage(string $title, string $slug, string $language, bool $active): int
    {
        return $this->repository->insert($this->createEntity($title, $slug, $language, $active));
    }

    private function createEntity(string $title, string $slug, string $language, bool $active): CustomPageEntity
    {
        $page = new CustomPageEntity();
        $page
            ->setLanguage($language)
            ->setPageTitle($title)
            ->setSlug($slug)
            ->setContent(sprintf('<p>%s content</p>', $title))
            ->setAuthorName('Test Author')
            ->setAuthorEmail('test@example.com')
            ->setActive($active)
            ->setCreated(new DateTime());

        return $page;
    }

    public function testPagesWithTheSameSortValueArePagedInAStableOrder(): void
    {
        // Both pages have the same creation date; the newer page comes first on every page of the list
        $first = $this->repository->insert($this->page('first'));
        $second = $this->repository->insert($this->page('second'));

        foreach (['DESC', 'ASC'] as $sortOrder) {
            $pageOne = iterator_to_array($this->repository->getAllPaginated('en', false, 1, 0, 'created', $sortOrder), false);
            $pageTwo = iterator_to_array($this->repository->getAllPaginated('en', false, 1, 1, 'created', $sortOrder), false);

            $this->assertSame([$second, $first], [(int) $pageOne[0]->id, (int) $pageTwo[0]->id], $sortOrder);
        }
    }

    public function testAListSortedByIdNamesTheIdOnce(): void
    {
        $queries = [];
        $db = $this->createStub(DatabaseDriver::class);
        $db->method('escape')->willReturnArgument(0);
        $db->method('query')->willReturnCallback(static function (string $query) use (&$queries): bool {
            $queries[] = $query;

            return true;
        });
        $db->method('fetchObject')->willReturn(false);
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($db);

        iterator_to_array(new CustomPageRepository($configuration)->getAllPaginated('en', false, 10, 0, 'id', 'ASC'));

        $this->assertStringEndsWith('ORDER BY id ASC', $queries[0]);
    }

    /**
     * SQL Server knows no LIMIT clause: the page is passed to the driver, which renders it.
     */
    public function testPaginatedQueriesPassThePageToTheDriver(): void
    {
        $calls = [];
        $db = $this->createMock(DatabaseDriver::class);
        $db->method('escape')->willReturnArgument(0);
        $db->method('query')->willReturnCallback(static function (
            string $query,
            int $offset = 0,
            int $rowcount = 0,
        ) use (&$calls): bool {
            $calls[] = [$query, $offset, $rowcount];

            return true;
        });
        $db->method('fetchObject')->willReturn(false);

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($db);
        $repository = new CustomPageRepository($configuration);

        iterator_to_array($repository->getAllPaginated('en', true, 10, 20, 'slug', 'ASC'));
        iterator_to_array($repository->getAllLanguagesPaginated(false, 5, 15, 'id', 'DESC'));
        iterator_to_array($repository->getAllPaginated('en', true, 0, 0, 'slug', 'ASC'));
        iterator_to_array($repository->getAllLanguagesPaginated(false, 0, 0, 'id', 'DESC'));

        $this->assertCount(2, $calls);
        $this->assertStringEndsWith('ORDER BY slug ASC, id DESC', $calls[0][0]);
        $this->assertStringNotContainsString('LIMIT', $calls[0][0]);
        $this->assertSame([20, 10], [$calls[0][1], $calls[0][2]]);
        $this->assertStringEndsWith('ORDER BY id DESC', $calls[1][0]);
        $this->assertStringNotContainsString('LIMIT', $calls[1][0]);
        $this->assertSame([15, 5], [$calls[1][1], $calls[1][2]]);
    }

    public function testTheTitlesOfNewsAreKeyedByPageIdAndLeavePlainPagesOut(): void
    {
        $newsId = $this->repository->insert($this->page('launch')->setPageType(PageType::News));
        $this->repository->insert($this->page('imprint'));
        $this->repository->insertTranslation($this->page('start', 'de')->setPageType(PageType::News), $newsId);

        $this->assertSame([$newsId => 'Title launch'], $this->repository->getNewsTitles('en'));
        $this->assertSame([$newsId => 'Title start'], $this->repository->getNewsTitles('de'));
    }
}
