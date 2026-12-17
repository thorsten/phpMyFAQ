<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use phpMyFAQ\Attachment\AttachmentFactory;
use phpMyFAQ\Attachment\AttachmentService;
use phpMyFAQ\CategoryAccessTestTrait;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\AttachmentStorageType;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Faq;
use phpMyFAQ\Faq\Permission;
use phpMyFAQ\Language;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[CoversClass(AttachmentController::class)]
#[UsesNamespace('phpMyFAQ')]
final class AttachmentControllerTest extends TestCase
{
    use CategoryAccessTestTrait;

    private string $databasePath;
    private Sqlite3 $dbHandle;
    private Configuration $configuration;
    private ?Configuration $previousConfiguration = null;
    private mixed $previousAttachmentStorageType = null;
    private mixed $previousAttachmentEncryptionEnabled = null;
    private mixed $previousAttachmentDefaultKey = null;

    /** @var list<string> */
    private array $createdFiles = [];

    /** @var list<int> */
    private array $createdAttachmentIds = [];

    /** @var list<int> */
    private array $createdFaqIds = [];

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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-frontend-attachment-');
        self::assertNotFalse($databasePath);
        self::assertTrue(copy(PMF_TEST_DIR . '/test.db', $databasePath));
        $this->databasePath = $databasePath;

        $this->dbHandle = new Sqlite3();
        $this->dbHandle->connect($databasePath, '', '');
        $this->configuration = new Configuration($this->dbHandle);
        $configurationProperty->setValue(null, $this->configuration);

