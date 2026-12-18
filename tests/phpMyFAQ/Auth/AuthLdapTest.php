<?php

namespace phpMyFAQ\Auth;

use Closure;
use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\AuthenticationSourceType;
use phpMyFAQ\Ldap as LdapCore;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\User;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[AllowMockObjectsWithoutExpectations]
class AuthLdapTest extends TestCase
{
    private Configuration $configuration;
    private Logger $logger;
    private LdapCore $ldapCore;
    private array $configValues = [];
    private array $ldapGroupConfig = [];

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        $this->logger = $this->createMock(Logger::class);
        $this->ldapCore = $this
            ->getMockBuilder(LdapCore::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['connect', 'bind', 'getCompleteName', 'getMail', 'getGroupMemberships', 'getDn'])
            ->getMock();

        $this->configuration = $this->createMock(Configuration::class);
        $this->configuration->method('getLogger')->willReturn($this->logger);
        $this->configuration
            ->method('getLdapServer')
            ->willReturn([
                0 => [
                    'ldap_server' => 'ldap.example.com',
                    'ldap_port' => 389,
                    'ldap_base' => 'dc=example,dc=com',
                    'ldap_user' => 'cn=admin,dc=example,dc=com',
                    'ldap_password' => 'secret',
                ],
            ]);
        $this->ldapGroupConfig = [
            'auto_assign' => false,
            'group_mapping' => [],
            'use_group_restriction' => false,
            'allowed_groups' => [],
        ];
        $this->configuration->method('getLdapGroupConfig')->willReturnCallback(fn(): array => $this->ldapGroupConfig);
        $this->configValues = [
            'ldap.ldap_use_multiple_servers' => false,
            'security.permLevel' => 'basic',
            'ldap.ldap_use_domain_prefix' => false,
        ];
        $this->configuration
            ->method('get')
            ->willReturnCallback(fn(string $item): mixed => $this->configValues[$item] ?? null);

