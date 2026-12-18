<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

final class LdapControllerTestRuntime
{
    public static ?bool $ldapExtensionLoaded = null;
}

function extension_loaded(string $extension): bool
{
    if ($extension === 'ldap' && LdapControllerTestRuntime::$ldapExtensionLoaded !== null) {
        return LdapControllerTestRuntime::$ldapExtensionLoaded;
    }

    return \extension_loaded($extension);
}

use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Ldap;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[CoversClass(LdapController::class)]
#[UsesNamespace('phpMyFAQ')]
final class LdapControllerTest extends TestCase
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
        LdapControllerTestRuntime::$ldapExtensionLoaded = null;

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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-ldap-api-controller-');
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
        LdapControllerTestRuntime::$ldapExtensionLoaded = null;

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

    private function createController(?Ldap $ldap = null): LdapController
    {
        return new LdapController($ldap ?? $this->createStub(Ldap::class));
    }

    private function createAuthenticatedContainer(): ContainerInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => $userId === 42
                && in_array(
                    $right,
                    [PermissionType::CONFIGURATION_EDIT, PermissionType::CONFIGURATION_EDIT->value],
                    true,
                ),
            );

        $currentUser = $this->createStub(CurrentUser::class);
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

    private function createAuthenticatedContainerWithoutPermission(): ContainerInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(false);

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(4711);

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

    public function testConfigurationRequiresConfigurationEditPermission(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainerWithoutPermission();
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->enforceAccessControl($controller, 'configuration', $container, new Request());
        $controller->configuration();
    }

    public function testHealthcheckRequiresConfigurationEditPermission(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainerWithoutPermission();
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->enforceAccessControl($controller, 'healthcheck', $container, new Request());
        $controller->healthcheck();
    }

    public function testConfigurationRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'configuration', $this->createGuestContainer(), new Request());
        $controller->configuration();
    }

    public function testHealthcheckRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'healthcheck', $this->createGuestContainer(), new Request());
        $controller->healthcheck();
    }

    public function testConfigurationStripsPasswords(): void
    {
        $configurationReflection = new \ReflectionClass(Configuration::class);
        $configProperty = $configurationReflection->getProperty('config');
        $config = $configProperty->getValue($this->configuration);
        $config['core.ldapServer'] = [[
            'ldap_server' => 'ldap.example.com',
            'ldap_port' => '389',
            'ldap_base' => 'dc=example,dc=com',
            'ldap_user' => 'cn=admin,dc=example,dc=com',
            'ldap_password' => 'secret-password',
        ]];
        $configProperty->setValue($this->configuration, $config);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->configuration();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('servers', $payload);
        self::assertArrayHasKey('mapping', $payload);
        self::assertArrayHasKey('options', $payload);
        self::assertArrayHasKey('groupConfig', $payload);
        self::assertArrayHasKey('generalSettings', $payload);

        // Verify passwords are stripped
        foreach ($payload['servers'] as $server) {
            self::assertSame('********', $server['ldap_password']);
        }
        self::assertTrue($payload['generalSettings']['domainPrefix']);
        self::assertFalse($payload['generalSettings']['sasl']);
        self::assertFalse($payload['generalSettings']['anonymousLogin']);
        self::assertFalse($payload['generalSettings']['dynamicLogin']);
        self::assertSame('uid', $payload['generalSettings']['dynamicLoginAttribute']);
        self::assertFalse($payload['generalSettings']['multipleServers']);
    }

    public function testHealthcheckReturnsUnavailableWhenExtensionMissing(): void
    {
        LdapControllerTestRuntime::$ldapExtensionLoaded = false;

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->healthcheck();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertFalse($payload['available']);
        self::assertSame('unavailable', $payload['status']);
        self::assertStringContainsString('LDAP extension', $payload['error']);
        self::assertArrayHasKey('servers', $payload);
        self::assertSame([], $payload['servers']);
    }

    public function testHealthcheckReturnsUnavailableWhenNoServerIsConfigured(): void
    {
        if (!extension_loaded('ldap')) {
            self::markTestSkipped('LDAP extension is not loaded; covered by missing extension path.');
        }

        $configurationReflection = new \ReflectionClass(Configuration::class);
        $configProperty = $configurationReflection->getProperty('config');
        $config = $configProperty->getValue($this->configuration);
        $config['core.ldapServer'] = [];
        $configProperty->setValue($this->configuration, $config);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->healthcheck();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertFalse($payload['available']);
        self::assertSame('unavailable', $payload['status']);
        self::assertSame('No LDAP server configured.', $payload['error']);
        self::assertSame([], $payload['servers']);
    }
}
