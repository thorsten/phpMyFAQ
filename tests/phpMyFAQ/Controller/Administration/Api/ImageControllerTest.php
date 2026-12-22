<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Instance\ImageDirectory;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(ImageController::class)]
#[UsesNamespace('phpMyFAQ')]
final class ImageControllerTest extends TestCase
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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-image-controller-');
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
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('pmf-csrf-token'), 0, 10)]);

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
    public function testUploadRequiresAuthentication(): void
    {
        $request = new Request();
        $controller = new ImageController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'upload', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testUploadReturnsUnauthorizedForInvalidCsrfToken(): void
    {
        $controller = new ImageController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $request = new Request([], [], [], [], [], ['HTTP_X_CSRF_TOKEN' => 'invalid-token']);
        $request->files->set('files', []);

        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertFalse($payload['success']);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $payload['data']['code']);
    }

    private function createAuthenticatedContainer(): ContainerInterface
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => (
                    $userId === 42
                    && $right === PermissionType::FAQ_EDIT->value
                ),
            );

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

        $session = new Session(new MockArraySessionStorage());

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session) {
                return match ($id) {
                    'phpmyfaq.configuration' => $this->configuration,
                    'phpmyfaq.user.current_user' => $currentUser,
                    'session' => $session,
                    default => null,
                };
            });

        return $container;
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
     * @throws \Exception
     */
    public function testUploadRejectsValidCsrfTokenInQueryString(): void
    {
        $controller = new ImageController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'pmf-csrf-token');
        $controller->setContainer($container);

        $request = new Request(['csrf' => $token]);
        $request->files->set('files', []);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $controller->upload($request)->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testUploadReturnsSuccessForValidCsrfWithNoFiles(): void
    {
        $controller = new ImageController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'pmf-csrf-token');
        $controller->setContainer($container);

        $request = new Request([], [], [], [], [], ['HTTP_X_CSRF_TOKEN' => $token]);
        $request->files->set('files', []);

        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);
        self::assertSame([], $payload['data']['files']);
    }

    /**
     * @throws \Exception
     */
    public function testUploadReturnsBadRequestForInvalidCharactersInFilename(): void
    {
        $controller = new ImageController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'pmf-csrf-token');
        $controller->setContainer($container);

        $file = $this->createMock(UploadedFile::class);
        $file->method('isValid')->willReturn(true);
        $file->method('getClientOriginalName')->willReturn('../bad.png');
        $file->method('getClientOriginalExtension')->willReturn('png');

        $request = new Request([], [], [], [], [], ['HTTP_X_CSRF_TOKEN' => $token]);
        $request->files->set('files', [$file]);

        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertFalse($payload['success']);
        self::assertSame(['Data contains invalid characters'], $payload['messages']);
    }

    /**
     * @throws \Exception
     */
    public function testUploadReturnsBadRequestForDisallowedExtension(): void
    {
        $controller = new ImageController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'pmf-csrf-token');
        $controller->setContainer($container);

        $file = $this->createMock(UploadedFile::class);
        $file->method('isValid')->willReturn(true);
        $file->method('getClientOriginalName')->willReturn('payload.exe');
        $file->method('getClientOriginalExtension')->willReturn('exe');

        $request = new Request([], [], [], [], [], ['HTTP_X_CSRF_TOKEN' => $token]);
        $request->files->set('files', [$file]);

        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertFalse($payload['success']);
        self::assertSame(['File extension not allowed'], $payload['messages']);
    }

    /**
     * @throws \Exception
     */
    public function testUploadReturnsUploadedFileUrlsAndCorsHeader(): void
    {
        $uploadDir = PMF_CONTENT_DIR . '/user/images/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0o755, true);
        }

        $controller = new ImageController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'pmf-csrf-token');
        $controller->setContainer($container);

        // Create a real PNG file for MIME validation
        $tmpFile = tempnam(sys_get_temp_dir(), 'pmf-test-img-');
        self::assertNotFalse($tmpFile);
        $img = imagecreatetruecolor(1, 1);
        imagepng($img, $tmpFile);
        unset($img);

        $file = new UploadedFile($tmpFile, 'hero image.png', 'image/png', null, true);

        $request = new Request(
            [],
            [],
            [],
            [],
            ['files' => [$file]],
            [
                'HTTP_X_CSRF_TOKEN' => $token,
                'HTTP_ORIGIN' => rtrim($this->configuration->getDefaultUrl(), '/'),
            ],
        );

        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        // Clean up uploaded file
        $uploadedFiles = glob($uploadDir . '*_hero_image.png');
        foreach ($uploadedFiles as $uploadedFile) {
            @unlink($uploadedFile);
        }

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);
        self::assertCount(1, $payload['data']['files']);
        self::assertMatchesRegularExpression(
            '#^' . preg_quote($this->configuration->getDefaultUrl(), '#') . 'content/user/images/\d+_hero_image\.png$#',
            $payload['data']['files'][0],
        );
        self::assertSame([true], $payload['data']['isImages']);
        self::assertSame(
            rtrim($this->configuration->getDefaultUrl(), '/'),
            $response->headers->get('Access-Control-Allow-Origin'),
        );
    }

    /**
     * PHP fills $_FILES for a real upload, and the security log must not re-read the
     * temporary file after it was moved into the images folder.
     *
     * @throws \Exception
     */
    public function testUploadSucceedsWhenTheTemporaryFileIsAlsoListedInFilesSuperglobal(): void
    {
        $uploadDir = PMF_CONTENT_DIR . '/user/images/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0o755, true);
        }

        $controller = new ImageController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'pmf-csrf-token');
        $controller->setContainer($container);

        $tmpFile = tempnam(sys_get_temp_dir(), 'pmf-test-img-');
        self::assertNotFalse($tmpFile);
        $img = imagecreatetruecolor(1, 1);
        imagepng($img, $tmpFile);
        unset($img);

        $previousFiles = $_FILES;
        $_FILES = [
            'files' => [
                'name' => ['global upload.png'],
                'type' => ['image/png'],
                'tmp_name' => [$tmpFile],
                'error' => [UPLOAD_ERR_OK],
                'size' => [(int) filesize($tmpFile)],
            ],
        ];

        $file = new UploadedFile($tmpFile, 'global upload.png', 'image/png', null, true);
        $request = new Request([], [], [], [], ['files' => [$file]], ['HTTP_X_CSRF_TOKEN' => $token]);

        try {
            $response = $controller->upload($request);
        } finally {
            $_FILES = $previousFiles;
            foreach (glob($uploadDir . '*_global_upload.png') ?: [] as $uploadedFile) {
                @unlink($uploadedFile);
            }
        }

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testUploadRejectsMismatchedMimeType(): void
    {
        $uploadDir = PMF_CONTENT_DIR . '/user/images/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0o755, true);
        }

        $controller = new ImageController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'pmf-csrf-token');
        $controller->setContainer($container);

        // Create an HTML file disguised as .jpg
        $tmpFile = tempnam(sys_get_temp_dir(), 'pmf-test-fake-');
        self::assertNotFalse($tmpFile);
        file_put_contents($tmpFile, '<html><body>XSS</body></html>');

        $file = new UploadedFile($tmpFile, 'evil.jpg', 'image/jpeg', null, true);

        $request = new Request([], [], [], [], [], ['HTTP_X_CSRF_TOKEN' => $token]);
        $request->files->set('files', [$file]);

        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertFalse($payload['success']);
        self::assertSame(['File content does not match the file extension'], $payload['messages']);

        // Verify the file was deleted
        $remainingFiles = glob($uploadDir . '*_evil.jpg');
        self::assertEmpty($remainingFiles);
    }

    /**
     * @throws \Exception
     */
    public function testUploadSkipsASingleInvalidFile(): void
    {
        $controller = new ImageController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'pmf-csrf-token');
        $controller->setContainer($container);

        $invalidFile = $this->createMock(UploadedFile::class);
        $invalidFile->method('isValid')->willReturn(false);
        $invalidFile->expects($this->never())->method('move');

        $request = new Request([], [], [], [], [], ['HTTP_X_CSRF_TOKEN' => $token]);
        $request->files->set('files', $invalidFile);

        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);
        self::assertSame([], $payload['data']['files']);
    }

    /**
     * @throws \Exception
     */
    public function testUploadAcceptsASafeSvg(): void
    {
        $uploadDir = PMF_CONTENT_DIR . '/user/images/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0o755, true);
        }

        $controller = new ImageController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'pmf-csrf-token');
        $controller->setContainer($container);

        $tmpFile = tempnam(sys_get_temp_dir(), 'pmf-test-svg-');
        self::assertNotFalse($tmpFile);
        file_put_contents($tmpFile, '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>');
        $file = new UploadedFile($tmpFile, 'safe.svg', 'image/svg+xml', null, true);

        $request = new Request([], [], [], [], [], ['HTTP_X_CSRF_TOKEN' => $token]);
        $request->files->set('files', [$file]);

        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $uploadedFiles = glob($uploadDir . '*_safe.svg');
        foreach ($uploadedFiles as $uploadedFile) {
            @unlink($uploadedFile);
        }

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertCount(1, $payload['data']['files']);
        self::assertStringEndsWith('_safe.svg', $payload['data']['files'][0]);
    }

    /**
     * @throws \Exception
     */
    public function testUploadSanitizesAnSvgWithAnEventHandler(): void
    {
        $uploadDir = PMF_CONTENT_DIR . '/user/images/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0o755, true);
        }

        $controller = new ImageController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'pmf-csrf-token');
        $controller->setContainer($container);

        $tmpFile = tempnam(sys_get_temp_dir(), 'pmf-test-svg-');
        self::assertNotFalse($tmpFile);
        file_put_contents(
            $tmpFile,
            '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><rect width="1" height="1"/></svg>',
        );
        $file = new UploadedFile($tmpFile, 'onload.svg', 'image/svg+xml', null, true);

        $request = new Request([], [], [], [], [], ['HTTP_X_CSRF_TOKEN' => $token]);
        $request->files->set('files', [$file]);

        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $uploadedFiles = glob($uploadDir . '*_onload.svg');
        $storedContent = $uploadedFiles === [] ? '' : (string) file_get_contents($uploadedFiles[0]);
        foreach ($uploadedFiles as $uploadedFile) {
            @unlink($uploadedFile);
        }

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertCount(1, $payload['data']['files']);
        self::assertStringNotContainsString('onload', $storedContent);
        self::assertStringContainsString('<svg', $storedContent);
    }

    /**
     * @throws \Exception
     */
    public function testUploadStripsAStyleElementFromAnSvg(): void
    {
        $uploadDir = PMF_CONTENT_DIR . '/user/images/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0o755, true);
        }

        $controller = new ImageController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'pmf-csrf-token');
        $controller->setContainer($container);

        $tmpFile = tempnam(sys_get_temp_dir(), 'pmf-test-svg-');
        self::assertNotFalse($tmpFile);
        file_put_contents(
            $tmpFile,
            '<svg xmlns="http://www.w3.org/2000/svg"><style>@import url(//evil.example/x.css);</style>'
            . '<rect width="1" height="1"/></svg>',
        );
        $file = new UploadedFile($tmpFile, 'styled.svg', 'image/svg+xml', null, true);

        $request = new Request([], [], [], [], [], ['HTTP_X_CSRF_TOKEN' => $token]);
        $request->files->set('files', [$file]);

        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $uploadedFiles = glob($uploadDir . '*_styled.svg');
        $storedContent = $uploadedFiles === [] ? '' : (string) file_get_contents($uploadedFiles[0]);
        foreach ($uploadedFiles as $uploadedFile) {
            @unlink($uploadedFile);
        }

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertCount(1, $payload['data']['files']);
        self::assertStringNotContainsString('style', $storedContent);
        self::assertStringNotContainsString('evil.example', $storedContent);
        self::assertStringContainsString('<rect', $storedContent);
    }

    /**
     * @throws \Exception
     */
    public function testUploadStripsAnExternalImageReferenceFromAnSvg(): void
    {
        $uploadDir = PMF_CONTENT_DIR . '/user/images/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0o755, true);
        }

        $controller = new ImageController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'pmf-csrf-token');
        $controller->setContainer($container);

        $tmpFile = tempnam(sys_get_temp_dir(), 'pmf-test-svg-');
        self::assertNotFalse($tmpFile);
        file_put_contents(
            $tmpFile,
            '<svg xmlns="http://www.w3.org/2000/svg"><image href="https://evil.example/x.png"/>'
            . '<rect width="1" height="1"/></svg>',
        );
        $file = new UploadedFile($tmpFile, 'external.svg', 'image/svg+xml', null, true);

        $request = new Request([], [], [], [], [], ['HTTP_X_CSRF_TOKEN' => $token]);
        $request->files->set('files', [$file]);

        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $uploadedFiles = glob($uploadDir . '*_external.svg');
        $storedContent = $uploadedFiles === [] ? '' : (string) file_get_contents($uploadedFiles[0]);
        foreach ($uploadedFiles as $uploadedFile) {
            @unlink($uploadedFile);
        }

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertCount(1, $payload['data']['files']);
        self::assertStringNotContainsString('evil.example', $storedContent);
        self::assertStringContainsString('<rect', $storedContent);
    }

    /**
     * @throws \Exception
     */
    public function testUploadDeletesAnSvgThatCannotBeSanitized(): void
    {
        $uploadDir = PMF_CONTENT_DIR . '/user/images/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0o755, true);
        }

        $controller = new ImageController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'pmf-csrf-token');
        $controller->setContainer($container);

        // The only <svg> element lives inside a script block: stripping the
        // script leaves no SVG behind, so sanitizing fails and the file is removed.
        $tmpFile = tempnam(sys_get_temp_dir(), 'pmf-test-svg-');
        self::assertNotFalse($tmpFile);
        file_put_contents(
            $tmpFile,
            "<?xml version=\"1.0\"?>\n<script><svg xmlns=\"http://www.w3.org/2000/svg\"></svg></script>",
        );
        $file = new UploadedFile($tmpFile, 'evil.svg', 'image/svg+xml', null, true);

        $request = new Request([], [], [], [], [], ['HTTP_X_CSRF_TOKEN' => $token]);
        $request->files->set('files', [$file]);

        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([], $payload['data']['files']);
        self::assertEmpty(glob($uploadDir . '*_evil.svg'));
    }

    /**
     * @throws \Exception
     */
    public function testUploadDeletesAnSvgThatIsNotWellFormedXml(): void
    {
        $uploadDir = PMF_CONTENT_DIR . '/user/images/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0o755, true);
        }

        $controller = new ImageController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'pmf-csrf-token');
        $controller->setContainer($container);

        // Nothing in it matches a dangerous pattern, but a lenient parser decides what it means.
        $tmpFile = tempnam(sys_get_temp_dir(), 'pmf-test-svg-');
        self::assertNotFalse($tmpFile);
        file_put_contents($tmpFile, '<svg xmlns="http://www.w3.org/2000/svg"><g><circle r="1"></svg>');
        $file = new UploadedFile($tmpFile, 'malformed.svg', 'image/svg+xml', null, true);

        $request = new Request([], [], [], [], [], ['HTTP_X_CSRF_TOKEN' => $token]);
        $request->files->set('files', [$file]);

        $response = $controller->upload($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([], $payload['data']['files']);
        self::assertEmpty(glob($uploadDir . '*_malformed.svg'));
    }

    /**
     * @throws \Exception
     */
    public function testUploadOfAClientInstanceLandsInItsOwnDirectory(): void
    {
        $contentDir = sys_get_temp_dir() . '/pmf-image-upload-multisite-' . bin2hex(random_bytes(6));
        $clientDir = $contentDir . '/user/images/multisite/a.faq.test';
        self::assertTrue(mkdir($contentDir . '/user/images', 0o755, true));

        $controller = new ImageController(new ImageDirectory($contentDir, '/srv/www/phpmyfaq/multisite/a.faq.test'));
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'pmf-csrf-token');
        $controller->setContainer($container);

        $tmpFile = tempnam(sys_get_temp_dir(), 'pmf-test-img-');
        self::assertNotFalse($tmpFile);
        $img = imagecreatetruecolor(1, 1);
        imagepng($img, $tmpFile);
        unset($img);

        $request = new Request([], [], [], [], [
            'files' => [new UploadedFile($tmpFile, 'client.png', 'image/png', null, true)],
        ], ['HTTP_X_CSRF_TOKEN' => $token]);

        try {
            $response = $controller->upload($request);
            $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $clientFiles = glob($clientDir . '/*_client.png');
            $sharedFiles = glob($contentDir . '/user/images/*_client.png');
        } finally {
            array_map(unlink(...), glob($clientDir . '/*') ?: []);
            @rmdir($clientDir);
            @rmdir(dirname($clientDir));
            @rmdir($contentDir . '/user/images');
            @rmdir($contentDir . '/user');
            @rmdir($contentDir);
        }

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertCount(1, $clientFiles);
        self::assertSame([], $sharedFiles);
        self::assertMatchesRegularExpression(
            '#^'
            . preg_quote($this->configuration->getDefaultUrl(), '#')
            . 'content/user/images/multisite/a\.faq\.test/\d+_client\.png$#',
            $payload['data']['files'][0],
        );
        self::assertSame('content/user/images/multisite/a.faq.test/', $payload['data']['sources'][0]['path']);
    }
}
