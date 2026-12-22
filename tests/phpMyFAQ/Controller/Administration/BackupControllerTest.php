<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Administration\AdminMenuBuilder;
use phpMyFAQ\Administration\Backup;
use phpMyFAQ\Administration\Backup\BackupExecuteResult;
use phpMyFAQ\Administration\Backup\BackupExportResult;
use phpMyFAQ\Administration\Backup\BackupParseResult;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(BackupController::class)]
#[UsesNamespace('phpMyFAQ')]
final class BackupControllerTest extends TestCase
{
    use AccessControlTestTrait;

    private Configuration $configuration;
    private Sqlite3 $dbHandle;
    private string $databasePath;
    private string $backupDirectory;

    /** @var list<string> */
    private array $temporaryFiles = [];
    private ?Configuration $previousConfiguration = null;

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

        $backupDirectory = sys_get_temp_dir() . '/pmf-backup-dir-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($backupDirectory . '/nested', 0o700, true));
        $this->backupDirectory = $backupDirectory . '/nested';

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-backup-page-controller-');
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
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('restore'), 0, 10)]);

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

        foreach (glob($this->backupDirectory . '/*') ?: [] as $leftover) {
            unlink($leftover);
        }
        @unlink(dirname($this->backupDirectory) . '/outside.sql');
        rmdir($this->backupDirectory);
        rmdir(dirname($this->backupDirectory));

        foreach ($this->temporaryFiles as $temporaryFile) {
            if (is_file($temporaryFile)) {
                unlink($temporaryFile);
            }
        }

        $this->temporaryFiles = [];

        parent::tearDown();
    }

    private function createController(): BackupController
    {
        return new BackupController($this->createStub(Backup::class), $this->backupDirectory);
    }

    /**
     * @throws \Exception
     */
    public function testIndexRendersInCurrentAnonymousAdminContext(): void
    {
        $request = new Request();
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'index', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testExportReturnsBadRequestForInvalidType(): void
    {
        $controller = $this->createAuthenticatedController();

        $response = $controller->export(new Request([], [], ['type' => 'invalid']));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testExportReturnsAttachmentForValidContentType(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup
            ->expects($this->once())
            ->method('export')
            ->willReturn(new BackupExportResult('backup.zip', 'backup-content'));

        $controller = $this->createAuthenticatedController($backup);

        $response = $controller->export(new Request([], [], ['type' => 'content']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('backup-content', $response->getContent());
        self::assertSame('application/octet-stream; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertStringContainsString('attachment;', (string) $response->headers->get('Content-Disposition'));
        self::assertStringContainsString('backup.zip', (string) $response->headers->get('Content-Disposition'));
    }

    /**
     * @throws \Exception
     */
    public function testExportReturnsInternalServerErrorWhenBackupExportFails(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup
            ->expects($this->once())
            ->method('export')
            ->willThrowException(new \SodiumException('export failed'));

        $controller = $this->createAuthenticatedController($backup);

        $response = $controller->export(new Request([], [], ['type' => 'content']));

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testRestoreThrowsForInvalidCsrfToken(): void
    {
        $controller = $this->createAuthenticatedController();

        $this->expectException(UnauthorizedHttpException::class);
        $controller->restore(new Request([], ['csrf' => 'invalid-token']));
    }

    /**
     * @throws \Exception
     */
    public function testRestoreRejectsValidCsrfTokenInQueryString(): void
    {
        $container = $this->createControllerContainer();
        $controller = new BackupController($this->createStub(Backup::class), $this->backupDirectory);
        $controller->setContainer($container);

        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $csrfToken = $this->createValidCsrfToken($session, 'restore');

        $this->expectException(UnauthorizedHttpException::class);
        $controller->restore(new Request(['csrf' => $csrfToken]));
    }

    /**
     * @throws \Exception
     */
    public function testRestoreReturnsErrorWhenNoFileWasUploaded(): void
    {
        $container = $this->createControllerContainer();
        $controller = new BackupController($this->createStub(Backup::class), $this->backupDirectory);
        $controller->setContainer($container);

        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $csrfToken = $this->createValidCsrfToken($session, 'restore');

        $response = $controller->restore(new Request([], ['csrf' => $csrfToken]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('No file was uploaded', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testRestoreReturnsErrorWhenUploadedFileIsInvalid(): void
    {
        $controller = $this->createAuthenticatedController();
        $request = $this->createRestoreRequestWithFile($this->createUploadedFile('backup', error: UPLOAD_ERR_PARTIAL));

        $response = $controller->restore($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('only partially uploaded', (string) $response->getContent());
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function uploadErrorProvider(): iterable
    {
        yield 'ini size' => [UPLOAD_ERR_INI_SIZE, 'exceeds the upload_max_filesize directive'];
        yield 'form size' => [UPLOAD_ERR_FORM_SIZE, 'exceeds the MAX_FILE_SIZE directive'];
        yield 'no file' => [UPLOAD_ERR_NO_FILE, 'No file was uploaded.'];
        yield 'no tmp dir' => [UPLOAD_ERR_NO_TMP_DIR, 'Missing a temporary folder.'];
        yield 'cannot write' => [UPLOAD_ERR_CANT_WRITE, 'Failed to write file to disk.'];
        yield 'extension' => [UPLOAD_ERR_EXTENSION, 'A PHP extension stopped the file upload.'];
        yield 'unknown' => [99, 'Undefined error.'];
    }

    /**
     * @throws \Exception
     */
    #[DataProvider('uploadErrorProvider')]
    public function testRestoreExplainsEveryUploadErrorCode(int $error, string $expectedMessage): void
    {
        $controller = $this->createAuthenticatedController();
        $request = $this->createRestoreRequestWithFile($this->createUploadedFile('backup', error: $error));

        $response = $controller->restore($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString($expectedMessage, (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testRestoreReturnsErrorWhenBackupVerificationFails(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->expects($this->once())->method('verifyBackup')->willReturn(false);
        $backup->expects($this->never())->method('parseBackupFile');

        $controller = $this->createAuthenticatedController($backup);
        $request = $this->createRestoreRequestWithFile($this->createUploadedFile('backup-data'));

        $response = $controller->restore($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('This file is not a verified backup file.', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testRestoreReturnsErrorWhenBackupVerificationThrows(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup
            ->expects($this->once())
            ->method('verifyBackup')
            ->willThrowException(new \SodiumException('verify failed'));
        $backup->expects($this->never())->method('parseBackupFile');

        $controller = $this->createAuthenticatedController($backup);
        $request = $this->createRestoreRequestWithFile($this->createUploadedFile('backup-data'));

        $response = $controller->restore($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('This file cannot be verified.', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testRestoreReturnsErrorWhenBackupParsingFails(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->expects($this->once())->method('verifyBackup')->willReturn(true);
        $backup->expects($this->once())->method('parseBackupFile')->willThrowException(new Exception('Parse failed'));

        $controller = $this->createAuthenticatedController($backup);
        $request = $this->createRestoreRequestWithFile($this->createUploadedFile('backup-data'));

        $response = $controller->restore($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Parse failed', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testRestoreReturnsErrorWhenBackupVersionDoesNotMatch(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->expects($this->once())->method('verifyBackup')->willReturn(true);
        $backup
            ->expects($this->once())
            ->method('parseBackupFile')
            ->willReturn(new BackupParseResult(false, '4.1.0', '4.2.0', [], ''));
        $backup->expects($this->never())->method('executeBackupQueries');

        $controller = $this->createAuthenticatedController($backup);
        $request = $this->createRestoreRequestWithFile($this->createUploadedFile('backup-data'));

        $response = $controller->restore($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString(
            'Version check failure: &quot;4.1.0&quot; found, &quot;4.2.0&quot; expected',
            (string) $response->getContent(),
        );
    }

    /**
     * @throws \Exception
     */
    public function testRestoreReturnsErrorWhenExecutingQueriesFails(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->expects($this->once())->method('verifyBackup')->willReturn(true);
        $backup
            ->expects($this->once())
            ->method('parseBackupFile')
            ->willReturn(new BackupParseResult(true, '4.2.0', '4.2.0', ['SELECT 1'], ''));
        $backup
            ->expects($this->once())
            ->method('executeBackupQueries')
            ->with(['SELECT 1'], '')
            ->willReturn(new BackupExecuteResult(0, 1, 'SELECT <bad>', 'syntax error'));

        $controller = $this->createAuthenticatedController($backup);
        $request = $this->createRestoreRequestWithFile($this->createUploadedFile('backup-data'));

        $response = $controller->restore($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('SELECT &lt;bad&gt;', (string) $response->getContent());
        self::assertStringContainsString('syntax error', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testRestoreReturnsSuccessWhenBackupIsImported(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->expects($this->once())->method('verifyBackup')->willReturn(true);
        $backup
            ->expects($this->once())
            ->method('parseBackupFile')
            ->willReturn(new BackupParseResult(true, '4.2.0', '4.2.0', ['SELECT 1', 'SELECT 2'], ''));
        $backup
            ->expects($this->once())
            ->method('executeBackupQueries')
            ->with(['SELECT 1', 'SELECT 2'], '')
            ->willReturn(new BackupExecuteResult(2, 0));

        $controller = $this->createAuthenticatedController($backup);
        $request = $this->createRestoreRequestWithFile($this->createUploadedFile('backup-data'));

        $response = $controller->restore($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('alert-success', (string) $response->getContent());
    }

    public function testDownloadServesTheFinishedBackupOfAToken(): void
    {
        $token = str_repeat('ab', 16);
        file_put_contents($this->backupDirectory . '/phpmyfaq-data.2026-12-06-10-00-00.sql', '-- backup');
        file_put_contents($this->backupDirectory . '/' . $token . '.name', 'phpmyfaq-data.2026-12-06-10-00-00.sql');

        $response = $this->createAuthenticatedController()->download(Request::create('/'), $token);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertStringContainsString('attachment;', (string) $response->headers->get('Content-Disposition'));
        self::assertStringContainsString(
            'phpmyfaq-data.2026-12-06-10-00-00.sql',
            (string) $response->headers->get('Content-Disposition'),
        );
        self::assertStringNotContainsString($this->backupDirectory, (string) $response->headers->get('Content-Disposition'));
    }

    #[DataProvider('unusableTokens')]
    public function testDownloadWithAnUnusableTokenIs404(string $token): void
    {
        file_put_contents($this->backupDirectory . '/evil.name', '../../../etc/passwd');

        $response = $this->createAuthenticatedController()->download(Request::create('/'), $token);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableTokens(): array
    {
        return [
            'unknown token' => [str_repeat('cd', 16)],
            'not hexadecimal' => ['evil'],
            'path traversal' => ['../../etc/passwd'],
        ];
    }

    #[DataProvider('hostilePointers')]
    public function testAPointerThatLeavesTheDirectoryIsNotFollowed(string $pointer): void
    {
        $token = str_repeat('ef', 16);
        file_put_contents(dirname($this->backupDirectory) . '/outside.sql', '-- secret');
        file_put_contents($this->backupDirectory . '/' . $token . '.name', $pointer);

        $response = $this->createAuthenticatedController()->download(Request::create('/'), $token);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostilePointers(): array
    {
        return [
            'parent directory' => ['../outside.sql'],
            'absolute path' => ['/etc/passwd'],
            'not a backup file' => ['something.txt'],
            'missing file' => ['gone.sql'],
        ];
    }

    public function testASymlinkLeadingOutOfTheDirectoryIsNotServed(): void
    {
        $token = str_repeat('12', 16);
        $outside = dirname($this->backupDirectory) . '/outside.sql';
        file_put_contents($outside, '-- secret');
        if (!@symlink($outside, $this->backupDirectory . '/linked.sql')) {
            self::markTestSkipped('The platform cannot create symlinks.');
        }

        file_put_contents($this->backupDirectory . '/' . $token . '.name', 'linked.sql');

        $response = $this->createAuthenticatedController()->download(Request::create('/'), $token);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertInstanceOf(Response::class, $response);
        self::assertNotInstanceOf(BinaryFileResponse::class, $response);
    }

    public function testDownloadWithoutTheBackupPermissionIsForbiddenAndReadsNoFile(): void
    {
        $token = str_repeat('34', 16);
        file_put_contents($this->backupDirectory . '/a.sql', '-- backup');
        file_put_contents($this->backupDirectory . '/' . $token . '.name', 'a.sql');
        $controller = new BackupController($this->createStub(Backup::class), $this->backupDirectory);
        $container = $this->createControllerContainer(userId: 7);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        try {
            $this->callWithAccessControl($controller, 'download', $container, Request::create('/'), $token);
        } finally {
            self::assertFileExists($this->backupDirectory . '/a.sql');
        }
    }

    public function testDownloadRequiresAnAuthenticatedUser(): void
    {
        $this->expectException(UnauthorizedHttpException::class);

        $this->callWithAccessControl(
            $this->createController(),
            'download',
            $this->createGuestContainer(),
            Request::create('/'),
            str_repeat('ab', 16),
        );
    }

    private function createAuthenticatedController(?Backup $backup = null): BackupController
    {
        $controller = new BackupController($backup ?? $this->createStub(Backup::class), $this->backupDirectory);
        $controller->setContainer($this->createControllerContainer());

        return $controller;
    }

    private function createRestoreRequestWithFile(UploadedFile $file): Request
    {
        $container = $this->createControllerContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $csrfToken = $this->createValidCsrfToken($session, 'restore');

        return new Request([], ['csrf' => $csrfToken], [], [], ['userfile' => $file]);
    }

    private function createUploadedFile(
        string $content,
        string $originalName = 'backup.sql',
        int $error = UPLOAD_ERR_OK,
    ): UploadedFile {
        $filePath = tempnam(sys_get_temp_dir(), 'pmf-backup-upload-');
        self::assertNotFalse($filePath);
        file_put_contents($filePath, $content);
        $this->temporaryFiles[] = $filePath;

        return new UploadedFile($filePath, $originalName, 'application/sql', $error, true);
    }

    private function createValidCsrfToken(Session $session, string $page): string
    {
        Token::resetInstanceForTests();
        $token = Token::getInstance($session)->getTokenString($page);
        $_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)] = $token;

        return $token;
    }

    private function createControllerContainer(int $userId = 42): ContainerInterface
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => $userId === 42
                && in_array($right, [PermissionType::BACKUP->value, PermissionType::RESTORE->value], true),
            );

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn($userId);
        $currentUser
            ->method('getUserData')
            ->willReturnMap([
                ['display_name', 'Test User'],
                ['email',        'test@example.com'],
            ]);

        $session = new Session(new MockArraySessionStorage());
        Token::getInstance($session);
        $adminLog = $this->createStub(AdminLog::class);
        $adminHelper = $this->createStub(AdminMenuBuilder::class);
        $adminHelper->method('canAccessContent')->willReturn(true);
        $adminHelper->method('addMenuEntry')->willReturn('');

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session, $adminLog, $adminHelper) {
                return match ($id) {
                    'phpmyfaq.configuration' => $this->configuration,
                    'phpmyfaq.user.current_user' => $currentUser,
                    'session' => $session,
                    'phpmyfaq.admin.admin-log' => $adminLog,
                    'phpmyfaq.admin.helper' => $adminHelper,
                    default => null,
                };
            });

        return $container;
    }
}
