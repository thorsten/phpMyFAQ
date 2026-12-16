<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use Exception;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\EventListener\AccessControlListener;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Strings;
use phpMyFAQ\System;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(BackupController::class)]
#[UsesClass(AccessControlListener::class)]
#[UsesNamespace('phpMyFAQ')]
class BackupControllerTest extends TestCase
{
    use AccessControlTestTrait;

    private Configuration $configuration;
    private Sqlite3 $dbHandle;
    private string $databasePath;
    private ?Configuration $previousConfiguration = null;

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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-api-backup-controller-');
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

        $this->dbHandle->close();
        $databaseReflection = new \ReflectionClass(Database::class);
        $databaseDriverProperty = $databaseReflection->getProperty('databaseDriver');
        $databaseDriverProperty->setValue(null, null);
        $dbTypeProperty = $databaseReflection->getProperty('dbType');
        $dbTypeProperty->setValue(null, '');
        @unlink($this->databasePath);
        unset($_SERVER['HTTP_X_PMF_TOKEN']);

        parent::tearDown();
    }

    private function createAuthenticatedContainer(
        bool $withApiToken = true,
        bool $loggedIn = true,
        bool $mayBackup = true,
    ): ContainerInterface
    {
        $this->configuration->getAll();
        $configProperty = new \ReflectionProperty(Configuration::class, 'config');
        $config = $configProperty->getValue($this->configuration);
        $config['api.apiClientToken'] = 'test-token';
        $configProperty->setValue($this->configuration, $config);

        if ($withApiToken) {
            $_SERVER['HTTP_X_PMF_TOKEN'] = 'test-token';
        }

        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => (
                    $mayBackup
                    && $userId === 42
                    && $right === PermissionType::BACKUP->value
                ),
            );

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn($loggedIn);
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

    public function testDownloadRequiresAuthentication(): void
    {
        $request = new Request();
        $request->attributes->set('type', 'data');
        $request->headers->set('x-pmf-token', 'test-token');

        $controller = new BackupController();
        $container = $this->createAuthenticatedContainer(loggedIn: false);
        $controller->setContainer($container);

        $this->expectException(UnauthorizedHttpException::class);
        $this->expectExceptionMessage('User is not authenticated.');
        $this->callWithAccessControl($controller, 'download', $container, $request);
    }

    public function testDownloadForbidsAUserWithoutTheBackupRight(): void
    {
        $request = new Request();
        $request->attributes->set('type', 'data');
        $request->headers->set('x-pmf-token', 'test-token');

        $controller = new BackupController();
        $container = $this->createAuthenticatedContainer(mayBackup: false);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->callWithAccessControl($controller, 'download', $container, $request);
    }

    public function testDownloadWithInvalidBackupTypeRequiresTheApiClientToken(): void
    {
        $request = new Request();
        $request->attributes->set('type', 'invalid');

        $controller = new BackupController();
        $container = $this->createAuthenticatedContainer(withApiToken: false);
        $controller->setContainer($container);

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'download', $container, $request);
    }

    public function testDownloadWithDataTypeRequiresTheApiClientToken(): void
    {
        $request = new Request();
        $request->attributes->set('type', 'data');

        $controller = new BackupController();
        $container = $this->createAuthenticatedContainer(withApiToken: false);
        $controller->setContainer($container);

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'download', $container, $request);
    }

    public function testDownloadWithLogsTypeRequiresTheApiClientToken(): void
    {
        $request = new Request();
        $request->attributes->set('type', 'logs');

        $controller = new BackupController();
        $container = $this->createAuthenticatedContainer(withApiToken: false);
        $controller->setContainer($container);

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'download', $container, $request);
    }

    public function testDownloadWithContentTypeRequiresTheApiClientToken(): void
    {
        $request = new Request();
        $request->attributes->set('type', 'content');

        $controller = new BackupController();
        $container = $this->createAuthenticatedContainer(withApiToken: false);
        $controller->setContainer($container);

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'download', $container, $request);
    }

    public function testDownloadReturnsBadRequestForInvalidBackupTypeWhenAuthenticated(): void
    {
        $request = new Request();
        $request->attributes->set('type', 'invalid');

        $controller = new BackupController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->download($request);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Invalid backup type.', (string) $response->getContent());
    }

    /**
     * The endpoint documents "x-pmf-token" as required, like every other authenticated
     * v4.0 endpoint: the BACKUP right alone must not be enough.
     */
    public function testDownloadRejectsAPermittedUserWithoutTheApiClientToken(): void
    {
        $request = new Request();
        $request->attributes->set('type', 'data');

        $controller = new BackupController();
        $container = $this->createAuthenticatedContainer(withApiToken: false);
        $controller->setContainer($container);

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'download', $container, $request);
    }

    public function testDownloadReturnsBackupDataWhenAuthenticated(): void
    {
        $request = new Request();
        $request->attributes->set('type', 'data');

        $controller = new BackupController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->download($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        self::assertStringContainsString('attachment;', (string) $response->headers->get('Content-Disposition'));
        self::assertNotEmpty((string) $response->getContent());
    }

    public function testDownloadReturnsBackupLogsWhenAuthenticated(): void
    {
        $request = new Request();
        $request->attributes->set('type', 'logs');

        $controller = new BackupController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->download($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        self::assertStringContainsString('attachment;', (string) $response->headers->get('Content-Disposition'));
        self::assertNotEmpty((string) $response->getContent());
    }

    public function testDownloadReturnsContentZipWhenAuthenticated(): void
    {
        $request = new Request();
        $request->attributes->set('type', 'content');

        $controller = new BackupController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->download($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('application/zip', $response->headers->get('Content-Type'));
        self::assertStringContainsString('attachment;', (string) $response->headers->get('Content-Disposition'));

        // The archive is streamed from disk rather than buffered, so assert on the file
        // itself. It has to sit outside the document root: it used to be written to
        // PMF_ROOT_DIR/content.zip, where anyone could fetch it without authenticating.
        self::assertInstanceOf(BinaryFileResponse::class, $response);

        $backupFile = $response->getFile();
        self::assertFileExists($backupFile->getPathname());
        self::assertGreaterThan(0, $backupFile->getSize());

        // Resolve both sides before comparing: on macOS sys_get_temp_dir() reports
        // /var/folders/... while tempnam() hands back the resolved /private/var/folders/...
        $backupFilePath = (string) realpath($backupFile->getPathname());
        self::assertStringStartsWith((string) realpath(sys_get_temp_dir()), $backupFilePath);
        self::assertStringStartsNotWith((string) realpath(PMF_ROOT_DIR), $backupFilePath);

        // The archive is only removed once the response has been sent, which never happens here.
        unlink($backupFilePath);
    }

    /**
     * PMF_CONTENT_DIR is shared by every instance of a multisite installation: the archive would hand
     * a tenant administrator the master's database credentials and the attachments of all other tenants.
     */
    public function testDownloadRefusesTheContentBackupOnAClientInstance(): void
    {
        $request = new Request();
        $request->attributes->set('type', 'content');

        $system = $this->createStub(System::class);
        $system->method('isMasterInstance')->willReturn(false);

        $controller = new BackupController($system);
        $controller->setContainer($this->createAuthenticatedContainer());

        $temporaryFilesBefore = glob(sys_get_temp_dir() . '/pmf_content_backup_*');

        try {
            $controller->download($request);
            self::fail('A client instance must not receive the content backup.');
        } catch (ForbiddenException $forbiddenException) {
            self::assertSame(
                'The content backup is only available on the master instance.',
                $forbiddenException->getMessage(),
            );
        }

        self::assertSame($temporaryFilesBefore, glob(sys_get_temp_dir() . '/pmf_content_backup_*'));
    }

    public function testDownloadStillReturnsTheDataBackupOnAClientInstance(): void
    {
        $request = new Request();
        $request->attributes->set('type', 'data');

        $system = $this->createStub(System::class);
        $system->method('isMasterInstance')->willReturn(false);

        $controller = new BackupController($system);
        $controller->setContainer($this->createAuthenticatedContainer());

        self::assertSame(Response::HTTP_OK, $controller->download($request)->getStatusCode());
    }
}
