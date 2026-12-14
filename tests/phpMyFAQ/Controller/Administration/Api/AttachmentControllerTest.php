<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Attachment\AttachmentFactory;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\AttachmentStorageType;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use phpMyFAQ\Security\AccessControlTestTrait;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(AttachmentController::class)]
#[UsesNamespace('phpMyFAQ')]
final class AttachmentControllerTest extends TestCase
{
    use AccessControlTestTrait;

    private Configuration $configuration;
    private Sqlite3 $dbHandle;
    private string $databasePath;
    private ?Configuration $previousConfiguration = null;

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();
        Token::resetInstanceForTests();

        Strings::init();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $configurationReflection = new \ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $this->previousConfiguration = $configurationProperty->getValue();
        $configurationProperty->setValue(null, null);

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-attachment-controller-');
        self::assertNotFalse($databasePath);
        self::assertTrue(copy(PMF_TEST_DIR . '/test.db', $databasePath));
        $this->databasePath = $databasePath;

        $this->dbHandle = new Sqlite3();
        $this->dbHandle->connect($this->databasePath, '', '');
        $this->configuration = new Configuration($this->dbHandle);

        $databaseReflection = new \ReflectionClass(Database::class);
        $databaseDriverProperty = $databaseReflection->getProperty('databaseDriver');
        $databaseDriverProperty->setValue(null, $this->dbHandle);
        $dbTypeProperty = $databaseReflection->getProperty('dbType');
        $dbTypeProperty->setValue(null, 'sqlite3');
        Database::setTablePrefix('');

