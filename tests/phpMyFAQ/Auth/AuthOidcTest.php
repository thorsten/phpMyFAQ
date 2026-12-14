<?php

declare(strict_types=1);

namespace phpMyFAQ\Auth;

use InvalidArgumentException;
use Monolog\Logger;
use phpMyFAQ\Auth\Oidc\OidcClientConfig;
use phpMyFAQ\Auth\Oidc\OidcProviderConfig;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Json;
use phpMyFAQ\Enums\AuthenticationSourceType;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\User;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(AuthOidc::class)]
#[UsesClass(Json::class)]
#[UsesClass(OidcClientConfig::class)]
#[UsesClass(OidcProviderConfig::class)]
final class AuthOidcTest extends TestCase
{
    private const string ISSUER = 'https://auth.example.test';

    public function testCheckCredentialsReturnsTrueForExistingLinkedUser(): void
    {
        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('getUserByLogin')->with('jane', false)->willReturn(true);
        $this->expectStoredIdentity($user, 'subject-123', self::ISSUER);

        $auth = new AuthOidc(
            $this->createStub(Configuration::class),
            $this->createProviderConfig(autoProvision: false),
            ['sub' => 'subject-123', 'preferred_username' => 'jane'],
            self::ISSUER,
            'jane',
            static fn(): User => $user,
        );

        $this->assertTrue($auth->checkCredentials('jane', ''));
    }

    public function testCheckCredentialsRejectsExistingUserWithoutStoredSubject(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getLogger')->willReturn($this->createMock(Logger::class));

        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('getUserByLogin')->with('jane', false)->willReturn(true);
        $this->expectStoredIdentity($user, '', self::ISSUER);
        $user->expects($this->never())->method('createUser');

        $auth = new AuthOidc(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            ['sub' => 'subject-123', 'preferred_username' => 'jane'],
            self::ISSUER,
            'jane',
            static fn(): User => $user,
        );

        $this->assertFalse($auth->checkCredentials('jane', ''));
    }

    public function testCheckCredentialsRejectsExistingUserLinkedToAnotherSubject(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getLogger')->willReturn($this->createMock(Logger::class));

        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('getUserByLogin')->with('jane', false)->willReturn(true);
        $this->expectStoredIdentity($user, 'other-subject', self::ISSUER);

        $auth = new AuthOidc(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            ['sub' => 'subject-123', 'preferred_username' => 'jane'],
            self::ISSUER,
            'jane',
            static fn(): User => $user,
        );

        $this->assertFalse($auth->checkCredentials('jane', ''));
    }

    public function testCheckCredentialsRejectsExistingUserLinkedToAnotherIssuer(): void
    {
        $warnings = [];
        $logger = $this->createMock(Logger::class);
        $logger
            ->expects($this->exactly(2))
            ->method('warning')
            ->willReturnCallback(static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            });
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getLogger')->willReturn($logger);

        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('getUserByLogin')->with('jane', false)->willReturn(true);
        $this->expectStoredIdentity($user, 'subject-123', 'https://other-issuer.example.test');
        $user->expects($this->never())->method('createUser');

        $auth = new AuthOidc(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            ['sub' => 'subject-123', 'preferred_username' => 'jane'],
            self::ISSUER,
            'jane',
            static fn(): User => $user,
        );