        $this->ldapCore->method('connect')->willReturn(true);
    }

    public function testConstructorThrowsWhenNoLdapServerIsConfigured(): void
    {
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getLdapServer')->willReturn([]);
        $configuration
            ->expects($this->once())
            ->method('get')
            ->with('ldap.ldap_use_multiple_servers')
            ->willReturn(false);

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('An error occurred while contacting LDAP: No configuration found.');

        new AuthLdap($configuration);
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCreatePopulatesUserDataFromLdap(): void
    {
        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('createUser')->with('alice', '', 'EXAMPLE')->willReturn(true);
        $user->expects($this->once())->method('setStatus')->with('active');
        $user->expects($this->once())->method('setAuthSource')->with(AuthenticationSourceType::AUTH_LDAP->value);
        $user
            ->expects($this->once())
            ->method('setUserData')
            ->with([
                'display_name' => 'Alice Example',
                'email' => 'alice@example.com',
            ]);

        $this->ldapCore->expects($this->exactly(2))->method('connect');
        $this->ldapCore->expects($this->once())->method('getCompleteName')->with('alice')->willReturn('Alice Example');
        $this->ldapCore->expects($this->once())->method('getMail')->with('alice')->willReturn('alice@example.com');

        $auth = $this->createAuthLdap(fn(): User => $user);

        $this->assertTrue($auth->create('alice', 'secret', 'EXAMPLE'));
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCreateLogsWarningWhenGroupMembershipLookupFails(): void
    {
        $user = $this->createMock(User::class);
        $user->method('createUser')->willReturn(true);
        $user->method('getUserId')->willReturn(42);

        $this->ldapGroupConfig = [
            'auto_assign' => true,
            'group_mapping' => [],
            'use_group_restriction' => false,
            'allowed_groups' => [],
        ];
        $this->configValues['security.permLevel'] = 'medium';

        $this->ldapCore->method('getCompleteName')->willReturn(false);
        $this->ldapCore->method('getMail')->willReturn(false);
        $this->ldapCore->expects($this->once())->method('getGroupMemberships')->with('alice')->willReturn(false);
        $this->logger
            ->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('Unable to retrieve group memberships for user: alice'));

        $permission = $this->createMock(MediumPermission::class);
        $permission->expects($this->never())->method('findOrCreateGroupByName');

        $auth = $this->createAuthLdap(fn(): User => $user, fn(): MediumPermission => $permission);

        $this->assertTrue($auth->create('alice', 'secret'));
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCreateLogsInfoWhenUserCreationThrows(): void
    {
        $user = $this->createMock(User::class);
        $user
            ->expects($this->once())
            ->method('createUser')
            ->with('alice', '', '')
            ->willThrowException(new \Exception('cannot create ldap user'));
        // No account was created or loaded: the user object still points at the anonymous
        // account (user ID -1), which must stay untouched.
        $user->method('getUserId')->willReturn(-1);
        $user->method('getStatus')->willReturn('');
        $user->expects($this->never())->method('setStatus');
        $user->expects($this->never())->method('setAuthSource');
        $user->expects($this->never())->method('setUserData');

        $this->logger->expects($this->once())->method('info')->with('cannot create ldap user');
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('"alice"'));

        $permission = $this->createMock(MediumPermission::class);
        $permission->expects($this->never())->method('addToGroup');
        $this->ldapGroupConfig['auto_assign'] = true;
        $this->configValues['security.permLevel'] = 'medium';

        $auth = $this->createAuthLdap(fn(): User => $user, fn(): MediumPermission => $permission);

        $this->assertFalse($auth->create('alice', 'secret'));
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCreateUpdatesAnAlreadyExistingLocalAccount(): void
    {
        $user = $this->createMock(User::class);
        $user->method('createUser')->willThrowException(new \Exception(User::ERROR_USER_LOGIN_NOT_UNIQUE));
        $user->method('getUserId')->willReturn(42);
        $user->method('getStatus')->willReturn('active');
        $user->expects($this->once())->method('setStatus')->with('active');
        $user->expects($this->once())->method('setAuthSource')->with(AuthenticationSourceType::AUTH_LDAP->value);
        $user
            ->expects($this->once())
            ->method('setUserData')
            ->with([
                'display_name' => '',
                'email' => '',
            ]);

        $this->ldapCore->method('getCompleteName')->willReturn(false);
        $this->ldapCore->method('getMail')->willReturn(false);

        $auth = $this->createAuthLdap(fn(): User => $user);

        $this->assertFalse($auth->create('alice', 'secret'));
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCreateNamesAGroupAfterItsLeadingRdnOnly(): void
    {
        $user = $this->createMock(User::class);
        $user->method('createUser')->willReturn(true);
        $user->method('getUserId')->willReturn(7);

        $this->ldapGroupConfig['auto_assign'] = true;
        $this->configValues['security.permLevel'] = 'medium';

        $this->ldapCore->method('getCompleteName')->willReturn('Alice');
        $this->ldapCore->method('getMail')->willReturn('alice@example.com');
        $this->ldapCore
            ->method('getGroupMemberships')
            ->willReturn([
                'OU=Staff,CN=Users,DC=example,DC=com',
                'cn=Editors,CN=Users,DC=example,DC=com',
            ]);

        $groupNames = [];
        $permission = $this->createMock(MediumPermission::class);
        $permission
            ->method('findOrCreateGroupByName')
            ->willReturnCallback(static function (string $name) use (&$groupNames): int {
                $groupNames[] = $name;
                return 10;
            });

        $auth = $this->createAuthLdap(fn(): User => $user, fn(): MediumPermission => $permission);

        $this->assertTrue($auth->create('alice', 'secret'));
        $this->assertSame(['OU=Staff,CN=Users,DC=example,DC=com', 'Editors'], $groupNames);
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCreateAssignsMappedGroupsWhenAutoAssignIsEnabled(): void
    {
        $user = $this->createMock(User::class);
        $user->method('createUser')->willReturn(true);
        $user->method('getUserId')->willReturn(7);

        $this->ldapGroupConfig = [
            'auto_assign' => true,
            'group_mapping' => ['AdminGroup' => 'Administrators'],
            'use_group_restriction' => false,
            'allowed_groups' => [],
        ];
        $this->configValues['security.permLevel'] = 'medium';

        $this->ldapCore->method('getCompleteName')->willReturn('Alice');
        $this->ldapCore->method('getMail')->willReturn('alice@example.com');
        $this->ldapCore
            ->expects($this->once())
            ->method('getGroupMemberships')
            ->with('alice')
            ->willReturn([
                'CN=AdminGroup,CN=Users,DC=example,DC=com',
                'CN=Editors,CN=Users,DC=example,DC=com',
            ]);

        $permission = $this->createMock(MediumPermission::class);
        $permission
            ->expects($this->exactly(2))
            ->method('findOrCreateGroupByName')
            ->with($this->logicalOr($this->equalTo('Administrators'), $this->equalTo('Editors')))
            ->willReturnMap([
                ['Administrators', 10],
                ['Editors',        11],
            ]);
        $permission
            ->expects($this->exactly(2))
            ->method('addToGroup')
            ->with($this->equalTo(7), $this->logicalOr($this->equalTo(10), $this->equalTo(11)));

        $this->logger->expects($this->exactly(2))->method('info');

        $auth = $this->createAuthLdap(fn(): User => $user, fn(): MediumPermission => $permission);

        $this->assertTrue($auth->create('alice', 'secret'));
    }

    public function testCheckCredentialsThrowsForEmptyPassword(): void
    {
        $auth = $this->createAuthLdap();

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage(User::ERROR_USER_INCORRECT_PASSWORD);

        $auth->checkCredentials('alice', '');
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testUpdateReturnsTrue(): void
    {
        $auth = $this->createAuthLdap();

        $this->assertTrue($auth->update('alice', 'secret'));
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testDeleteReturnsTrue(): void
    {
        $auth = $this->createAuthLdap();

        $this->assertTrue($auth->delete('alice'));
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCheckCredentialsUsesDomainPrefixWhenConfigured(): void
    {
        $this->configValues['ldap.ldap_use_domain_prefix'] = true;

        $this->ldapCore->expects($this->once())->method('bind')->with('EXAMPLE\\alice', 'secret')->willReturn(true);

        $auth = $this
            ->getMockBuilder(AuthLdap::class)
            ->setConstructorArgs([$this->configuration, $this->ldapCore])
            ->onlyMethods(['create'])
            ->getMock();
        $auth->expects($this->once())->method('create')->with('alice', 'secret')->willReturn(true);

        $this->assertTrue($auth->checkCredentials('alice', 'secret', ['domain' => 'EXAMPLE']));
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCheckCredentialsThrowsWhenUserIsNotInAllowedGroup(): void
    {
        $this->configValues['ldap.ldap_use_domain_prefix'] = true;
        $this->ldapGroupConfig = [
            'auto_assign' => false,
            'group_mapping' => [],
            'use_group_restriction' => true,
            'allowed_groups' => ['CN=Admins'],
        ];

        $this->ldapCore->method('bind')->willReturn(true);
        $this->ldapCore
            ->expects($this->once())
            ->method('getGroupMemberships')
            ->with('alice')
            ->willReturn([
                'CN=Editors,CN=Users,DC=example,DC=com',
            ]);

        $auth = $this->createAuthLdap();

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('User is not a member of any allowed LDAP/Active Directory groups');

        $auth->checkCredentials('alice', 'secret', ['domain' => 'EXAMPLE']);
    }

    /**
     * An enabled restriction without a configured group must not let everybody in.
     *
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCheckCredentialsDeniesEveryoneWhenTheRestrictionHasNoAllowedGroups(): void
    {
        $this->configValues['ldap.ldap_use_domain_prefix'] = true;
        $this->ldapGroupConfig['use_group_restriction'] = true;
        $this->ldapGroupConfig['allowed_groups'] = [];

        $this->ldapCore->method('bind')->willReturn(true);
        $this->ldapCore->method('getGroupMemberships')->willReturn(['CN=Editors,CN=Users,DC=example,DC=com']);
        $this->logger
            ->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('ldap.ldap_group_allowed_groups is empty'));

        $auth = $this
            ->getMockBuilder(AuthLdap::class)
            ->setConstructorArgs([$this->configuration, $this->ldapCore])
            ->onlyMethods(['create'])
            ->getMock();
        $auth->expects($this->never())->method('create');

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('User is not a member of any allowed LDAP/Active Directory groups');

        $auth->checkCredentials('alice', 'secret', ['domain' => 'EXAMPLE']);
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCheckCredentialsThrowsWhenBindFails(): void
    {
        $this->configValues['ldap.ldap_use_domain_prefix'] = false;

        $this->ldapCore
            ->expects($this->once())
            ->method('getDn')
            ->with('alice')
            ->willReturn('cn=alice,dc=example,dc=com');
        $this->ldapCore->method('bind')->willReturn(false);
        $this->ldapCore->error = 'LDAP bind failed';

        $auth = $this->createAuthLdap();

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('LDAP bind failed');

        $auth->checkCredentials('alice', 'secret');
    }

    /**
     * A locally blocked account must not be silently reactivated by a successful LDAP bind.
     * create() must throw and leave the account untouched instead of running setStatus('active').
     *
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCreateDoesNotReactivateBlockedLocalAccount(): void
    {
        $user = $this->createMock(User::class);
        $user->method('createUser')->willThrowException(new \Exception('Login is not unique.'));
        $user->method('getStatus')->willReturn('blocked');
        $user->expects($this->never())->method('setStatus');

        $auth = $this->createAuthLdap(fn(): User => $user);

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('Local account "blockedUser" is blocked and cannot be activated via LDAP.');

        $auth->create('blockedUser', 'irrelevant-password');
    }

    /**
     * A locally protected account must likewise be off-limits to LDAP activation.
     *
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCreateDoesNotReactivateProtectedLocalAccount(): void
    {
        $user = $this->createMock(User::class);
        $user->method('createUser')->willThrowException(new \Exception('Login is not unique.'));
        $user->method('getStatus')->willReturn('protected');
        $user->expects($this->never())->method('setStatus');

        $auth = $this->createAuthLdap(fn(): User => $user);

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('Local account "protectedUser" is protected and cannot be activated via LDAP.');

        $auth->create('protectedUser', 'irrelevant-password');
    }

    /**
     * A status stored in another letter case is the same status.
     *
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCreateDoesNotReactivateAProtectedLocalAccountStoredInAnotherLetterCase(): void
    {
        $user = $this->createMock(User::class);
        $user->method('createUser')->willThrowException(new \Exception('Login is not unique.'));
        $user->method('getStatus')->willReturn('Protected');
        $user->expects($this->never())->method('setStatus');

        $auth = $this->createAuthLdap(fn(): User => $user);

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('Local account "protectedUser" is protected and cannot be activated via LDAP.');

        $auth->create('protectedUser', 'irrelevant-password');
    }

    /**
     * @throws \ReflectionException
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testIsValidLoginReturnsLengthOfCompleteName(): void
    {
        $this->ldapCore->expects($this->once())->method('getCompleteName')->with('alice')->willReturn('Alice Example');

        $auth = $this->createAuthLdap();

        $this->assertSame(13, $auth->isValidLogin('alice'));

        $reflection = new ReflectionClass($auth);
        $method = $reflection->getMethod('extractGroupNameFromDn');
        $this->assertSame('Domain Admins', $method->invoke($auth, 'CN=Domain Admins,CN=Users,DC=example,DC=com'));
        $this->assertSame('plain-group', $method->invoke($auth, 'plain-group'));
    }

    /**
     * @throws \ReflectionException
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testPrivateCreateUserUsesInjectedFactory(): void
    {
        $user = $this->createMock(User::class);
        $auth = $this->createAuthLdap(fn(): User => $user);

        $reflection = new ReflectionClass($auth);
        $method = $reflection->getMethod('createUser');

        $this->assertSame($user, $method->invoke($auth));
    }

    /**
     * @throws \ReflectionException
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testPrivateCreateUserFallsBackToConcreteUser(): void
    {
        $auth = $this->createAuthLdap();

        $reflection = new ReflectionClass($auth);
        $method = $reflection->getMethod('createUser');
        $createdUser = $method->invoke($auth);

        $this->assertInstanceOf(User::class, $createdUser);
    }

    /**
     * @throws \ReflectionException
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testPrivateCreateMediumPermissionUsesInjectedFactory(): void
    {
        $permission = $this->createMock(MediumPermission::class);
        $auth = $this->createAuthLdap(null, fn(): MediumPermission => $permission);

        $reflection = new ReflectionClass($auth);
        $method = $reflection->getMethod('createMediumPermission');

        $this->assertSame($permission, $method->invoke($auth));
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCheckCredentialsConnectsToTheFirstConfiguredServerWhenMultipleServersAreUsed(): void
    {
        $this->configValues['ldap.ldap_use_multiple_servers'] = true;
        $this->configValues['ldap.ldap_use_domain_prefix'] = true;

        $this->ldapCore->method('bind')->willReturn(true);
        // constructor, server selection in checkCredentials, user bind
        $this->ldapCore->expects($this->exactly(3))->method('connect');

        $auth = $this
            ->getMockBuilder(AuthLdap::class)
            ->setConstructorArgs([$this->configuration, $this->ldapCore])
            ->onlyMethods(['create'])
            ->getMock();
        $auth->expects($this->once())->method('create')->with('alice', 'secret')->willReturn(true);

        $this->assertTrue($auth->checkCredentials('alice', 'secret', ['domain' => 'EXAMPLE']));
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testIsValidLoginConnectsToTheFirstConfiguredServerWhenMultipleServersAreUsed(): void
    {
        $this->configValues['ldap.ldap_use_multiple_servers'] = true;

        // constructor, server selection in isValidLogin, and the lookup connection
        $this->ldapCore->expects($this->exactly(3))->method('connect');
        $this->ldapCore->expects($this->once())->method('getCompleteName')->with('alice')->willReturn('Alice');

        $auth = $this->createAuthLdap();

        $this->assertSame(5, $auth->isValidLogin('alice'));
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCheckCredentialsThrowsWhenGroupMembershipsCannotBeRead(): void
    {
        $this->configValues['ldap.ldap_use_domain_prefix'] = true;
        $this->ldapGroupConfig = [
            'auto_assign' => false,
            'group_mapping' => [],
            'use_group_restriction' => true,
            'allowed_groups' => ['CN=Admins'],
        ];

        $this->ldapCore->method('bind')->willReturn(true);
        $this->ldapCore->expects($this->once())->method('getGroupMemberships')->with('alice')->willReturn(false);

        $auth = $this->createAuthLdap();

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('Unable to retrieve user group memberships');

        $auth->checkCredentials('alice', 'secret', ['domain' => 'EXAMPLE']);
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCheckCredentialsAcceptsUsersInAnAllowedGroup(): void
    {
        $this->configValues['ldap.ldap_use_domain_prefix'] = true;
        $this->ldapGroupConfig = [
            'auto_assign' => false,
            'group_mapping' => [],
            'use_group_restriction' => true,
            'allowed_groups' => ['CN=Editors', ' CN=Admins '],
        ];

        $this->ldapCore->method('bind')->willReturn(true);
        $this->ldapCore
            ->expects($this->once())
            ->method('getGroupMemberships')
            ->with('alice')
            ->willReturn(['CN=Users,DC=example,DC=com', 'CN=Admins,CN=Users,DC=example,DC=com']);

        $auth = $this
            ->getMockBuilder(AuthLdap::class)
            ->setConstructorArgs([$this->configuration, $this->ldapCore])
            ->onlyMethods(['create'])
            ->getMock();
        $auth->expects($this->once())->method('create')->with('alice', 'secret')->willReturn(true);

        $this->assertTrue($auth->checkCredentials('alice', 'secret', ['domain' => 'EXAMPLE']));
    }

    /**
     * @return array<string, array{0: list<string>, 1: list<string>}>
     */
    public static function groupsThatMustNotMatchProvider(): array
    {
        return [
            'name is only a suffix of the group name' => [
                ['Admins'],
                ['CN=Not-Admins,CN=Users,DC=example,DC=com'],
            ],
            'RDN is only a prefix of the group RDN' => [
                ['CN=Admin'],
                ['CN=Admins,CN=Users,DC=example,DC=com'],
            ],
            'name only matches a parent container' => [
                ['Users'],
                ['CN=Editors,CN=Users,DC=example,DC=com'],
            ],
            'name only matches a domain component' => [
                ['example'],
                ['CN=Editors,CN=Users,DC=example,DC=com'],
            ],
            'empty entry from a trailing comma' => [
                ['Admins', ' '],
                ['CN=Editors,CN=Users,DC=example,DC=com'],
            ],
        ];
    }

    /**
     * @param list<string> $allowedGroups
     * @param list<string> $userGroups
     * @throws \phpMyFAQ\Core\Exception
     */
    #[DataProvider('groupsThatMustNotMatchProvider')]
    public function testCheckCredentialsDeniesGroupsThatOnlyPartiallyMatch(
        array $allowedGroups,
        array $userGroups,
    ): void {
        $this->ldapGroupConfig = [
            'auto_assign' => false,
            'group_mapping' => [],
            'use_group_restriction' => true,
            'allowed_groups' => $allowedGroups,
        ];

        $this->ldapCore->method('bind')->willReturn(true);
        $this->ldapCore->method('getDn')->willReturn('uid=alice,dc=example,dc=com');
        $this->ldapCore->method('getGroupMemberships')->willReturn($userGroups);

        $auth = $this
            ->getMockBuilder(AuthLdap::class)
            ->setConstructorArgs([$this->configuration, $this->ldapCore])
            ->onlyMethods(['create'])
            ->getMock();
        $auth->expects($this->never())->method('create');

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('User is not a member of any allowed LDAP/Active Directory groups');

        $auth->checkCredentials('alice', 'secret');
    }

    /**
     * @return array<string, array{0: list<string>}>
     */
    public static function allowedGroupFormsProvider(): array
    {
        return [
            'group name' => [['Admins']],
            'group name in another case' => [['admins']],
            'leading RDN' => [['CN=Admins']],
            'full DN' => [['CN=Admins,CN=Users,DC=example,DC=com']],
            'full DN split at its commas by the configuration' => [
                ['CN=Admins', 'CN=Users', 'DC=example', 'DC=com'],
            ],
        ];
    }

    /**
     * @param list<string> $allowedGroups
     * @throws \phpMyFAQ\Core\Exception
     */
    #[DataProvider('allowedGroupFormsProvider')]
    public function testCheckCredentialsAcceptsEveryInputFormOfAnAllowedGroup(array $allowedGroups): void
    {
        $this->ldapGroupConfig = [
            'auto_assign' => false,
            'group_mapping' => [],
            'use_group_restriction' => true,
            'allowed_groups' => $allowedGroups,
        ];

        $this->ldapCore->method('bind')->willReturn(true);
        $this->ldapCore->method('getDn')->willReturn('uid=alice,dc=example,dc=com');
        $this->ldapCore
            ->method('getGroupMemberships')
            ->willReturn(['CN=Editors,OU=Staff,DC=example,DC=com', 'CN=Admins,CN=Users,DC=example,DC=com']);

        $auth = $this
            ->getMockBuilder(AuthLdap::class)
            ->setConstructorArgs([$this->configuration, $this->ldapCore])
            ->onlyMethods(['create'])
            ->getMock();
        $auth->expects($this->once())->method('create')->with('alice', 'secret')->willReturn(true);

        $this->assertTrue($auth->checkCredentials('alice', 'secret'));
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCheckCredentialsMatchesAFullDnRegardlessOfSpacesAroundItsSeparators(): void
    {
        $this->ldapGroupConfig = [
            'auto_assign' => false,
            'group_mapping' => [],
            'use_group_restriction' => true,
            'allowed_groups' => ['CN=Admins,OU=Groups,DC=example,DC=com'],
        ];

        $this->ldapCore->method('bind')->willReturn(true);
        $this->ldapCore->method('getDn')->willReturn('uid=alice,dc=example,dc=com');
        $this->ldapCore->method('getGroupMemberships')->willReturn(['cn=Admins, ou=Groups, dc=example, dc=com']);

        $auth = $this
            ->getMockBuilder(AuthLdap::class)
            ->setConstructorArgs([$this->configuration, $this->ldapCore])
            ->onlyMethods(['create'])
            ->getMock();
        $auth->expects($this->once())->method('create')->with('alice', 'secret')->willReturn(true);

        $this->assertTrue($auth->checkCredentials('alice', 'secret'));
    }

    /**
     * The restriction flag arrives as a boolean: Configuration::get() converts the stored
     * 'true'. A disabled restriction must not consult the directory for groups at all.
     *
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testCheckCredentialsSkipsTheGroupCheckWhenTheRestrictionIsDisabled(): void
    {
        $this->ldapGroupConfig = [
            'auto_assign' => false,
            'group_mapping' => [],
            'use_group_restriction' => false,
            'allowed_groups' => ['Admins'],
        ];

        $this->ldapCore->method('bind')->willReturn(true);
        $this->ldapCore->method('getDn')->willReturn('uid=alice,dc=example,dc=com');
        $this->ldapCore->expects($this->never())->method('getGroupMemberships');

        $auth = $this
            ->getMockBuilder(AuthLdap::class)
            ->setConstructorArgs([$this->configuration, $this->ldapCore])
            ->onlyMethods(['create'])
            ->getMock();
        $auth->expects($this->once())->method('create')->with('alice', 'secret')->willReturn(true);

        $this->assertTrue($auth->checkCredentials('alice', 'secret'));
    }

    /**
     * @throws \ReflectionException
     * @throws \phpMyFAQ\Core\Exception
     */
    public function testPrivateCreateMediumPermissionFallsBackToConcreteMediumPermission(): void
    {
        $auth = $this->createAuthLdap();

        $reflection = new ReflectionClass($auth);
        $method = $reflection->getMethod('createMediumPermission');

        $this->assertInstanceOf(MediumPermission::class, $method->invoke($auth));
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    private function createAuthLdap(?callable $userFactory = null, ?callable $mediumPermissionFactory = null): AuthLdap
    {
        return new AuthLdap(
            $this->configuration,
            $this->ldapCore,
            $userFactory === null ? null : Closure::fromCallable($userFactory),
            $mediumPermissionFactory === null ? null : Closure::fromCallable($mediumPermissionFactory),
        );
    }
}
