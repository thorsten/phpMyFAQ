<?php

declare(strict_types=1);

namespace phpMyFAQ\Auth;

use Monolog\Logger;
use phpMyFAQ\Auth;
use phpMyFAQ\Auth\Oidc\OidcClientConfig;
use phpMyFAQ\Auth\Oidc\OidcProviderConfig;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Json;
use phpMyFAQ\Encryption;
use phpMyFAQ\EncryptionTypes\Hash;
use phpMyFAQ\Enums\AuthenticationSourceType;
use phpMyFAQ\Environment;
use phpMyFAQ\Permission;
use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Permission\BasicPermissionRepository;
use phpMyFAQ\Permission\GroupCategoryPermissionRepository;
use phpMyFAQ\Permission\LanguagePermissionRepository;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Permission\MediumPermissionRepository;
use phpMyFAQ\User;
use phpMyFAQ\User\UserData;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(AuthKeycloak::class)]
#[UsesClass(Json::class)]
#[UsesClass(OidcClientConfig::class)]
#[UsesClass(OidcProviderConfig::class)]
#[UsesClass(Auth::class)]
#[UsesClass(AuthDatabase::class)]
#[UsesClass(BasicPermission::class)]
#[UsesClass(BasicPermissionRepository::class)]
#[UsesClass(Encryption::class)]
#[UsesClass(Environment::class)]
#[UsesClass(GroupCategoryPermissionRepository::class)]
#[UsesClass(Hash::class)]
#[UsesClass(LanguagePermissionRepository::class)]
#[UsesClass(MediumPermission::class)]
#[UsesClass(MediumPermissionRepository::class)]
#[UsesClass(PasswordHasher::class)]
#[UsesClass(Permission::class)]
#[UsesClass(User::class)]
#[UsesClass(UserData::class)]
#[UsesClass(\phpMyFAQ\Permission\RightGrant::class)]
#[UsesClass(\phpMyFAQ\Permission\RightScope::class)]
final class AuthKeycloakTest extends TestCase
{
    public function testCheckCredentialsReturnsTrueForExistingLinkedUser(): void
    {
        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('getUserByLogin')->with('john', false)->willReturn(true);
        $user->expects($this->once())->method('getUserData')->with('keycloak_sub')->willReturn('subject-123');

        $auth = new AuthKeycloak(
            $this->createStub(Configuration::class),
            $this->createProviderConfig(autoProvision: false),
            ['sub' => 'subject-123', 'preferred_username' => 'john'],
            'john',
            static fn(): User => $user,
        );

        $this->assertTrue($auth->checkCredentials('john', ''));
    }

    public function testCheckCredentialsRejectsExistingUserWithoutStoredSubject(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getLogger')->willReturn($this->createStub(Logger::class));

        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('getUserByLogin')->with('john', false)->willReturn(true);
        $user->expects($this->once())->method('getUserData')->with('keycloak_sub')->willReturn('');
        $user->expects($this->never())->method('createUser');
        $user->expects($this->never())->method('setUserData');

        $auth = new AuthKeycloak(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            ['sub' => 'subject-123', 'preferred_username' => 'john', 'email' => 'john@example.com'],
            'john',
            static fn(): User => $user,
        );

        $this->assertFalse($auth->checkCredentials('john', ''));
    }

    public function testCheckCredentialsRejectsExistingUserLinkedToAnotherSubject(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getLogger')->willReturn($this->createStub(Logger::class));

        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('getUserByLogin')->with('john', false)->willReturn(true);
        $user->expects($this->once())->method('getUserData')->with('keycloak_sub')->willReturn('other-subject');
        $user->expects($this->never())->method('setUserData');

        $auth = new AuthKeycloak(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            ['sub' => 'subject-123', 'preferred_username' => 'john'],
            'john',
            static fn(): User => $user,
        );

        $this->assertFalse($auth->checkCredentials('john', ''));
    }