        $this->assertFalse($auth->checkCredentials('jane', ''));
        $this->assertStringContainsString('issuer mismatch', $warnings[0]);
    }

    public function testCheckCredentialsRejectsExistingUserWithoutStoredIssuer(): void
    {
        $warnings = [];
        $logger = $this->createMock(Logger::class);
        $logger
            ->expects($this->exactly(2))
            ->method('warning')
            ->willReturnCallback(static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            });
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getLogger')->willReturn($logger);

        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('getUserByLogin')->with('jane', false)->willReturn(true);
        $this->expectStoredIdentity($user, 'subject-123', '');

        $auth = new AuthOidc(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            ['sub' => 'subject-123', 'preferred_username' => 'jane'],
            self::ISSUER,
            'jane',
            static fn(): User => $user,
        );

        $this->assertFalse($auth->checkCredentials('jane', ''));
        $this->assertStringContainsString('predates issuer binding', $warnings[0]);
    }

    public function testConstructorRejectsEmptyIssuer(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AuthOidc(
            $this->createStub(Configuration::class),
            $this->createProviderConfig(autoProvision: false),
            ['sub' => 'subject-123'],
            '',
            'jane',
        );
    }

    public function testCheckCredentialsRejectsUnknownUserWhenAutoProvisionIsOff(): void
    {
        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('getUserByLogin')->with('jane', false)->willReturn(false);
        $user->expects($this->never())->method('createUser');

        $auth = new AuthOidc(
            $this->createStub(Configuration::class),
            $this->createProviderConfig(autoProvision: false),
            ['sub' => 'subject-123', 'preferred_username' => 'jane'],
            self::ISSUER,
            'jane',
            static fn(): User => $user,
        );

        $this->assertFalse($auth->checkCredentials('jane', ''));
    }

    public function testCheckCredentialsProvisionsNewUserWithSubjectAndDisplayName(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturn(null);

        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('getUserByLogin')->with('jane', false)->willReturn(false);
        $user->expects($this->once())->method('createUser')->with('jane', '', '')->willReturn(true);
        $user
            ->expects($this->once())
            ->method('setUserData')
            ->with([
                'display_name' => 'Jane Doe',
                'email' => 'jane@example.com',
                'oidc_sub' => 'subject-123',
                'oidc_iss' => self::ISSUER,
            ])
            ->willReturn(true);
        $user->expects($this->once())->method('setStatus')->with('active');
        $user->expects($this->once())->method('setAuthSource')->with(AuthenticationSourceType::AUTH_OIDC->value);

        $auth = new AuthOidc(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            ['sub' => 'subject-123', 'name' => 'Jane Doe', 'email' => 'jane@example.com'],
            self::ISSUER,
            'jane',
            static fn(): User => $user,
        );

        $this->assertTrue($auth->checkCredentials('jane', ''));
    }

    public function testCreateAssignsGroupsFromConfiguredClaim(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'oidc.groupAutoAssign' => 'true',
                'oidc.groupsClaim' => 'roles',
                'oidc.groupMapping' => '{"faq-admins":"Administrators"}',
                'security.permLevel' => 'medium',
                default => null,
            });
        $configuration->method('getLogger')->willReturn($this->createMock(Logger::class));

        $user = $this->createMock(User::class);
        $user->method('createUser')->willReturn(true);
        $user->method('setUserData')->willReturn(true);
        $user->method('getUserId')->willReturn(42);

        $permission = $this->createMock(MediumPermission::class);
        $permission->expects($this->once())->method('getUserGroups')->with(42)->willReturn([]);
        $permission->expects($this->once())->method('findOrCreateGroupByName')->with('Administrators')->willReturn(10);
        $permission->expects($this->once())->method('addToGroup')->with(42, 10);
        $permission->expects($this->never())->method('removeFromGroup');

        $auth = new AuthOidc(
            $configuration,
            $this->createProviderConfig(autoProvision: true),
            ['sub' => 'subject-123', 'roles' => ['faq-admins', 'unmapped']],
            self::ISSUER,
            'jane',
            static fn(): User => $user,
            static fn(): MediumPermission => $permission,
        );

        $this->assertTrue($auth->create('jane', ''));
    }

    public function testCheckCredentialsSynchronizesGroupsForExistingUserWhenEnabled(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'oidc.groupSyncOnLogin' => 'true',
                'oidc.groupsClaim' => '',
                'oidc.groupMapping' => '{"faq-admins":"Administrators","faq-editors":"Editors"}',
                'security.permLevel' => 'medium',
                default => null,
            });
        $configuration->method('getLogger')->willReturn($this->createMock(Logger::class));

        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('getUserByLogin')->with('jane', false)->willReturn(true);
        $this->expectStoredIdentity($user, 'subject-123', self::ISSUER);
        $user->expects($this->once())->method('getUserId')->willReturn(42);

        $permission = $this->createMock(MediumPermission::class);
        $permission->expects($this->once())->method('getUserGroups')->with(42)->willReturn([11]);
        $permission->expects($this->once())->method('findOrCreateGroupByName')->with('Administrators')->willReturn(10);
        $permission
            ->expects($this->exactly(2))
            ->method('getGroupId')
            ->willReturnCallback(static fn(string $groupName): int => match ($groupName) {
                'Administrators' => 10,
                'Editors' => 11,
                default => 0,
            });
        $permission->expects($this->once())->method('addToGroup')->with(42, 10);
        $permission->expects($this->once())->method('removeFromGroup')->with(42, 11);

        // Empty oidc.groupsClaim falls back to the default claim name "groups".
        $auth = new AuthOidc(
            $configuration,
            $this->createProviderConfig(autoProvision: false),
            ['sub' => 'subject-123', 'groups' => ['faq-admins']],
            self::ISSUER,
            'jane',
            static fn(): User => $user,
            static fn(): MediumPermission => $permission,
        );

        $this->assertTrue($auth->checkCredentials('jane', ''));
    }

    public function testGroupsClaimThatIsNotAListIsIgnored(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'oidc.groupSyncOnLogin' => 'true',
                'oidc.groupsClaim' => 'groups',
                'oidc.groupMapping' => '{"faq-admins":"Administrators"}',
                'security.permLevel' => 'medium',
                default => null,
            });
        $configuration->method('getLogger')->willReturn($this->createMock(Logger::class));

        $user = $this->createMock(User::class);
        $user->method('getUserByLogin')->willReturn(true);
        $this->expectStoredIdentity($user, 'subject-123', self::ISSUER);
        $user->method('getUserId')->willReturn(42);

        $permission = $this->createMock(MediumPermission::class);
        $permission->method('getUserGroups')->willReturn([]);
        $permission->method('getGroupId')->willReturn(0);
        $permission->expects($this->never())->method('addToGroup');
        $permission->expects($this->never())->method('findOrCreateGroupByName');

        $auth = new AuthOidc(
            $configuration,
            $this->createProviderConfig(autoProvision: false),
            ['sub' => 'subject-123', 'groups' => 'faq-admins'],
            self::ISSUER,
            'jane',
            static fn(): User => $user,
            static fn(): MediumPermission => $permission,
        );

        $this->assertTrue($auth->checkCredentials('jane', ''));
    }

    public function testInvalidGroupMappingJsonIsIgnored(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'oidc.groupSyncOnLogin' => 'true',
                'oidc.groupsClaim' => 'groups',
                'oidc.groupMapping' => '{not json',
                'security.permLevel' => 'medium',
                default => null,
            });
        $logger = $this->createMock(Logger::class);
        $logger->expects($this->once())->method('warning');
        $configuration->method('getLogger')->willReturn($logger);

        $user = $this->createMock(User::class);
        $user->method('getUserByLogin')->willReturn(true);
        $this->expectStoredIdentity($user, 'subject-123', self::ISSUER);
        $user->method('getUserId')->willReturn(42);

        $permission = $this->createMock(MediumPermission::class);
        $permission->expects($this->never())->method('addToGroup');

        $auth = new AuthOidc(
            $configuration,
            $this->createProviderConfig(autoProvision: false),
            ['sub' => 'subject-123', 'groups' => ['faq-admins']],
            self::ISSUER,
            'jane',
            static fn(): User => $user,
            static fn(): MediumPermission => $permission,
        );

        $this->assertTrue($auth->checkCredentials('jane', ''));
    }

    public function testUpdateAndDeleteLeaveTheAccountToTheProvider(): void
    {
        $auth = $this->createAuth(['sub' => 'subject-123']);

        $this->assertTrue($auth->update('jane', 'new-password'));
        $this->assertTrue($auth->delete('jane'));
    }

    public function testCheckCredentialsRejectsALoginThatIsNotTheResolvedOne(): void
    {
        $user = $this->createMock(User::class);
        $user->expects($this->never())->method('getUserByLogin');
        $auth = $this->createAuth(['sub' => 'subject-123'], static fn(): User => $user);

        $this->assertFalse($auth->checkCredentials('mallory', ''));
    }

    public function testCreateFailsAndLogsARedactedEmailWhenTheUserCannotBeCreated(): void
    {
        $messages = [];
        $user = $this->createMock(User::class);
        $user->method('createUser')->willThrowException(new \RuntimeException('duplicate login'));
        $user->expects($this->never())->method('setUserData');
        $auth = $this->createAuth(
            ['sub' => 'subject-123'],
            static fn(): User => $user,
            $this->capturingConfiguration($messages),
            'jane@example.com',
        );

        $this->assertFalse($auth->create('jane@example.com', ''));
        $this->assertSame(
            ['error' => 'OpenID Connect user creation failed for "j***@example.com": duplicate login'],
            $messages,
        );
    }

    public function testCreateFailsWhenTheUserIsNotCreated(): void
    {
        $user = $this->createMock(User::class);
        $user->method('createUser')->willReturn(false);
        $user->expects($this->never())->method('setUserData');
        $auth = $this->createAuth(['sub' => 'subject-123'], static fn(): User => $user);

        $this->assertFalse($auth->create('jane', ''));
    }

    public function testCreateFailsAndLogsAShortLoginMaskedWhenTheUserDataCannotBePersisted(): void
    {
        $messages = [];
        $user = $this->createMock(User::class);
        $user->method('createUser')->willReturn(true);
        $user->method('setUserData')->willThrowException(new \RuntimeException('disk full'));
        $user->expects($this->never())->method('setStatus');
        $auth = $this->createAuth(
            ['sub' => 'subject-123'],
            static fn(): User => $user,
            $this->capturingConfiguration($messages),
            'bob',
        );

        $this->assertFalse($auth->create('bob', ''));
        $this->assertSame(['error' => 'OpenID Connect user data persistence failed for "***": disk full'], $messages);
    }

    public function testCreateFailsWhenTheUserDataIsNotSaved(): void
    {
        $messages = [];
        $user = $this->createMock(User::class);
        $user->method('createUser')->willReturn(true);
        $user->method('setUserData')->willReturn(false);
        $user->expects($this->never())->method('setStatus');
        $auth = $this->createAuth(
            ['sub' => 'subject-123'],
            static fn(): User => $user,
            $this->capturingConfiguration($messages),
            'jane-long-login',
        );

        $this->assertFalse($auth->create('jane-long-login', ''));
        $this->assertSame(
            ['error' => 'OpenID Connect user data persistence returned false for "jan…"'],
            $messages,
        );
    }

    public function testTheDisplayNameFallsBackToThePreferredUsernameAndThenToTheLogin(): void
    {
        $saved = [];
        $factory = function () use (&$saved): User {
            $user = $this->createMock(User::class);
            $user->method('createUser')->willReturn(true);
            $user->method('setUserData')->willReturnCallback(static function (array $data) use (&$saved): bool {
                $saved[] = $data['display_name'];

                return true;
            });

            return $user;
        };

        $this->createAuth(['sub' => 'subject-123', 'name' => '  ', 'preferred_username' => ' jdoe '], $factory)->create(
            'jane',
            '',
        );
        $this->createAuth(['sub' => 'subject-123'], $factory)->create('jane', '');

        $this->assertSame(['jdoe', 'jane'], $saved);
    }

    public function testGroupMappingEntriesAndClaimValuesThatAreNotUsableAreSkipped(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'oidc.groupSyncOnLogin' => 'true',
                'oidc.groupMapping' => '{"a":"Alpha","b":5,"c":"Gamma"}',
                'security.permLevel' => 'medium',
                default => null,
            });
        $configuration->method('getLogger')->willReturn($this->createMock(Logger::class));

        $user = $this->createMock(User::class);
        $user->method('getUserByLogin')->willReturn(true);
        $this->expectStoredIdentity($user, 'subject-123', self::ISSUER);
        $user->method('getUserId')->willReturn(42);

        $permission = $this->createMock(MediumPermission::class);
        $permission->method('getUserGroups')->willReturn([10]);
        $permission
            ->method('findOrCreateGroupByName')
            ->willReturnCallback(static fn(string $name): int => $name === 'Alpha' ? 10 : 0);
        $permission->method('getGroupId')->willReturnCallback(static fn(string $name): int => $name === 'Alpha' ? 10 : 0);
        $permission->expects($this->never())->method('addToGroup');
        $permission->expects($this->never())->method('removeFromGroup');

        // "b" has no usable mapping, "" and 5 are no group names, the second "a" is a duplicate.
        $auth = new AuthOidc(
            $configuration,
            $this->createProviderConfig(autoProvision: false),
            ['sub' => 'subject-123', 'groups' => ['a', '', 5, 'b', 'c', 'a']],
            self::ISSUER,
            'jane',
            static fn(): User => $user,
            static fn(): MediumPermission => $permission,
        );

        $this->assertTrue($auth->checkCredentials('jane', ''));
    }

    public function testNoGroupIsManagedWithoutAGroupMapping(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'oidc.groupSyncOnLogin' => 'true',
                'oidc.groupMapping' => '  ',
                'security.permLevel' => 'medium',
                default => null,
            });

        $user = $this->createMock(User::class);
        $user->method('getUserByLogin')->willReturn(true);
        $this->expectStoredIdentity($user, 'subject-123', self::ISSUER);
        $user->method('getUserId')->willReturn(42);

        $permission = $this->createMock(MediumPermission::class);
        $permission->expects($this->never())->method('getUserGroups');
        $permission->expects($this->never())->method('addToGroup');

        $auth = new AuthOidc(
            $configuration,
            $this->createProviderConfig(autoProvision: false),
            ['sub' => 'subject-123', 'groups' => ['a']],
            self::ISSUER,
            'jane',
            static fn(): User => $user,
            static fn(): MediumPermission => $permission,
        );

        $this->assertTrue($auth->checkCredentials('jane', ''));
    }

    public function testNoGroupIsManagedForAUserWithoutAnId(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'oidc.groupSyncOnLogin' => 'true',
                'oidc.groupMapping' => '{"a":"Alpha"}',
                'security.permLevel' => 'medium',
                default => null,
            });

        $user = $this->createMock(User::class);
        $user->method('getUserByLogin')->willReturn(true);
        $this->expectStoredIdentity($user, 'subject-123', self::ISSUER);
        $user->method('getUserId')->willReturn(0);

        $factoryCalls = 0;
        $auth = new AuthOidc(
            $configuration,
            $this->createProviderConfig(autoProvision: false),
            ['sub' => 'subject-123', 'groups' => ['a']],
            self::ISSUER,
            'jane',
            static fn(): User => $user,
            static function () use (&$factoryCalls): MediumPermission {
                ++$factoryCalls;

                throw new \LogicException('The permission must not be built.');
            },
        );

        $this->assertTrue($auth->checkCredentials('jane', ''));
        $this->assertSame(0, $factoryCalls);
    }

    public function testIsValidLoginOnlyAcceptsTheResolvedLogin(): void
    {
        $auth = new AuthOidc(
            $this->createStub(Configuration::class),
            $this->createProviderConfig(autoProvision: false),
            ['sub' => 'subject-123'],
            self::ISSUER,
            'jane',
        );

        $this->assertSame(1, $auth->isValidLogin('jane'));
        $this->assertSame(0, $auth->isValidLogin('john'));
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function createAuth(
        array $claims,
        ?\Closure $userFactory = null,
        ?Configuration $configuration = null,
        string $login = 'jane',
    ): AuthOidc {
        $stub = $this->createStub(Configuration::class);
        $stub->method('get')->willReturn(null);

        return new AuthOidc(
            $configuration ?? $stub,
            $this->createProviderConfig(autoProvision: true),
            $claims,
            self::ISSUER,
            $login,
            $userFactory ?? fn(): User => $this->createStub(User::class),
        );
    }

    /**
     * @param array<string, string> $messages
     */
    private function capturingConfiguration(array &$messages): Configuration
    {
        $logger = $this->createMock(Logger::class);
        $logger->method('error')->willReturnCallback(static function (string $message) use (&$messages): void {
            $messages['error'] = $message;
        });
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturn(null);
        $configuration->method('getLogger')->willReturn($logger);

        return $configuration;
    }

    private function expectStoredIdentity(User&MockObject $user, string $subject, string $issuer): void
    {
        $user
            ->expects($this->atLeastOnce())
            ->method('getUserData')
            ->willReturnMap([['oidc_sub', $subject], ['oidc_iss', $issuer]]);
    }

    private function createProviderConfig(bool $autoProvision): OidcProviderConfig
    {
        return new OidcProviderConfig(
            'oidc',
            true,
            'https://auth.example.test/.well-known/openid-configuration',
            new OidcClientConfig(
                'phpmyfaq',
                'secret',
                'https://faq.example.test/auth/oidc/callback',
                ['openid', 'profile', 'email'],
            ),
            $autoProvision,
            'https://faq.example.test/',
        );
    }
}
