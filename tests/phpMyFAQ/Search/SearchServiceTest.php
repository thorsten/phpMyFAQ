<?php

declare(strict_types=1);

namespace phpMyFAQ\Search;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Faq;
use phpMyFAQ\Language;
use phpMyFAQ\Search;
use phpMyFAQ\Strings;
use phpMyFAQ\Tags;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;

#[AllowMockObjectsWithoutExpectations]
class SearchServiceTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration|MockObject $configuration;
    private CurrentUser|MockObject $currentUser;
    private array $currentGroups;
    private SearchService $searchService;

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        Strings::init('en');

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        // Create configuration with real database
        $dbHandle = $this->connectToTestDatabaseCopy(new Sqlite3());
        $baseConfiguration = new Configuration($dbHandle);

        $language = new Language($baseConfiguration, $this->createStub(Session::class));
        $baseConfiguration->setLanguage($language);

        // Set configuration values
        $baseConfiguration->set('records.numberOfRecordsPerPage', 10);
        $baseConfiguration->set('search.numberSearchTerms', 7);
        $baseConfiguration->set('search.searchForSolutionId', true);

        // Create an anonymous class that extends Configuration and overrides getDefaultUrl
        $this->configuration = new class($dbHandle) extends Configuration {
            public function getDefaultUrl(): string
            {
                return 'http://example.com/';
            }
        };

        // Copy the configuration from base
        $this->configuration->setLanguage($language);
        $this->configuration->set('records.numberOfRecordsPerPage', 10);
        $this->configuration->set('search.numberSearchTerms', 7);
        $this->configuration->set('search.searchForSolutionId', true);

        // Create mock current user
        $this->currentUser = $this->createMock(CurrentUser::class);
        $this->currentUser->method('getUserId')->willReturn(1);

        $this->currentGroups = [1];
    }

    /**
     * @throws Exception
     */
    public function testConstructor(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);
        $this->assertInstanceOf(SearchService::class, $searchService);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchWithEmptySearchTerm(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $result = $searchService->processSearch(
            inputSearchTerm: '',
            inputTag: '',
            inputCategory: 0,
            allLanguages: false,
            page: 1,
        );

        $this->assertIsArray($result);
        $this->assertArrayHasKey('tagSearch', $result);
        $this->assertArrayHasKey('selectedCategory', $result);
        $this->assertArrayHasKey('categories', $result);
        $this->assertArrayHasKey('numberOfSearchResults', $result);
        $this->assertArrayHasKey('totalPages', $result);
        $this->assertArrayHasKey('currentPage', $result);
        $this->assertArrayHasKey('searchTerm', $result);
        $this->assertArrayHasKey('searchResults', $result);
        $this->assertArrayHasKey('pagination', $result);
        $this->assertFalse($result['tagSearch']);
        $this->assertEquals(1, $result['currentPage']);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchWithCategoryPercentConvertsToZero(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $result = $searchService->processSearch(
            inputSearchTerm: '',
            inputTag: '',
            inputCategory: '%',
            allLanguages: false,
            page: 1,
        );

        $this->assertEquals(0, $result['selectedCategory']);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchPagination(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $result = $searchService->processSearch(
            inputSearchTerm: '',
            inputTag: '',
            inputCategory: 0,
            allLanguages: false,
            page: 2,
        );

        $this->assertEquals(2, $result['currentPage']);
        $this->assertNotEmpty($result['pagination']);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchReturnsAllRequiredKeys(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $result = $searchService->processSearch(
            inputSearchTerm: 'test',
            inputTag: '',
            inputCategory: 0,
            allLanguages: false,
            page: 1,
        );

        $expectedKeys = [
            'tagSearch',
            'selectedCategory',
            'categories',
            'numberOfSearchResults',
            'totalPages',
            'currentPage',
            'searchTerm',
            'searchTags',
            'searchResults',
            'allLanguages',
            'mostPopularSearches',
            'relatedTags',
            'tagList',
            'pagination',
        ];

        foreach ($expectedKeys as $key) {
            $this->assertArrayHasKey($key, $result, "Missing key: $key");
        }
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchWithAllLanguages(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $result = $searchService->processSearch(
            inputSearchTerm: 'test',
            inputTag: '',
            inputCategory: 0,
            allLanguages: true,
            page: 1,
        );

        $this->assertTrue($result['allLanguages']);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testShouldRedirectToSolutionIdReturnsTrueForValidSolutionId(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $result = $searchService->shouldRedirectToSolutionId('1000', 5);
        $this->assertTrue($result);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testShouldRedirectToSolutionIdReturnsFalseForNonNumeric(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $result = $searchService->shouldRedirectToSolutionId('test', 5);
        $this->assertFalse($result);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testShouldRedirectToSolutionIdReturnsFalseForSmallNumber(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $result = $searchService->shouldRedirectToSolutionId('10', 5);
        $this->assertFalse($result);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testShouldRedirectToSolutionIdReturnsFalseForZeroResults(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $result = $searchService->shouldRedirectToSolutionId('1000', 0);
        $this->assertFalse($result);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testShouldRedirectToSolutionIdReturnsFalseWhenDisabled(): void
    {
        // Temporarily disable solution ID redirect
        $this->configuration->set('search.searchForSolutionId', false);

        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $result = $searchService->shouldRedirectToSolutionId('1000', 5);
        $this->assertFalse($result);

        // Restore original value
        $this->configuration->set('search.searchForSolutionId', true);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testGetSolutionIdRedirectUrl(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $result = $searchService->getSolutionIdRedirectUrl('1000');
        $this->assertSame('http://example.com/solution_id_1000.html', $result);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchCalculatesTotalPages(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        // Mock configuration to return 10 records per page
        $result = $searchService->processSearch(
            inputSearchTerm: '',
            inputTag: '',
            inputCategory: 0,
            allLanguages: false,
            page: 1,
        );

        // With no results, total pages should be 0
        $this->assertIsInt($result['totalPages']);
        $this->assertGreaterThanOrEqual(0, $result['totalPages']);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchReturnsEmptyTagsForNonTagSearch(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $result = $searchService->processSearch(
            inputSearchTerm: 'test',
            inputTag: '',
            inputCategory: 0,
            allLanguages: false,
            page: 1,
        );

        $this->assertEquals('', $result['searchTags']);
        $this->assertFalse($result['tagSearch']);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchWithValidCategory(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $result = $searchService->processSearch(
            inputSearchTerm: 'test',
            inputTag: '',
            inputCategory: 5,
            allLanguages: false,
            page: 1,
        );

        $this->assertEquals(5, $result['selectedCategory']);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchReturnsArrays(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $result = $searchService->processSearch(
            inputSearchTerm: '',
            inputTag: '',
            inputCategory: 0,
            allLanguages: false,
            page: 1,
        );

        $this->assertIsArray($result['categories']);
        $this->assertIsArray($result['searchResults']);
        $this->assertIsArray($result['mostPopularSearches']);
        $this->assertIsArray($result['tagList']);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchWithHighPageNumber(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $result = $searchService->processSearch(
            inputSearchTerm: '',
            inputTag: '',
            inputCategory: 0,
            allLanguages: false,
            page: 100,
        );

        $this->assertEquals(100, $result['currentPage']);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchPreservesSearchTerm(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $searchTerm = 'my search query';
        $result = $searchService->processSearch(
            inputSearchTerm: $searchTerm,
            inputTag: '',
            inputCategory: 0,
            allLanguages: false,
            page: 1,
        );

        $this->assertEquals($searchTerm, $result['searchTerm']);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchHandlesStringRecordIdsInTagSearch(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $tags = $this->createMock(Tags::class);
        $tags
            ->expects($this->atLeast(2))
            ->method('getTagNameById')
            ->willReturnMap([
                [13, 'Shared'],
                [7, 'Related'],
            ]);
        $tags->method('getFaqsByIntersectionTags')->willReturn(['1']);
        $tags->expects($this->once())->method('getAllTagsById')->with(1)->willReturn([13 => 'Shared', 7 => 'Related']);
        $tags->method('getPopularTags')->willReturn([]);

        $faq = $this->createMock(Faq::class);
        $faq->expects($this->once())->method('getFaqsDataByIds')->with([1], 'fd.id', 'ASC', false)->willReturn([]);

        $reflection = new \ReflectionClass($searchService);
        $tagsProperty = $reflection->getProperty('tags');
        $tagsProperty->setValue($searchService, $tags);

        $faqProperty = $reflection->getProperty('faq');
        $faqProperty->setValue($searchService, $faq);

        $result = $searchService->processSearch(
            inputSearchTerm: '',
            inputTag: '13',
            inputCategory: 0,
            allLanguages: false,
            page: 1,
        );

        $this->assertTrue($result['tagSearch']);
        $this->assertSame(1, $result['numberOfSearchResults']);
        $this->assertStringContainsString('search.html?tagging_id=13,7', $result['relatedTags']);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchFormatsResultsAndDropsFaqsThatNoLongerExist(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $existing = new \stdClass();
        $existing->id = 1;
        $existing->lang = 'en';
        $deleted = new \stdClass();
        $deleted->id = 2;
        $deleted->lang = 'en';

        $faqSearch = $this->createMock(Search::class);
        $faqSearch->method('search')->willReturn([$existing, $deleted]);

        $database = $this->configuration->getDb();
        $faq = $this->createMock(Faq::class);
        $faq->method('getFaqResult')->willReturnCallback(static fn(int $faqId): mixed => $database->query(
            $faqId === 1 ? 'SELECT 1' : 'SELECT 1 WHERE 0',
        ));

        $searchResultSet = $this->createMock(SearchResultSet::class);
        $searchResultSet
            ->expects($this->once())
            ->method('reviewResultSet')
            ->with($this->callback(static function (array $results): bool {
                self::assertSame([0], array_keys($results));
                return true;
            }));
        $searchResultSet->method('getNumberOfResults')->willReturn(1);

        $reflection = new \ReflectionClass($searchService);
        $reflection->getProperty('faqSearch')->setValue($searchService, $faqSearch);
        $reflection->getProperty('faq')->setValue($searchService, $faq);
        $reflection->getProperty('searchResultSet')->setValue($searchService, $searchResultSet);

        $result = $searchService->processSearch(
            inputSearchTerm: 'phpmyfaq',
            inputTag: '',
            inputCategory: 0,
            allLanguages: false,
            page: 1,
        );

        $this->assertSame(1, $result['numberOfSearchResults']);
        $this->assertIsArray($result['searchResults']);
    }

    /**
     * A custom page hit carries a page ID. It must neither be looked up as a FAQ nor be
     * dropped because no FAQ with that ID exists.
     *
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchKeepsCustomPageHitsWithoutLookingThemUpAsFaqs(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $page = new \stdClass();
        $page->id = 2;
        $page->lang = 'en';
        $page->content_type = 'page';

        $faqSearch = $this->createMock(Search::class);
        $faqSearch->method('search')->willReturn([$page]);

        $faq = $this->createMock(Faq::class);
        $faq->expects($this->never())->method('getFaqResult');

        $searchResultSet = $this->createMock(SearchResultSet::class);
        $searchResultSet
            ->expects($this->once())
            ->method('reviewResultSet')
            ->with($this->callback(static function (array $results) use ($page): bool {
                self::assertSame([$page], $results);
                return true;
            }));
        $searchResultSet->method('getNumberOfResults')->willReturn(1);

        $reflection = new \ReflectionClass($searchService);
        $reflection->getProperty('faqSearch')->setValue($searchService, $faqSearch);
        $reflection->getProperty('faq')->setValue($searchService, $faq);
        $reflection->getProperty('searchResultSet')->setValue($searchService, $searchResultSet);

        $result = $searchService->processSearch(
            inputSearchTerm: 'phpmyfaq',
            inputTag: '',
            inputCategory: 0,
            allLanguages: false,
            page: 1,
        );

        $this->assertSame(1, $result['numberOfSearchResults']);
    }

    public function testProcessSearchFallsBackToTheRawResultsWhenFormattingThemFails(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $rawResult = new \stdClass();
        $rawResult->id = 1;
        $rawResult->lang = 'en';

        $faqSearch = $this->createMock(Search::class);
        $faqSearch->method('search')->willReturn([$rawResult]);

        $database = $this->configuration->getDb();
        $faq = $this->createMock(Faq::class);
        $faq->method('getFaqResult')->willReturnCallback(static fn(): mixed => $database->query('SELECT 1'));

        // The SearchHelper reads the result set while formatting; a failure there must not
        // break the search page but fall back to the unformatted results.
        $searchResultSet = $this->createMock(SearchResultSet::class);
        $searchResultSet->method('getNumberOfResults')->willReturn(1);
        $searchResultSet->method('getResultSet')->willThrowException(new \Exception('result set unavailable'));

        $reflection = new \ReflectionClass($searchService);
        $reflection->getProperty('faqSearch')->setValue($searchService, $faqSearch);
        $reflection->getProperty('faq')->setValue($searchService, $faq);
        $reflection->getProperty('searchResultSet')->setValue($searchService, $searchResultSet);

        $result = $searchService->processSearch(
            inputSearchTerm: 'phpmyfaq',
            inputTag: '',
            inputCategory: 0,
            allLanguages: false,
            page: 1,
        );

        $this->assertSame(1, $result['numberOfSearchResults']);
        $this->assertSame([$rawResult], $result['searchResults']);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchLogsResultCountAndCategory(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $faqSearch = $this->createMock(Search::class);
        $faqSearch->method('search')->willReturn([]);
        $faqSearch->expects($this->once())->method('logSearchTerm')->with('nothing', 0, 0);

        $searchResultSet = $this->createMock(SearchResultSet::class);
        $searchResultSet->method('getNumberOfResults')->willReturn(0);

        $reflection = new \ReflectionClass($searchService);
        $reflection->getProperty('faqSearch')->setValue($searchService, $faqSearch);
        $reflection->getProperty('searchResultSet')->setValue($searchService, $searchResultSet);

        $searchService->processSearch(
            inputSearchTerm: 'nothing',
            inputTag: '',
            inputCategory: 0,
            allLanguages: false,
            page: 1,
        );
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchLogsAnUnknownResultCountWhenTheSearchFailed(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $faqSearch = $this->createMock(Search::class);
        $faqSearch->method('search')->willThrowException(new \Exception('search backend unavailable'));
        $faqSearch->expects($this->once())->method('logSearchTerm')->with('phpmyfaq', null, 0);

        new \ReflectionProperty(SearchService::class, 'faqSearch')->setValue($searchService, $faqSearch);

        $result = $searchService->processSearch(
            inputSearchTerm: 'phpmyfaq',
            inputTag: '',
            inputCategory: 0,
            allLanguages: false,
            page: 1,
        );

        $this->assertSame(0, $result['numberOfSearchResults']);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchSurvivesFailingSearchAndLogging(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $faqSearch = $this->createMock(Search::class);
        $faqSearch->method('search')->willThrowException(new \Exception('search backend unavailable'));
        $faqSearch->method('logSearchTerm')->willThrowException(new \Exception('logging unavailable'));

        new \ReflectionProperty(SearchService::class, 'faqSearch')->setValue($searchService, $faqSearch);

        $result = $searchService->processSearch(
            inputSearchTerm: 'phpmyfaq',
            inputTag: '',
            inputCategory: 0,
            allLanguages: true,
            page: 1,
        );

        $this->assertSame(0, $result['numberOfSearchResults']);
        $this->assertSame([], $result['searchResults']);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchIgnoresDuplicateAndInvalidTagIdsAndLimitsRelatedTags(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $relatedTags = [];
        $tagNames = [[13, 'Shared']];
        for ($tagId = 100; $tagId < 130; ++$tagId) {
            $relatedTags[$tagId] = 'Related ' . $tagId;
            $tagNames[] = [$tagId, 'Related ' . $tagId];
        }

        $tags = $this->createMock(Tags::class);
        $tags->method('getTagNameById')->willReturnMap($tagNames);
        $tags->expects($this->once())->method('getFaqsByIntersectionTags')->with([13 => 'Shared'])->willReturn([1]);
        $tags
            ->expects($this->once())
            ->method('getAllTagsById')
            ->with(1)
            ->willReturn([13 => 'Shared'] + $relatedTags);
        $tags->method('getPopularTags')->willReturn([]);

        $faq = $this->createMock(Faq::class);
        $faq->method('getFaqsDataByIds')->willReturn([]);

        $reflection = new \ReflectionClass($searchService);
        $reflection->getProperty('tags')->setValue($searchService, $tags);
        $reflection->getProperty('faq')->setValue($searchService, $faq);

        $result = $searchService->processSearch(
            inputSearchTerm: '',
            inputTag: '13,13,not-a-number',
            inputCategory: 0,
            allLanguages: false,
            page: 1,
        );

        $this->assertTrue($result['tagSearch']);
        $this->assertSame(1, $result['numberOfSearchResults']);
        $this->assertSame(22, substr_count($result['relatedTags'], 'tagging_id=13,'));
        $this->assertStringNotContainsString('tagging_id=13,129', $result['relatedTags']);
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    public function testProcessSearchHidesTheNamesOfTagsWithoutReadableFaqs(): void
    {
        $searchService = new SearchService($this->configuration, $this->currentUser, $this->currentGroups);

        $tags = $this->createMock(Tags::class);
        $tags
            ->expects($this->atLeast(1))
            ->method('getTagNameById')
            ->willReturnMap([[13, 'Secret project']]);
        $tags->expects($this->once())->method('getFaqsByIntersectionTags')->willReturn([]);
        $tags->expects($this->never())->method('getAllTagsById');
        $tags->method('getPopularTags')->willReturn([]);

        $faq = $this->createMock(Faq::class);
        $faq->expects($this->never())->method('getFaqsDataByIds');

        $reflection = new \ReflectionClass($searchService);
        $reflection->getProperty('tags')->setValue($searchService, $tags);
        $reflection->getProperty('faq')->setValue($searchService, $faq);

        $result = $searchService->processSearch(
            inputSearchTerm: '',
            inputTag: '13',
            inputCategory: 0,
            allLanguages: false,
            page: 1,
        );

        $this->assertTrue($result['tagSearch']);
        $this->assertSame(0, $result['numberOfSearchResults']);
        $this->assertStringNotContainsString('Secret project', $result['searchTags']);
        $this->assertSame('', $result['relatedTags']);
    }
}