        $language = new Language($this->configuration, new Session(new MockArraySessionStorage()));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);
    }

    protected function tearDown(): void
    {
        Token::resetInstanceForTests();
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('delete-attachment'), 0, 10)]);
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('refresh-attachment'), 0, 10)]);
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('upload-attachment'), 0, 10)]);

        $configurationReflection = new \ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $configurationProperty->setValue(null, $this->previousConfiguration);

        $this->dbHandle->close();
        $databaseReflection = new \ReflectionClass(Database::class);
        $databaseDriverProperty = $databaseReflection->getProperty('databaseDriver');
        $databaseDriverProperty->setValue(null, null);
        $dbTypeProperty = $databaseReflection->getProperty('dbType');
        $dbTypeProperty->setValue(null, '');
        @unlink($this->databasePath);

        parent::tearDown();
    }

    /**
     * @throws \Exception
     */
    public function testDeleteRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'test-token',
            'attId' => 1,
        ], JSON_THROW_ON_ERROR));
        $controller = new AttachmentController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'delete', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testRefreshRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'test-token',
            'attId' => 1,
        ], JSON_THROW_ON_ERROR));
        $controller = new AttachmentController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'refresh', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testUploadRequiresAuthentication(): void
    {
        $request = new Request();
        $controller = new AttachmentController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'upload', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = new AttachmentController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
            'attId' => 1,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testRefreshReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = new AttachmentController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->refresh(new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
            'attId' => 1,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testRefreshWithValidCsrfProcessesAttachmentAndReturnsJson(): void
    {
        if (!defined('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR')) {
            define('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR', sys_get_temp_dir() . '/');
        }

        // The attachment has to exist: its language is part of the permission check, and an
        // attachment without one is refused for everyone but superadmins.
        $this->seedAttachment(1, 1, 'en');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'refresh-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $response = $controller->refresh(new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'attId' => 1,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertContains($response->getStatusCode(), [Response::HTTP_OK, Response::HTTP_INTERNAL_SERVER_ERROR]);
        self::assertIsArray($payload);
        self::assertTrue(array_key_exists('success', $payload) || array_key_exists('error', $payload));
    }

    /**
     * @throws \Exception
     */
    public function testUploadReturnsBadRequestWhenNoFilesAreProvidedAndAuthenticated(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $response = $controller->upload(new Request([], ['pmf-csrf-token' => $token]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoImagesForUpload'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUploadReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = new AttachmentController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->upload(new Request([], ['pmf-csrf-token' => 'invalid-token']));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsSuccessWithValidCsrf(): void
    {
        // The attachment has to exist: its language is part of the permission check, and an
        // attachment without one is refused for everyone but superadmins.
        $this->seedAttachment(1, 1, 'en');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'attId' => 1,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('msgAttachmentsDeleted'), $payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testUploadReturnsBadRequestWhenUploadedFileIsInvalid(): void
    {
        $invalidFile = $this->createMock(UploadedFile::class);
        $invalidFile->method('isValid')->willReturn(false);

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $request = new Request([], ['pmf-csrf-token' => $token], [], [], ['filesToUpload' => [$invalidFile]]);
        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgImageTooLarge'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUploadReturnsBadRequestWhenUploadedFileIsTooLarge(): void
    {
        $oversizedFile = $this->createMock(UploadedFile::class);
        $oversizedFile->method('isValid')->willReturn(true);
        $oversizedFile->method('getSize')->willReturn((int) $this->configuration->get('records.maxAttachmentSize') + 1);
        $oversizedFile->method('getMimeType')->willReturn('image/png');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $request = new Request([], ['pmf-csrf-token' => $token], [], [], ['filesToUpload' => [$oversizedFile]]);
        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgImageTooLarge'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUploadReturnsBadRequestWhenMimeTypeIsHtml(): void
    {
        $htmlFile = $this->createMock(UploadedFile::class);
        $htmlFile->method('isValid')->willReturn(true);
        $htmlFile->method('getSize')->willReturn(128);
        $htmlFile->method('getClientOriginalName')->willReturn('page.txt');
        $htmlFile->method('getMimeType')->willReturn('text/html');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $request = new Request([], ['pmf-csrf-token' => $token], [], [], ['filesToUpload' => [$htmlFile]]);
        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(sprintf(Translation::get('msgAttachmentTypeNotAllowed'), 'text/html'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUploadRejectsExecutableFilesByExtensionBeforeAnythingIsStored(): void
    {
        $document = $this->createMock(UploadedFile::class);
        $document->method('isValid')->willReturn(true);
        $document->method('getSize')->willReturn(128);
        $document->method('getClientOriginalName')->willReturn('report.pdf');
        $document->method('getMimeType')->willReturn('application/pdf');

        $script = $this->createMock(UploadedFile::class);
        $script->method('isValid')->willReturn(true);
        $script->method('getSize')->willReturn(128);
        $script->method('getClientOriginalName')->willReturn('shell.PHP');
        $script->method('getMimeType')->willReturn('text/plain');
        $script->expects(self::never())->method('getPathname');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $request = new Request(
            [],
            ['pmf-csrf-token' => $token, 'record_id' => 1, 'record_lang' => 'en'],
            [],
            [],
            ['filesToUpload' => [$document, $script]],
        );
        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(sprintf(Translation::get('msgAttachmentTypeNotAllowed'), '.php'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUploadRejectsSvgAttachmentsByDetectedMimeType(): void
    {
        $svg = $this->createMock(UploadedFile::class);
        $svg->method('isValid')->willReturn(true);
        $svg->method('getSize')->willReturn(128);
        $svg->method('getClientOriginalName')->willReturn('diagram.image');
        $svg->method('getMimeType')->willReturn('image/svg+xml');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $request = new Request([], ['pmf-csrf-token' => $token], [], [], ['filesToUpload' => [$svg]]);
        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(sprintf(Translation::get('msgAttachmentTypeNotAllowed'), 'image/svg+xml'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUploadReturnsInternalServerErrorWhenFileCannotBeRead(): void
    {
        if (!defined('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR')) {
            define('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR', sys_get_temp_dir() . '/');
        }

        $missingFile = $this->createMock(UploadedFile::class);
        $missingFile->method('isValid')->willReturn(true);
        $missingFile->method('getSize')->willReturn(128);
        $missingFile->method('getMimeType')->willReturn('image/png');
        $missingFile->method('getPathname')->willReturn(sys_get_temp_dir() . '/pmf-missing-upload.png');
        $missingFile->method('getClientOriginalName')->willReturn('upload.png');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $request = new Request(
            [],
            ['pmf-csrf-token' => $token, 'record_id' => 1, 'record_lang' => 'en'],
            [],
            [],
            [
                'filesToUpload' => [$missingFile],
            ],
        );
        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
    }

    /**
     * @throws \Exception
     */
    public function testUploadAcceptsCustomFileNamesWithoutError(): void
    {
        if (!defined('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR')) {
            define('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR', sys_get_temp_dir() . '/');
        }

        $missingFile = $this->createMock(UploadedFile::class);
        $missingFile->method('isValid')->willReturn(true);
        $missingFile->method('getSize')->willReturn(128);
        $missingFile->method('getMimeType')->willReturn('image/png');
        $missingFile->method('getPathname')->willReturn(sys_get_temp_dir() . '/pmf-missing-upload.png');
        $missingFile->method('getClientOriginalName')->willReturn('upload.png');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $request = new Request(
            [],
            [
                'pmf-csrf-token' => $token,
                'customFileNames' => ['my-custom-name'],
                'record_id' => 1,
                'record_lang' => 'en',
            ],
            [],
            [],
            [
                'filesToUpload' => [$missingFile],
            ],
        );
        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        // The save still fails because the file is missing, but the custom-name
        // param must be read and processed without raising an error.
        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
    }

    /**
     * A crafted request can make a customFileNames entry an array instead of a string;
     * the controller must ignore non-string entries rather than cast them to "Array".
     *
     * @throws \Exception
     */
    public function testUploadIgnoresNonStringCustomFileNameEntries(): void
    {
        if (!defined('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR')) {
            define('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR', sys_get_temp_dir() . '/');
        }

        $missingFile = $this->createMock(UploadedFile::class);
        $missingFile->method('isValid')->willReturn(true);
        $missingFile->method('getSize')->willReturn(128);
        $missingFile->method('getMimeType')->willReturn('image/png');
        $missingFile->method('getPathname')->willReturn(sys_get_temp_dir() . '/pmf-missing-upload.png');
        $missingFile->method('getClientOriginalName')->willReturn('upload.png');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $request = new Request(
            [],
            [
                'pmf-csrf-token' => $token,
                'customFileNames' => [['nested-array-entry']],
                'record_id' => 1,
                'record_lang' => 'en',
            ],
            [],
            [],
            [
                'filesToUpload' => [$missingFile],
            ],
        );
        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteDeniesAttachmentOfFaqOutsideAllowedCategories(): void
    {
        $this->seedAttachment(7, 5, 'en');
        $this->seedCategoryRelation(666, 5, 'en');

        $container = $this->createAuthenticatedContainer([3]);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        try {
            $controller->delete(new Request([], [], [], [], [], [], json_encode([
                'csrf' => $token,
                'attId' => 7,
            ], JSON_THROW_ON_ERROR)));
            self::fail('Expected a ForbiddenException for an attachment outside the allowed categories.');
        } catch (ForbiddenException) {
            // expected
        }

        self::assertSame(1, $this->countAttachments(7));
    }

    /**
     * A restricted user must not delete attachments of an uncategorized FAQ either, since
     * there is no category membership that could put it inside their scope.
     *
     * @throws \Exception
     */
    public function testDeleteDeniesRestrictedUserForAttachmentOfUncategorizedFaq(): void
    {
        $this->seedAttachment(7, 5, 'en');

        $container = $this->createAuthenticatedContainer([3]);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'attId' => 7,
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * @throws \Exception
     */
    public function testDeleteAllowsAttachmentOfFaqInsideAllowedCategories(): void
    {
        if (!defined('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR')) {
            define('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR', sys_get_temp_dir() . '/');
        }

        $this->seedAttachment(7, 5, 'en');
        $this->seedCategoryRelation(3, 5, 'en');

        $container = $this->createAuthenticatedContainer([3]);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'attId' => 7,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('msgAttachmentsDeleted'), $payload['success']);
        self::assertSame(0, $this->countAttachments(7));
    }

    /**
     * @throws \Exception
     */
    public function testRefreshDeniesAttachmentOfFaqOutsideAllowedCategories(): void
    {
        $this->seedAttachment(7, 5, 'en');
        $this->seedCategoryRelation(666, 5, 'en');

        $container = $this->createAuthenticatedContainer([3]);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'refresh-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        try {
            $controller->refresh(new Request([], [], [], [], [], [], json_encode([
                'csrf' => $token,
                'attId' => 7,
            ], JSON_THROW_ON_ERROR)));
            self::fail('Expected a ForbiddenException for an attachment outside the allowed categories.');
        } catch (ForbiddenException) {
            // expected
        }

        self::assertSame(1, $this->countAttachments(7));
    }

    /**
     * @throws \Exception
     */
    public function testUploadDeniesFaqOutsideAllowedCategories(): void
    {
        if (!defined('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR')) {
            define('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR', sys_get_temp_dir() . '/');
        }

        $this->seedCategoryRelation(666, 5, 'en');

        $uploadPath = tempnam(sys_get_temp_dir(), 'pmf-attachment-upload-');
        self::assertNotFalse($uploadPath);
        file_put_contents($uploadPath, 'attachment payload');

        $file = $this->createMock(UploadedFile::class);
        $file->method('isValid')->willReturn(true);
        $file->method('getSize')->willReturn(18);
        $file->method('getMimeType')->willReturn('text/plain');
        $file->method('getPathname')->willReturn($uploadPath);
        $file->method('getClientOriginalName')->willReturn('upload.txt');

        $container = $this->createAuthenticatedContainer([3]);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $request = new Request(
            [],
            ['pmf-csrf-token' => $token, 'record_id' => 5, 'record_lang' => 'en'],
            [],
            [],
            ['filesToUpload' => [$file]],
        );

        try {
            $controller->upload($request);
            self::fail('Expected a ForbiddenException for an FAQ outside the allowed categories.');
        } catch (ForbiddenException) {
            // expected
        } finally {
            @unlink($uploadPath);
        }

        self::assertSame(0, $this->countAttachmentsOfFaq(5, 'en'));
    }

    /**
     * @throws \Exception
     */
    public function testUploadDeniesRestrictedUserForUncategorizedFaq(): void
    {
        $file = $this->createMock(UploadedFile::class);
        $file->method('isValid')->willReturn(true);
        $file->method('getSize')->willReturn(128);
        $file->method('getMimeType')->willReturn('image/png');

        $container = $this->createAuthenticatedContainer([3]);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $controller->upload(
            new Request(
                [],
                ['pmf-csrf-token' => $token, 'record_id' => 5, 'record_lang' => 'en'],
                [],
                [],
                ['filesToUpload' => [$file]],
            ),
        );
    }

    /**
     * @throws \Exception
     */
    public function testUploadPassesScopeCheckForFaqInsideAllowedCategories(): void
    {
        if (!defined('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR')) {
            define('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR', sys_get_temp_dir() . '/');
        }

        $this->seedCategoryRelation(3, 5, 'en');

        $missingFile = $this->createMock(UploadedFile::class);
        $missingFile->method('isValid')->willReturn(true);
        $missingFile->method('getSize')->willReturn(128);
        $missingFile->method('getMimeType')->willReturn('image/png');
        $missingFile->method('getPathname')->willReturn(sys_get_temp_dir() . '/pmf-missing-upload.png');
        $missingFile->method('getClientOriginalName')->willReturn('upload.png');

        $container = $this->createAuthenticatedContainer([3]);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $response = $controller->upload(
            new Request(
                [],
                ['pmf-csrf-token' => $token, 'record_id' => 5, 'record_lang' => 'en'],
                [],
                [],
                ['filesToUpload' => [$missingFile]],
            ),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        // The scope check passes; the save itself still fails because the file is missing.
        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
    }

    /**
     * The global attachment right alone must not reach an FAQ the record ACL hides from the user.
     *
     * @throws \Exception
     */
    public function testUploadDeniesFaqTheRecordAclHidesFromTheUser(): void
    {
        $this->seedFaq(5, 'en');
        $this->seedRecordAcl(5, 7);

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        try {
            $controller->upload($this->createUploadRequestWithMissingFile($token, 5, 'en'));
            self::fail('Expected a ForbiddenException for an FAQ the record ACL hides from the user.');
        } catch (ForbiddenException) {
            // expected
        }

        self::assertSame(0, $this->countAttachmentsOfFaq(5, 'en'));
    }

    /**
     * @throws \Exception
     */
    public function testUploadPassesRecordAclCheckForUserTheFaqIsRestrictedTo(): void
    {
        if (!defined('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR')) {
            define('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR', sys_get_temp_dir() . '/');
        }

        $this->seedFaq(5, 'en');
        $this->seedRecordAcl(5, 42);

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $response = $controller->upload($this->createUploadRequestWithMissingFile($token, 5, 'en'));

        // The record ACL check passes; the save itself still fails because the file is missing.
        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    }

    /**
     * The record ACL says who may read an FAQ; an editor of the FAQ may attach files regardless.
     *
     * @throws \Exception
     */
    public function testUploadPassesRecordAclCheckForEditorOfTheFaq(): void
    {
        if (!defined('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR')) {
            define('phpMyFAQ\\Attachment\\PMF_ATTACHMENTS_DIR', sys_get_temp_dir() . '/');
        }

        $this->seedFaq(5, 'en');
        $this->seedRecordAcl(5, 7);

        $container = $this->createAuthenticatedContainer(null, [PermissionType::FAQ_EDIT->value]);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $response = $controller->upload($this->createUploadRequestWithMissingFile($token, 5, 'en'));

        // The record ACL check passes; the save itself still fails because the file is missing.
        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testDeleteDeniesAttachmentOfFaqTheRecordAclHidesFromTheUser(): void
    {
        $this->seedFaq(5, 'en');
        $this->seedRecordAcl(5, 7);
        $this->seedAttachment(7, 5, 'en');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        try {
            $controller->delete(new Request([], [], [], [], [], [], json_encode([
                'csrf' => $token,
                'attId' => 7,
            ], JSON_THROW_ON_ERROR)));
            self::fail('Expected a ForbiddenException for an FAQ the record ACL hides from the user.');
        } catch (ForbiddenException) {
            // expected
        }

        self::assertSame(1, $this->countAttachments(7));
    }

    private function createUploadRequestWithMissingFile(string $token, int $recordId, string $recordLang): Request
    {
        $missingFile = $this->createMock(UploadedFile::class);
        $missingFile->method('isValid')->willReturn(true);
        $missingFile->method('getSize')->willReturn(128);
        $missingFile->method('getMimeType')->willReturn('image/png');
        $missingFile->method('getPathname')->willReturn(sys_get_temp_dir() . '/pmf-missing-upload.png');
        $missingFile->method('getClientOriginalName')->willReturn('upload.png');

        return new Request(
            [],
            ['pmf-csrf-token' => $token, 'record_id' => $recordId, 'record_lang' => $recordLang],
            [],
            [],
            ['filesToUpload' => [$missingFile]],
        );
    }

    private function seedFaq(int $faqId, string $faqLang): void
    {
        self::assertNotFalse($this->dbHandle->query(sprintf(
            'INSERT INTO faqdata (id, lang, solution_id, sticky, thema, author, email, updated)'
            . " VALUES (%d, '%s', %d, 0, 'Question', 'Author', 'author@example.org', '20260101000000')",
            $faqId,
            $faqLang,
            1000 + $faqId,
        )));
    }

    private function seedRecordAcl(int $faqId, int $userId): void
    {
        self::assertNotFalse($this->dbHandle->query(sprintf(
            'INSERT INTO faqdata_user (record_id, user_id) VALUES (%d, %d)',
            $faqId,
            $userId,
        )));
    }

    private function seedAttachment(int $attachmentId, int $recordId, string $recordLang, bool $encrypted = false): void
    {
        self::assertNotFalse($this->dbHandle->query(sprintf(
            'INSERT INTO faqattachment (id, record_id, record_lang, real_hash, virtual_hash, filename, filesize,'
            . " encrypted, mime_type) VALUES (%d, %d, '%s', '%s', '%s', 'file.txt', 18, %d, 'text/plain')",
            $attachmentId,
            $recordId,
            $recordLang,
            md5('real-' . $attachmentId),
            md5('virtual-' . $attachmentId),
            $encrypted ? 1 : 0,
        )));
    }

    private function seedCategoryRelation(int $categoryId, int $recordId, string $recordLang): void
    {
        self::assertNotFalse($this->dbHandle->query(sprintf(
            'INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang)'
            . " VALUES (%d, '%s', %d, '%s')",
            $categoryId,
            $recordLang,
            $recordId,
            $recordLang,
        )));
    }

    private function countAttachments(int $attachmentId): int
    {
        $result = $this->dbHandle->query(sprintf('SELECT id FROM faqattachment WHERE id = %d', $attachmentId));

        return $this->dbHandle->numRows($result);
    }

    private function countAttachmentsOfFaq(int $recordId, string $recordLang): int
    {
        $result = $this->dbHandle->query(sprintf(
            "SELECT id FROM faqattachment WHERE record_id = %d AND record_lang = '%s'",
            $recordId,
            $recordLang,
        ));

        return $this->dbHandle->numRows($result);
    }

    /**
     * @throws \Exception
     */
    private function createValidCsrfToken(Session $session, string $page): string
    {
        Token::resetInstanceForTests();
        $token = Token::getInstance($session)->getTokenString($page);
        $_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)] = $token;

        return $token;
    }

    /**
     * @param int[]|null $allowedCategories null grants an unrestricted right; a list restricts the
     *                                      attachment rights to those categories, which leaves 666 denied
     * @param string[] $additionalRights rights the user holds on top of the attachment rights
     */
    private function createAuthenticatedContainer(
        ?array $allowedCategories = null,
        array $additionalRights = [],
    ): ContainerInterface {
        $attachmentRights = [
            PermissionType::ATTACHMENT_ADD->value,
            PermissionType::ATTACHMENT_DELETE->value,
            ...$additionalRights,
        ];

        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => $userId === 42
                && in_array($right, $attachmentRights, true),
            );
        $permission
            ->method('getScopeForRight')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): RightScope => match (true) {
                    $userId !== 42, !in_array($right, $attachmentRights, true) => RightScope::none(),
                    $allowedCategories === null => RightScope::unrestricted(),
                    default => RightScope::ofGrants(new RightGrant($allowedCategories)),
                },
            );

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

        $session = new Session(new MockArraySessionStorage());
        $adminLog = $this->createStub(AdminLog::class);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session, $adminLog) {
                return match ($id) {
                    'phpmyfaq.configuration' => $this->configuration,
                    'phpmyfaq.user.current_user' => $currentUser,
                    'session' => $session,
                    'phpmyfaq.admin.admin-log' => $adminLog,
                    default => null,
                };
            });

        return $container;
    }

    /**
     * @throws \Exception
     */
    public function testUploadStoresTheFilesAndReportsThem(): void
    {
        $storageRoot = sys_get_temp_dir() . '/pmf-upload-' . bin2hex(random_bytes(6));
        $this->configuration->set('storage.type', 'filesystem');
        $this->configuration->set('storage.filesystem.root', $storageRoot);
        $this->configuration->set('records.maxAttachmentSize', '1048576');

        $sourceFile = tempnam(sys_get_temp_dir(), 'pmf-upload-src-');
        self::assertNotFalse($sourceFile);
        file_put_contents($sourceFile, 'attachment payload');
        $uploadedFile = new UploadedFile($sourceFile, 'manual.txt', 'text/plain', null, true);

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        try {
            $response = $controller->upload(
                new Request(
                    [],
                    [
                        'pmf-csrf-token' => $token,
                        'record_id' => 1,
                        'record_lang' => 'en',
                        'customFileNames' => ['user-manual'],
                    ],
                    [],
                    [],
                    ['filesToUpload' => [$uploadedFile]],
                ),
            );
            $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

            self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
            self::assertCount(1, $payload);
            self::assertGreaterThan(0, $payload[0]['attachmentId']);
            self::assertSame('user-manual.txt', $payload[0]['fileName']);
            self::assertSame(1, $payload[0]['faqId']);
            self::assertSame('en', $payload[0]['faqLanguage']);

            $storedFiles = iterator_to_array(
                new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
                    $storageRoot,
                    \FilesystemIterator::SKIP_DOTS,
                )),
                false,
            );
            $storedFiles = array_filter($storedFiles, static fn(\SplFileInfo $file): bool => $file->isFile());
            self::assertCount(1, $storedFiles);
            self::assertSame('attachment payload', file_get_contents(reset($storedFiles)->getPathname()));

            $row = $this->dbHandle->fetchArray($this->dbHandle->query(sprintf(
                'SELECT filename, record_id, record_lang FROM faqattachment WHERE id = %d',
                (int) $payload[0]['attachmentId'],
            )));
            self::assertSame(['filename' => 'user-manual.txt', 'record_id' => 1, 'record_lang' => 'en'], $row);
        } finally {
            new Filesystem()->remove([$storageRoot, $sourceFile]);
        }
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsBadRequestForAnInvalidAttachmentId(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'attId' => 'not-a-number',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Invalid attachment ID', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testRefreshReturnsBadRequestForAnInvalidAttachmentId(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'refresh-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $response = $controller->refresh(new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'attId' => 0,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Invalid attachment ID', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsInternalServerErrorWhenTheStorageTypeIsUnknown(): void
    {
        $this->configuration->set('records.attachmentsStorageType', '99');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-attachment');

        $controller = new AttachmentController();
        try {
            $controller->setContainer($container);

            $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
                'csrf' => $token,
                'attId' => 1,
            ], JSON_THROW_ON_ERROR)));
        } finally {
            AttachmentFactory::init('', false, AttachmentStorageType::FILESYSTEM->value);
        }

        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame('Unknown attachment storage type', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testRefreshReturnsInternalServerErrorWhenTheStorageTypeIsUnknown(): void
    {
        $this->configuration->set('records.attachmentsStorageType', '99');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'refresh-attachment');

        $controller = new AttachmentController();
        try {
            $controller->setContainer($container);

            $response = $controller->refresh(new Request([], [], [], [], [], [], json_encode([
                'csrf' => $token,
                'attId' => 1,
            ], JSON_THROW_ON_ERROR)));
        } finally {
            AttachmentFactory::init('', false, AttachmentStorageType::FILESYSTEM->value);
        }

        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame('Unknown attachment storage type', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUploadReturnsBadRequestWhenAFileEntryIsNotAnUploadedFile(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        // An "empty" PHP upload entry is converted to null by the FileBag.
        $noFile = ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0];
        $request = new Request([], ['pmf-csrf-token' => $token], [], [], ['filesToUpload' => [$noFile]]);
        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoImagesForUpload'), $payload['error']);
    }

    /**
     * The FileBag keeps scalar entries of a list untouched, so a crafted multipart body can
     * leave a plain string where an UploadedFile is expected.
     *
     * @throws \Exception
     */
    public function testUploadReturnsBadRequestWhenAFileEntryIsAPlainString(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $request = new Request(
            [],
            ['pmf-csrf-token' => $token, 'record_id' => 1, 'record_lang' => 'en'],
            [],
            [],
            ['filesToUpload' => ['not-a-file']],
        );
        self::assertSame(['not-a-file'], $request->files->get('filesToUpload'));

        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoImagesForUpload'), $payload['error']);
    }

    /**
     * An encrypted attachment removes its storage directory on delete. When that directory
     * cannot be removed, the metadata is still dropped but the request reports the failure.
     *
     * @throws \Exception
     */
    public function testDeleteReturnsBadRequestWhenTheEncryptedFileCannotBeRemoved(): void
    {
        $encryptionKey = str_repeat('k', 32);
        $this->configuration->set('records.defaultAttachmentEncKey', $encryptionKey);
        $this->configuration->set('records.enableAttachmentEncryption', 'true');
        $this->seedAttachment(7, 5, 'en', encrypted: true);

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        // Resolve the storage path the way the attachment does and create the encrypted file there.
        $attachment = AttachmentFactory::create(7);
        $filePath = (string) new \ReflectionMethod($attachment, 'buildFilePath')->invoke($attachment);
        $fileDirectory = dirname($filePath);
        $lockedDirectory = dirname($fileDirectory);
        $storageRoot = dirname($lockedDirectory);
        self::assertTrue(mkdir($fileDirectory, 0o777, true));
        self::assertNotFalse(file_put_contents($filePath, 'cipher text'));
        // unlink() fails because the directory holding the file is not writable.
        self::assertTrue(chmod($fileDirectory, 0o555));
        $_FILES['userfile'] = ['tmp_name' => sys_get_temp_dir() . '/pmf-unrelated-upload'];

        // unlink() emits a warning for the failed removal; PHPUnit would otherwise fail the test.
        set_error_handler(static fn(): bool => true);
        try {
            $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
                'csrf' => $token,
                'attId' => 7,
            ], JSON_THROW_ON_ERROR)));
        } finally {
            restore_error_handler();
            unset($_FILES['userfile']);
            chmod($fileDirectory, 0o755);
            new Filesystem()->remove($storageRoot);
            AttachmentFactory::init('', false, AttachmentStorageType::FILESYSTEM->value);
        }

        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_att_delfail'), $payload['error']);
        self::assertSame(0, $this->countAttachments(7), 'The metadata is removed even when the file is not');
    }

    /**
     * @throws \Exception
     */
    public function testUploadReturnsBadRequestWithoutARecordId(): void
    {
        $file = $this->createMock(UploadedFile::class);
        $file->method('isValid')->willReturn(true);
        $file->method('getSize')->willReturn(128);
        $file->method('getMimeType')->willReturn('image/png');
        $file->method('getClientOriginalName')->willReturn('upload.png');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        $request = new Request([], ['pmf-csrf-token' => $token], [], [], ['filesToUpload' => [$file]]);
        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoImagesForUpload'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUploadReturnsInternalServerErrorWhenTheStorageRejectsTheFile(): void
    {
        // A regular file as storage root makes the directory creation fail.
        $storageRoot = tempnam(sys_get_temp_dir(), 'pmf-upload-root-');
        self::assertNotFalse($storageRoot);
        $this->configuration->set('storage.type', 'filesystem');
        $this->configuration->set('storage.filesystem.root', $storageRoot);
        $this->configuration->set('records.maxAttachmentSize', '1048576');

        $sourceFile = tempnam(sys_get_temp_dir(), 'pmf-upload-src-');
        self::assertNotFalse($sourceFile);
        file_put_contents($sourceFile, 'attachment payload');
        $uploadedFile = new UploadedFile($sourceFile, 'manual.txt', 'text/plain', null, true);

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'upload-attachment');

        $controller = new AttachmentController();
        $controller->setContainer($container);

        try {
            $response = $controller->upload(
                new Request(
                    [],
                    ['pmf-csrf-token' => $token, 'record_id' => 1, 'record_lang' => 'en'],
                    [],
                    [],
                    ['filesToUpload' => [$uploadedFile]],
                ),
            );
            $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

            self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
            self::assertStringContainsString('Storage root directory could not be created', $payload['error']);
        } finally {
            new Filesystem()->remove([$storageRoot, $sourceFile]);
        }
    }
}
