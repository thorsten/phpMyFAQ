<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use phpMyFAQ\CategoryAccessTestTrait;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Faq;
use phpMyFAQ\Language;
use phpMyFAQ\Strings;
use phpMyFAQ\Tags;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[CoversClass(PdfController::class)]
#[UsesNamespace('phpMyFAQ')]
final class PdfControllerTest extends TestCase
{
    use CategoryAccessTestTrait;

    private string $databasePath;
    private Sqlite3 $dbHandle;
    private ?Configuration $previousConfiguration = null;
    private mixed $previousAttachmentStorageType = null;
    private mixed $previousAttachmentEncryptionEnabled = null;
    private mixed $previousAttachmentDefaultKey = null;

    protected function setUp(): void
    {
        parent::setUp();

        Strings::init('en');
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $configurationReflection = new \ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $this->previousConfiguration = $configurationProperty->getValue();

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-frontend-pdf-');
        self::assertNotFalse($databasePath);
        self::assertTrue(copy(PMF_TEST_DIR . '/test.db', $databasePath));
        $this->databasePath = $databasePath;

        $this->dbHandle = new Sqlite3();
        $this->dbHandle->connect($this->databasePath, '', '');
        $configuration = new Configuration($this->dbHandle);
        $configurationProperty->setValue(null, $configuration);

        Database::setTablePrefix('');
        $databaseReflection = new \ReflectionClass(Database::class);
        $databaseDriverProperty = $databaseReflection->getProperty('databaseDriver');
        $databaseDriverProperty->setValue(null, $this->dbHandle);
        $dbTypeProperty = $databaseReflection->getProperty('dbType');
        $dbTypeProperty->setValue(null, 'sqlite3');

        $language = new Language($configuration, new Session(new MockArraySessionStorage()));
        $language->setLanguageFromConfiguration('en');
        $configuration->setLanguage($language);

        $attachmentFactoryReflection = new \ReflectionClass(\phpMyFAQ\Attachment\AttachmentFactory::class);
        $storageTypeProperty = $attachmentFactoryReflection->getProperty('storageType');
        $encryptionEnabledProperty = $attachmentFactoryReflection->getProperty('encryptionEnabled');
        $defaultKeyProperty = $attachmentFactoryReflection->getProperty('defaultKey');
        $this->previousAttachmentStorageType = $storageTypeProperty->getValue();
        $this->previousAttachmentEncryptionEnabled = $encryptionEnabledProperty->getValue();
        $this->previousAttachmentDefaultKey = $defaultKeyProperty->getValue();
    }