    public function testCheckCredentialsSynchronizesGroupsForExistingUserWhenEnabled(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'keycloak.groupSyncOnLogin' => 'true',
                'keycloak.groupMapping' => '{"manage-users":"Administrators","faq-editors":"faq-editors"}',
                'keycloak.clientId' => 'phpmyfaq',
                'security.permLevel' => 'medium',
                default => null,
            });
        $configuration->method('getLogger')->willReturn($this->createStub(Logger::class));

        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('getUserByLogin')->with('john', false)->willReturn(true);
        $user->expects($this->once())->method('getUserData')->with('keycloak_sub')->willReturn('subject-123');
        $user->expects($this->once())->method('getUserId')->willReturn(42);

        $permission = $this->createMock(MediumPermission::class);
        $permission->expects($this->once())->method('getUserGroups')->with(42)->willReturn([11]);
        $permission->expects($this->once())->method('findOrCreateGroupByName')->with('Administrators')->willReturn(10);
        $permission
            ->expects($this->exactly(2))
            ->method('getGroupId')
            ->willReturnCallback(static fn(string $groupName): int => match ($groupName) {
                'Administrators' => 10,
                'faq-editors' => 11,
                default => 0,
            });
        $permission->expects($this->once())->method('addToGroup')->with(42, 10);
        $permission->expects($this->once())->method('removeFromGroup')->with(42, 11);

        $auth = new AuthKeycloak(
            $configuration,
            $this->createProviderConfig(autoProvision: false),
            [
                'sub' => 'subject-123',
                'preferred_username' => 'john',
                'realm_access' => ['roles' => ['manage-users']],
                'resource_access' => ['phpmyfaq' => ['roles' => []]],
            ],
            'john',
            static fn(): User => $user,
            static fn(): MediumPermission => $permission,
        );

        $this->assertTrue($auth->checkCredentials('john', ''));
    }

    public function testCheckCredentialsReturnsFalseWhenAutoProvisionIsDisabled(): void
    {
        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('getUserByLogin')->with('john', false)->willReturn(false);

        $auth = new AuthKeycloak(
            $this->createStub(Configuration::class),
            $this->createProviderConfig(autoProvision: false),
            ['preferred_username' => 'john'],
            'john',
            static fn(): User => $user,
        );

        $this->assertFalse($auth->checkCredentials('john', ''));
    }

    public function testCheckCredentialsAutoProvisionsUserWhenEnabled(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'keycloak.groupAutoAssign' => 'false',
                'security.permLevel' => 'basic',
                default => null,
            });
        $configuration->method('getLogger')->willReturn($this->createStub(Logger::class));

        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('getUserByLogin')->with('john', false)->willReturn(false);
        $user->expects($this->once())->method('createUser')->with('john', '', '')->willReturn(true);
        $user->expects($this->once())->method('setStatus')->with('active');
        $user->expects($this->once())->method('setAuthSource')->with(AuthenticationSourceType::AUTH_KEYCLOAK->value);
        $user
            ->expects($this->once())
            ->method('setUserData')
            ->with([
                'display_name' => 'John Doe',
                'email' => 'john@example.com',
                'keycloak_sub' => 'subject-123',
            ])
            ->willReturn(true);

        $auth = new AuthKeycloak(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            [
                'preferred_username' => 'john',
                'name' => 'John Doe',
                'email' => 'john@example.com',
                'sub' => 'subject-123',
            ],
            'john',
            static fn(): User => $user,
        );

        $this->assertTrue($auth->checkCredentials('john', ''));
    }

    public function testCreateAssignsMappedGroupsFromKeycloakRoles(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'keycloak.groupAutoAssign' => 'true',
                'keycloak.groupSyncOnLogin' => 'false',
                'keycloak.groupMapping' => '{"manage-users":"Administrators","faq-editors":"faq-editors"}',
                'keycloak.clientId' => 'phpmyfaq',
                'security.permLevel' => 'medium',
                default => null,
            });
        $configuration->method('getLogger')->willReturn($this->createStub(Logger::class));

        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('createUser')->with('john', '', '')->willReturn(true);
        $user->expects($this->once())->method('setStatus')->with('active');
        $user->expects($this->once())->method('setAuthSource')->with(AuthenticationSourceType::AUTH_KEYCLOAK->value);
        $user
            ->expects($this->once())
            ->method('setUserData')
            ->with([
                'display_name' => 'John Doe',
                'email' => 'john@example.com',
                'keycloak_sub' => 'subject-123',
            ])
            ->willReturn(true);
        $user->expects($this->once())->method('getUserId')->willReturn(42);

        $permission = $this->createMock(MediumPermission::class);
        $permission
            ->expects($this->exactly(2))
            ->method('findOrCreateGroupByName')
            ->willReturnCallback(static fn(string $groupName): int => match ($groupName) {
                'Administrators' => 10,
                'faq-editors' => 11,
                default => 0,
            });
        $permission
            ->expects($this->exactly(2))
            ->method('addToGroup')
            ->with($this->equalTo(42), $this->logicalOr($this->equalTo(10), $this->equalTo(11)));

        $auth = new AuthKeycloak(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            [
                'preferred_username' => 'john',
                'name' => 'John Doe',
                'email' => 'john@example.com',
                'sub' => 'subject-123',
                'realm_access' => [
                    'roles' => ['manage-users'],
                ],
                'resource_access' => [
                    'phpmyfaq' => [
                        'roles' => ['faq-editors'],
                    ],
                ],
            ],
            'john',
            static fn(): User => $user,
            static fn(): MediumPermission => $permission,
        );

        $this->assertTrue($auth->create('john', ''));
    }

    public function testCreateSynchronizesMappedGroupsWhenEnabled(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'keycloak.groupAutoAssign' => 'true',
                'keycloak.groupSyncOnLogin' => 'true',
                'keycloak.groupMapping' => '{"manage-users":"Administrators","faq-editors":"faq-editors"}',
                'keycloak.clientId' => 'phpmyfaq',
                'security.permLevel' => 'medium',
                default => null,
            });
        $configuration->method('getLogger')->willReturn($this->createStub(Logger::class));

        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('createUser')->with('john', '', '')->willReturn(true);
        $user->expects($this->once())->method('setStatus')->with('active');
        $user->expects($this->once())->method('setAuthSource')->with(AuthenticationSourceType::AUTH_KEYCLOAK->value);
        $user->expects($this->once())->method('setUserData')->willReturn(true);
        $user->expects($this->once())->method('getUserId')->willReturn(42);

        $permission = $this->createMock(MediumPermission::class);
        $permission->expects($this->once())->method('getUserGroups')->with(42)->willReturn([10, 11]);
        $permission->expects($this->once())->method('findOrCreateGroupByName')->with('Administrators')->willReturn(10);
        $permission
            ->expects($this->exactly(2))
            ->method('getGroupId')
            ->willReturnCallback(static fn(string $groupName): int => match ($groupName) {
                'Administrators' => 10,
                'faq-editors' => 11,
                default => 0,
            });
        $permission->expects($this->never())->method('addToGroup');
        $permission->expects($this->once())->method('removeFromGroup')->with(42, 11);

        $auth = new AuthKeycloak(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            [
                'preferred_username' => 'john',
                'name' => 'John Doe',
                'email' => 'john@example.com',
                'sub' => 'subject-123',
                'realm_access' => [
                    'roles' => ['manage-users'],
                ],
                'resource_access' => [
                    'phpmyfaq' => [
                        'roles' => [],
                    ],
                ],
            ],
            'john',
            static fn(): User => $user,
            static fn(): MediumPermission => $permission,
        );

        $this->assertTrue($auth->create('john', ''));
    }

    public function testCheckCredentialsReturnsFalseForLoginMismatch(): void
    {
        $auth = new AuthKeycloak(
            $this->createStub(Configuration::class),
            $this->createProviderConfig(autoProvision: true),
            ['preferred_username' => 'john'],
            'john',
        );

        $this->assertFalse($auth->checkCredentials('jane', ''));
    }

    public function testUpdateAndDeleteAreNoOps(): void
    {
        $auth = new AuthKeycloak(
            $this->createStub(Configuration::class),
            $this->createProviderConfig(autoProvision: true),
            [],
            'john',
        );

        $this->assertTrue($auth->update('john', ''));
        $this->assertTrue($auth->delete('john'));
    }

    public function testCreateReturnsFalseWhenUserCreationThrows(): void
    {
        $logger = $this->createMock(Logger::class);
        $logger->expects($this->once())->method('error');

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getLogger')->willReturn($logger);

        $user = $this->createMock(User::class);
        $user->method('createUser')->willThrowException(new \RuntimeException('boom'));

        $auth = new AuthKeycloak(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            ['preferred_username' => 'john'],
            'john',
            static fn(): User => $user,
        );

        $this->assertFalse($auth->create('john@example.com', ''));
    }

    public function testCreateReturnsFalseWhenUserCreationReturnsFalse(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getLogger')->willReturn($this->createStub(Logger::class));

        $user = $this->createMock(User::class);
        $user->method('createUser')->willReturn(false);

        $auth = new AuthKeycloak(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            ['preferred_username' => 'john'],
            'john',
            static fn(): User => $user,
        );

        $this->assertFalse($auth->create('john', ''));
    }

    public function testCreateReturnsFalseWhenSetUserDataThrows(): void
    {
        $logger = $this->createMock(Logger::class);
        $logger->expects($this->once())->method('error');

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getLogger')->willReturn($logger);

        $user = $this->createMock(User::class);
        $user->method('createUser')->willReturn(true);
        $user->method('setUserData')->willThrowException(new \RuntimeException('persist failed'));

        $auth = new AuthKeycloak(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            ['preferred_username' => 'john'],
            'john',
            static fn(): User => $user,
        );

        $this->assertFalse($auth->create('jo', ''));
    }

    public function testCreateReturnsFalseWhenSetUserDataReturnsFalse(): void
    {
        $logger = $this->createMock(Logger::class);
        $logger->expects($this->once())->method('error');

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getLogger')->willReturn($logger);

        $user = $this->createMock(User::class);
        $user->method('createUser')->willReturn(true);
        $user->method('setUserData')->willReturn(false);

        $auth = new AuthKeycloak(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            ['preferred_username' => 'long-username'],
            'long-username',
            static fn(): User => $user,
        );

        $this->assertFalse($auth->create('long-username', ''));
    }

    public function testCreateUsesPreferredUsernameWhenNameClaimMissing(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'security.permLevel' => 'basic',
                default => null,
            });
        $configuration->method('getLogger')->willReturn($this->createStub(Logger::class));

        $user = $this->createMock(User::class);
        $user->method('createUser')->willReturn(true);
        $user
            ->expects($this->once())
            ->method('setUserData')
            ->with([
                'display_name' => 'preferred-john',
                'email' => '',
                'keycloak_sub' => '',
            ])
            ->willReturn(true);

        $auth = new AuthKeycloak(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            ['preferred_username' => 'preferred-john'],
            'preferred-john',
            static fn(): User => $user,
        );

        $this->assertTrue($auth->create('preferred-john', ''));
    }

    public function testCreateFallsBackToResolvedLoginForDisplayName(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'security.permLevel' => 'basic',
                default => null,
            });
        $configuration->method('getLogger')->willReturn($this->createStub(Logger::class));

        $user = $this->createMock(User::class);
        $user->method('createUser')->willReturn(true);
        $user
            ->expects($this->once())
            ->method('setUserData')
            ->with($this->callback(static function (array $data): bool {
                self::assertSame('resolved-login', $data['display_name']);
                return true;
            }))
            ->willReturn(true);

        $auth = new AuthKeycloak(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            [],
            'resolved-login',
            static fn(): User => $user,
        );

        $this->assertTrue($auth->create('resolved-login', ''));
    }

    public function testIsValidLoginMatchesResolvedLogin(): void
    {
        $auth = new AuthKeycloak(
            $this->createStub(Configuration::class),
            $this->createProviderConfig(autoProvision: true),
            ['preferred_username' => 'john'],
            'john',
        );

        $this->assertSame(1, $auth->isValidLogin('john'));
        $this->assertSame(0, $auth->isValidLogin('jane'));
    }

    public function testGroupSynchronizationSkipsUsersWithoutAnId(): void
    {
        $configuration = $this->createGroupSyncConfiguration('{"manage-users":"Administrators"}');

        $user = $this->createMock(User::class);
        $user->method('getUserByLogin')->willReturn(true);
        $user->method('getUserData')->willReturn('subject-123');
        $user->method('getUserId')->willReturn(0);

        $permission = $this->createMock(MediumPermission::class);
        $permission->expects($this->never())->method('getUserGroups');

        $auth = $this->createAuthWithGroupSync($configuration, $user, $permission, ['manage-users']);

        $this->assertTrue($auth->checkCredentials('john', ''));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusableGroupMappingProvider(): iterable
    {
        yield 'not configured' => [null];
        yield 'blank' => ['   '];
        yield 'not json' => ['{manage-users'];
        yield 'no string group names' => ['{"manage-users":1,"faq-editors":["Editors"]}'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableGroupMappingProvider')]
    public function testGroupSynchronizationDoesNothingWithoutAUsableGroupMapping(mixed $groupMapping): void
    {
        $configuration = $this->createGroupSyncConfiguration($groupMapping);

        $user = $this->createMock(User::class);
        $user->method('getUserByLogin')->willReturn(true);
        $user->method('getUserData')->willReturn('subject-123');
        $user->method('getUserId')->willReturn(42);

        $permission = $this->createMock(MediumPermission::class);
        $permission->expects($this->never())->method('getUserGroups');
        $permission->expects($this->never())->method('addToGroup');

        $auth = $this->createAuthWithGroupSync($configuration, $user, $permission, ['manage-users']);

        $this->assertTrue($auth->checkCredentials('john', ''));
    }

    public function testGroupSynchronizationIgnoresUnmappedRolesAndUnknownGroups(): void
    {
        $configuration = $this->createGroupSyncConfiguration(
            '{"manage-users":"Administrators","faq-editors":"faq-editors"}',
        );

        $user = $this->createMock(User::class);
        $user->method('getUserByLogin')->willReturn(true);
        $user->method('getUserData')->willReturn('subject-123');
        $user->method('getUserId')->willReturn(42);

        $permission = $this->createMock(MediumPermission::class);
        $permission->method('getUserGroups')->willReturn([10]);
        $permission
            ->expects($this->exactly(2))
            ->method('findOrCreateGroupByName')
            ->willReturnCallback(static fn(string $groupName): int => $groupName === 'Administrators' ? 10 : 0);
        $permission
            ->expects($this->exactly(2))
            ->method('getGroupId')
            ->willReturnCallback(static fn(string $groupName): int => $groupName === 'Administrators' ? 10 : 0);
        $permission->expects($this->never())->method('addToGroup');
        $permission->expects($this->never())->method('removeFromGroup');

        $auth = $this->createAuthWithGroupSync(
            $configuration,
            $user,
            $permission,
            ['manage-users', 42, '', 'unmapped-role'],
            ['faq-editors', null],
        );

        $this->assertTrue($auth->checkCredentials('john', ''));
    }

    public function testPrivateFactoriesFallBackToConcreteUserAndMediumPermission(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturnCallback(static fn(string $item): mixed => $item
            === 'security.permLevel'
                ? 'basic'
                : null);

        $auth = new AuthKeycloak(
            $configuration,
            $this->createProviderConfig(autoProvision: false),
            ['sub' => 'subject-123', 'preferred_username' => 'john'],
            'john',
        );

        $reflection = new \ReflectionClass($auth);

        $this->assertInstanceOf(User::class, $reflection->getMethod('createUser')->invoke($auth));
        $this->assertInstanceOf(
            MediumPermission::class,
            $reflection->getMethod('createMediumPermission')->invoke($auth),
        );
    }

    private function createGroupSyncConfiguration(mixed $groupMapping): Configuration
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'keycloak.groupSyncOnLogin' => 'true',
                'keycloak.groupMapping' => $groupMapping,
                'keycloak.clientId' => 'phpmyfaq',
                'security.permLevel' => 'medium',
                default => null,
            });
        $configuration->method('getLogger')->willReturn($this->createStub(Logger::class));

        return $configuration;
    }

    /**
     * @param array<mixed> $realmRoles
     * @param array<mixed> $clientRoles
     */
    private function createAuthWithGroupSync(
        Configuration $configuration,
        User $user,
        MediumPermission $permission,
        array $realmRoles,
        array $clientRoles = [],
    ): AuthKeycloak {
        return new AuthKeycloak(
            $configuration,
            $this->createProviderConfig(autoProvision: false),
            [
                'sub' => 'subject-123',
                'preferred_username' => 'john',
                'realm_access' => ['roles' => $realmRoles],
                'resource_access' => ['phpmyfaq' => ['roles' => $clientRoles]],
            ],
            'john',
            static fn(): User => $user,
            static fn(): MediumPermission => $permission,
        );
    }

    private function createProviderConfig(bool $autoProvision): OidcProviderConfig
    {
        return new OidcProviderConfig(
            'keycloak',
            true,
            'https://sso.example.test/realms/phpmyfaq/.well-known/openid-configuration',
            new OidcClientConfig(
                'phpmyfaq',
                'secret',
                'https://faq.example.test/auth/keycloak/callback',
                ['openid', 'profile', 'email'],
            ),
            $autoProvision,
            'https://faq.example.test/',
        );
    }
}
