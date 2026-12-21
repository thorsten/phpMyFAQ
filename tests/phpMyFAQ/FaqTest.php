<?php

namespace phpMyFAQ;

use DateTime;
use Elastic\Elasticsearch\ClientBuilder;
use GuzzleHttp\Psr7\Response;
use phpMyFAQ\Attachment\AttachmentException;
use phpMyFAQ\Attachment\AttachmentFactory;
use phpMyFAQ\Attachment\Filesystem\File\FileException;
use phpMyFAQ\Configuration\ElasticsearchConfiguration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Entity\FaqEntity;
use phpMyFAQ\Enums\AttachmentStorageType;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Tenant\QuotaExceededException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Session\Session;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(Faq::class)]
#[UsesNamespace('phpMyFAQ')]
class FaqTest extends TestCase
{
    use TestDatabaseTrait;

    /** @var Configuration */
    private Configuration $configuration;

    /** @var Faq */
    private Faq $faq;

    /** @var array<int, array{id: int, lang: string}> */
    private array $createdFaqs = [];

    /**
     * @throws Exception
     * @throws \PHPUnit\Framework\MockObject\Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $this->resetConfigurationSingleton();
        $dbHandle = $this->connectToTestDatabaseCopy(new Sqlite3());
        $this->configuration = new Configuration($dbHandle);
        $this->configuration->set('main.currentVersion', System::getVersion());
        $this->configuration->set('main.language', 'language_en.php');
        $this->configuration->set('main.referenceURL', 'https://localhost/');
        $this->configuration->set('records.numberOfRecordsPerPage', 10);
        $this->configuration->set('records.randomSort', false);
        $this->configuration->set('records.orderStickyFaqsCustom', false);
        $this->configuration->set('search.enableElasticsearch', false);
        $this->configuration->set('security.permLevel', 'basic');

        $language = new Language($this->configuration, $this->createStub(Session::class));
        $this->configuration->setLanguage($language);
        Language::$language = 'en';

        $this->faq = new Faq($this->configuration);
    }

    /**
     * @throws AttachmentException
     * @throws FileException
     */
    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->createdFaqs as $createdFaq) {
            if ($this->faq->hasTranslation($createdFaq['id'], $createdFaq['lang'])) {
                $this->faq->delete($createdFaq['id'], $createdFaq['lang']);
            }
        }

        $this->createdFaqs = [];
        putenv('PMF_TENANT_QUOTA_MAX_FAQS');
        Language::$language = '';
    }

    public function testSetGroups(): void
    {
        $this->assertInstanceOf(Faq::class, $this->faq->setGroups([-1]));
    }

    public function testConstructorEnablesGroupSupportForNonBasicPermissionLevel(): void
    {
        $this->configuration->set('security.permLevel', 'medium');
        $this->setConfigurationValue('security.permLevel', 'medium');

        $faq = new Faq($this->configuration);

        $property = new ReflectionProperty(Faq::class, 'groupSupport');
        $this->assertTrue($property->getValue($faq));
    }

    public function testSetUser(): void
    {
        $this->assertInstanceOf(Faq::class, $this->faq->setUser(-1));
    }

    public function testHasTitleAHash(): void
    {
        $this->assertTrue($this->faq->hasTitleAHash('H#llo World!'));
        $this->assertTrue($this->faq->hasTitleAHash('#Hallo World!'));
        $this->assertTrue($this->faq->hasTitleAHash('#'));
        $this->assertFalse($this->faq->hasTitleAHash('Hallo World!'));
        $this->assertFalse($this->faq->hasTitleAHash(''));
    }

    public function testCreate(): void
    {
        $faqEntity = $this->getFaqEntity();

        // Call the method being tested
        $result = $this->createTrackedFaq($faqEntity);

        // Assert that the method returns an integer
        $this->assertIsInt($result->getId());
        $this->assertGreaterThan(0, $result->getId());
    }

    public function testGetNextSolutionId(): void
    {
        $this->assertIsInt($this->faq->getNextSolutionId());
        $this->assertGreaterThan(0, $this->faq->getNextSolutionId());

        $this->createTrackedFaq($this->getFaqEntity());

        $this->assertGreaterThan(1, $this->faq->getNextSolutionId());
    }

    public function testCreateThrowsWhenFaqQuotaIsExceeded(): void
    {
        putenv('PMF_TENANT_QUOTA_MAX_FAQS=0');

        $this->expectException(QuotaExceededException::class);
        $this->faq->create($this->getFaqEntity());
    }

    public function testUpdate(): void
    {
        $faqEntity = $this->getFaqEntity();

        $faqEntity = $this->createTrackedFaq($faqEntity);

        $faqEntity->setId($faqEntity->getId());

        $faqEntity->setRevisionId(1);
        $faqEntity->setQuestion('Updated question');
        $faqEntity->setAnswer('Updated answer');

        $result = $this->faq->update($faqEntity);

        $this->assertInstanceOf(FaqEntity::class, $result);
    }

    /**
     * @throws AttachmentException
     * @throws FileException
     */
    public function testDeleteRecord(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());

        $result = $this->faq->delete($faqEntity->getId(), $faqEntity->getLanguage());

        $this->assertTrue($result);
    }

    public function testDeleteReturnsFalseForMissingTranslation(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());

        $this->assertFalse($this->faq->delete($faqEntity->getId(), 'de'));
        $this->assertTrue($this->faq->hasTranslation($faqEntity->getId(), 'en'));
    }

    /**
     * @throws AttachmentException
     * @throws FileException
     */
    public function testDeleteOneTranslationKeepsSharedDataOfOtherTranslation(): void
    {
        $english = $this->createTrackedFaq($this->getFaqEntity());
        $faqId = $english->getId();

        $german = $this->getFaqEntity();
        $german->setId($faqId)->setLanguage('de')->setQuestion('Frage');
        $this->faq->create($german);

        $this->grantPublicAccess($english);
        $this->grantGroupAccess($english, -1);
        $db = $this->configuration->getDb();
        $db->query(sprintf('INSERT INTO faqdata_tags (record_id, tagging_id) VALUES (%d, 99999)', $faqId));
        $db->query(sprintf(
            "INSERT INTO faqvoting (id, artikel, vote, usr, datum, ip) VALUES (%d, %d, 5, 1, '%s', '127.0.0.1')",
            $db->nextId('faqvoting', 'id'),
            $faqId,
            date('YmdHis'),
        ));

        $this->assertTrue($this->faq->delete($faqId, 'en'));

        $this->assertFalse($this->faq->hasTranslation($faqId, 'en'));
        $this->assertTrue($this->faq->hasTranslation($faqId, 'de'));
        $this->assertSame(1, $this->countRows('faqdata_user', 'record_id', $faqId));
        $this->assertSame(1, $this->countRows('faqdata_group', 'record_id', $faqId));
        $this->assertSame(1, $this->countRows('faqdata_tags', 'record_id', $faqId));
        $this->assertSame(1, $this->countRows('faqvoting', 'artikel', $faqId));

        $this->assertTrue($this->faq->delete($faqId, 'de'));

        $this->assertFalse($this->faq->hasTranslation($faqId, 'de'));
        $this->assertSame(0, $this->countRows('faqdata_user', 'record_id', $faqId));
        $this->assertSame(0, $this->countRows('faqdata_group', 'record_id', $faqId));
        $this->assertSame(0, $this->countRows('faqdata_tags', 'record_id', $faqId));
        $this->assertSame(0, $this->countRows('faqvoting', 'artikel', $faqId));
    }

    public function testGetSolutionIdFromId(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());

        $this->assertIsInt($this->faq->getSolutionIdFromId($faqEntity->getId(), $faqEntity->getLanguage()));
        $this->assertGreaterThan(0, $this->faq->getSolutionIdFromId($faqEntity->getId(), $faqEntity->getLanguage()));
    }

    public function testHasTranslation(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());

        $this->assertTrue($this->faq->hasTranslation($faqEntity->getId(), $faqEntity->getLanguage()));
        $this->assertFalse($this->faq->hasTranslation($faqEntity->getId(), 'de'));
    }

    public function testIsActive(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());

        $this->assertTrue($this->faq->isActive($faqEntity->getId(), $faqEntity->getLanguage()));
    }

    public function testGetRecordBySolutionIdReturnsVisiblePublicFaq(): void
    {
        $faqEntity = $this->createFaqWithSolutionId(42);
        $this->grantPublicAccess($faqEntity);

        $record = $this->faq->getIdFromSolutionId(42);
        $this->assertNotEmpty($record);
        $this->assertIsArray($record);
        $this->assertGreaterThan(0, (int) $record['id']);
        $this->assertEquals($faqEntity->getId(), (int) $record['id']);
        $this->assertSame(1, (int) $record['category_id']);

        $this->faq->getFaqBySolutionId(42);
        $this->assertArrayHasKey('solution_id', $this->faq->faqRecord);
        $this->assertEquals(42, (int) $this->faq->faqRecord['solution_id']);
    }

    public function testGetFaqsDataByCategoryIdReturnsPaginatedItemsAndMetadata(): void
    {
        $this->configuration->set('records.numberOfRecordsPerPage', 1);
        $this->setConfigurationValue('records.numberOfRecordsPerPage', 1);

        $this->seedFaqRecord(
            id: 5020,
            solutionId: 7020,
            categoryId: 1,
            question: 'Rendered FAQ One',
            answer: 'Rendered answer one',
            visits: 11,
        );
        $this->seedFaqRecord(
            id: 5021,
            solutionId: 7021,
            categoryId: 1,
            question: 'Rendered FAQ Two',
            answer: 'Rendered answer two',
            visits: 12,
        );

        $_GET['seite'] = '1';

        try {
            $data = $this->faq->getFaqsDataByCategoryId(1);
        } finally {
            unset($_GET['seite']);
        }

        // One FAQ per page, two FAQs in the category -> two pages, first page shows one item.
        $this->assertSame(1, $data['page']);
        $this->assertSame(2, $data['pages']);
        $this->assertCount(1, $data['items']);
        $this->assertStringContainsString('Rendered FAQ One', $data['items'][0]['anchor']);
        $this->assertStringContainsString('/content/1/5020/en/rendered-faq-one.html', $data['items'][0]['anchor']);
        $this->assertNotSame('', $data['pagination']);
        $this->assertSame(Translation::get(key: 'msgPage'), $data['msgPage']);
    }

    public function testGetFaqsDataByCategoryIdReturnsRequestedPage(): void
    {
        $this->configuration->set('records.numberOfRecordsPerPage', 1);
        $this->setConfigurationValue('records.numberOfRecordsPerPage', 1);

        $this->seedFaqRecord(
            id: 5022,
            solutionId: 7022,
            categoryId: 1,
            question: 'Rendered FAQ One',
            answer: 'Rendered answer one',
            visits: 11,
        );
        $this->seedFaqRecord(
            id: 5023,
            solutionId: 7023,
            categoryId: 1,
            question: 'Rendered FAQ Two',
            answer: 'Rendered answer two',
            visits: 12,
        );

        $data = $this->faq->getFaqsDataByCategoryId(1, page: 2);

        $this->assertSame(2, $data['page']);
        $this->assertSame(2, $data['pages']);
        $this->assertCount(1, $data['items']);
        $this->assertStringContainsString('Rendered FAQ Two', $data['items'][0]['anchor']);
    }

    public function testGetFaqReturnsInactiveMessageForFrontendAndRawContentForAdmin(): void
    {
        $this->seedFaqRecord(id: 5001, solutionId: 7001, active: 'no', answer: 'Inactive answer');

        $this->faq->getFaq(5001);
        $this->assertSame(Translation::get(key: 'err_inactiveArticle'), $this->faq->faqRecord['content']);

        $this->faq->getFaq(5001, null, true);
        $this->assertSame('Inactive answer', $this->faq->faqRecord['content']);
    }

    public function testGetFaqReturnsExpiredMessageForFrontend(): void
    {
        $this->seedFaqRecord(id: 5002, solutionId: 7002, dateEnd: '20000101000000', answer: 'Expired answer');

        $this->faq->getFaq(5002);

        $this->assertSame(Translation::get(key: 'err_expiredArticle'), $this->faq->faqRecord['content']);
    }

    public function testGetFaqFallsBackToDefaultLanguage(): void
    {
        $this->seedFaqRecord(id: 5003, solutionId: 7003, lang: 'en', question: 'English Question');
        Language::$language = 'de';

        $this->faq->getFaq(5003);

        $this->assertSame('English Question', strip_tags((string) $this->faq->faqRecord['title']));
        $this->assertSame('en', $this->faq->faqRecord['lang']);
    }

    public function testGetFaqWithExplicitLanguageIgnoresUiLanguage(): void
    {
        $this->seedFaqRecord(id: 5008, solutionId: 7008, lang: 'en', question: 'English Question');
        $this->seedFaqRecord(id: 5008, solutionId: 7008, lang: 'de', question: 'Deutsche Frage');
        Language::$language = 'en';

        $this->faq->getFaq(5008, null, true, 'de');

        $this->assertSame('Deutsche Frage', strip_tags((string) $this->faq->faqRecord['title']));
        $this->assertSame('de', $this->faq->faqRecord['lang']);
    }

    public function testGetFaqWithExplicitLanguageDoesNotFallBackToDefaultLanguage(): void
    {
        $this->seedFaqRecord(id: 5009, solutionId: 7009, lang: 'en', question: 'English Question');

        $this->faq->getFaq(5009, null, true, 'de');

        $this->assertSame(42, $this->faq->faqRecord['solution_id']);
        $this->assertSame('de', $this->faq->faqRecord['lang']);
    }

    public function testGetFaqBySolutionIdFallsBackWithoutPermissionFilter(): void
    {
        $this->seedFaqRecord(id: 5004, solutionId: 7004, question: 'Fallback question', userId: null);

        $this->faq->getFaqBySolutionId(7004);

        $this->assertSame(5004, (int) $this->faq->faqRecord['id']);
        $this->assertSame(7004, (int) $this->faq->faqRecord['solution_id']);
        $this->assertSame('Fallback question', strip_tags((string) $this->faq->faqRecord['title']));
    }

    public function testGetFaqBySolutionIdReturnsExpiredMessageForInactiveExpiredFaq(): void
    {
        $this->seedFaqRecord(
            id: 50041,
            solutionId: 70041,
            active: 'no',
            dateEnd: '20000101000000',
            answer: 'Should not be visible',
        );

        $this->faq->getFaqBySolutionId(70041);

        $this->assertSame(50041, (int) $this->faq->faqRecord['id']);
        $this->assertSame(70041, (int) $this->faq->faqRecord['solution_id']);
        $this->assertSame(Translation::get(key: 'err_expiredArticle'), $this->faq->faqRecord['content']);
    }

    public function testGetQuestionAndKeywordsUseCachedRecordWhenAvailable(): void
    {
        $this->faq->faqRecord = [
            'id' => 5005,
            'title' => 'Cached Question',
            'keywords' => 'cached,keywords',
        ];

        $this->assertSame('Cached Question', $this->faq->getQuestion(5005));
        $this->assertSame('cached,keywords', $this->faq->getKeywords(5005));
    }

    public function testGetQuestionAndKeywordsReadDatabaseAndMissingQuestionFallsBackToTranslation(): void
    {
        $this->seedFaqRecord(id: 5006, solutionId: 7006, keywords: 'alpha & beta', question: 'Database Question');

        $this->assertSame('Database Question', $this->faq->getQuestion(5006));
        $this->assertSame('alpha &amp; beta', $this->faq->getKeywords(5006));
        $this->assertSame(Translation::get(key: 'no_cats'), $this->faq->getQuestion(999999));
    }

    public function testGetKeywordsReturnsEmptyStringWhenFaqDoesNotExist(): void
    {
        $this->assertSame('', $this->faq->getKeywords(999996));
    }

    public function testGetFaqsByIdsAndGetFaqByIdAndCategoryIdReturnMappedData(): void
    {
        $this->seedFaqRecord(
            id: 5007,
            solutionId: 7007,
            categoryId: 77,
            question: 'Mapped FAQ',
            answer: 'Mapped answer',
        );

        $records = $this->faq->getFaqsByIds([5007]);
        $record = $this->faq->getFaqByIdAndCategoryId(5007, 77);

        $this->assertCount(1, $records);
        $this->assertSame(5007, $records[0]['record_id']);
        $this->assertStringContainsString('/content/77/5007/en/mapped-faq.html', $records[0]['record_link']);
        $this->assertSame(5007, $record['id']);
        $this->assertSame(77, $record['category_id']);
        $this->assertStringContainsString('/content/77/5007/en/mapped-faq.html', $record['link']);
        $this->assertSame([], $this->faq->getIdFromSolutionId(999999));
    }

    public function testGetFaqByIdAndCategoryIdReturnsEmptyArrayWhenRecordDoesNotExist(): void
    {
        $this->assertSame([], $this->faq->getFaqByIdAndCategoryId(999995, 999994));
    }

    public function testGetFaqBySolutionIdKeepsRequestedSolutionIdWhenRecordDoesNotExist(): void
    {
        $this->faq->getFaqBySolutionId(999993);

        $this->assertSame(['solution_id' => 999993], $this->faq->faqRecord);
    }

    public function testGetAllAvailableFaqsByCategoryIdReturnsPreviewAndFullData(): void
    {
        $this->seedFaqRecord(
            id: 5008,
            solutionId: 7008,
            categoryId: 88,
            question: 'Preview FAQ',
            answer: 'A long answer for previews',
        );

        $previewData = $this->faq->getAllAvailableFaqsByCategoryId(88);
        $fullData = $this->faq->getAllAvailableFaqsByCategoryId(88, 'visits', 'DESC', false);

        $this->assertCount(1, $previewData);
        $this->assertSame('Preview FAQ', $previewData[0]['record_title']);
        $this->assertNotSame('', $previewData[0]['record_preview']);
        $this->assertStringContainsString('/content/88/5008/en/preview-faq.html', $previewData[0]['record_link']);

        $this->assertCount(1, $fullData);
        $this->assertSame('Preview FAQ', $fullData[0]['question']);
        $this->assertSame('A long answer for previews', $fullData[0]['answer']);
        $this->assertStringContainsString('/content/88/5008/en/preview-faq.html', $fullData[0]['link']);
    }

    public function testRenderFaqsByFaqIdsReturnsDistinctResultsWithoutPagination(): void
    {
        $this->seedFaqRecord(
            id: 5009,
            solutionId: 7009,
            categoryId: 91,
            question: 'Duplicate FAQ',
            answer: 'Duplicated once',
        );
        $this->configuration
            ->getDb()
            ->query(
                "INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (92, 'en', 5009, 'en')",
            );

        $results = $this->faq->getFaqsDataByIds([5009], usePagination: false);

        $this->assertCount(1, $results);
        $this->assertSame('Duplicate FAQ', trim($results[0]->question));
        $this->assertStringContainsString('/content/91/5009/en/duplicate-faq.html', $results[0]->url);
        $this->assertNotSame('', $results[0]->answerPreview);
    }

    public function testGetReturnsMappedFaqRows(): void
    {
        $this->seedFaqRecord(
            id: 5010,
            solutionId: 7010,
            categoryId: 93,
            question: 'Mapped row',
            answer: 'Mapped content',
        );

        $rows = $this->faq->get(categoryId: 93, lang: 'en');

        $this->assertCount(1, $rows);
        $this->assertSame(5010, $rows[0]['id']);
        $this->assertSame(7010, $rows[0]['solution_id']);
        $this->assertSame('Mapped row', $rows[0]['topic']);
        $this->assertSame('Mapped content', $rows[0]['content']);
    }

    public function testGetStickyFaqsDataSortsByCustomOrderAndSkipsDuplicateFaqs(): void
    {
        $this->configuration->set('records.orderStickyFaqsCustom', 'true');
        $this->setConfigurationValue('records.orderStickyFaqsCustom', 'true');
        $this->seedFaqRecord(
            id: 5011,
            solutionId: 7011,
            categoryId: 101,
            question: 'Second sticky',
            sticky: 1,
            stickyOrder: 2,
            visits: 10,
        );
        $this->seedFaqRecord(
            id: 5012,
            solutionId: 7012,
            categoryId: 102,
            question: 'First sticky',
            sticky: 1,
            stickyOrder: 1,
            visits: 5,
        );
        $this->configuration
            ->getDb()
            ->query(
                "INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (103, 'en', 5012, 'en')",
            );

        $sticky = $this->faq->getStickyFaqsData();

        $this->assertCount(2, $sticky);
        $this->assertSame(5012, $sticky[0]['id']);
        $this->assertSame(5011, $sticky[1]['id']);
        $this->assertStringContainsString('/content/102/5012/en/first-sticky.html', $sticky[0]['url']);
    }

    public function testGetStickyFaqsDataReturnsStickyFaqWithoutVisitsRow(): void
    {
        $this->seedFaqRecord(
            id: 5016,
            solutionId: 7016,
            categoryId: 104,
            question: 'Sticky without visits',
            sticky: 1,
            insertVisits: false,
        );

        $sticky = $this->faq->getStickyFaqsData();

        $this->assertCount(1, $sticky);
        $this->assertSame(5016, $sticky[0]['id']);
        $this->assertSame('Sticky without visits', $sticky[0]['question']);
        $this->assertStringContainsString('/content/104/5016/en/sticky-without-visits.html', $sticky[0]['url']);
    }

    public function testGetAllFaqsBuildsRecordsAndReplacesInactiveAndExpiredContent(): void
    {
        $this->seedFaqRecord(
            id: 5013,
            solutionId: 7013,
            categoryId: 111,
            question: 'Inactive FAQ',
            answer: 'Should be hidden',
            active: 'no',
        );
        $this->seedFaqRecord(
            id: 5014,
            solutionId: 7014,
            categoryId: 112,
            question: 'Expired FAQ',
            answer: 'Should expire',
            dateEnd: '20000101000000',
        );
        $this->seedFaqRecord(
            id: 5015,
            solutionId: 7015,
            categoryId: 113,
            question: 'Visible FAQ',
            answer: 'Visible answer',
            notes: 'some note',
        );

        $this->faq->getAllFaqs(Faq::SORTING_TYPE_FAQID, ['fd.id' => ['5015']], 'ASC');

        $this->assertCount(1, $this->faq->faqRecords);
        $this->assertSame(5015, $this->faq->faqRecords[0]['id']);

        $this->faq->faqRecords = [];
        $this->faq->getAllFaqs(Faq::SORTING_TYPE_FAQID, ['fd.id' => ['5013', '5014']], 'ASC');

        $this->assertCount(2, $this->faq->faqRecords);
        $this->assertSame(Translation::get(key: 'err_inactiveArticle'), $this->faq->faqRecords[0]['content']);
        $this->assertSame(Translation::get(key: 'err_expiredArticle'), $this->faq->faqRecords[1]['content']);
    }

    public function testGetAllFaqsReplacesTheContentOfAFaqThatIsNotPublishedYet(): void
    {
        $this->seedFaqRecord(
            id: 5016,
            solutionId: 7016,
            categoryId: 114,
            question: 'Scheduled FAQ',
            answer: 'Not to be read before its start date',
        );
        $this->configuration->getDb()->query("UPDATE faqdata SET date_start = '29990101000000' WHERE id = 5016");

        $this->faq->getAllFaqs(Faq::SORTING_TYPE_FAQID, ['fd.id' => ['5016']], 'ASC');

        $this->assertCount(1, $this->faq->faqRecords);
        $this->assertSame(Translation::get(key: 'err_inactiveArticle'), $this->faq->faqRecords[0]['content']);
    }

    public function testGetAllFaqsLoadsOnePageWhileCountAllFaqsReportsTheTotal(): void
    {
        $this->seedFaqRecord(id: 5016, solutionId: 7016, categoryId: 114, question: 'Charlie');
        $this->seedFaqRecord(id: 5017, solutionId: 7017, categoryId: 114, question: 'Alpha');
        $this->seedFaqRecord(id: 5018, solutionId: 7018, categoryId: 114, question: 'Bravo');
        $condition = ['fd.id' => ['5016', '5017', '5018']];

        $this->faq->getAllFaqs(Faq::SORTING_TYPE_FAQTITLE, $condition, 'ASC', 2, 1);

        $this->assertSame(['Bravo', 'Charlie'], array_column($this->faq->faqRecords, 'title'));
        $this->assertSame(3, $this->faq->countAllFaqs($condition));
    }

    public function testGetSolutionIdFromIdReturnsNextSolutionIdWhenRecordIsMissing(): void
    {
        $next = $this->faq->getNextSolutionId();

        $this->assertSame($next, $this->faq->getSolutionIdFromId(999998, 'en'));
    }

    public function testIsActiveHandlesNewsAndMissingRecords(): void
    {
        $this->configuration
            ->getDb()
            ->query(
                "INSERT INTO faqnews (id, lang, header, artikel, datum, author_name, author_email, active, comment, link, linktitel, target)
             VALUES (6001, 'en', 'News header', 'News article', '20260301000000', 'Author', 'author@example.com', 'n', 'n', '', '', '_self')",
            );

        $this->assertFalse($this->faq->isActive(6001, 'en', 'news'));
        $this->assertFalse($this->faq->isActive(999997, 'en'));
    }

    public function testGetRecordBySolutionIdDoesNotReturnFaqRestrictedToAnotherUser(): void
    {
        $faqEntity = $this->createFaqWithSolutionId(84);
        $this->grantUserAccess($faqEntity, 1);

        $this->assertSame([], $this->faq->getIdFromSolutionId(84));

        $this->faq->getFaqBySolutionId(84);

        $this->assertSame(['solution_id' => 84], $this->faq->faqRecord);
    }

    public function testGetRecordBySolutionIdReturnsFaqForAuthorizedUser(): void
    {
        $faqEntity = $this->createFaqWithSolutionId(126);
        $this->createReaderAccount(23);
        $this->grantUserAccess($faqEntity, 23);

        $this->faq->setUser(23);

        $record = $this->faq->getIdFromSolutionId(126);

        $this->assertNotEmpty($record);
        $this->assertSame($faqEntity->getId(), (int) $record['id']);
        $this->assertSame(1, (int) $record['category_id']);

        $this->faq->getFaqBySolutionId(126);

        $this->assertSame(126, (int) $this->faq->faqRecord['solution_id']);
        $this->assertSame($faqEntity->getQuestion(), strip_tags((string) $this->faq->faqRecord['title']));
    }

    public function testGetRecordBySolutionIdReturnsFaqForAuthorizedGroup(): void
    {
        $this->configuration->set('security.permLevel', 'medium');
        $groupConfiguration = new Configuration($this->configuration->getDb());
        $groupConfiguration->set('security.permLevel', 'medium');
        $groupConfiguration->setLanguage($this->configuration->getLanguage());
        $faq = new Faq($groupConfiguration);

        $faqEntity = $this->createFaqWithSolutionId(168, $faq);
        // Open to all users, restricted to group 7: both dimensions have to match.
        $this->grantPublicAccess($faqEntity);
        $this->grantGroupAccess($faqEntity, 7);

        $this->assertSame([], $faq->getIdFromSolutionId(168));

        $faq->setGroups([7]);

        $record = $faq->getIdFromSolutionId(168);

        $this->assertNotEmpty($record);
        $this->assertSame($faqEntity->getId(), (int) $record['id']);
        $this->assertSame(1, (int) $record['category_id']);

        $faq->getFaqBySolutionId(168);

        $this->assertSame(168, (int) $faq->faqRecord['solution_id']);
    }

    public function testIsFaqAccessibleForUserReturnsTrueForVisiblePublicFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        $this->assertTrue($this->faq->isFaqAccessibleForUser($faqEntity->getId()));
    }

    public function testIsFaqAccessibleForUserReturnsFalseForFaqRestrictedToAnotherUser(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantUserAccess($faqEntity, 1);

        // Anonymous requester (user -1) must not see a FAQ restricted to user 1.
        $this->assertFalse($this->faq->isFaqAccessibleForUser($faqEntity->getId()));
    }

    public function testIsFaqAccessibleForUserReturnsTrueForAuthorizedUser(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->createReaderAccount(23);
        $this->grantUserAccess($faqEntity, 23);

        $this->faq->setUser(23);

        $this->assertTrue($this->faq->isFaqAccessibleForUser($faqEntity->getId()));
    }

    public function testIsFaqAccessibleForUserReturnsFalseForInactiveFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setStatus(FaqStatus::Draft);
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        $this->assertFalse($this->faq->isFaqAccessibleForUser($faqEntity->getId()));
    }

    public function testIsFaqAccessibleForUserReturnsFalseForInactiveFaqRequestedInAnotherLanguage(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setStatus(FaqStatus::Draft);
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        // A mismatched Accept-Language must not bypass the published/ACL check.
        Language::$language = 'de';

        $this->assertFalse($this->faq->isFaqAccessibleForUser($faqEntity->getId()));
    }

    public function testIsFaqAccessibleForUserReturnsFalseForRestrictedFaqRequestedInAnotherLanguage(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantUserAccess($faqEntity, 1);

        Language::$language = 'de';

        $this->assertFalse($this->faq->isFaqAccessibleForUser($faqEntity->getId()));
    }

    public function testIsFaqAccessibleForUserReturnsFalseForPublicFaqWithoutTranslationInCurrentLanguage(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        Language::$language = 'de';

        $this->assertFalse($this->faq->isFaqAccessibleForUser($faqEntity->getId()));
    }

    public function testIsFaqAccessibleForUserReturnsTrueForNonExistentFaq(): void
    {
        $this->assertTrue($this->faq->isFaqAccessibleForUser(999999));
    }

    public function testIsFaqAccessibleForUserChecksTheGivenLanguageInsteadOfTheCurrentOne(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        Language::$language = 'de';

        // Child resources such as attachments carry their own record language.
        $this->assertTrue($this->faq->isFaqAccessibleForUser($faqEntity->getId(), 'en'));
        $this->assertFalse($this->faq->isFaqAccessibleForUser($faqEntity->getId(), 'de'));
        $this->assertFalse($this->faq->isFaqAccessibleForUser($faqEntity->getId()));
    }

    public function testIsFaqAccessibleForUserWithGivenLanguageStillDeniesDraftFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setStatus(FaqStatus::Draft);
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        $this->assertFalse($this->faq->isFaqAccessibleForUser($faqEntity->getId(), 'en'));
    }

    /**
     * Security regression: the category permissions separate the content management responsibilities.
     * An editor without access to the category of a FAQ must not be able to modify or delete it, even
     * if the FAQ itself is open to everybody (BOLA on the admin FAQ API).
     */
    public function testIsFaqEditableForUserRespectsGroupRestrictedCategory(): void
    {
        $faqEntity = $this->createFaqInCategories([9911]);
        $this->restrictCategory(9911, userId: -1, groupId: 7);

        try {
            $this->assertFalse(
                $this->createMediumFaq(23, [-1, 5])->isFaqEditableForUser($faqEntity->getId(), 'en'),
                'non-member',
            );
            $this->assertTrue(
                $this->createMediumFaq(23, [-1, 7])->isFaqEditableForUser($faqEntity->getId(), 'en'),
                'member',
            );
        } finally {
            $this->cleanUpCategoryFixture([9911], $faqEntity);
        }
    }

    public function testIsFaqEditableForUserRespectsUserRestrictedCategory(): void
    {
        $faqEntity = $this->createFaqInCategories([9911]);
        $this->restrictCategory(9911, userId: 42, groupId: -1);

        try {
            $this->assertFalse(
                $this->createMediumFaq(23, [-1])->isFaqEditableForUser($faqEntity->getId(), 'en'),
                'other user',
            );
            $this->assertTrue(
                $this->createMediumFaq(42, [-1])->isFaqEditableForUser($faqEntity->getId(), 'en'),
                'permitted user',
            );
        } finally {
            $this->cleanUpCategoryFixture([9911], $faqEntity);
        }
    }

    /**
     * Other than reading, modifying a FAQ requires access to every category it is listed in: a FAQ
     * shared between a restricted and a public category must not be writable through the public one.
     */
    public function testIsFaqEditableForUserRequiresAccessToAllCategories(): void
    {
        $faqEntity = $this->createFaqInCategories([9911, 9912]);
        $this->restrictCategory(9911, userId: -1, groupId: 7);
        $this->restrictCategory(9912, userId: -1, groupId: -1);

        try {
            $this->assertFalse(
                $this->createMediumFaq(23, [-1, 5])->isFaqEditableForUser($faqEntity->getId(), 'en'),
                'non-member',
            );
            $this->assertTrue(
                $this->createMediumFaq(23, [-1, 7])->isFaqEditableForUser($faqEntity->getId(), 'en'),
                'member',
            );
        } finally {
            $this->cleanUpCategoryFixture([9911, 9912], $faqEntity);
        }
    }

    public function testIsFaqEditableForUserIgnoresPublicationStateWithCategories(): void
    {
        $faqEntity = $this->createFaqInCategories([9911]);
        $this->restrictCategory(9911, userId: -1, groupId: 7);
        $this->configuration
            ->getDb()
            ->query(sprintf("UPDATE faqdata SET status = 'draft' WHERE id = %d", $faqEntity->getId()));

        try {
            $this->assertTrue($this->createMediumFaq(23, [-1, 7])->isFaqEditableForUser($faqEntity->getId(), 'en'));
        } finally {
            $this->cleanUpCategoryFixture([9911], $faqEntity);
        }
    }

    public function testAreCategoriesWritableForUser(): void
    {
        $db = $this->configuration->getDb();
        foreach ([9921, 9922] as $categoryId) {
            $db->query(sprintf(
                'INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active, show_home)'
                . " VALUES (%d, 'en', 0, 'Category %d', '', 1, -1, 1, 0)",
                $categoryId,
                $categoryId,
            ));
        }
        $this->restrictCategory(9921, userId: -1, groupId: -1);
        $this->restrictCategory(9922, userId: -1, groupId: 7);

        try {
            $nonMember = $this->createMediumFaq(23, [-1, 5]);
            $member = $this->createMediumFaq(23, [-1, 7]);

            $this->assertTrue($nonMember->areCategoriesWritableForUser([]), 'nothing to check');
            $this->assertTrue($nonMember->areCategoriesWritableForUser([9921]), 'public category');
            $this->assertTrue($nonMember->areCategoriesWritableForUser([9921, '9921']), 'duplicates');
            $this->assertFalse($nonMember->areCategoriesWritableForUser([9922]), 'restricted category');
            $this->assertFalse($nonMember->areCategoriesWritableForUser([9921, 9922]), 'mixed categories');
            $this->assertFalse($nonMember->areCategoriesWritableForUser([987654]), 'non-existing category');
            $this->assertTrue($member->areCategoriesWritableForUser([9921, 9922]), 'member');
        } finally {
            $db->query('DELETE FROM faqcategories WHERE id IN (9921, 9922)');
            $db->query('DELETE FROM faqcategory_user WHERE category_id IN (9921, 9922)');
            $db->query('DELETE FROM faqcategory_group WHERE category_id IN (9921, 9922)');
            $this->configuration->set('security.permLevel', 'basic');
        }
    }

    public function testGetAllAvailableFaqsByCategoryIdSanitizesLanguageAndSorting(): void
    {
        Language::$language = "en' OR 1=1 -- ";

        $result = $this->faq->getAllAvailableFaqsByCategoryId(
            1,
            'id DESC; DROP TABLE faqdata; --',
            'DESC; DROP TABLE faqdata; --',
        );

        $this->assertSame([], $result);
        $this->assertStringContainsString("en'' or 1=1 -- ", $this->configuration->getDb()->log());
        $this->assertStringContainsString('ORDER BY', $this->configuration->getDb()->log());
        $this->assertStringContainsString('fd.id ASC', $this->configuration->getDb()->log());
        $this->assertStringNotContainsString('DROP TABLE', $this->configuration->getDb()->log());
    }

    public function testGetFaqsByIdsNormalizesIdLists(): void
    {
        Language::$language = 'en';

        $result = $this->faq->getFaqsByIds(['1) OR 1=1 -- ', '2']);

        $this->assertSame([], $result);
        $this->assertStringContainsString('fd.id IN (1, 2)', $this->configuration->getDb()->log());
        $this->assertStringNotContainsString('OR 1=1', $this->configuration->getDb()->log());
    }

    public function testIsFaqRecordVisibleReturnsTrueForActivePublicFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        $this->faq->getFaq($faqEntity->getId());

        $this->assertTrue($this->faq->isFaqRecordVisible());
    }

    public function testIsFaqRecordVisibleReturnsFalseForInactiveFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setStatus(FaqStatus::Draft);
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        $this->faq->getFaq($faqEntity->getId());

        // getFaq() still loads the metadata of an inactive FAQ and only masks the answer, so the
        // visibility check is the only thing keeping the title out of a public response.
        $this->assertSame($faqEntity->getQuestion(), strip_tags((string) $this->faq->faqRecord['title']));
        $this->assertFalse($this->faq->isFaqRecordVisible());
    }

    public function testIsFaqRecordVisibleReturnsFalseForNotYetPublishedFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);
        $this->setPublicationWindow($faqEntity, '99990101000000', '99991231235959');

        $this->faq->getFaq($faqEntity->getId());

        $this->assertFalse($this->faq->isFaqRecordVisible());
    }

    public function testIsFaqRecordVisibleReturnsFalseForExpiredFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);
        $this->setPublicationWindow($faqEntity, '00000000000000', '20200101000000');

        $this->faq->getFaq($faqEntity->getId());

        $this->assertFalse($this->faq->isFaqRecordVisible());
    }

    public function testIsFaqRecordVisibleReturnsFalseForFaqRestrictedToAnotherUser(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantUserAccess($faqEntity, 23);

        $this->faq->getFaq($faqEntity->getId());

        $this->assertFalse($this->faq->isFaqRecordVisible());
    }

    public function testIsFaqRecordVisibleReturnsFalseForNonExistingFaq(): void
    {
        $this->faq->getFaq(999_999);

        $this->assertSame(42, (int) $this->faq->faqRecord['solution_id']);
        $this->assertFalse($this->faq->isFaqRecordVisible());
    }

    /**
     * @param int[] $groups
     */
    private function createMediumFaq(int $userId, array $groups): Faq
    {
        $this->configuration->set('security.permLevel', 'medium');
        $groupConfiguration = new Configuration($this->configuration->getDb());
        $groupConfiguration->set('security.permLevel', 'medium');
        $groupConfiguration->setLanguage($this->configuration->getLanguage());

        return new Faq($groupConfiguration)->setUser($userId)->setGroups($groups);
    }

    /**
     * Creates a FAQ that is open to all users and groups and files it in the given categories.
     *
     * @param int[] $categoryIds
     */
    private function createFaqInCategories(array $categoryIds): FaqEntity
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setSolutionId(990011);
        $faqEntity = $this->createTrackedFaq($faqEntity);
        $this->grantPublicAccess($faqEntity);
        $this->grantGroupAccess($faqEntity, -1);

        foreach ($categoryIds as $categoryId) {
            $this->addCategoryRelation($faqEntity, $categoryId);
        }

        return $faqEntity;
    }

    private function restrictCategory(int $categoryId, int $userId, int $groupId): void
    {
        $db = $this->configuration->getDb();
        $db->query(sprintf(
            'INSERT INTO faqcategory_user (category_id, user_id) VALUES (%d, %d)',
            $categoryId,
            $userId,
        ));
        $db->query(sprintf(
            'INSERT INTO faqcategory_group (category_id, group_id) VALUES (%d, %d)',
            $categoryId,
            $groupId,
        ));
    }

    /**
     * @param int[] $categoryIds
     */
    private function cleanUpCategoryFixture(array $categoryIds, FaqEntity $faqEntity): void
    {
        $db = $this->configuration->getDb();
        $categoryList = implode(', ', $categoryIds);
        $db->query(sprintf('DELETE FROM faqcategory_user WHERE category_id IN (%s)', $categoryList));
        $db->query(sprintf('DELETE FROM faqcategory_group WHERE category_id IN (%s)', $categoryList));
        $db->query(sprintf('DELETE FROM faqcategoryrelations WHERE category_id IN (%s)', $categoryList));
        $db->query(sprintf('DELETE FROM faqdata_user WHERE record_id = %d', $faqEntity->getId()));
        $db->query(sprintf('DELETE FROM faqdata_group WHERE record_id = %d', $faqEntity->getId()));
        $this->configuration->set('security.permLevel', 'basic');
    }

    private function setPublicationWindow(FaqEntity $faqEntity, string $dateStart, string $dateEnd): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "UPDATE faqdata SET date_start = '%s', date_end = '%s' WHERE id = %d",
                $dateStart,
                $dateEnd,
                $faqEntity->getId(),
            ));
    }

    private function getFaqEntity(): FaqEntity
    {
        $faqEntity = new FaqEntity();
        $faqEntity
            ->setRevisionId(0)
            ->setLanguage('en')
            ->setStatus(FaqStatus::Published)
            ->setSticky(true)
            ->setKeywords('Keywords')
            ->setQuestion('Question')
            ->setAnswer('Answer')
            ->setAuthor('Author')
            ->setEmail('foo@bar.baz')
            ->setComment(true)
            ->setNotes('')
            ->setUpdatedDate(new DateTime());

        return $faqEntity;
    }

    private function createFaqWithSolutionId(int $solutionId, ?Faq $faq = null): FaqEntity
    {
        $faq ??= $this->faq;

        $faqEntity = $this->getFaqEntity();
        $faqEntity->setSolutionId($solutionId);
        $faqEntity = $this->createTrackedFaq($faqEntity, $faq);
        $this->addCategoryRelation($faqEntity);

        return $faqEntity;
    }

    private function createTrackedFaq(FaqEntity $faqEntity, ?Faq $faq = null): FaqEntity
    {
        $faq ??= $this->faq;

        $createdFaq = $faq->create($faqEntity);
        $this->trackFaqForCleanup($createdFaq);

        return $createdFaq;
    }

    private function trackFaqForCleanup(FaqEntity $faqEntity): void
    {
        if (is_null($faqEntity->getId())) {
            return;
        }

        $this->createdFaqs[$faqEntity->getId()] = [
            'id' => $faqEntity->getId(),
            'lang' => $faqEntity->getLanguage(),
        ];
    }

    private function addCategoryRelation(FaqEntity $faqEntity, int $categoryId = 1): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (%d, '%s', %d, '%s')",
                $categoryId,
                $this->configuration->getDb()->escape($faqEntity->getLanguage()),
                $faqEntity->getId(),
                $this->configuration->getDb()->escape($faqEntity->getLanguage()),
            ));
    }

    private function countRows(string $table, string $column, int $value): int
    {
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf('SELECT %s FROM %s WHERE %s = %d', $column, $table, $column, $value));

        return $db->numRows($result);
    }

    private function grantPublicAccess(FaqEntity $faqEntity): void
    {
        $this->grantUserAccess($faqEntity, -1);
    }

    private function grantUserAccess(FaqEntity $faqEntity, int $userId): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                'INSERT INTO faqdata_user (record_id, user_id) VALUES (%d, %d)',
                $faqEntity->getId(),
                $userId,
            ));
    }

    /**
     * Creates a real account holding the FAQ read right.
     *
     * Reading is gated on PermissionType::FAQS_VIEW for logged-in users, so a bare user id with
     * only a faqdata_user row is denied — as it would be on a real installation, where the
     * upgrade and User::createUser() are what hand out the right.
     */
    private function createReaderAccount(int $userId): void
    {
        $database = $this->configuration->getDb();

        $database->query(sprintf(
            "INSERT INTO faquser (user_id, login, session_timestamp, member_since, account_status)
             VALUES (%d, 'reader%d', 0, '20260101000000', 'active')",
            $userId,
            $userId,
        ));

        $database->query(sprintf(
            'INSERT INTO faquser_right (user_id, right_id)
             SELECT %d, right_id FROM faqright WHERE name = %s',
            $userId,
            "'" . $database->escape(PermissionType::FAQS_VIEW->value) . "'",
        ));
    }

    private function grantGroupAccess(FaqEntity $faqEntity, int $groupId): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                'INSERT INTO faqdata_group (record_id, group_id) VALUES (%d, %d)',
                $faqEntity->getId(),
                $groupId,
            ));
    }

    private function seedFaqRecord(
        int $id,
        int $solutionId,
        int $categoryId = 1,
        string $lang = 'en',
        string $active = 'yes',
        int $sticky = 0,
        int $stickyOrder = 0,
        string $question = 'Question',
        string $answer = 'Answer',
        string $keywords = 'Keywords',
        string $dateEnd = '99991231235959',
        int $visits = 1,
        bool $insertVisits = true,
        ?int $userId = -1,
        string $notes = '',
    ): void {
        $question = $this->configuration->getDb()->escape($question);
        $answer = $this->configuration->getDb()->escape($answer);
        $keywords = $this->configuration->getDb()->escape($keywords);
        $notes = $this->configuration->getDb()->escape($notes);
        $status = 'yes' === $active ? FaqStatus::Published->value : FaqStatus::Draft->value;

        $this->configuration
            ->getDb()
            ->query(sprintf(
                "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, email, comment, updated, date_start, date_end, created, notes, sticky_order)
                 VALUES (%d, '%s', %d, 0, '%s', %d, '%s', '%s', '%s', 'Author', 'author@example.com', 'y', '20260301010101', '00000000000000', '%s', '2026-03-01 01:01:01', '%s', %d)",
                $id,
                $lang,
                $solutionId,
                $status,
                $sticky,
                $keywords,
                $question,
                $answer,
                $dateEnd,
                $notes,
                $stickyOrder,
            ));
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (%d, '%s', %d, '%s')",
                $categoryId,
                $lang,
                $id,
                $lang,
            ));
        if ($insertVisits) {
            $this->configuration
                ->getDb()
                ->query(sprintf(
                    "INSERT INTO faqvisits (id, lang, visits, last_visit) VALUES (%d, '%s', %d, 20260301010101)",
                    $id,
                    $lang,
                    $visits,
                ));
        }

        if ($userId !== null) {
            $this->configuration
                ->getDb()
                ->query(sprintf('INSERT INTO faqdata_user (record_id, user_id) VALUES (%d, %d)', $id, $userId));
        }
    }

    private function resetConfigurationSingleton(): void
    {
        $reflectionProperty = new ReflectionProperty(Configuration::class, 'configuration');
        $reflectionProperty->setValue(null, null);
    }

    private function setConfigurationValue(string $key, mixed $value): void
    {
        $reflectionProperty = new ReflectionProperty(Configuration::class, 'config');
        $config = $reflectionProperty->getValue($this->configuration);
        $config[$key] = $value;
        $reflectionProperty->setValue($this->configuration, $config);
    }

    public function testIsFaqAccessibleForUserReturnsFalseForNotYetPublishedFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);
        $this->setPublicationWindow($faqEntity, '99990101000000', '99991231235959');

        $this->assertFalse($this->faq->isFaqAccessibleForUser($faqEntity->getId(), 'en'));
    }

    public function testIsFaqAccessibleForUserReturnsFalseForExpiredFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);
        $this->setPublicationWindow($faqEntity, '00000000000000', '20200101000000');

        $this->assertFalse($this->faq->isFaqAccessibleForUser($faqEntity->getId(), 'en'));
    }

    public function testIsFaqAccessibleForUserFallsBackToCurrentLanguageForEmptyLanguage(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        $this->assertTrue($this->faq->isFaqAccessibleForUser($faqEntity->getId(), ''));
    }

    public function testIsFaqEditableForUserReturnsTrueForPublicFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);
        $this->createReaderAccount(23);

        $this->faq->setUser(23);

        $this->assertTrue($this->faq->isFaqEditableForUser($faqEntity->getId(), 'en'));
    }

    /**
     * Security regression: an editor holding the global "edit FAQ" right must not be able
     * to modify a record that is restricted to another user (BOLA on PUT /faq/update).
     */
    public function testIsFaqEditableForUserReturnsFalseForFaqRestrictedToAnotherUser(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantUserAccess($faqEntity, 1);
        $this->createReaderAccount(23);

        $this->faq->setUser(23);

        $this->assertFalse($this->faq->isFaqEditableForUser($faqEntity->getId(), 'en'));
    }

    public function testIsFaqEditableForUserReturnsTrueForAuthorizedUser(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->createReaderAccount(23);
        $this->grantUserAccess($faqEntity, 23);

        $this->faq->setUser(23);

        $this->assertTrue($this->faq->isFaqEditableForUser($faqEntity->getId(), 'en'));
    }

    public function testIsFaqEditableForUserReturnsTrueForDraftFaqOfAuthorizedUser(): void
    {
        // Unlike the public read path, editors must be able to work on unpublished records.
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setStatus(FaqStatus::Draft);
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->createReaderAccount(23);
        $this->grantUserAccess($faqEntity, 23);

        $this->faq->setUser(23);

        $this->assertTrue($this->faq->isFaqEditableForUser($faqEntity->getId(), 'en'));
    }

    public function testIsFaqEditableForUserReturnsFalseForOtherLanguage(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        $this->assertFalse($this->faq->isFaqEditableForUser($faqEntity->getId(), 'de'));
    }

    public function testIsFaqEditableForUserReturnsFalseForNonExistingFaq(): void
    {
        $this->createReaderAccount(23);
        $this->faq->setUser(23);

        $this->assertFalse($this->faq->isFaqEditableForUser(987654321, 'en'));
    }

    public function testIsFaqEditableForUserRespectsGroupPermissions(): void
    {
        $this->configuration->set('security.permLevel', 'medium');
        $groupConfiguration = new Configuration($this->configuration->getDb());
        $groupConfiguration->set('security.permLevel', 'medium');
        $groupConfiguration->setLanguage($this->configuration->getLanguage());
        $faq = new Faq($groupConfiguration);

        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity, $faq)->getId());
        // Open to all users, restricted to group 7: both dimensions have to match.
        $this->grantPublicAccess($faqEntity);
        $this->grantGroupAccess($faqEntity, 7);

        $faq->setGroups([5]);
        $this->assertFalse($faq->isFaqEditableForUser($faqEntity->getId(), 'en'));

        $faq->setGroups([7]);
        $this->assertTrue($faq->isFaqEditableForUser($faqEntity->getId(), 'en'));
    }

    /**
     * @return iterable<string, array{string, array{string, string}, string}>
     */
    public static function orderNormalisationProvider(): iterable
    {
        yield 'visits' => ['visits', ['fv', 'visits'], 'fv.visits'];
        yield 'updated' => ['updated', ['fd', 'updated'], 'fd.updated'];
        yield 'created' => ['created', ['fd', 'created'], 'fd.created'];
        yield 'thema' => ['thema', ['fd', 'thema'], 'fd.thema'];
        yield 'question' => ['question', ['fd', 'thema'], 'fd.thema'];
        yield 'sticky' => ['sticky', ['fd', 'sticky'], 'fd.id'];
        yield 'sticky order' => ['sticky_order', ['fd', 'sticky_order'], 'fd.id'];
        yield 'qualified column' => ['fd.updated', ['fd', 'id'], 'fd.updated'];
        yield 'injection attempt' => ['id; DROP TABLE faqdata', ['fd', 'id'], 'fd.id'];
    }

    /**
     * @param array{string, string} $categoryOrder
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('orderNormalisationProvider')]
    public function testOrderColumnsAreNormalisedToKnownColumns(
        string $requested,
        array $categoryOrder,
        string $faqOrderBy,
    ): void {
        $this->assertSame($categoryOrder, new \ReflectionMethod(Faq::class, 'normalizeCategoryOrder')->invoke(
            $this->faq,
            $requested,
        ));
        $this->assertSame($faqOrderBy, new \ReflectionMethod(Faq::class, 'normalizeFaqOrderBy')->invoke(
            $this->faq,
            $requested,
        ));
    }

    public function testGetFaqsDataByCategoryIdShufflesTheItemsWhenRandomSortIsEnabled(): void
    {
        $this->configuration->set('records.randomSort', true);
        $this->seedFaqRecord(id: 5301, solutionId: 7301, categoryId: 301, question: 'Random One');
        $this->seedFaqRecord(id: 5302, solutionId: 7302, categoryId: 301, question: 'Random Two');

        $data = $this->faq->getFaqsDataByCategoryId(301);

        $this->assertCount(2, $data['items']);
        $anchors = implode(' ', array_column($data['items'], 'anchor'));
        $this->assertStringContainsString('Random One', $anchors);
        $this->assertStringContainsString('Random Two', $anchors);
    }

    public function testGetStatusReturnsTheStoredStatus(): void
    {
        $this->seedFaqRecord(id: 5303, solutionId: 7303, active: 'yes');
        $this->seedFaqRecord(id: 5304, solutionId: 7304, active: 'no');

        $this->assertSame(FaqStatus::Published, $this->faq->getStatus(5303, 'en'));
        $this->assertSame(FaqStatus::Draft, $this->faq->getStatus(5304, 'en'));
    }

    public function testGetAllFaqsSupportsEverySortingType(): void
    {
        $this->seedFaqRecord(id: 5305, solutionId: 7305, categoryId: 305, question: 'Charlie');
        $this->seedFaqRecord(id: 5306, solutionId: 7306, categoryId: 305, question: 'Alpha');
        $this->seedFaqRecord(id: 5307, solutionId: 7307, categoryId: 306, question: 'Bravo');
        $condition = ['fd.id' => ['5305', '5306', '5307']];

        $sortingTypes = [
            Faq::SORTING_TYPE_CATID_FAQID,
            Faq::SORTING_TYPE_FAQTITLE_FAQID,
            Faq::SORTING_TYPE_DATE_FAQID,
            Faq::SORTING_TYPE_AUTHOR,
            Faq::SORTING_TYPE_UPDATED,
            Faq::SORTING_TYPE_CREATED,
            Faq::SORTING_TYPE_NONE,
        ];
        foreach ($sortingTypes as $sortingType) {
            $this->faq->faqRecords = [];
            $this->faq->getAllFaqs($sortingType, $condition, 'DESC');

            $this->assertCount(3, $this->faq->faqRecords, 'Sorting type ' . $sortingType . ' loads every record');
        }

        $this->faq->faqRecords = [];
        $this->faq->getAllFaqs(Faq::SORTING_TYPE_FAQTITLE_FAQID, $condition, 'ASC');

        $this->assertSame(['Alpha', 'Charlie', 'Bravo'], array_column($this->faq->faqRecords, 'title'));
    }

    public function testDeleteRemovesTheAttachmentsOfTheFaq(): void
    {
        $this->seedFaqRecord(id: 5401, solutionId: 7401, question: 'FAQ with attachment');

        // Attachments read their metadata through the Database singleton; point it at the private copy.
        $databaseDriver = new ReflectionProperty(Database::class, 'databaseDriver');
        $databaseType = new ReflectionProperty(Database::class, 'dbType');
        $previousDriver = $databaseDriver->getValue();
        $previousType = $databaseType->getValue();
        $previousFactoryState = [];
        foreach (['defaultKey', 'storageType', 'encryptionEnabled'] as $name) {
            $previousFactoryState[$name] = new ReflectionProperty(AttachmentFactory::class, $name)->getValue();
        }

        $storageRoot = sys_get_temp_dir() . '/pmf-faq-attachment-' . bin2hex(random_bytes(6));
        $sourceFile = tempnam(sys_get_temp_dir(), 'pmf-faq-attachment-src-');
        $this->assertNotFalse($sourceFile);
        file_put_contents($sourceFile, 'attachment payload');

        try {
            $databaseDriver->setValue(null, $this->configuration->getDb());
            $databaseType->setValue(null, 'sqlite3');
            $this->configuration->set('storage.type', 'filesystem');
            $this->configuration->set('storage.filesystem.root', $storageRoot);
            AttachmentFactory::init('', false, AttachmentStorageType::FILESYSTEM->value);

            $attachment = AttachmentFactory::create();
            $attachment->setRecordId(5401);
            $attachment->setRecordLang('en');
            $this->assertTrue($attachment->save($sourceFile, 'manual.txt'));
            $this->assertSame(1, $this->countAttachmentRows(5401));
            $this->assertCount(1, $this->storedFiles($storageRoot));

            $this->assertTrue($this->faq->delete(5401, 'en'));

            $this->assertFalse($this->faq->hasTranslation(5401, 'en'));
            $this->assertSame(0, $this->countAttachmentRows(5401));
            $this->assertSame([], $this->storedFiles($storageRoot));
        } finally {
            foreach ($previousFactoryState as $name => $value) {
                new ReflectionProperty(AttachmentFactory::class, $name)->setValue(null, $value);
            }

            $databaseDriver->setValue(null, $previousDriver);
            $databaseType->setValue(null, $previousType);
            new Filesystem()->remove([$storageRoot, $sourceFile]);
        }
    }

    public function testDeleteRemovesTheElasticsearchDocumentWhenElasticsearchIsEnabled(): void
    {
        $this->seedFaqRecord(id: 5402, solutionId: 7402, question: 'Indexed FAQ');
        $this->configuration->set('search.enableElasticsearch', true);
        $this->setConfigurationValue('search.enableElasticsearch', true);

        $httpClient = new class implements ClientInterface {
            /** @var list<RequestInterface> */
            public array $requests = [];

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;

                return new Response(
                    200,
                    ['X-Elastic-Product' => 'Elasticsearch', 'Content-Type' => 'application/json'],
                    '{"result":"deleted"}',
                );
            }
        };
        $this->configuration->setElasticsearch(
            ClientBuilder::create()->setHosts(['http://localhost:9200'])->setHttpClient($httpClient)->build(),
        );

        $elasticsearchConfigFile = tempnam(sys_get_temp_dir(), 'pmf-faq-elasticsearch-');
        $this->assertNotFalse($elasticsearchConfigFile);
        file_put_contents(
            $elasticsearchConfigFile,
            "<?php\n\$PMF_ES = ['hosts' => ['http://localhost:9200'], 'index' => 'faq-index'];\n",
        );
        try {
            $this->configuration->setElasticsearchConfig(new ElasticsearchConfiguration($elasticsearchConfigFile));
        } finally {
            // nosemgrep: php.lang.security.unlink-use.unlink-use - temp file created above
            unlink($elasticsearchConfigFile);
        }

        $this->assertTrue($this->faq->delete(5402, 'en'));

        $this->assertFalse($this->faq->hasTranslation(5402, 'en'));
        $this->assertCount(1, $httpClient->requests);
        $this->assertSame('DELETE', $httpClient->requests[0]->getMethod());
        $this->assertSame('/faq-index/_doc/7402', $httpClient->requests[0]->getUri()->getPath());
    }

    private function countAttachmentRows(int $recordId): int
    {
        $db = $this->configuration->getDb();
        $row = $db->fetchArray($db->query(sprintf(
            'SELECT COUNT(*) AS n FROM faqattachment WHERE record_id = %d',
            $recordId,
        )));

        return (int) ($row['n'] ?? 0);
    }

    /**
     * @return list<string>
     */
    private function storedFiles(string $storageRoot): array
    {
        if (!is_dir($storageRoot)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $storageRoot,
            \FilesystemIterator::SKIP_DOTS,
        ));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
