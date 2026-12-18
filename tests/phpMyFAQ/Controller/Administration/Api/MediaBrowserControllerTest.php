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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(MediaBrowserController::class)]
#[UsesNamespace('phpMyFAQ')]
final class MediaBrowserControllerTest extends TestCase
{
    use AccessControlTestTrait;

    private Configuration $configuration;
    private Sqlite3 $dbHandle;
    private string $databasePath;
    private string $createdMediaFile = '';
    private ?Configuration $previousConfiguration = null;
    private string $multisiteContentDir = '';

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-media-browser-controller-');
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
        $configurationReflection = new \ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $configurationProperty->setValue(null, $this->previousConfiguration);

        if ($this->createdMediaFile !== '' && is_file($this->createdMediaFile)) {
            unlink($this->createdMediaFile);
        }

        if ($this->multisiteContentDir !== '') {
            $this->removeDirectory($this->multisiteContentDir);
        }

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
    public function testIndexRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['action' => 'browse'], JSON_THROW_ON_ERROR));
        $controller = new MediaBrowserController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'index', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testIndexReturnsFilesForAuthenticatedBrowseRequest(): void
    {
        $fileName = 'pmf-media-browser-test.jpg';
        $this->createdMediaFile = PMF_CONTENT_DIR . '/user/images/' . $fileName;
        file_put_contents($this->createdMediaFile, 'fake-image');

        $controller = new MediaBrowserController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $request = new Request([], [], [], [], [], [], json_encode(['action' => 'browse'], JSON_THROW_ON_ERROR));

        $response = $controller->index($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $fileNames = array_column($payload['data']['sources'][0]['files'], 'file');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);
        self::assertContains($fileName, $fileNames);
    }

    /**
     * @throws \Exception
     */
    public function testIndexIgnoresFilesWithUnsupportedExtension(): void
    {
        $fileName = 'pmf-media-browser-test.txt';
        $this->createdMediaFile = PMF_CONTENT_DIR . '/user/images/' . $fileName;
        file_put_contents($this->createdMediaFile, 'not-an-image');

        $controller = new MediaBrowserController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $request = new Request([], [], [], [], [], [], json_encode(['action' => 'browse'], JSON_THROW_ON_ERROR));

        $response = $controller->index($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $fileNames = array_column($payload['data']['sources'][0]['files'], 'file');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertNotContains($fileName, $fileNames);
    }

    /**
     * @throws \Exception
     */
    public function testIndexRemovesFileWhenFileRemoveActionIsRequested(): void
    {
        $fileName = 'pmf-media-browser-delete.jpg';
        $this->createdMediaFile = PMF_CONTENT_DIR . '/user/images/' . $fileName;
        file_put_contents($this->createdMediaFile, 'fake-image');

        $session = new Session(new MockArraySessionStorage());

        // Set up a valid CSRF token in the session
        Token::resetInstanceForTests();
        $csrfToken = md5(base64_encode(random_bytes(32)));
        $tokenObj = Token::getInstance($session);
        $tokenPage = 'pmf-csrf-token';
        $sessionKey = sprintf('%s.%s', Token::PMF_SESSION_NAME, $tokenPage);

        // Use reflection to create a Token object for session storage
        $tokenReflection = new \ReflectionClass(Token::class);
        $storedToken = $tokenReflection->newInstanceWithoutConstructor();
        $storedToken->setPage($tokenPage);
        $storedToken->setExpiry(time() + 3600);
        $storedToken->setSessionToken($csrfToken);
        $storedToken->setCookieToken('');

        $session->set($sessionKey, $storedToken);

        $controller = new MediaBrowserController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request([], [], [], [], [], [], json_encode([
            'action' => 'fileRemove',
            'name' => $fileName,
            'csrfToken' => $csrfToken,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->index($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);
        self::assertFalse(is_file($this->createdMediaFile));
        $this->createdMediaFile = '';
    }

    private function createAuthenticatedContainer(?Session $session = null): ContainerInterface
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

        $session ??= new Session(new MockArraySessionStorage());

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
    public function testIndexReturnsBadRequestWhenTheImagesDirectoryIsMissing(): void
    {
        $imagesDir = PMF_CONTENT_DIR . '/user/images';
        $parkedDir = $imagesDir . '.pmf-missing-' . bin2hex(random_bytes(4));
        self::assertTrue(rename($imagesDir, $parkedDir));

        try {
            $controller = new MediaBrowserController();
            $controller->setContainer($this->createAuthenticatedContainer());

            $response = $controller->index(new Request([], [], [], [], [], [], json_encode([
                'action' => 'browse',
            ], JSON_THROW_ON_ERROR)));
        } finally {
            rename($parkedDir, $imagesDir);
        }

        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(sprintf(Translation::getString('ad_dir_missing'), '/images'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testIndexReturnsUnauthorizedForFileRemoveWithAnInvalidCsrfToken(): void
    {
        $controller = new MediaBrowserController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->index(new Request([], [], [], [], [], [], json_encode([
            'action' => 'fileRemove',
            'name' => 'anything.jpg',
            'csrfToken' => 'invalid-token',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testIndexRejectsFileRemoveForAFileOutsideTheImagesDirectory(): void
    {
        $session = new Session(new MockArraySessionStorage());

        Token::resetInstanceForTests();
        $csrfToken = md5(base64_encode(random_bytes(32)));
        $tokenPage = 'pmf-csrf-token';
        $tokenReflection = new \ReflectionClass(Token::class);
        $storedToken = $tokenReflection->newInstanceWithoutConstructor();
        $storedToken->setPage($tokenPage);
        $storedToken->setExpiry(time() + 3600);
        $storedToken->setSessionToken($csrfToken);
        $storedToken->setCookieToken('');
        $session->set(sprintf('%s.%s', Token::PMF_SESSION_NAME, $tokenPage), $storedToken);

        $controller = new MediaBrowserController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        // basename() reduces the traversal to "..", which resolves to the parent directory.
        $response = $controller->index(new Request([], [], [], [], [], [], json_encode([
            'action' => 'fileRemove',
            'name' => '..',
            'csrfToken' => $csrfToken,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Invalid file path', $payload['error']);
        self::assertDirectoryExists(PMF_CONTENT_DIR . '/user');
    }

    /**
     * @throws \Exception
     */
    public function testClientInstanceDoesNotListImagesOfOtherInstances(): void
    {
        $this->createMultisiteImage(null, 'master.jpg');
        $this->createMultisiteImage('b.faq.test', 'client-b.jpg');
        $this->createMultisiteImage('a.faq.test', 'client-a.jpg');

        $response = $this->createMultisiteController('a.faq.test')->index($this->createBrowseRequest());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['client-a.jpg'], array_column($payload['data']['sources'][0]['files'], 'file'));
        self::assertSame('content/user/images/multisite/a.faq.test/', $payload['data']['sources'][0]['path']);
    }

    /**
     * @throws \Exception
     */
    public function testMasterInstanceDoesNotListImagesOfClientInstances(): void
    {
        $this->createMultisiteImage(null, 'master.jpg');
        $this->createMultisiteImage('a.faq.test', 'client-a.jpg');

        $response = $this->createMultisiteController(null)->index($this->createBrowseRequest());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['master.jpg'], array_column($payload['data']['sources'][0]['files'], 'file'));
        self::assertSame('content/user/images/', $payload['data']['sources'][0]['path']);
    }

    /**
     * @throws \Exception
     */
    public function testClientInstanceWithoutUploadsListsNoFiles(): void
    {
        $this->createMultisiteImage(null, 'master.jpg');

        $response = $this->createMultisiteController('a.faq.test')->index($this->createBrowseRequest());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([], $payload['data']['sources'][0]['files']);
    }

    /**
     * @throws \Exception
     */
    public function testClientInstanceCannotRemoveImagesOfOtherInstances(): void
    {
        $masterFile = $this->createMultisiteImage(null, 'shared-name.jpg');
        $otherClientFile = $this->createMultisiteImage('b.faq.test', 'shared-name.jpg');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = $this->storeValidCsrfToken($session);

        $response = $this->createMultisiteController('a.faq.test', $session)->index(new Request(
            [],
            [],
            [],
            [],
            [],
            [],
            json_encode([
                'action' => 'fileRemove',
                'name' => 'shared-name.jpg',
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR),
        ));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertFileExists($masterFile);
        self::assertFileExists($otherClientFile);
    }

    /**
     * @throws \Exception
     */
    public function testClientInstanceRemovesItsOwnImage(): void
    {
        $masterFile = $this->createMultisiteImage(null, 'shared-name.jpg');
        $ownFile = $this->createMultisiteImage('a.faq.test', 'shared-name.jpg');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = $this->storeValidCsrfToken($session);

        $response = $this->createMultisiteController('a.faq.test', $session)->index(new Request(
            [],
            [],
            [],
            [],
            [],
            [],
            json_encode([
                'action' => 'fileRemove',
                'name' => 'shared-name.jpg',
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR),
        ));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertFileDoesNotExist($ownFile);
        self::assertFileExists($masterFile);
    }

    private function createBrowseRequest(): Request
    {
        return new Request([], [], [], [], [], [], json_encode(['action' => 'browse'], JSON_THROW_ON_ERROR));
    }

    /**
     * Builds a controller for the master instance (null) or the given client instance of a
     * throw-away multisite content directory.
     */
    private function createMultisiteController(?string $clientHostname, ?Session $session = null): MediaBrowserController
    {
        $controller = new MediaBrowserController(new ImageDirectory(
            $this->multisiteContentDir(),
            $clientHostname === null ? null : '/srv/www/phpmyfaq/multisite/' . $clientHostname,
        ));
        $controller->setContainer($this->createAuthenticatedContainer($session));

        return $controller;
    }

    private function createMultisiteImage(?string $clientHostname, string $fileName): string
    {
        $directory = $this->multisiteContentDir() . '/user/images';
        if ($clientHostname !== null) {
            $directory .= '/multisite/' . $clientHostname;
        }

        if (!is_dir($directory)) {
            self::assertTrue(mkdir($directory, 0o755, true));
        }

        $file = $directory . '/' . $fileName;
        self::assertNotFalse(file_put_contents($file, 'fake-image'));

        return $file;
    }

    private function multisiteContentDir(): string
    {
        if ($this->multisiteContentDir === '') {
            $this->multisiteContentDir = sys_get_temp_dir() . '/pmf-media-browser-multisite-' . bin2hex(random_bytes(6));
            self::assertTrue(mkdir($this->multisiteContentDir . '/user/images', 0o755, true));
        }

        return $this->multisiteContentDir;
    }

    private function storeValidCsrfToken(Session $session): string
    {
        Token::resetInstanceForTests();
        $csrfToken = md5(base64_encode(random_bytes(32)));
        $tokenPage = 'pmf-csrf-token';
        $storedToken = new \ReflectionClass(Token::class)->newInstanceWithoutConstructor();
        $storedToken->setPage($tokenPage);
        $storedToken->setExpiry(time() + 3600);
        $storedToken->setSessionToken($csrfToken);
        $storedToken->setCookieToken('');
        $session->set(sprintf('%s.%s', Token::PMF_SESSION_NAME, $tokenPage), $storedToken);

        return $csrfToken;
    }

    private function removeDirectory(string $directory): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($directory);
    }
}