        $this->initializeDatabaseStatics($this->dbHandle);
        $this->initializeLanguage();
        $this->backupAttachmentFactoryState();
        $this->setAttachmentFactoryState();
    }

    protected function tearDown(): void
    {
        foreach ($this->createdAttachmentIds as $attachmentId) {
            $this->dbHandle->query(sprintf('DELETE FROM faqattachment WHERE id = %d', $attachmentId));
        }

        foreach ($this->createdFaqIds as $faqId) {
            $this->dbHandle->query(sprintf('DELETE FROM faqdata WHERE id = %d', $faqId));
            $this->dbHandle->query(sprintf('DELETE FROM faqdata_user WHERE record_id = %d', $faqId));
            $this->dbHandle->query(sprintf('DELETE FROM faqdata_group WHERE record_id = %d', $faqId));
            $this->dbHandle->query(sprintf('DELETE FROM faqcategoryrelations WHERE record_id = %d', $faqId));
        }

        foreach (array_reverse($this->createdFiles) as $path) {
            if (is_file($path)) {
                unlink($path);
            }

            $directory = dirname($path);
            $attachmentsRoot = $this->getAttachmentsRoot();
            while (str_starts_with($directory, $attachmentsRoot) && $directory !== $attachmentsRoot) {
                if (!is_dir($directory) || scandir($directory) !== ['.', '..']) {
                    break;
                }

                rmdir($directory);
                $directory = dirname($directory);
            }
        }

        $this->restoreAttachmentFactoryState();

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

        if (is_file($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();
    }

    /**
     * @throws \Exception
     */
    public function testIndexReturnsErrorPageWhenAttachmentIdIsInvalid(): void
    {
        $controller = $this->createController();

        $response = $controller->index(new Request([], [], ['attachmentId' => 'invalid']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString(
            Translation::get(key: 'msgAttachmentInvalid'),
            (string) $response->getContent(),
        );
    }

    /**
     * @throws \Exception
     */
    public function testIndexReturnsErrorPageWhenAttachmentDoesNotExist(): void
    {
        $this->enableGuestDownloads();
        $controller = $this->createController();

        $response = $controller->index(new Request([], [], ['attachmentId' => '999999']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString(
            Translation::get(key: 'msgAttachmentInvalid'),
            (string) $response->getContent(),
        );
    }

    /**
     * @throws \Exception
     */
    public function testIndexReturnsErrorPageWhenAttachmentLookupThrowsException(): void
    {
        $this->enableGuestDownloads();

        $reflection = new \ReflectionClass(AttachmentFactory::class);
        $storageTypeProperty = $reflection->getProperty('storageType');
        $storageTypeProperty->setValue(null, 999);

        $controller = $this->createController();
        $response = $controller->index(new Request([], [], ['attachmentId' => '1']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString(
            Translation::get(key: 'msgAttachmentInvalid'),
            (string) $response->getContent(),
        );
    }

    /**
     * The controller constructor re-initialises the AttachmentFactory from the configuration,
     * so the unknown storage type has to be injected after construction to reach the lookup.
     *
     * @throws \Exception
     */
    public function testIndexRendersAttachmentExceptionMessageWhenLookupFails(): void
    {
        $this->enableGuestDownloads();
        $controller = $this->createController();

        $reflection = new \ReflectionClass(AttachmentFactory::class);
        $storageTypeProperty = $reflection->getProperty('storageType');
        $storageTypeProperty->setValue(null, 999);

        $response = $controller->index(new Request([], [], ['attachmentId' => '1']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString(
            Translation::get(key: 'msgAttachmentInvalid') . ' (Unknown attachment storage type)',
            (string) $response->getContent(),
        );
    }

    /**
     * @throws \Exception
     */
    public function testIndexStreamsPdfAttachmentInline(): void
    {
        $attachmentId = $this->seedAttachment(900001, 'manual.pdf', 'application/pdf', '%PDF-test attachment');
        $this->enableGuestDownloads();
        $attachmentService = new AttachmentService(
            $this->configuration,
            new CurrentUser($this->configuration),
            new Permission($this->configuration),
            new Faq($this->configuration),
        );
        self::assertTrue((bool) $this->configuration->get('records.allowDownloadsForGuests'));
        $attachment = $attachmentService->getAttachment($attachmentId);
        self::assertSame(1, $attachment->getRecordId());
        self::assertTrue($attachmentService->canDownloadAttachment($attachment));

        $controller = $this->createController();

        ob_start();
        $response = $controller->index(new Request([], [], ['attachmentId' => (string) $attachmentId]));
        $outputWhileHandling = (string) ob_get_clean();

        // The controller hands the download to the kernel instead of sending it itself and
        // returning an HTML page that would be appended to the file.
        self::assertSame('', $outputWhileHandling);
        self::assertInstanceOf(\Symfony\Component\HttpFoundation\StreamedResponse::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringStartsWith('inline;', (string) $response->headers->get('Content-Disposition'));
    }

    /**
     * @throws \Exception
     */
    public function testIndexStreamsNonPdfAttachmentAsDownload(): void
    {
        $attachmentId = $this->seedAttachment(900002, 'notes.txt', 'text/plain', 'plain-text attachment');
        $this->enableGuestDownloads();
        $attachmentService = new AttachmentService(
            $this->configuration,
            new CurrentUser($this->configuration),
            new Permission($this->configuration),
            new Faq($this->configuration),
        );
        self::assertTrue((bool) $this->configuration->get('records.allowDownloadsForGuests'));
        $attachment = $attachmentService->getAttachment($attachmentId);
        self::assertSame(1, $attachment->getRecordId());
        self::assertTrue($attachmentService->canDownloadAttachment($attachment));

        $controller = $this->createController();

        ob_start();
        $response = $controller->index(new Request([], [], ['attachmentId' => (string) $attachmentId]));
        $outputWhileHandling = (string) ob_get_clean();

        // The controller hands the download to the kernel instead of sending it itself and
        // returning an HTML page that would be appended to the file.
        self::assertSame('', $outputWhileHandling);
        self::assertInstanceOf(\Symfony\Component\HttpFoundation\StreamedResponse::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
    }

    /**
     * Regression: an attachment of a draft FAQ was downloadable although the FAQ
     * itself answered with 404 - the download path never looked at the parent
     * record's publication state. The per-record ACL is wide open here, so the
     * only thing standing between the requester and the file is the draft status.
     *
     * @throws \Exception
     */
    public function testIndexDeniesDownloadWhenParentFaqIsDraft(): void
    {
        $faqId = $this->seedFaq(900010, FaqStatus::Draft);
        $attachmentId = $this->seedAttachment(900004, 'canary.txt', 'text/plain', 'PMF-DRAFT-CANARY', $faqId);
        $this->enableGuestDownloads();

        $controller = $this->createController();

        ob_start();
        $response = $controller->index(new Request([], [], ['attachmentId' => (string) $attachmentId]));
        $streamedOutput = (string) ob_get_clean();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('', $streamedOutput);
        self::assertStringContainsString(
            Translation::get(key: 'msgAttachmentInvalid'),
            (string) $response->getContent(),
        );
        self::assertStringNotContainsString('PMF-DRAFT-CANARY', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testIndexStreamsDownloadWhenParentFaqIsPublished(): void
    {
        $faqId = $this->seedFaq(900011, FaqStatus::Published);
        $attachmentId = $this->seedAttachment(900005, 'public.txt', 'text/plain', 'PMF-PUBLISHED-CANARY', $faqId);
        $this->enableGuestDownloads();

        $controller = $this->createController();

        $response = $controller->index(new Request([], [], ['attachmentId' => (string) $attachmentId]));

        self::assertInstanceOf(\Symfony\Component\HttpFoundation\StreamedResponse::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        ob_start();
        $response->sendContent();
        $streamedOutput = (string) ob_get_clean();

        // Exactly the file: no HTML page after it.
        self::assertSame('PMF-PUBLISHED-CANARY', $streamedOutput);
    }

    /**
     * @throws \Exception
     */
    public function testDownloadResponseSetsNosniffHeader(): void
    {
        $attachmentId = $this->seedAttachment(900003, 'policy.txt', 'text/plain', 'plain-text attachment');
        $this->enableGuestDownloads();
        $attachmentService = new AttachmentService(
            $this->configuration,
            new CurrentUser($this->configuration),
            new Permission($this->configuration),
            new Faq($this->configuration),
        );
        $attachment = $attachmentService->getAttachment($attachmentId);

        $controller = $this->createController();
        $response = $controller->createDownloadResponse($attachment);

        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame('text/plain', $response->headers->get('Content-Type'));
        self::assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
    }

    private function createController(): AttachmentController
    {
        $this->enableGuestDownloads();
        $controller = new AttachmentController(new Permission($this->configuration), new Faq($this->configuration));

        $configurationProperty = new \ReflectionProperty($controller, 'configuration');
        $configurationProperty->setValue($controller, $this->configuration);

        $currentUserProperty = new \ReflectionProperty($controller, 'currentUser');
        $currentUserProperty->setValue($controller, new CurrentUser($this->configuration));

        return $controller;
    }

    private function enableGuestDownloads(): void
    {
        $this->dbHandle->query(
            "UPDATE faqconfig SET config_value = 'true' WHERE config_name = 'records.allowDownloadsForGuests'",
        );
        $this->dbHandle->query(
            "UPDATE faqconfig SET config_value = 'false' WHERE config_name = 'security.enableLoginOnly'",
        );
        $this->dbHandle->query("UPDATE faqconfig SET config_value = 'filesystem' WHERE config_name = 'storage.type'");

        $this->overrideConfigurationValues([
            'records.allowDownloadsForGuests' => 'true',
            'security.enableLoginOnly' => 'false',
            'storage.type' => 'filesystem',
        ]);
    }

    private function initializeLanguage(): void
    {
        $language = new Language($this->configuration, new Session(new MockArraySessionStorage()));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);
        Language::$language = 'en';
    }

    private function initializeDatabaseStatics(Sqlite3 $dbHandle): void
    {
        $databaseReflection = new \ReflectionClass(Database::class);
        $databaseDriverProperty = $databaseReflection->getProperty('databaseDriver');
        $databaseDriverProperty->setValue(null, $dbHandle);
        $dbTypeProperty = $databaseReflection->getProperty('dbType');
        $dbTypeProperty->setValue(null, 'sqlite3');
        Database::setTablePrefix('');
    }

    /**
     * @param array<string, mixed> $values
     */
    private function overrideConfigurationValues(array $values): void
    {
        $reflection = new \ReflectionClass(Configuration::class);
        $configProperty = $reflection->getProperty('config');
        $config = $configProperty->getValue($this->configuration);
        self::assertIsArray($config);
        $configProperty->setValue($this->configuration, array_merge($config, $values));
    }

    private function backupAttachmentFactoryState(): void
    {
        $reflection = new \ReflectionClass(AttachmentFactory::class);

        $storageTypeProperty = $reflection->getProperty('storageType');
        $this->previousAttachmentStorageType = $storageTypeProperty->getValue();

        $encryptionEnabledProperty = $reflection->getProperty('encryptionEnabled');
        $this->previousAttachmentEncryptionEnabled = $encryptionEnabledProperty->getValue();

        $defaultKeyProperty = $reflection->getProperty('defaultKey');
        $this->previousAttachmentDefaultKey = $defaultKeyProperty->getValue();
    }

    private function setAttachmentFactoryState(): void
    {
        $reflection = new \ReflectionClass(AttachmentFactory::class);

        $storageTypeProperty = $reflection->getProperty('storageType');
        $storageTypeProperty->setValue(null, AttachmentStorageType::FILESYSTEM->value);

        $encryptionEnabledProperty = $reflection->getProperty('encryptionEnabled');
        $encryptionEnabledProperty->setValue(null, false);

        $defaultKeyProperty = $reflection->getProperty('defaultKey');
        $defaultKeyProperty->setValue(null, '');
    }

    private function restoreAttachmentFactoryState(): void
    {
        $reflection = new \ReflectionClass(AttachmentFactory::class);

        $storageTypeProperty = $reflection->getProperty('storageType');
        $storageTypeProperty->setValue(null, $this->previousAttachmentStorageType);

        $encryptionEnabledProperty = $reflection->getProperty('encryptionEnabled');
        $encryptionEnabledProperty->setValue(null, $this->previousAttachmentEncryptionEnabled);

        $defaultKeyProperty = $reflection->getProperty('defaultKey');
        $defaultKeyProperty->setValue(null, $this->previousAttachmentDefaultKey);
    }

    /**
     * Inserts a FAQ record in English with an "open to all users and groups" ACL,
     * so that only the given publication status decides its visibility.
     */
    private function seedFaq(int $faqId, FaqStatus $faqStatus): int
    {
        $this->createdFaqIds[] = $faqId;

        $query = sprintf(
            "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, email, comment, updated, date_start, date_end, created, notes, sticky_order)
            VALUES (%d, 'en', %d, 0, '%s', 0, '', 'Question', 'Answer', 'Author', 'author@example.org', 'n', '%s', '00000000000000', '99991231235959', '%s', '', 0)",
            $faqId,
            $faqId + 1000,
            $this->dbHandle->escape($faqStatus->value),
            date('YmdHis'),
            date('Y-m-d H:i:s'),
        );
        $this->dbHandle->query($query);
        $this->dbHandle->query(sprintf('INSERT INTO faqdata_user (record_id, user_id) VALUES (%d, -1)', $faqId));
        $this->dbHandle->query(sprintf('INSERT INTO faqdata_group (record_id, group_id) VALUES (%d, -1)', $faqId));
        $this->placeFaqInPublicCategory($this->dbHandle, $faqId);

        return $faqId;
    }

    private function seedAttachment(
        int $attachmentId,
        string $filename,
        string $mimeType,
        string $contents,
        int $recordId = 1,
    ): int {
        $realHash = md5($contents);
        $virtualHash = $realHash;
        $storagePath = $this->buildStoragePath($realHash);
        $absolutePath = $this->getAttachmentsRoot() . '/0/attachments/' . $storagePath;

        $directory = dirname($absolutePath);
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        file_put_contents($absolutePath, $contents);

        $this->createdFiles[] = $absolutePath;
        $this->createdAttachmentIds[] = $attachmentId;

        $query = sprintf(
            "INSERT INTO faqattachment (id, record_id, record_lang, real_hash, virtual_hash, password_hash, filename, filesize, encrypted, mime_type)
            VALUES (%d, %d, 'en', '%s', '%s', '', '%s', %d, 0, '%s')",
            $attachmentId,
            $recordId,
            $this->dbHandle->escape($realHash),
            $this->dbHandle->escape($virtualHash),
            $this->dbHandle->escape($filename),
            strlen($contents),
            $this->dbHandle->escape($mimeType),
        );
        $this->dbHandle->query($query);

        // canDownloadAttachment() enforces the FAQ record's per-user AND per-group ACL
        // (security.permLevel is "medium" in test.db) before the guest-downloads flag
        // is even considered, so record_id 1 needs explicit "open to all" grants on
        // both - it has no faqdata row of its own in test.db.
        $this->dbHandle->query('INSERT OR IGNORE INTO faqdata_user (record_id, user_id) VALUES (1, -1)');
        $this->dbHandle->query('INSERT OR IGNORE INTO faqdata_group (record_id, group_id) VALUES (1, -1)');

        return $attachmentId;
    }

    private function buildStoragePath(string $virtualHash): string
    {
        return implode('/', [
            substr($virtualHash, 0, 5),
            substr($virtualHash, 5, 5),
            substr($virtualHash, 10, 5),
            substr($virtualHash, 15),
        ]);
    }

    private function getAttachmentsRoot(): string
    {
        if (defined('PMF_ATTACHMENTS_DIR') && PMF_ATTACHMENTS_DIR !== false) {
            return rtrim((string) PMF_ATTACHMENTS_DIR, '/');
        }

        return PMF_ROOT_DIR . '/content/user/attachments';
    }
}
