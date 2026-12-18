<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Administration\AdminMenuBuilder;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Entity\InstanceEntity;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Instance;
use phpMyFAQ\Instance\Client;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Session\Token;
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

    /**
     * @throws \Exception
     */
    public function testEditRendersExistingInstance(): void
    {
        $instance = $this->createMock(Instance::class);
        $instance
            ->expects($this->once())
            ->method('getById')
            ->with(7)
            ->willReturn((object) [
                'id' => 7,
                'url' => 'https://demo.example.com',
                'instance' => 'demo',
                'comment' => 'Demo instance',
            ]);
        $instance->expects($this->once())->method('getInstanceConfig')->with(7)->willReturn(['isMaster' => 'false']);

        $controller = new InstanceController(
            $instance,
            new TestInstanceClient($this->configuration),
            $this->createSystemStub(),
        );
        $controller->setContainer($this->createControllerContainer());

        $response = $controller->edit(new Request([], [], ['id' => '7']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Demo instance', (string) $response->getContent());
        self::assertStringContainsString('https://demo.example.com', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testUpdateMovesClientFolderWhenUrlChangesForNonMasterInstance(): void
    {
        $instance = $this->createMock(Instance::class);
        $instance->method('getAll')->willReturn([$this->createSite(1, 'https://old.example.com', 'demo', 'Demo')]);
        $instance->method('getInstanceConfig')->willReturn(['isMaster' => false]);
        $instance->expects($this->once())->method('getConfig')->with('isMaster')->willReturn(false);
        $instance->expects($this->once())->method('setId')->with(1);

        $client = new TestInstanceClient($this->configuration);
        TestInstanceClient::$moveClientFolderCalls = [];
        TestInstanceClient::$deleteClientFolderCalls = [];
        TestInstanceClient::$updateCalls = 0;
        $client->currentInstance = (object) ['url' => 'https://old.example.com'];
        $client->updateReturnValue = true;

        $container = $this->createControllerContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-instance');

        $controller = new InstanceController($instance, $client, $this->createSystemStub());
        $controller->setContainer($container);

        $response = $controller->update(
            new Request(server: ['HTTP_HOST' => 'example.com'], request: [
                'pmf-csrf-token' => $token,
                'id' => '1',
                'url' => 'https://new.example.com',
                'instance' => 'demo',
                'comment' => 'Demo moved',
            ]),
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('alert-success', (string) $response->getContent());
        self::assertSame(
            [['https://old.example.com', 'https://new.example.com']],
            TestInstanceClient::$moveClientFolderCalls,
        );
        self::assertSame(['https://old.example.com'], TestInstanceClient::$deleteClientFolderCalls);
        self::assertSame(1, TestInstanceClient::$updateCalls);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateDoesNotRenderSuccessWhenUpdateFails(): void
    {
        $instance = $this->createMock(Instance::class);
        $instance->method('getAll')->willReturn([$this->createSite(1, 'https://old.example.com', 'demo', 'Demo')]);
        $instance->method('getInstanceConfig')->willReturn(['isMaster' => false]);
        $instance->expects($this->once())->method('getConfig')->with('isMaster')->willReturn(false);
        $instance->expects($this->once())->method('setId')->with(1);

        $client = new TestInstanceClient($this->configuration);
        TestInstanceClient::$moveClientFolderCalls = [];
        TestInstanceClient::$deleteClientFolderCalls = [];
        TestInstanceClient::$updateCalls = 0;
        $client->currentInstance = (object) ['url' => 'https://old.example.com'];
        $client->updateReturnValue = false;

        $container = $this->createControllerContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-instance');

        $controller = new InstanceController($instance, $client, $this->createSystemStub());
        $controller->setContainer($container);

        $response = $controller->update(
            new Request(server: ['HTTP_HOST' => 'example.com'], request: [
                'pmf-csrf-token' => $token,
                'id' => '1',
                'url' => 'https://stable.example.com',
                'instance' => 'demo',
                'comment' => 'Broken demo',
            ]),
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringNotContainsString('alert-success', (string) $response->getContent());
        self::assertSame(1, TestInstanceClient::$updateCalls);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRejectsInvalidCsrfToken(): void
    {
        $controller = new InstanceController(
            $this->createStub(Instance::class),
            new TestInstanceClient($this->configuration),
            $this->createSystemStub(),
        );
        $controller->setContainer($this->createControllerContainer());

        $this->expectException(UnauthorizedHttpException::class);

        $controller->update(new Request([], ['pmf-csrf-token' => 'forged', 'id' => '1']));
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRendersErrorForInvalidInstanceUrl(): void
    {
        $instance = $this->createMock(Instance::class);
        $instance->method('getAll')->willReturn([$this->createSite(1, 'https://old.example.com', 'demo', 'Demo')]);
        $instance->method('getInstanceConfig')->willReturn(['isMaster' => false]);
        $instance->expects($this->never())->method('getConfig');

        $client = new TestInstanceClient($this->configuration);
        TestInstanceClient::$moveClientFolderCalls = [];
        $client->currentInstance = (object) ['url' => 'https://old.example.com'];

        $container = $this->createControllerContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-instance');

        $controller = new InstanceController($instance, $client, $this->createSystemStub());
        $controller->setContainer($container);

        $response = $controller->update(
            new Request(server: ['HTTP_HOST' => 'example.com'], request: [
                'pmf-csrf-token' => $token,
                'id' => '1',
                'url' => 'not a url',
                'instance' => 'demo',
                'comment' => 'Broken',
            ]),
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Invalid instance URL.', (string) $response->getContent());
        self::assertSame([], TestInstanceClient::$moveClientFolderCalls);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReportsDatabaseErrorWhenOriginalUrlCannotBeMoved(): void
    {
        $instance = $this->createMock(Instance::class);
        $instance->method('getAll')->willReturn([$this->createSite(1, 'broken', 'demo', 'Demo')]);
        $instance->method('getInstanceConfig')->willReturn(['isMaster' => false]);
        $instance->expects($this->once())->method('getConfig')->with('isMaster')->willReturn(false);

        $client = new TestInstanceClient($this->configuration);
        TestInstanceClient::$moveClientFolderCalls = [];
        TestInstanceClient::$deleteClientFolderCalls = [];
        $client->currentInstance = (object) ['url' => null];
        $client->updateReturnValue = true;

        $container = $this->createControllerContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-instance');

        $controller = new InstanceController($instance, $client, $this->createSystemStub());
        $controller->setContainer($container);

        $response = $controller->update(
            new Request(server: ['HTTP_HOST' => 'example.com'], request: [
                'pmf-csrf-token' => $token,
                'id' => '1',
                'url' => 'https://new.example.com',
                'instance' => 'demo',
                'comment' => 'Demo',
            ]),
        );

        // The database error is logged, but a successful update still wins the rendered result.
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('alert-success', (string) $response->getContent());
        self::assertSame([['', 'https://new.example.com']], TestInstanceClient::$moveClientFolderCalls);
        self::assertSame([''], TestInstanceClient::$deleteClientFolderCalls);
    }

    /**
     * @throws \Exception
     */
    public function testIndexIsForbiddenOnATenantInstance(): void
    {
        $controller = $this->createTenantController();

        $this->expectException(ForbiddenException::class);
        $controller->index(new Request());
    }

    /**
     * @throws \Exception
     */
    public function testEditIsForbiddenOnATenantInstance(): void
    {
        $controller = $this->createTenantController();

        $this->expectException(ForbiddenException::class);
        $controller->edit(new Request([], [], ['id' => '7']));
    }

    /**
     * A tenant admin must not point an instance row at the hostname of another instance.
     *
     * @throws \Exception
     */
    public function testUpdateIsForbiddenOnATenantInstance(): void
    {
        TestInstanceClient::$updateCalls = 0;
        $controller = $this->createTenantController();

        try {
            $controller->update(new Request(server: ['HTTP_HOST' => 'a.example.com'], request: [
                'pmf-csrf-token' => 'irrelevant',
                'id' => '2',
                'url' => 'https://b.example.com',
                'instance' => 'poc',
                'comment' => 'poc',
            ]));
            self::fail('A tenant instance must not update instances.');
        } catch (ForbiddenException) {
            self::assertSame(0, TestInstanceClient::$updateCalls);
        }
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRejectsAHostnameOutsideTheMasterHost(): void
    {
        $response = $this->updateInstanceUrl('https://tenant.other.test');

        self::assertStringContainsString('Invalid instance URL.', (string) $response->getContent());
        self::assertSame(0, TestInstanceClient::$updateCalls);
        self::assertSame([], TestInstanceClient::$moveClientFolderCalls);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRejectsTheMasterHostItself(): void
    {
        $response = $this->updateInstanceUrl('https://example.com');

        self::assertStringContainsString('Invalid instance URL.', (string) $response->getContent());
        self::assertSame(0, TestInstanceClient::$updateCalls);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRejectsAHostnameThatAlreadyHasAClientFolder(): void
    {
        $clientFolder = PMF_ROOT_DIR . '/multisite/taken-by-test.example.com';
        self::assertDirectoryDoesNotExist($clientFolder);
        self::assertTrue(mkdir($clientFolder, 0777, true));

        try {
            $response = $this->updateInstanceUrl('https://taken-by-test.example.com');
        } finally {
            rmdir($clientFolder);
        }

        self::assertStringContainsString('Invalid instance URL.', (string) $response->getContent());
        self::assertSame(0, TestInstanceClient::$updateCalls);
        self::assertSame([], TestInstanceClient::$moveClientFolderCalls);
    }

    /**
     * Sends an update for instance 1 (https://old.example.com) from the master host example.com.
     *
     * @throws \Exception
     */
    private function updateInstanceUrl(string $url): Response
    {
        $instance = $this->createStub(Instance::class);
        $instance->method('getAll')->willReturn([$this->createSite(1, 'https://old.example.com', 'demo', 'Demo')]);
        $instance->method('getInstanceConfig')->willReturn(['isMaster' => false]);
        $instance->method('getConfig')->willReturn(false);

        $client = new TestInstanceClient($this->configuration);
        TestInstanceClient::$moveClientFolderCalls = [];
        TestInstanceClient::$deleteClientFolderCalls = [];
        TestInstanceClient::$updateCalls = 0;
        $client->currentInstance = (object) ['url' => 'https://old.example.com'];

        $container = $this->createControllerContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-instance');

        $controller = new InstanceController($instance, $client, $this->createSystemStub());
        $controller->setContainer($container);

        return $controller->update(new Request(server: ['HTTP_HOST' => 'example.com'], request: [
            'pmf-csrf-token' => $token,
            'id' => '1',
            'url' => $url,
            'instance' => 'demo',
            'comment' => 'Demo',
        ]));
    }

    private function createSystemStub(bool $isMasterInstance = true): System
    {
        $system = $this->createStub(System::class);
        $system->method('isMasterInstance')->willReturn($isMasterInstance);

        return $system;
    }

    private function createTenantController(): InstanceController
    {
        $controller = new InstanceController(
            $this->createStub(Instance::class),
            new TestInstanceClient($this->configuration),
            $this->createSystemStub(isMasterInstance: false),
        );
        $controller->setContainer($this->createControllerContainer());

        return $controller;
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

    private function createSite(int $id, string $url, string $instance, string $comment): object
    {
        return (object) [
            'id' => $id,
            'url' => $url,
            'instance' => $instance,
            'comment' => $comment,
        ];
    }

    private function createControllerContainer(): ContainerInterface
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => $userId === 42
                && in_array(
                    $right,
                    [
                        PermissionType::INSTANCE_ADD,
                        PermissionType::INSTANCE_ADD->value,
                        PermissionType::INSTANCE_EDIT,
                        PermissionType::INSTANCE_EDIT->value,
                    ],
                    true,
                ),
            );

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);
        $currentUser
            ->method('getUserData')
            ->willReturnMap([
                ['display_name', 'Test User'],
                ['email',        'test@example.com'],
            ]);

        $session = new Session(new MockArraySessionStorage());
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

final class TestInstanceClient extends Client
{
    public \stdClass $currentInstance;
    public bool $updateReturnValue = true;
    /** Static because the controller works on clones of the injected client. */
    public static int $updateCalls = 0;
    /** @var array<int, array{0:string,1:string}> */
    public static array $moveClientFolderCalls = [];
    /** @var string[] */
    public static array $deleteClientFolderCalls = [];

    public function setFileSystem(\phpMyFAQ\Filesystem\Filesystem $fileSystem): void {}

    public function getById(int $id): \stdClass
    {
        return $this->currentInstance;
    }

    public function update(int $id, InstanceEntity $instanceEntity): bool
    {
        ++self::$updateCalls;

        return $this->updateReturnValue;
    }

    public function moveClientFolder(string $oldHostname, string $newHostname): bool
    {
        self::$moveClientFolderCalls[] = [$oldHostname, (string) $newHostname];
        return true;
    }

    public function deleteClientFolder(string $hostname): bool
    {
        self::$deleteClientFolderCalls[] = $hostname;
        return true;
    }
}
