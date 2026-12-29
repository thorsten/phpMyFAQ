<?php

namespace phpMyFAQ;

use Elastic\Elasticsearch\ClientBuilder as ElasticsearchClientBuilder;
use Exception;
use GuzzleHttp\Psr7\Response;
use OpenSearch\Client as OpenSearchClient;
use phpMyFAQ\Configuration\ElasticsearchConfiguration;
use phpMyFAQ\Configuration\OpenSearchConfiguration;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Faq\EditScope;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Plugin\PluginException;
use phpMyFAQ\Search\Search\Elasticsearch;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use stdClass;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

#[AllowMockObjectsWithoutExpectations]
#[UsesClass(Elasticsearch::class)]
#[UsesClass(ElasticsearchConfiguration::class)]
#[UsesClass(OpenSearchConfiguration::class)]
class SearchTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;
    private Search $search;
    private Sqlite3 $dbHandle;

    /**
     * @throws PluginException|Core\Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();
        Language::$language = 'en';

        $this->dbHandle = $this->connectToTestDatabaseCopy(new Sqlite3());
        $this->setDatabaseType('sqlite3');
        $this->configuration = new Configuration($this->dbHandle);
        $this->configuration->setLanguage(
            new Language($this->configuration, $this->createStub(SessionInterface::class)),
        );
        $this->search = new Search($this->configuration);

        // Clean up any existing search terms to ensure test isolation
        $this->search->deleteAllSearchTerms();
    }

    protected function tearDown(): void
    {
        $this->search->deleteAllSearchTerms();
    }

    /**
     * Helper method to set configuration values for testing using reflection
     */
    private function setConfigValue(string $key, mixed $value): void
    {
        $reflection = new ReflectionClass($this->configuration);
        $property = $reflection->getProperty('config');
        $config = $property->getValue($this->configuration);
        $config[$key] = $value;
        $property->setValue($this->configuration, $config);
    }

    private function invokePrivateMethod(object $object, string $method, mixed ...$arguments): mixed
    {
        $reflectionMethod = new ReflectionMethod($object, $method);

        return $reflectionMethod->invoke($object, ...$arguments);
    }

    private function setDatabaseType(string $databaseType): void
    {
        $reflectionProperty = new ReflectionProperty(Database::class, 'dbType');
        $reflectionProperty->setValue(null, $databaseType);
    }

    public function testSetCategoryId(): void
    {
        $this->search->setCategoryId(1);
        $this->assertSame(1, $this->search->getCategoryId());
    }

    public function testGetCategoryId(): void
    {
        $this->search->setCategoryId(1);
        $this->assertSame(1, $this->search->getCategoryId());
    }

    /**
     * @throws Exception
     */
    public function testSearchWithNumericTermWhenSolutionIdSearchEnabled(): void
    {
        $this->setConfigValue('search.searchForSolutionId', 'true');

        $this->search = $this
            ->getMockBuilder(Search::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['searchDatabase'])
            ->getMock();

        $this->search->expects($this->once())->method('searchDatabase')->with('123', true)->willReturn([]);

        $this->assertEquals([], $this->search->search('123'));
    }

    /**
     * @throws Exception
     * When solution ID search is disabled and no search engines are enabled,
     * numeric searches should fall through to searchDatabase() which will
     * perform a full-text search (not a solution ID search). The database
     * search classes check the configuration internally to determine the
     * search type. The second parameter (true) indicates search across all
     * languages, not the search type.
     */
    public function testSearchWithNumericTermWhenSolutionIdSearchDisabled(): void
    {
        $this->setConfigValue('search.searchForSolutionId', 'false');
        $this->setConfigValue('search.enableElasticsearch', 'false');
        $this->setConfigValue('search.enableOpenSearch', 'false');

        $this->search = $this
            ->getMockBuilder(Search::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['searchDatabase'])
            ->getMock();

        $this->search->expects($this->once())->method('searchDatabase')->with('123', true)->willReturn([]);

        $this->assertEquals([], $this->search->search('123'));
    }

    /**
     * @throws Exception
     */
    public function testSearchWithNumericTermWhenElasticsearchEnabledAndSolutionIdSearchDisabled(): void
    {
        $this->setConfigValue('search.searchForSolutionId', 'false');
        $this->setConfigValue('search.enableElasticsearch', 'true');
        $this->setConfigValue(
            'core.elasticsearch',
            ElasticsearchClientBuilder::create()->setHosts(['http://localhost:9200'])->build(),
        );

        $this->search = $this
            ->getMockBuilder(Search::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['searchElasticsearch'])
            ->getMock();

        $this->search->expects($this->once())->method('searchElasticsearch')->with('123', true)->willReturn([]);

        $this->assertEquals([], $this->search->search('123'));
    }

    /**
     * @throws Exception
     */
    public function testSearchWithNumericTermWhenOpenSearchEnabledAndSolutionIdSearchDisabled(): void
    {
        $this->setConfigValue('search.searchForSolutionId', 'false');
        $this->setConfigValue('search.enableElasticsearch', 'false');
        $this->setConfigValue('search.enableOpenSearch', 'true');
        $this->setConfigValue('core.opensearch', $this->createMock(OpenSearchClient::class));

        $this->search = $this
            ->getMockBuilder(Search::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['searchOpenSearch'])
            ->getMock();

        $this->search->expects($this->once())->method('searchOpenSearch')->with('123', true)->willReturn([]);

        $this->assertEquals([], $this->search->search('123'));
    }

    /**
     * @throws Exception
     */
    public function testSearchFallsBackToDatabaseWhenElasticsearchClientIsMissing(): void
    {
        $this->setConfigValue('search.searchForSolutionId', 'false');
        $this->setConfigValue('search.enableElasticsearch', 'true');
        $this->setConfigValue('search.enableOpenSearch', 'false');

        $search = $this
            ->getMockBuilder(Search::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['searchDatabase', 'searchElasticsearch'])
            ->getMock();

        $search->expects($this->never())->method('searchElasticsearch');
        $search->expects($this->once())->method('searchDatabase')->with('test', true)->willReturn([]);

        $this->assertSame([], $search->search('test'));
    }

    /**
     * @throws Exception
     */
    public function testSearchFallsBackToDatabaseWhenOpenSearchClientIsMissing(): void
    {
        $this->setConfigValue('search.searchForSolutionId', 'false');
        $this->setConfigValue('search.enableElasticsearch', 'false');
        $this->setConfigValue('search.enableOpenSearch', 'true');

        $search = $this
            ->getMockBuilder(Search::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['searchDatabase', 'searchOpenSearch'])
            ->getMock();

        $search->expects($this->never())->method('searchOpenSearch');
        $search->expects($this->once())->method('searchDatabase')->with('test', true)->willReturn([]);

        $this->assertSame([], $search->search('test'));
    }

    /**
     * @throws Exception
     */
    public function testSearchFallsBackToDatabaseWhenElasticsearchCannotBeReached(): void
    {
        $language = $this->createMock(Language::class);
        $language->method('getLanguage')->willReturn('en');

        $logger = $this->createMock(\Monolog\Logger::class);
        $logger
            ->expects($this->exactly(2))
            ->method('error')
            ->with($this->stringStartsWith('Elasticsearch search failed, falling back to database search: '));

        $config = $this->createElasticsearchConfigurationMock($this->createUnreachableHttpClient(), $language);
        $config
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'search.enableElasticsearch' => true,
                default => null,
            });
        $config->method('hasElasticsearch')->willReturn(true);
        $config->method('getLogger')->willReturn($logger);

        $category = $this->createMock(Category::class);
        $category->method('getAllCategoryIds')->willReturn([1]);

        $search = $this
            ->getMockBuilder(Search::class)
            ->setConstructorArgs([$config])
            ->onlyMethods(['searchDatabase'])
            ->getMock();
        $search->setCategory($category);
        $search
            ->expects($this->exactly(2))
            ->method('searchDatabase')
            ->willReturnMap([['down', true, ['from database']], ['down', false, ['completed by database']]]);

        $this->assertSame(['from database'], $search->search('down'));
        $this->assertSame(['completed by database'], $search->autoComplete('down'));
    }

    /**
     * @throws Exception
     */
    public function testSearchFallsBackToDatabaseWhenOpenSearchCannotBeReached(): void
    {
        $language = $this->createMock(Language::class);
        $language->method('getLanguage')->willReturn('en');

        $client = $this
            ->getMockBuilder(OpenSearchClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['search'])
            ->getMock();
        $client
            ->expects($this->exactly(2))
            ->method('search')
            ->willThrowException(new \RuntimeException('Idle timeout reached for "http://localhost:9200/".'));

        $logger = $this->createMock(\Monolog\Logger::class);
        $logger
            ->expects($this->exactly(2))
            ->method('error')
            ->with($this->stringStartsWith('OpenSearch search failed, falling back to database search: '));

        $openSearchConfigFile = tempnam(sys_get_temp_dir(), 'pmf-opensearch-');
        file_put_contents(
            $openSearchConfigFile,
            "<?php\n\$PMF_OS = ['hosts' => ['http://localhost:9200'], 'index' => 'faq-index'];\n",
        );
        $openSearchConfiguration = new OpenSearchConfiguration($openSearchConfigFile);
        unlink($openSearchConfigFile);

        $config = $this->createMock(Configuration::class);
        $config
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'search.enableOpenSearch' => true,
                default => null,
            });
        $config->method('getLanguage')->willReturn($language);
        $config->method('hasOpenSearch')->willReturn(true);
        $config->method('getOpenSearch')->willReturn($client);
        $config->method('getOpenSearchConfig')->willReturn($openSearchConfiguration);
        $config->method('getDb')->willReturn($this->dbHandle);
        $config->method('getLogger')->willReturn($logger);

        $category = $this->createMock(Category::class);
        $category->method('getAllCategoryIds')->willReturn([1]);

        $search = $this
            ->getMockBuilder(Search::class)
            ->setConstructorArgs([$config])
            ->onlyMethods(['searchDatabase'])
            ->getMock();
        $search->setCategory($category);
        $search
            ->expects($this->exactly(2))
            ->method('searchDatabase')
            ->willReturnMap([['down', true, ['from database']], ['down', false, ['completed by database']]]);

        $this->assertSame(['from database'], $search->search('down'));
        $this->assertSame(['completed by database'], $search->autoComplete('down'));
    }

    /**
     * @throws Exception
     */
    public function testAutoCompleteFallsBackToDatabaseWhenElasticsearchClientIsMissing(): void
    {
        $this->setConfigValue('search.enableElasticsearch', 'true');
        $this->setConfigValue('search.enableOpenSearch', 'false');

        $search = $this
            ->getMockBuilder(Search::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['searchDatabase'])
            ->getMock();

        $search->expects($this->once())->method('searchDatabase')->with('foo', false)->willReturn([]);

        $this->assertSame([], $search->autoComplete('foo'));
    }

    /**
     * @throws Exception
     */
    public function testAutoCompleteFallsBackToDatabaseWhenOpenSearchClientIsMissing(): void
    {
        $this->setConfigValue('search.enableElasticsearch', 'false');
        $this->setConfigValue('search.enableOpenSearch', 'true');

        $search = $this
            ->getMockBuilder(Search::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['searchDatabase'])
            ->getMock();

        $search->expects($this->once())->method('searchDatabase')->with('foo', false)->willReturn([]);

        $this->assertSame([], $search->autoComplete('foo'));
    }

    /**
     * @throws Exception
     */
    public function testSearchWithNonNumericTerm(): void
    {
        $this->search = $this
            ->getMockBuilder(Search::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['searchDatabase'])
            ->getMock();

        $this->search->expects($this->once())->method('searchDatabase')->with('test', true)->willReturn([]);

        $this->assertEquals([], $this->search->search('test'));
    }

    /**
     * @throws Exception
     */
    public function testSearchForAdminSearchesAllLanguagesAndInactiveFaqsAsSubstring(): void
    {
        $dbHandle = $this
            ->getMockBuilder(Sqlite3::class)
            ->onlyMethods(['query', 'escape', 'numRows', 'fetchAll'])
            ->getMock();
        $dbHandle->method('escape')->willReturnCallback(static fn(string $value): string => $value);
        $dbHandle
            ->expects($this->once())
            ->method('query')
            ->with($this->callback(static function (string $query): bool {
                return (
                    str_contains($query, "fd.thema LIKE '%reinigung%' ESCAPE '|'")
                    && str_contains($query, "fd.keywords LIKE '%reinigung%' ESCAPE '|'")
                    && !str_contains($query, "fd.lang = '")
                    && !str_contains($query, 'fd.active')
                    && !str_contains($query, 'MATCH')
                );
            }))
            ->willReturn(true);
        $dbHandle->method('numRows')->willReturn(1);
        $row = (object) ['id' => 1, 'lang' => 'de', 'category_id' => 1];
        $dbHandle->method('fetchAll')->willReturn([$row]);

        $search = new Search(new Configuration($dbHandle));

        $this->assertEquals([$row], $search->searchForAdmin('reinigung', $this->editScope()));
    }

    /**
     * @throws Exception
     */
    public function testSearchForAdminReturnsEmptyArrayWithoutHits(): void
    {
        $dbHandle = $this
            ->getMockBuilder(Sqlite3::class)
            ->onlyMethods(['query', 'escape', 'numRows', 'fetchAll'])
            ->getMock();
        $dbHandle->method('escape')->willReturnCallback(static fn(string $value): string => $value);
        $dbHandle->method('query')->willReturn(true);
        $dbHandle->method('numRows')->willReturn(0);
        $dbHandle->expects($this->never())->method('fetchAll');

        $search = new Search(new Configuration($dbHandle));

        $this->assertSame([], $search->searchForAdmin('nothing', $this->editScope()));
    }

    /**
     * FAQ_EDIT can be limited to categories. The admin search matches the answer text of
     * unpublished FAQs, so without the scope a restricted editor could probe which words
     * occur in drafts they may not open.
     *
     * @throws Exception
     */
    public function testSearchForAdminDropsHitsOutsideTheCategoriesOfTheEditScope(): void
    {
        $this->insertDraftForAdminSearch(94001, 'en', [1]);
        $this->insertDraftForAdminSearch(94002, 'en', [2]);
        // One category outside the scope is enough for the edit page to reject the FAQ.
        $this->insertDraftForAdminSearch(94003, 'en', [1, 2]);
        // An FAQ without a category lies outside every category restriction.
        $this->insertDraftForAdminSearch(94004, 'en', []);

        $hits = $this->search->searchForAdmin('salarymarker', $this->editScope(categories: [1]));

        $this->assertSame([94001], $this->idsOf($hits));
    }

    /**
     * @throws Exception
     */
    public function testSearchForAdminDropsHitsOutsideTheLanguagesOfTheEditScope(): void
    {
        $this->insertDraftForAdminSearch(94011, 'en', [1]);
        $this->insertDraftForAdminSearch(94012, 'de', [1]);

        $hits = $this->search->searchForAdmin('salarymarker', $this->editScope(languages: ['en']));

        $this->assertSame([94011], $this->idsOf($hits));
    }

    /**
     * "German only" through one grant and "category 1 only" through another do not add up to
     * "category 2 in English": a draft must lie within a single grant.
     *
     * @throws Exception
     */
    public function testSearchForAdminDoesNotMergeTheRestrictionsOfSeparateGrants(): void
    {
        $this->insertDraftForAdminSearch(94031, 'en', [1]);
        $this->insertDraftForAdminSearch(94032, 'en', [2]);
        $this->insertDraftForAdminSearch(94033, 'de', [2]);
        $this->insertDraftForAdminSearch(94034, 'en', [1, 2]);
        $this->insertDraftForAdminSearch(94035, 'en', []);
        $this->insertDraftForAdminSearch(94036, 'de', []);

        $hits = $this->search->searchForAdmin('salarymarker', $this->editScopeOf(RightScope::ofGrants(
            new RightGrant(languages: ['de']),
            new RightGrant([1]),
        )));

        $this->assertSame([94031, 94033, 94036], $this->idsOf($hits));
    }

    /**
     * @throws Exception
     */
    public function testSearchForAdminFindsEveryFaqForAnUnrestrictedEditor(): void
    {
        $this->insertDraftForAdminSearch(94021, 'en', [1]);
        $this->insertDraftForAdminSearch(94022, 'de', [2]);
        $this->insertDraftForAdminSearch(94023, 'en', []);

        $hits = $this->search->searchForAdmin('salarymarker', $this->editScope());

        $this->assertSame([94021, 94022, 94023], $this->idsOf($hits));
    }

    /**
     * @param array<int>|null    $categories null means every category
     * @param array<string>|null $languages  null means every language
     */
    private function editScope(?array $categories = null, ?array $languages = null): EditScope
    {
        return $this->editScopeOf(
            $categories === null && $languages === null
                ? RightScope::unrestricted()
                : RightScope::ofGrants(new RightGrant($categories, $languages)),
        );
    }

    private function editScopeOf(RightScope $rightScope): EditScope
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission->method('getScopeForRight')->willReturn($rightScope);

        return EditScope::forUser($permission, 5);
    }

    /**
     * Inserts a draft whose search term occurs in the answer only.
     *
     * @param list<int> $categoryIds
     */
    private function insertDraftForAdminSearch(int $id, string $language, array $categoryIds): void
    {
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqdata (id, lang, solution_id, status, sticky, thema, content, author, email, updated)'
            . " VALUES (%d, '%s', %d, 'draft', 0, 'Question %d', 'The salarymarker answer', 'Tester',"
            . " 'tester@example.org', '%s')",
            $id,
            $language,
            1000 + $id,
            $id,
            date('YmdHis'),
        ));

        foreach ($categoryIds as $categoryId) {
            $this->dbHandle->query(sprintf(
                'INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang)'
                . " VALUES (%d, '%s', %d, '%s')",
                $categoryId,
                $language,
                $id,
                $language,
            ));
        }
    }

    /**
     * @param stdClass[] $hits
     * @return list<int> the distinct FAQ ids of the hits, sorted
     */
    private function idsOf(array $hits): array
    {
        $ids = array_values(array_unique(array_map(static fn(stdClass $hit): int => (int) $hit->id, $hits)));
        sort($ids);

        return $ids;
    }

    public function testDeleteSearchTermById(): void
    {
        $this->dbHandle->query("INSERT INTO faqsearches (id, lang, searchterm, searchdate) VALUES (1, 'en', 'foo', ''), (2, 'en', 'bar', '')");

        $result = $this->search->deleteSearchTermById(1);

        $this->assertTrue($result);
        $this->assertSame(1, $this->search->getSearchesCount());
    }

    public function testDeleteAllSearchTermsSuccess(): void
    {
        $this->dbHandle->query("INSERT INTO faqsearches (id, lang, searchterm, searchdate) VALUES (1, 'en', 'foo', ''), (2, 'en', 'bar', '')");

        $this->assertTrue($this->search->deleteAllSearchTerms());
    }

    public function testGetMostPopularSearches(): void
    {
        $this->dbHandle->query(
            "INSERT INTO faqsearches (id, lang, searchterm, searchdate) VALUES (1, 'en', 'foo', '2023-01-01 12:00:00'), (2, 'en', 'bar', '2023-01-01 12:00:00'), (3, 'en', 'foo', '2023-01-01 12:00:00')",
        );

        $actualSearches = $this->search->getMostPopularSearches(2);

        $this->assertSame(2, count($actualSearches));
        $this->assertEquals('foo', $actualSearches[0]['searchterm']);
        $this->assertEquals(2, $actualSearches[0]['number']);
    }

    public function testGetMostPopularSearchesWithLimit(): void
    {
        $this->dbHandle->query(
            "INSERT INTO faqsearches (id, lang, searchterm, searchdate) VALUES (1, 'en', 'foo', '2023-01-01 12:00:00'), (2, 'en', 'bar', '2023-01-01 12:00:00'), (3, 'en', 'baz', '2023-01-01 12:00:00'), (4, 'en', 'foo', '2023-01-01 12:00:00')",
        );

        $actualSearches = $this->search->getMostPopularSearches(1);

        $this->assertSame(1, count($actualSearches));
        $this->assertEquals('foo', $actualSearches[0]['searchterm']);
        $this->assertEquals(2, $actualSearches[0]['number']);
    }

    public function testGetMostPopularSearchesBackwardCompatibility(): void
    {
        $this->dbHandle->query(
            "INSERT INTO faqsearches (id, lang, searchterm, searchdate) VALUES (1, 'en', 'foo', '2023-01-01 12:00:00'), (2, 'en', 'bar', '2023-01-01 12:00:00'), (3, 'en', 'foo', '2023-01-01 12:00:00')",
        );

        // Test existing signature still works (backward compatibility)
        $actualSearches = $this->search->getMostPopularSearches(2, false);

        $this->assertSame(2, count($actualSearches));
        $this->assertEquals('foo', $actualSearches[0]['searchterm']);
        $this->assertEquals(2, $actualSearches[0]['number']);
    }

    public function testGetSearchesCount(): void
    {
        $this->dbHandle->query("INSERT INTO faqsearches (id, lang, searchterm, searchdate) VALUES (1, 'en', 'foo', ''), (2, 'en', 'bar', '')");

        $actualCount = $this->search->getSearchesCount();

        $this->assertSame(2, $actualCount);
    }

    public function testSetAndGetCategory(): void
    {
        $categoryMock = $this->createStub(Category::class);
        $this->search->setCategory($categoryMock);

        $this->assertEquals($categoryMock, $this->search->getCategory());
    }

    /**
     * @throws Exception
     */
    public function testAutoCompleteFallsBackToDatabaseSearch(): void
    {
        $this->setConfigValue('search.enableElasticsearch', false);
        $this->setConfigValue('search.enableOpenSearch', false);

        $search = $this
            ->getMockBuilder(Search::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['searchDatabase'])
            ->getMock();

        $search
            ->expects($this->once())
            ->method('searchDatabase')
            ->with('foo', false)
            ->willReturn([['question' => 'foo']]);

        $this->assertSame([['question' => 'foo']], $search->autoComplete('foo'));
    }

    /**
     * @throws Exception
     */
    public function testLogSearchTermReturnsEarlyForEmptyString(): void
    {
        $this->assertSame(0, $this->search->getSearchesCount());

        $this->search->logSearchTerm('');

        $this->assertSame(0, $this->search->getSearchesCount());
    }

    /**
     * @throws Exception
     */
    public function testLogSearchTermStoresResultCountAndCategory(): void
    {
        $this->search->logSearchTerm('no hits here', 0, 3);

        $row = $this->dbHandle->fetchObject($this->dbHandle->query(
            "SELECT results, category_id FROM faqsearches WHERE searchterm = 'no hits here'",
        ));

        $this->assertSame(0, (int) $row->results);
        $this->assertNotNull($row->results);
        $this->assertSame(3, (int) $row->category_id);
    }

    /**
     * @throws Exception
     */
    public function testLogSearchTermStoresNullForUnknownCountAndUnrestrictedSearch(): void
    {
        $this->search->logSearchTerm('legacy caller');
        $this->search->logSearchTerm('all categories', 5, 0);

        $legacy = $this->dbHandle->fetchObject($this->dbHandle->query(
            "SELECT results, category_id FROM faqsearches WHERE searchterm = 'legacy caller'",
        ));
        $unrestricted = $this->dbHandle->fetchObject($this->dbHandle->query(
            "SELECT results, category_id FROM faqsearches WHERE searchterm = 'all categories'",
        ));

        $this->assertNull($legacy->results);
        $this->assertNull($legacy->category_id);
        $this->assertSame(5, (int) $unrestricted->results);
        $this->assertNull($unrestricted->category_id);
    }

    /**
     * @throws Exception
     */
    public function testAutoCompleteUsesOpenSearchWhenConfigured(): void
    {
        $language = $this->createMock(Language::class);
        $language->method('getLanguage')->willReturn('en');

        $category = $this->createMock(Category::class);
        $category->method('getAllCategoryIds')->willReturn([1, 2, 3]);

        $client = $this
            ->getMockBuilder(OpenSearchClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['search'])
            ->getMock();
        $client
            ->expects($this->once())
            ->method('search')
            ->with($this->callback(static function (array $params): bool {
                self::assertSame('en', $params['body']['query']['bool']['filter']['term']['lang']);
                return true;
            }))
            ->willReturn([
                'hits' => [
                    'total' => ['value' => 1],
                    'hits' => [
                        [
                            '_source' => [
                                'id' => 42,
                                'lang' => 'en',
                                'question' => 'elastic result',
                                'answer' => 'answer',
                                'keywords' => 'phpmyfaq',
                                'category_id' => 1,
                            ],
                            '_score' => 1.0,
                        ],
                    ],
                ],
            ]);

        $config = $this->createMock(Configuration::class);
        $openSearchConfigFile = tempnam(sys_get_temp_dir(), 'pmf-opensearch-');
        file_put_contents(
            $openSearchConfigFile,
            "<?php\n\$PMF_OS = ['hosts' => ['http://localhost:9200'], 'index' => 'faq-index'];\n",
        );
        $config
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'search.enableElasticsearch' => false,
                'search.enableOpenSearch' => true,
                default => null,
            });
        $config->method('getLanguage')->willReturn($language);
        $config->method('hasOpenSearch')->willReturn(true);
        $config->method('getOpenSearch')->willReturn($client);
        $config->method('getOpenSearchConfig')->willReturn(new OpenSearchConfiguration($openSearchConfigFile));
        $config->method('getDb')->willReturn($this->dbHandle);
        $this->insertFaqForEngineHit(42);

        $search = new Search($config);
        $search->setCategory($category);

        $results = $search->autoComplete('elastic');

        $this->assertCount(1, $results);
        $this->assertSame('elastic result', $results[0]->question);

        unlink($openSearchConfigFile);
    }

    /**
     * @throws Exception
     */
    public function testSearchOpenSearchUsesCategoryAndLanguageFilters(): void
    {
        $language = $this->createMock(Language::class);
        $language->method('getLanguage')->willReturn('en');

        $category = $this->createMock(Category::class);
        $category->method('getAllCategoryIds')->willReturn([1, 2, 3]);
        $category->expects($this->once())->method('getChildNodes')->with(2)->willReturn([4, 5]);

        $client = $this
            ->getMockBuilder(OpenSearchClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['search'])
            ->getMock();
        $client
            ->expects($this->once())
            ->method('search')
            ->with($this->callback(static function (array $params): bool {
                self::assertSame([
                    2,
                    4,
                    5,
                ], $params['body']['query']['bool']['should'][0]['bool']['filter']['terms']['category_id']);
                return true;
            }))
            ->willReturn([
                'hits' => [
                    'total' => ['value' => 1],
                    'hits' => [
                        [
                            '_source' => [
                                'id' => 84,
                                'lang' => 'en',
                                'question' => 'open search result',
                                'answer' => 'answer',
                                'keywords' => 'phpmyfaq',
                                'category_id' => 2,
                            ],
                            '_score' => 1.5,
                        ],
                    ],
                ],
            ]);

        $config = $this->createMock(Configuration::class);
        $openSearchConfigFile = tempnam(sys_get_temp_dir(), 'pmf-opensearch-');
        file_put_contents(
            $openSearchConfigFile,
            "<?php\n\$PMF_OS = ['hosts' => ['http://localhost:9200'], 'index' => 'faq-index'];\n",
        );
        $config->method('getLanguage')->willReturn($language);
        $config->method('getOpenSearch')->willReturn($client);
        $config->method('getOpenSearchConfig')->willReturn(new OpenSearchConfiguration($openSearchConfigFile));
        $config->method('getDb')->willReturn($this->dbHandle);
        $this->insertFaqForEngineHit(84);

        $search = new Search($config);
        $search->setCategory($category);
        $search->setCategoryId(2);

        $results = $search->searchOpenSearch('elastic', false);

        $this->assertCount(1, $results);
        $this->assertSame('open search result', $results[0]->question);

        unlink($openSearchConfigFile);
    }

    public function testResolveSearchDatabaseTypeMapsKnownDrivers(): void
    {
        $driverMap = [
            [new \phpMyFAQ\Database\PdoMysql(), 'pdo_mysql'],
            [new \phpMyFAQ\Database\PdoPgsql(), 'pdo_pgsql'],
            [new \phpMyFAQ\Database\PdoSqlite(), 'pdo_sqlite'],
            [new \phpMyFAQ\Database\PdoSqlsrv(), 'pdo_sqlsrv'],
            [new \phpMyFAQ\Database\Sqlite3(), 'sqlite3'],
        ];

        foreach ($driverMap as [$driver, $expectedType]) {
            $config = $this->createMock(Configuration::class);
            $config->method('getDb')->willReturn($driver);
            $search = new Search($config);

            $this->assertSame($expectedType, $this->invokePrivateMethod($search, 'resolveSearchDatabaseType'));
        }
    }

    private function insertPageWithState(int $id, string $active, ?string $expires): void
    {
        $expiresSql = $expires === null ? 'NULL' : "'" . $expires . "'";
        $this->dbHandle->query(
            'INSERT INTO faqcustompages (id, lang, page_title, slug, content, author_name, author_email, active, created, expires, page_type) VALUES '
            . sprintf(
                "(%d, 'en', 'Visibility Page', 'visibility-%d', 'Visibility body', 'Test', 'test@example.org', '%s', '2024-01-01 00:00:00', %s, 'news')",
                $id,
                $id,
                $active,
                $expiresSql,
            ),
        );
    }

    public function testAnExpiredPageIsNotFound(): void
    {
        $this->insertPageWithState(701, 'y', date('Y-m-d H:i:s', strtotime('-1 day')));

        $this->assertSame([], $this->invokePrivateMethod($this->search, 'searchCustomPages', 'Visibility', true));

        $this->dbHandle->query('DELETE FROM faqcustompages WHERE id = 701');
    }

    public function testAnInactivePageIsNotFound(): void
    {
        $this->insertPageWithState(702, 'n', null);

        $this->assertSame([], $this->invokePrivateMethod($this->search, 'searchCustomPages', 'Visibility', true));

        $this->dbHandle->query('DELETE FROM faqcustompages WHERE id = 702');
    }

    public function testAVisibleNewsPageIsFound(): void
    {
        $this->insertPageWithState(703, 'y', date('Y-m-d H:i:s', strtotime('+1 day')));
        $this->insertPageWithState(704, 'y', null);

        $result = $this->invokePrivateMethod($this->search, 'searchCustomPages', 'Visibility', true);

        $this->assertCount(2, $result);
        $this->assertSame('Visibility Page', $result[0]->question);

        $this->dbHandle->query('DELETE FROM faqcustompages WHERE id IN (703, 704)');
    }

    public function testSearchCustomPagesReturnsEmptyArrayForShortSearchWordsOnly(): void
    {
        $this->assertSame([], $this->invokePrivateMethod($this->search, 'searchCustomPages', 'an of', false));
    }

    public function testSearchCustomPagesReturnsLanguageScopedCustomPageResults(): void
    {
        $this->dbHandle->query(
            'INSERT INTO faqcustompages (id, lang, page_title, slug, content, author_name, author_email, active, created, updated) VALUES '
            . "(501, 'en', 'Search Page', 'search-page', 'Search body content', 'Unit Test', 'test@example.org', 'y', '2024-01-01 00:00:00', '2024-01-01 00:00:00'),"
            . "(502, 'de', 'Deutsche Suche', 'deutsche-suche', 'Search body content', 'Unit Test', 'test@example.org', 'y', '2024-01-01 00:00:00', '2024-01-01 00:00:00')",
        );

        $result = $this->invokePrivateMethod($this->search, 'searchCustomPages', 'Search body', false);

        $this->assertCount(1, $result);
        $this->assertSame('Search Page', $result[0]->question);
        $this->assertSame('search-page', $result[0]->slug);
        $this->assertSame('page', $result[0]->content_type);
    }

    public function testGetMostPopularSearchesBuildsPgsqlTimeWindowClause(): void
    {
        $db = $this->createMock(Sqlite3::class);
        $db
            ->expects($this->once())
            ->method('query')
            ->with($this->stringContains("NOW() - INTERVAL '7 days'"))
            ->willReturn(false);
        $db->expects($this->never())->method('fetchObject');

        $config = $this->createMock(Configuration::class);
        $config->method('getDb')->willReturn($db);

        $search = new Search($config);
        $this->setDatabaseType('pdo_pgsql');

        $this->assertSame([], $search->getMostPopularSearches(5, false, 7));
    }

    public function testGetMostPopularSearchesBuildsSqliteTimeWindowClause(): void
    {
        $db = $this->createMock(Sqlite3::class);
        $db
            ->expects($this->once())
            ->method('query')
            ->with($this->stringContains("datetime('now', '-3 days')"))
            ->willReturn(false);
        $db->expects($this->never())->method('fetchObject');

        $config = $this->createMock(Configuration::class);
        $config->method('getDb')->willReturn($db);

        $search = new Search($config);
        $this->setDatabaseType('pdo_sqlite');

        $this->assertSame([], $search->getMostPopularSearches(5, false, 3));
    }

    public function testGetMostPopularSearchesBuildsSqlsrvClauses(): void
    {
        $db = $this->createMock(Sqlite3::class);
        $db
            ->expects($this->once())
            ->method('query')
            ->with($this->logicalAnd(
                $this->stringContains('DATEADD(day, -4, GETDATE())'),
                $this->stringContains('OFFSET 0 ROWS FETCH NEXT 2 ROWS ONLY'),
            ))
            ->willReturn(false);
        $db->expects($this->never())->method('fetchObject');

        $config = $this->createMock(Configuration::class);
        $config->method('getDb')->willReturn($db);

        $search = new Search($config);
        $this->setDatabaseType('pdo_sqlsrv');

        $this->assertSame([], $search->getMostPopularSearches(2, false, 4));
    }

    public function testGetMostPopularSearchesBuildsDefaultTimeWindowClause(): void
    {
        $db = $this->createMock(Sqlite3::class);
        $db
            ->expects($this->once())
            ->method('query')
            ->with($this->stringContains('DATE_SUB(NOW(), INTERVAL 9 DAY)'))
            ->willReturn(false);
        $db->expects($this->never())->method('fetchObject');

        $config = $this->createMock(Configuration::class);
        $config->method('getDb')->willReturn($db);

        $search = new Search($config);
        $this->setDatabaseType('mysqli');

        $this->assertSame([], $search->getMostPopularSearches(5, false, 9));
    }

    // =========================================================================
    // LIKE wildcard injection tests for searchCustomPages()
    // =========================================================================

    /**
     * Helper to insert test custom pages and clean up after test.
     */
    private function insertCustomPages(): void
    {
        $this->dbHandle->query(
            'INSERT INTO faqcustompages (id, lang, page_title, slug, content, author_name, author_email, active, created, updated) VALUES '
            . "(601, 'en', 'FAQ Setup Guide', 'faq-setup', 'How to configure your FAQ system', 'Test', 'test@example.org', 'y', '2024-01-01 00:00:00', '2024-01-01 00:00:00'),"
            . "(602, 'en', 'API Documentation', 'api-docs', 'REST API endpoints and authentication', 'Test', 'test@example.org', 'y', '2024-01-01 00:00:00', '2024-01-01 00:00:00'),"
            . "(603, 'en', 'Internal Credentials Page', 'internal-creds', 'Database password: secret_value_123', 'Test', 'test@example.org', 'y', '2024-01-01 00:00:00', '2024-01-01 00:00:00'),"
            . "(604, 'en', 'Release Notes v4.1', 'release-notes', 'Bug fixes and improvements for version 4.1', 'Test', 'test@example.org', 'y', '2024-01-01 00:00:00', '2024-01-01 00:00:00'),"
            . "(605, 'de', 'Deutsche Seite', 'de-page', 'Inhalt auf Deutsch', 'Test', 'test@example.org', 'y', '2024-01-01 00:00:00', '2024-01-01 00:00:00')",
        );
    }

    private function deleteCustomPages(): void
    {
        $this->dbHandle->query('DELETE FROM faqcustompages WHERE id IN (601, 602, 603, 604, 605)');
    }

    public function testSearchCustomPagesDoesNotMatchAllRecordsWithPercentWildcard(): void
    {
        $this->insertCustomPages();

        // "_%_" is 3 chars, passes the strlen > 2 filter.
        // Without the fix, this would generate LIKE '%_%_%' matching virtually all rows.
        $result = $this->invokePrivateMethod($this->search, 'searchCustomPages', '_%_', true);

        // The literal string "_%_" does not appear in any of our test pages,
        // so the result should be empty.
        $this->assertCount(0, $result);

        $this->deleteCustomPages();
    }

    public function testSearchCustomPagesDoesNotMatchWithPercentOnlyTerm(): void
    {
        $this->insertCustomPages();

        // "%%%" is 3 chars. Without fix, LIKE '%%%%%' matches everything.
        $result = $this->invokePrivateMethod($this->search, 'searchCustomPages', '%%%', true);

        $this->assertCount(0, $result);

        $this->deleteCustomPages();
    }

    public function testSearchCustomPagesDoesNotMatchWithUnderscoreWildcard(): void
    {
        $this->insertCustomPages();

        // "F_Q" should NOT match "FAQ" because _ must be treated as literal.
        $result = $this->invokePrivateMethod($this->search, 'searchCustomPages', 'F_Q', true);

        $this->assertCount(0, $result);

        $this->deleteCustomPages();
    }

    public function testSearchCustomPagesMatchesExactTermWithPercent(): void
    {
        // Insert a page that literally contains "100% complete" in the content
        $this->dbHandle->query(
            'INSERT INTO faqcustompages (id, lang, page_title, slug, content, author_name, author_email, active, created, updated) VALUES '
            . "(610, 'en', 'Progress Report', 'progress', 'The migration is 100% complete now', 'Test', 'test@example.org', 'y', '2024-01-01 00:00:00', '2024-01-01 00:00:00')",
        );

        // Searching for "100%" should still find this page (the % is literal in the content)
        $result = $this->invokePrivateMethod($this->search, 'searchCustomPages', '100%', true);

        $this->assertCount(1, $result);
        $this->assertSame('Progress Report', $result[0]->question);

        $this->dbHandle->query('DELETE FROM faqcustompages WHERE id = 610');
    }

    public function testSearchCustomPagesMatchesExactTermWithUnderscore(): void
    {
        // Insert a page that literally contains "my_variable" in the content
        $this->dbHandle->query(
            'INSERT INTO faqcustompages (id, lang, page_title, slug, content, author_name, author_email, active, created, updated) VALUES '
            . "(611, 'en', 'Code Docs', 'code-docs', 'Use my_variable to store the value', 'Test', 'test@example.org', 'y', '2024-01-01 00:00:00', '2024-01-01 00:00:00')",
        );

        // Searching for "my_variable" should find the page (literal underscore match)
        $result = $this->invokePrivateMethod($this->search, 'searchCustomPages', 'my_variable', true);

        $this->assertCount(1, $result);
        $this->assertSame('Code Docs', $result[0]->question);

        $this->dbHandle->query('DELETE FROM faqcustompages WHERE id = 611');
    }

    public function testSearchCustomPagesLiteralSearchStillWorks(): void
    {
        $this->insertCustomPages();

        // Normal search should still find matching pages
        $result = $this->invokePrivateMethod($this->search, 'searchCustomPages', 'FAQ Setup', true);

        $this->assertCount(1, $result);
        $this->assertSame('FAQ Setup Guide', $result[0]->question);

        $this->deleteCustomPages();
    }

    public function testSearchCustomPagesDoesNotMatchWithMixedWildcards(): void
    {
        $this->insertCustomPages();

        // "a%b_c" contains both wildcards, should be treated literally
        $result = $this->invokePrivateMethod($this->search, 'searchCustomPages', 'a%b_c', true);

        $this->assertCount(0, $result);

        $this->deleteCustomPages();
    }

    public function testSearchCustomPagesWildcardDoesNotDumpAllPages(): void
    {
        $this->insertCustomPages();

        // "___" (three underscores) would match any 3-char substring without fix.
        // With fix, it searches for literal "___" which appears nowhere.
        $result = $this->invokePrivateMethod($this->search, 'searchCustomPages', '___', true);

        $this->assertCount(0, $result);

        $this->deleteCustomPages();
    }

    public function testSearchCustomPagesWildcardPercentUnderscoreCombo(): void
    {
        $this->insertCustomPages();

        // "%_%_%_%" is 7 chars, passes filter. Without fix, matches almost everything.
        $result = $this->invokePrivateMethod($this->search, 'searchCustomPages', '%_%_%_%', true);

        $this->assertCount(0, $result);

        $this->deleteCustomPages();
    }

    public function testSearchCustomPagesMultipleWordsWithWildcards(): void
    {
        $this->insertCustomPages();

        // "FAQ _%_" — "FAQ" is a real match, but "_%_" should not broaden it
        $result = $this->invokePrivateMethod($this->search, 'searchCustomPages', 'FAQ _%_', true);

        // Should find pages matching "FAQ" literally, but not everything
        foreach ($result as $row) {
            $this->assertTrue(
                str_contains($row->question, 'FAQ') || str_contains($row->answer, 'FAQ'),
                'All results should contain the literal word "FAQ"',
            );
        }

        $this->deleteCustomPages();
    }

    public function testSearchCustomPagesBackslashInSearchTerm(): void
    {
        // Insert a page with a literal backslash in content
        $this->dbHandle->query(
            'INSERT INTO faqcustompages (id, lang, page_title, slug, content, author_name, author_email, active, created, updated) VALUES '
            . "(612, 'en', 'Windows Paths', 'win-paths', 'Use C:\\\\Users\\\\path for Windows', 'Test', 'test@example.org', 'y', '2024-01-01 00:00:00', '2024-01-01 00:00:00')",
        );

        // Search with a backslash should not cause SQL errors
        $result = $this->invokePrivateMethod($this->search, 'searchCustomPages', 'C:\\Users', true);

        // Whether it matches depends on escape handling, but it must not error out
        $this->assertIsArray($result);

        $this->dbHandle->query('DELETE FROM faqcustompages WHERE id = 612');
    }

    /**
     * @throws Exception
     */
    public function testSearchBySolutionIdReturnsTheMatchingFaq(): void
    {
        $this->setConfigValue('search.searchForSolutionId', 'true');
        $this->dbHandle->query("INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author,
                email, comment, updated, date_start, date_end, created, notes, sticky_order)
            VALUES (1, 'en', 1000, 0, 'published', 0, '', 'Solution question', 'Solution answer', 'author',
                'author@example.com', 'n', '20260101000000', '00000000000000', '99991231235959',
                '2026-01-01 00:00:00', '', 0)");
        $this->dbHandle->query("INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang)
            VALUES (1, 'en', 1, 'en')");

        $results = $this->search->search('1000');

        $this->assertCount(1, $results);
        $this->assertSame('Solution question', $results[0]->question);
        $this->assertSame(1000, (int) $results[0]->solution_id);
        $this->assertSame([], $this->search->search('1001'));
    }

    /**
     * The solution-ID lookup has to honour the same conditions as the full-text search:
     * a draft must not become readable just because its solution ID is known.
     *
     * @throws Exception
     */
    public function testSearchBySolutionIdDoesNotReturnADraftFaq(): void
    {
        $this->setConfigValue('search.searchForSolutionId', 'true');
        foreach ([
            [2, 1002, 'draft'],
            [3, 1003, 'published'],
        ] as [$id, $solutionId, $status]) {
            $this->dbHandle->query(sprintf(
                "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content,
                    author, email, comment, updated, date_start, date_end, created, notes, sticky_order)
                VALUES (%d, 'en', %d, 0, '%s', 0, '', 'Question %d', 'Answer', 'author',
                    'author@example.com', 'n', '20260101000000', '00000000000000', '99991231235959',
                    '2026-01-01 00:00:00', '', 0)",
                $id,
                $solutionId,
                $status,
                $solutionId,
            ));
            $this->dbHandle->query(sprintf("INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang)
                VALUES (1, 'en', %d, 'en')", $id));
        }

        $this->assertSame([], $this->search->search('1002'));

        $published = $this->search->search('1003');
        $this->assertCount(1, $published);
        $this->assertSame(1003, (int) $published[0]->solution_id);
    }

    /**
     * @throws Exception
     */
    public function testSearchBySolutionIdHonoursTheSelectedCategory(): void
    {
        $this->setConfigValue('search.searchForSolutionId', 'true');
        $this->dbHandle->query("INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author,
                email, comment, updated, date_start, date_end, created, notes, sticky_order)
            VALUES (4, 'en', 1004, 0, 'published', 0, '', 'Category question', 'Answer', 'author',
                'author@example.com', 'n', '20260101000000', '00000000000000', '99991231235959',
                '2026-01-01 00:00:00', '', 0)");
        $this->dbHandle->query("INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang)
            VALUES (7, 'en', 4, 'en')");
        $category = $this->createStub(Category::class);
        $category->method('getChildNodes')->willReturn([]);
        $this->search->setCategory($category);

        $this->search->setCategoryId(8);
        $this->assertSame([], $this->search->search('1004'));

        $this->search->setCategoryId(7);
        $this->assertCount(1, $this->search->search('1004'));
    }

    /**
     * @throws Exception
     */
    public function testSearchElasticsearchUsesCategoryAndLanguageFilters(): void
    {
        $language = $this->createMock(Language::class);
        $language->method('getLanguage')->willReturn('en');

        $category = $this->createMock(Category::class);
        $category->method('getAllCategoryIds')->willReturn([1, 2, 3]);
        $category->expects($this->once())->method('getChildNodes')->with(2)->willReturn([4, 5]);

        $httpClient = $this->createElasticsearchHttpClient([
            'hits' => [
                'total' => ['value' => 1],
                'hits' => [
                    [
                        '_source' => [
                            'id' => 84,
                            'lang' => 'en',
                            'question' => 'elasticsearch result',
                            'answer' => 'answer',
                            'keywords' => 'phpmyfaq',
                            'category_id' => 2,
                        ],
                        '_score' => 1.5,
                    ],
                ],
            ],
        ]);

        $config = $this->createElasticsearchConfigurationMock($httpClient, $language);
        $this->insertFaqForEngineHit(84);

        $search = new Search($config);
        $search->setCategory($category);
        $search->setCategoryId(2);

        $results = $search->searchElasticsearch('elastic', false);

        $this->assertCount(1, $results);
        $this->assertSame('elasticsearch result', $results[0]->question);
        $this->assertCount(1, $httpClient->requests);
        $this->assertSame('/faq-index/_search', $httpClient->requests[0]->getUri()->getPath());
        $this->assertStringContainsString('"category_id":[2,4,5]', (string) $httpClient->requests[0]->getBody());
    }

    /**
     * @throws Exception
     */
    public function testAutoCompleteUsesElasticsearchWhenConfigured(): void
    {
        $language = $this->createMock(Language::class);
        $language->method('getLanguage')->willReturn('en');

        $category = $this->createMock(Category::class);
        $category->method('getAllCategoryIds')->willReturn([1, 2, 3]);

        $httpClient = $this->createElasticsearchHttpClient([
            'hits' => [
                'total' => ['value' => 1],
                'hits' => [
                    [
                        '_source' => [
                            'id' => 42,
                            'lang' => 'en',
                            'question' => 'elastic autocomplete',
                            'answer' => 'answer',
                            'keywords' => 'phpmyfaq',
                            'category_id' => 1,
                        ],
                        '_score' => 1.0,
                    ],
                ],
            ],
        ]);

        $config = $this->createElasticsearchConfigurationMock($httpClient, $language);
        $config
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'search.enableElasticsearch' => true,
                default => null,
            });
        $config->method('hasElasticsearch')->willReturn(true);
        $this->insertFaqForEngineHit(42);

        $search = new Search($config);
        $search->setCategory($category);

        $results = $search->autoComplete('elastic');

        $this->assertCount(1, $results);
        $this->assertSame('elastic autocomplete', $results[0]->question);
        $this->assertStringContainsString('"lang":"en"', (string) $httpClient->requests[0]->getBody());
    }

    /**
     * @param array<string, mixed> $body
     * @return ClientInterface&object{requests: list<RequestInterface>}
     */
    private function createElasticsearchHttpClient(array $body): ClientInterface
    {
        return new class($body) implements ClientInterface {
            /** @var list<RequestInterface> */
            public array $requests = [];

            /**
             * @param array<string, mixed> $body
             */
            public function __construct(
                private readonly array $body,
            ) {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;

                return new Response(
                    200,
                    ['X-Elastic-Product' => 'Elasticsearch', 'Content-Type' => 'application/json'],
                    json_encode($this->body, JSON_THROW_ON_ERROR),
                );
            }
        };
    }

    /**
     * An HTTP client as the search engine client sees it while the cluster is down.
     */
    private function createUnreachableHttpClient(): ClientInterface
    {
        return new class implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new class('Connection refused') extends \RuntimeException implements
                    \Psr\Http\Client\NetworkExceptionInterface {
                    public function getRequest(): RequestInterface
                    {
                        throw new \LogicException('Not needed.');
                    }
                };
            }
        };
    }

    private function createElasticsearchConfigurationMock(
        ClientInterface $httpClient,
        Language $language,
    ): Configuration&\PHPUnit\Framework\MockObject\MockObject {
        $client = ElasticsearchClientBuilder::create()
            ->setHosts(['http://localhost:9200'])
            ->setHttpClient($httpClient)
            ->build();

        $elasticsearchConfigFile = tempnam(sys_get_temp_dir(), 'pmf-elasticsearch-');
        file_put_contents(
            $elasticsearchConfigFile,
            "<?php\n\$PMF_ES = ['hosts' => ['http://localhost:9200'], 'index' => 'faq-index'];\n",
        );
        $elasticsearchConfiguration = new ElasticsearchConfiguration($elasticsearchConfigFile);
        unlink($elasticsearchConfigFile);

        $config = $this->createMock(Configuration::class);
        $config->method('getLanguage')->willReturn($language);
        $config->method('getElasticsearch')->willReturn($client);
        $config->method('getElasticsearchConfig')->willReturn($elasticsearchConfiguration);
        $config->method('getDb')->willReturn($this->dbHandle);

        return $config;
    }

    private function insertFaqForEngineHit(
        int $id,
        string $status = 'published',
        string $dateStart = '00000000000000',
        string $dateEnd = '99991231235959',
    ): void {
        $this->dbHandle->query(sprintf(
            "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content,
                author, email, comment, updated, date_start, date_end, created, notes, sticky_order)
            VALUES (%d, 'en', %d, 0, '%s', 0, '', 'Question %d', 'Answer', 'author',
                'author@example.com', 'n', '20260101000000', '%s', '%s', '2026-01-01 00:00:00', '', 0)",
            $id,
            $id + 1000,
            $status,
            $id,
            $dateStart,
            $dateEnd,
        ));
        $this->dbHandle->query(sprintf("INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang)
            VALUES (1, 'en', %d, 'en')", $id));
    }

    /**
     * @return array<string, mixed>
     */
    private function engineHit(int $id, string $contentType = 'faq'): array
    {
        return [
            '_source' => [
                'id' => $id,
                'lang' => 'en',
                'question' => 'hit ' . $id,
                'answer' => 'answer',
                'keywords' => '',
                'category_id' => $contentType === 'faq' ? 1 : 0,
                'content_type' => $contentType,
                'slug' => 'slug-' . $id,
            ],
            '_score' => 1.0,
        ];
    }

    /**
     * The index knows neither status nor publication dates, so hits are checked against the
     * database: scheduled, expired, unpublished and deleted FAQs are dropped, pages are kept.
     *
     * @throws Exception
     */
    public function testSearchElasticsearchDropsFaqHitsThatAreNotVisibleRightNow(): void
    {
        $language = $this->createMock(Language::class);
        $language->method('getLanguage')->willReturn('en');
        $category = $this->createStub(Category::class);
        $category->method('getAllCategoryIds')->willReturn([1]);

        $this->insertFaqForEngineHit(701);
        $this->insertFaqForEngineHit(702, dateStart: '29990101000000');
        $this->insertFaqForEngineHit(703, dateEnd: '20000101000000');
        $this->insertFaqForEngineHit(704, status: 'draft');

        $httpClient = $this->createElasticsearchHttpClient([
            'hits' => [
                'hits' => [
                    $this->engineHit(701),
                    $this->engineHit(702),
                    $this->engineHit(703),
                    $this->engineHit(704),
                    $this->engineHit(705),
                    $this->engineHit(702, 'page'),
                ],
            ],
        ]);
        $config = $this->createElasticsearchConfigurationMock($httpClient, $language);
        $config
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'search.enableElasticsearch' => true,
                default => null,
            });
        $config->method('hasElasticsearch')->willReturn(true);

        $search = new Search($config);
        $search->setCategory($category);

        $this->assertSame(['hit 701', 'hit 702'], array_column($search->searchElasticsearch('hit'), 'question'));
        $this->assertSame(['hit 701', 'hit 702'], array_column($search->autoComplete('hit'), 'question'));
    }

    /**
     * @throws Exception
     */
    public function testSearchOpenSearchDropsFaqHitsThatAreNotVisibleRightNow(): void
    {
        $language = $this->createMock(Language::class);
        $language->method('getLanguage')->willReturn('en');
        $category = $this->createStub(Category::class);
        $category->method('getAllCategoryIds')->willReturn([1]);

        $this->insertFaqForEngineHit(711);
        $this->insertFaqForEngineHit(712, dateStart: '29990101000000');
        $this->insertFaqForEngineHit(713, dateEnd: '20000101000000');

        $client = $this
            ->getMockBuilder(OpenSearchClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['search'])
            ->getMock();
        $client
            ->method('search')
            ->willReturn([
                'hits' => [
                    'hits' => [
                        $this->engineHit(711),
                        $this->engineHit(712),
                        $this->engineHit(713),
                        $this->engineHit(713, 'page'),
                    ],
                ],
            ]);

        $openSearchConfigFile = tempnam(sys_get_temp_dir(), 'pmf-opensearch-');
        file_put_contents(
            $openSearchConfigFile,
            "<?php\n\$PMF_OS = ['hosts' => ['http://localhost:9200'], 'index' => 'faq-index'];\n",
        );
        $config = $this->createMock(Configuration::class);
        $config
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'search.enableOpenSearch' => true,
                default => null,
            });
        $config->method('getLanguage')->willReturn($language);
        $config->method('hasOpenSearch')->willReturn(true);
        $config->method('getOpenSearch')->willReturn($client);
        $config->method('getOpenSearchConfig')->willReturn(new OpenSearchConfiguration($openSearchConfigFile));
        $config->method('getDb')->willReturn($this->dbHandle);
        unlink($openSearchConfigFile);

        $search = new Search($config);
        $search->setCategory($category);

        $this->assertSame(['hit 711', 'hit 713'], array_column($search->searchOpenSearch('hit'), 'question'));
        $this->assertSame(['hit 711', 'hit 713'], array_column($search->autoComplete('hit'), 'question'));
    }

    /**
     * @throws Exception
     */
    public function testSearchDatabaseSkipsFaqsOutsideTheirPublicationWindow(): void
    {
        $this->setConfigValue('search.enableElasticsearch', 'false');
        $this->setConfigValue('search.enableOpenSearch', 'false');
        $this->insertFaqForEngineHit(721);
        $this->insertFaqForEngineHit(722, dateStart: '29990101000000');
        $this->insertFaqForEngineHit(723, dateEnd: '20000101000000');
        $this->dbHandle->query("UPDATE faqdata SET thema = 'Windowsearch ' || id WHERE id IN (721, 722, 723)");

        $questions = array_column($this->search->search('Windowsearch'), 'question');

        $this->assertSame(['Windowsearch 721'], $questions);
    }
}
