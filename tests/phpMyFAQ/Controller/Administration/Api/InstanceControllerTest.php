<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Instance;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Strings;
use phpMyFAQ\System;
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
#[CoversClass(InstanceController::class)]
#[UsesNamespace('phpMyFAQ')]
final class InstanceControllerTest extends TestCase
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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-instance-controller-');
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

        parent::tearDown();
    }

    private function createSystemStub(bool $isMasterInstance = true): System
    {
        $system = $this->createStub(System::class);
        $system->method('isMasterInstance')->willReturn($isMasterInstance);

        return $system;
    }

    private function createController(bool $isMasterInstance = true): InstanceController
    {
        return new InstanceController($this->createStub(Instance::class), $this->createSystemStub($isMasterInstance));
    }

    /**
     * @throws \Exception
     */
    public function testAddIsForbiddenOnATenantInstance(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'add-instance');

        $controller = $this->createController(isMasterInstance: false);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $controller->add(new Request(server: ['HTTP_HOST' => 'localhost'], content: json_encode([
            'csrf' => $token,
            'url' => 'tenant',
            'instance' => 'Unit Test Instance',
            'comment' => 'Unit Test Comment',
            'email' => 'admin@example.com',
            'admin' => 'admin',
            'password' => 'password',
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * A tenant admin must not delete the configuration folder of another instance.
     *
     * @throws \Exception
     */
    public function testDeleteIsForbiddenOnATenantInstance(): void
    {
        $instanceId = $this->insertInstance('https://other-tenant.localhost', 'Other tenant', 'Victim');
        $clientFolder = PMF_ROOT_DIR . '/multisite/other-tenant.localhost';
        self::assertDirectoryDoesNotExist($clientFolder);
        self::assertTrue(mkdir($clientFolder, 0777, true));

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-instance');

        $controller = $this->createController(isMasterInstance: false);
        $controller->setContainer($container);

        try {
            $controller->delete(
                new Request(content: json_encode([
                    'csrf' => $token,
                    'instanceId' => $instanceId,
                ], JSON_THROW_ON_ERROR)),
            );
            self::fail('A tenant instance must not delete instances.');
        } catch (ForbiddenException) {
            self::assertDirectoryExists($clientFolder);
            self::assertNotNull($this->fetchInstanceById($instanceId));
        } finally {
            $this->removeDirectory($clientFolder);
        }
    }

    /**
     * @throws \Exception
     */
    public function testAddRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['csrf' => 'test-token'], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'add', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['csrf' => 'test-token'], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'delete', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testAddWithInvalidJsonStillRequiresAuthenticationFirst(): void
    {
        $request = new Request([], [], [], [], [], [], 'invalid json');
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'add', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testAddReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->add(new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
            'instanceId' => 2,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsBadRequestWhenInstanceIdIsMissing(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-instance');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->delete(
            new Request(content: json_encode([
                'csrf' => $token,
                'instanceId' => null,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
        self::assertNull($payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsBadRequestForProtectedMasterInstance(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-instance');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->delete(
            new Request(content: json_encode([
                'csrf' => $token,
                'instanceId' => 1,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(1, $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsBadRequestWhenClientFolderDeletionFails(): void
    {
        $instanceId = $this->insertInstance('https://missing-delete.localhost', 'Delete failure', 'Missing folder');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-instance');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->delete(
            new Request(content: json_encode([
                'csrf' => $token,
                'instanceId' => $instanceId,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame($instanceId, $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsSuccessWhenClientFolderAndDatabaseRowAreRemoved(): void
    {
        $instanceId = $this->insertInstance('https://delete-success.localhost', 'Delete success', 'Folder exists');
        $clientFolder = PMF_ROOT_DIR . '/multisite/delete-success.localhost';
        self::assertDirectoryDoesNotExist($clientFolder);
        self::assertTrue(mkdir($clientFolder, 0777, true));

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-instance');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->delete(
            new Request(content: json_encode([
                'csrf' => $token,
                'instanceId' => $instanceId,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame($instanceId, $payload['deleted']);
        self::assertDirectoryDoesNotExist($clientFolder);
        self::assertNull($this->fetchInstanceById($instanceId));
    }

    /**
     * @throws \Exception
     */
    public function testAddReturnsBadRequestWhenRequiredFieldsAreMissing(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'add-instance');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->add(new Request(server: ['HTTP_HOST' => 'localhost'], content: json_encode([
            'csrf' => $token,
            'url' => '',
            'instance' => '',
            'comment' => '',
            'email' => '',
            'admin' => '',
            'password' => '',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Cannot create instance.', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testAddReturnsBadRequestForWrongUrl(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'add-instance');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->add(new Request(server: ['HTTP_HOST' => 'localhost'], content: json_encode([
            'csrf' => $token,
            'url' => 'invalid host',
            'instance' => 'Unit Test Instance',
            'comment' => 'Unit Test Comment',
            'email' => 'admin@example.com',
            'admin' => 'admin',
            'password' => 'password',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Cannot create instance: wrong URL', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testAddReturnsBadRequestWhenTenantProvisioningFails(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'add-instance');

        $tenantPrefix = 'codexinst' . substr(md5((string) microtime(true)), 0, 6);
        $tenantHost = $tenantPrefix . '.localhost';
        $tenantDir = PMF_ROOT_DIR . '/multisite/' . $tenantHost;
        if (is_dir($tenantDir)) {
            $this->removeDirectory($tenantDir);
        }

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->add(new Request(server: ['HTTP_HOST' => 'localhost'], content: json_encode([
            'csrf' => $token,
            'url' => $tenantPrefix,
            'instance' => 'Unit Test Instance',
            'comment' => 'Unit Test Comment',
            'email' => 'admin@example.com',
            'admin' => 'admin',
            'password' => 'password',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
        self::assertNotSame('', (string) $payload['error']);
        self::assertDirectoryDoesNotExist($tenantDir);
    }

    /**
     * Lets the tenant provisioning run through on the private SQLite copy. SQLite keeps index
     * names per database file, so the tenant tables cannot be created next to the master tables
     * while the master indexes exist. The tenant admin is created as user 1 and inherits the
     * master rights of user 1, so the read right it is granted on creation must not be among them.
     */
    private function prepareDatabaseForTenantProvisioning(): void
    {
        $result = $this->dbHandle->query("SELECT name FROM sqlite_master WHERE type = 'index' AND sql IS NOT NULL");
        self::assertNotFalse($result);

        $indexNames = [];
        while (($row = $this->dbHandle->fetchArray($result)) !== null && $row !== []) {
            $indexNames[] = (string) $row['name'];
        }

        foreach ($indexNames as $indexName) {
            self::assertNotFalse($this->dbHandle->query(sprintf('DROP INDEX %s', $indexName)));
        }

        self::assertNotFalse($this->dbHandle->query(
            'DELETE FROM faquser_right WHERE user_id = 1'
            . " AND right_id = (SELECT right_id FROM faqright WHERE name = 'view_faqs')",
        ));
    }

    /**
     * The instance row belongs to the master tables: when provisioning fails after the table
     * prefix was switched to the tenant, the row must still be removed with the master prefix.
     *
     * @throws \Exception
     */
    public function testAddRemovesTheInstanceWithTheMasterPrefixWhenProvisioningFailsLate(): void
    {
        $this->prepareDatabaseForTenantProvisioning();
        // Creating the tenant admin fails once the tenant tables exist: its default read right is a duplicate.
        self::assertNotFalse($this->dbHandle->query(
            "INSERT INTO faquser_right (user_id, right_id) SELECT 1, right_id FROM faqright WHERE name = 'view_faqs'",
        ));

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'add-instance');

        $tenantPrefix = 'tenant' . substr(md5((string) microtime(true)), 0, 6);
        [$request, , $tenantDir] = $this->createTenantRequest($token, $tenantPrefix);

        $prefixOnDelete = null;
        $instance = $this->createMock(Instance::class);
        $instance->method('create')->willReturn(23);
        $instance
            ->expects($this->once())
            ->method('delete')
            ->with(23)
            ->willReturnCallback(static function () use (&$prefixOnDelete): bool {
                $prefixOnDelete = Database::getTablePrefix();

                return true;
            });

        $controller = new InstanceController($instance, $this->createSystemStub());
        $controller->setContainer($container);

        try {
            $response = $controller->add($request);
        } finally {
            $this->removeDirectory($tenantDir);
        }

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('', $prefixOnDelete);
    }

    /**
     * @return array{Request, string, string}
     * @throws \Exception
     */
    private function createTenantRequest(string $token, string $tenantPrefix): array
    {
        $tenantHost = $tenantPrefix . '.localhost';
        $request = new Request(server: ['HTTP_HOST' => 'localhost'], content: json_encode([
            'csrf' => $token,
            'url' => $tenantPrefix,
            'instance' => 'Unit Test Instance',
            'comment' => 'Unit Test Comment',
            'email' => 'tenant-admin@example.com',
            'admin' => 'tenantadmin',
            'password' => 'tenant-password',
        ], JSON_THROW_ON_ERROR));

        return [$request, $tenantHost, PMF_ROOT_DIR . '/multisite/' . $tenantHost];
    }

    /**
     * @throws \Exception
     */
    public function testAddProvisionsTheTenantAndReturnsTheNewInstanceId(): void
    {
        $this->prepareDatabaseForTenantProvisioning();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'add-instance');

        $tenantPrefix = 'tenant' . substr(md5((string) microtime(true)), 0, 6);
        [$request, $tenantHost, $tenantDir] = $this->createTenantRequest($token, $tenantPrefix);

        $instance = $this->createMock(Instance::class);
        $instance->expects($this->once())->method('create')->willReturn(23);
        $instance->expects($this->never())->method('delete');

        $controller = new InstanceController($instance, $this->createSystemStub());
        $controller->setContainer($container);

        try {
            $response = $controller->add($request);
            $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

            self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame(['added' => 23, 'url' => 'https://' . $tenantHost], $payload);
            self::assertFileExists($tenantDir . '/database.php');
            self::assertFileExists($tenantDir . '/constants.php');
        } finally {
            $this->removeDirectory($tenantDir);
        }

        // The table prefix of the master instance is restored once the tenant is provisioned.
        self::assertSame('', Database::getTablePrefix());

        $admin = $this->fetchTenantUser($tenantPrefix, 1);
        self::assertSame('tenantadmin', $admin['login']);
        self::assertSame('protected', $admin['account_status']);
        self::assertSame('tenant-admin@example.com', $admin['email']);

        $anonymous = $this->fetchTenantUser($tenantPrefix, -1);
        self::assertSame('anonymous', $anonymous['login']);
        self::assertSame('protected', $anonymous['account_status']);
    }

    /**
     * @throws \Exception
     */
    public function testAddReturnsBadRequestWhenNoInstanceIdWasAssigned(): void
    {
        $this->prepareDatabaseForTenantProvisioning();

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'add-instance');

        $tenantPrefix = 'tenant' . substr(md5((string) microtime(true)), 0, 6);
        [$request, , $tenantDir] = $this->createTenantRequest($token, $tenantPrefix);

        $instance = $this->createMock(Instance::class);
        $instance->expects($this->once())->method('create')->willReturn(0);
        $instance->expects($this->never())->method('delete');

        $controller = new InstanceController($instance, $this->createSystemStub());
        $controller->setContainer($container);

        try {
            $response = $controller->add($request);
        } finally {
            $this->removeDirectory($tenantDir);
        }

        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(['error' => 0], $payload);
    }

    /**
     * @throws \Exception
     */
    public function testAddRemovesTheInstanceWhenTheClientFolderCannotBeCreated(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'add-instance');

        $tenantPrefix = 'blocked' . substr(md5((string) microtime(true)), 0, 6);
        [$request, , $tenantDir] = $this->createTenantRequest($token, $tenantPrefix);

        // A regular file where the client folder should go makes mkdir() fail.
        self::assertNotFalse(file_put_contents($tenantDir, ''));

        $instance = $this->createMock(Instance::class);
        $instance->expects($this->once())->method('create')->willReturn(17);
        $instance->expects($this->once())->method('delete')->with(17);

        $controller = new InstanceController($instance, $this->createSystemStub());
        $controller->setContainer($container);

        // mkdir() warns about the existing path; PHPUnit would otherwise fail the test on it.
        set_error_handler(static fn(): bool => true);
        try {
            $response = $controller->add($request);
        } finally {
            restore_error_handler();
            unlink($tenantDir);
        }

        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(['error' => 'Cannot create instance.'], $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchTenantUser(string $tablePrefix, int $userId): array
    {
        $result = $this->dbHandle->query(sprintf(
            'SELECT u.login, u.account_status, d.email FROM %1$sfaquser u'
            . ' LEFT JOIN %1$sfaquserdata d ON d.user_id = u.user_id WHERE u.user_id = %2$d',
            $tablePrefix,
            $userId,
        ));
        self::assertNotFalse($result);
        $row = $this->dbHandle->fetchArray($result);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @throws \Exception
     */
    private function createValidCsrfToken(Session $session, string $page): string
    {
        $token = \phpMyFAQ\Session\Token::getInstance($session)->getTokenString($page);
        $_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)] = $token;

        return $token;
    }

    private function createAuthenticatedContainer(): ContainerInterface
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(static function (int $userId, mixed $right): bool {
                return $userId === 42
                && in_array(
                    $right,
                    [
                        PermissionType::INSTANCE_ADD->value,
                        PermissionType::INSTANCE_DELETE->value,
                    ],
                    true,
                );
            });

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

        $session = new Session(new MockArraySessionStorage());
        $adminLog = $this->createStub(AdminLog::class);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $adminLog, $session) {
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

    private function insertInstance(string $url, string $instance, string $comment): int
    {
        $nextId = (int) $this->dbHandle->nextId('faqinstances', 'id');
        $query = sprintf(
            "INSERT INTO faqinstances VALUES (%d, '%s', '%s', '%s', %s, %s)",
            $nextId,
            $this->dbHandle->escape($url),
            $this->dbHandle->escape($instance),
            $this->dbHandle->escape($comment),
            $this->dbHandle->now(),
            $this->dbHandle->now(),
        );
        self::assertNotFalse($this->dbHandle->query($query));

        return $nextId;
    }

    private function fetchInstanceById(int $instanceId): ?object
    {
        $result = $this->dbHandle->query(sprintf('SELECT * FROM faqinstances WHERE id = %d', $instanceId));
        self::assertNotFalse($result);
        $instance = $this->dbHandle->fetchObject($result);

        return $instance === false ? null : $instance;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            if ($entry->isDir()) {
                rmdir($entry->getPathname());
                continue;
            }

            unlink($entry->getPathname());
        }

        rmdir($directory);
    }

    /**
     * @throws \Exception
     */
    public function testAddReturnsBadRequestWhenTheClientUrlContainsAPath(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'add-instance');

        $controller = $this->createController();
        $controller->setContainer($container);

        // "https://tenant/path.localhost" is a valid URL, but not a bare client hostname.
        $response = $controller->add(new Request(server: ['HTTP_HOST' => 'localhost'], content: json_encode([
            'csrf' => $token,
            'url' => 'tenant/path',
            'instance' => 'Unit Test Instance',
            'comment' => 'Unit Test Comment',
            'email' => 'admin@example.com',
            'admin' => 'admin',
            'password' => 'password',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Cannot create instance: wrong URL', $payload['error']);
    }
}