    protected function tearDown(): void
    {
        $configurationReflection = new \ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $configurationProperty->setValue(null, $this->previousConfiguration);

        $this->dbHandle->close();
        $databaseReflection = new \ReflectionClass(Database::class);
        $databaseDriverProperty = $databaseReflection->getProperty('databaseDriver');
        $databaseDriverProperty->setValue(null, null);
        $dbTypeProperty = $databaseReflection->getProperty('dbType');
        $dbTypeProperty->setValue(null, '');
        Database::setTablePrefix('');

        $attachmentFactoryReflection = new \ReflectionClass(\phpMyFAQ\Attachment\AttachmentFactory::class);
        $storageTypeProperty = $attachmentFactoryReflection->getProperty('storageType');
        $encryptionEnabledProperty = $attachmentFactoryReflection->getProperty('encryptionEnabled');
        $defaultKeyProperty = $attachmentFactoryReflection->getProperty('defaultKey');
        $storageTypeProperty->setValue(null, $this->previousAttachmentStorageType);
        $encryptionEnabledProperty->setValue(null, $this->previousAttachmentEncryptionEnabled);
        $defaultKeyProperty->setValue(null, $this->previousAttachmentDefaultKey);

        if (is_file($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();
    }

    /**
     * @throws \Exception
     */
    public function testIndexRedirectsWhenParametersAreInvalid(): void
    {
        $controller = new PdfController(
            new Faq(Configuration::getConfigurationInstance()),
            new Tags(Configuration::getConfigurationInstance()),
        );

        $response = $controller->index(
            new Request(
                [],
                [],
                [
                    'categoryId' => 'not-an-int',
                    'faqId' => 'also-invalid',
                    'faqLanguage' => 'en',
                ],
            ),
        );

        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        self::assertSame(
            Configuration::getConfigurationInstance()->getDefaultUrl(),
            $response->headers->get('Location'),
        );
    }

    /**
     * @throws \Exception
     */
    public function testIndexReturnsPdfResponseForValidFaq(): void
    {
        $configuration = Configuration::getConfigurationInstance();
        $configurationReflection = new \ReflectionClass(Configuration::class);
        $configProperty = $configurationReflection->getProperty('config');
        $config = $configProperty->getValue($configuration);
        self::assertIsArray($config);
        $config['records.disableAttachments'] = true;
        $configProperty->setValue($configuration, $config);

        $this->seedFaqRow(faqId: 1);

        $response = $this->requestPdf(faqId: 1);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testIndexReturnsPdfResponseWhenAttachmentLookupIsEnabled(): void
    {
        // Any later lookup of a missing key reloads the whole config from the database, which
        // would silently revert an in-memory override; persist the flag in the private copy.
        self::assertTrue(Configuration::getConfigurationInstance()->set('records.disableAttachments', 'false'));

        $this->seedFaqRow(faqId: 1);

        $response = $this->requestPdf(faqId: 1);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testIndexReturnsPdfResponseWhenAttachmentLookupThrowsException(): void
    {
        // Any later lookup of a missing key reloads the whole config from the database, which
        // would silently revert an in-memory override; persist the flag in the private copy.
        self::assertTrue(Configuration::getConfigurationInstance()->set('records.disableAttachments', 'false'));

        // The controller re-initializes the attachment factory from the configuration, so the
        // unknown storage type has to come from there to make the attachment lookup throw.
        self::assertTrue(Configuration::getConfigurationInstance()->set('records.attachmentsStorageType', '999'));

        $this->seedFaqRow(faqId: 1);
        $this->seedAttachmentRow(990001);

        $response = $this->requestPdf(faqId: 1);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testIndexReturnsNotFoundForInactiveFaq(): void
    {
        $this->seedFaqRow(faqId: 990101, status: 'draft');

        $response = $this->requestPdf(faqId: 990101);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testIndexReturnsNotFoundForReviewFaq(): void
    {
        $this->seedFaqRow(faqId: 990103, status: 'review');

        $response = $this->requestPdf(faqId: 990103);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testIndexReturnsNotFoundForExpiredFaq(): void
    {
        $this->seedFaqRow(faqId: 990102, dateEnd: '20200101000000');

        $response = $this->requestPdf(faqId: 990102);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testIndexReturnsNotFoundForFaqBeforeItsPublicationDate(): void
    {
        $this->seedFaqRow(faqId: 990103, dateStart: '29991231235959');

        $response = $this->requestPdf(faqId: 990103);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    /**
     * Regression guard: getFaq() signals "you may not read this" by leaving the record at
     * its defaults, which carry solution_id 42 and an access-denied body. Exporting that
     * placeholder as a PDF told an enumerator the id was worth probing.
     *
     * @throws \Exception
     */
    public function testIndexReturnsNotFoundForFaqTheRequesterMayNotRead(): void
    {
        $response = $this->requestPdf(faqId: 990199);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    /**
     * The link names the category: a FAQ that is public in one category is not exported under
     * a category restricted to another user.
     *
     * @throws \Exception
     */
    public function testIndexReturnsNotFoundUnderACategoryTheRequesterMayNotEnter(): void
    {
        $this->seedFaqRow(faqId: 1);
        $this->dbHandle->query(
            "INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (2, 'en', 1, 'en')",
        );
        $this->grantCategoryAccess($this->dbHandle, 2, userId: 5);

        self::assertSame(Response::HTTP_OK, $this->requestPdf(faqId: 1)->getStatusCode());
        self::assertSame(Response::HTTP_NOT_FOUND, $this->requestPdf(faqId: 1, categoryId: 2)->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testIndexReturnsNotFoundUnderACategoryTheFaqIsNotListedIn(): void
    {
        $this->seedFaqRow(faqId: 1);

        self::assertSame(Response::HTTP_NOT_FOUND, $this->requestPdf(faqId: 1, categoryId: 4711)->getStatusCode());
    }

    /**
     * Seeds a guest-readable FAQ. Defaults describe a published record; individual
     * tests override whatever makes their record non-public.
     */
    /**
     * The route names the translation to export; the UI language (English here) must not
     * decide which one is rendered.
     *
     * @throws \Exception
     */
    public function testIndexReturnsNotFoundForATranslationThatDoesNotExist(): void
    {
        $this->seedFaqRow(faqId: 1);

        $response = $this->requestPdf(faqId: 1, faqLanguage: 'de');

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    private function seedFaqRow(
        int $faqId,
        string $status = 'published',
        string $dateStart = '00000000000000',
        string $dateEnd = '99991231235959',
    ): void {
        $this->dbHandle->query(sprintf('DELETE FROM faqdata WHERE id = %d', $faqId));
        $this->dbHandle->query(sprintf('DELETE FROM faqdata_user WHERE record_id = %d', $faqId));
        $this->dbHandle->query(sprintf('DELETE FROM faqdata_group WHERE record_id = %d', $faqId));
        $this->dbHandle->query(sprintf('DELETE FROM faqcategoryrelations WHERE record_id = %d', $faqId));

        $this->dbHandle->query(sprintf(
            "INSERT INTO faqdata
                (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content,
                 author, email, comment, updated, date_start, date_end, notes)
             VALUES
                (%d, 'en', %d, 0, '%s', 0, 'secret keyword', 'Unreleased product name', 'Draft answer body',
                 'Draft Author', 'draft@example.org', 'n', '20260101120000', '%s', '%s', 'internal notes')",
            $faqId,
            $faqId,
            $status,
            $dateStart,
            $dateEnd,
        ));
        $this->dbHandle->query(sprintf('INSERT INTO faqdata_user (record_id, user_id) VALUES (%d, -1)', $faqId));
        $this->dbHandle->query(sprintf('INSERT INTO faqdata_group (record_id, group_id) VALUES (%d, -1)', $faqId));
        $this->dbHandle->query(sprintf(
            "INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang)
             VALUES (1, 'en', %d, 'en')",
            $faqId,
        ));
        $this->grantCategoryAccess($this->dbHandle, 1);
    }

    private function requestPdf(int $faqId, int $categoryId = 1, string $faqLanguage = 'en'): Response
    {
        $configuration = Configuration::getConfigurationInstance();
        $controller = new PdfController(new Faq($configuration), new Tags($configuration));

        return $controller->index(
            new Request(
                [],
                [],
                [
                    'categoryId' => (string) $categoryId,
                    'faqId' => (string) $faqId,
                    'faqLanguage' => $faqLanguage,
                ],
            ),
        );
    }

    private function seedAttachmentRow(int $attachmentId): void
    {
        $this->dbHandle->query(sprintf('DELETE FROM faqattachment WHERE id = %d', $attachmentId));
        $this->dbHandle->query(sprintf(
            "INSERT INTO faqattachment
                (id, record_id, record_lang, real_hash, virtual_hash, password_hash, filename, filesize, encrypted, mime_type)
             VALUES
                (%d, 1, 'en', '11111111111111111111111111111111', '22222222222222222222222222222222', NULL, 'manual.pdf', 16, 0, 'application/pdf')",
            $attachmentId,
        ));
    }
}
