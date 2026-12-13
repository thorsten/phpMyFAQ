<?php

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Session\Token;
use phpMyFAQ\User\CurrentUser;
use phpMyFAQ\User\UserData;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
class UserControllerTest extends TestCase
{
    protected function setUp(): void
    {
        $instance = new ReflectionProperty(Token::class, 'instance');
        $instance->setValue(null, null);
        $_COOKIE = [];
    }

    protected function tearDown(): void
    {
        $instance = new ReflectionProperty(Token::class, 'instance');
        $instance->setValue(null, null);
        $_COOKIE = [];
    }

    private function buildController(
        Session $session,
        CurrentUser $actingUser,
        ?CurrentUser $targetUser = null,
    ): UserController {
        $controller = (new ReflectionClass(UserController::class))->newInstanceWithoutConstructor();

        $container = $this->createMock(ContainerBuilder::class);
        $container
            ->method('get')
            ->willReturnCallback(static function (string $id) use ($session, $targetUser) {
                return match ($id) {
                    'session' => $session,
                    'phpmyfaq.user.current_user' => $targetUser,
                    default => null,
                };
            });

        $parent = (new ReflectionClass(UserController::class))->getParentClass();
        $parent->getProperty('container')->setValue($controller, $container);
        $parent->getProperty('currentUser')->setValue($controller, $actingUser);

        return $controller;
    }

    /**
     * Builds a CurrentUser mock with USER_ADD/USER_EDIT/USER_DELETE granted, and
     * the supplied userId / SuperAdmin flag.
     */
    private function buildActingUser(int $userId, bool $isSuperAdmin): CurrentUser
    {
        $perm = $this->createMock(PermissionInterface::class);
        $perm->method('hasPermission')->willReturn(true);

        $user = $this->createMock(CurrentUser::class);
        $user->perm = $perm;
        $user->method('isLoggedIn')->willReturn(true);
        $user->method('getUserId')->willReturn($userId);
        $user->method('isSuperAdmin')->willReturn($isSuperAdmin);

        return $user;
    }

    /**
     * Primes the CSRF token in session and $_COOKIE so that verifyToken() returns true.
     */
    private function primeCsrf(Session $session, string $page): string
    {
        $tokenValue = 'unit-test-token-' . bin2hex(random_bytes(8));
        $cookieName = 'pmf-csrf-token-' . substr(md5($page), 0, 10);

        $reflection = new ReflectionClass(Token::class);
        $token = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('session')->setValue($token, $session);
        $token->setPage($page);
        $token->setExpiry(time() + 3600);
        $token->setSessionToken($tokenValue);
        $token->setCookieToken($tokenValue);

        $session->set('pmf-csrf-token.' . $page, $token);
        $_COOKIE[$cookieName] = $tokenValue;

        return $tokenValue;
    }

    private function jsonRequest(array $payload): Request
    {
        return new Request([], [], [], [], [], [], json_encode($payload));
    }

    public function testRejectsRequestWithBadCsrfToken(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);

        $request = $this->jsonRequest([
            'userId' => 5,
            'csrf' => 'nope',
            'newPassword' => 'longenoughpw',
            'passwordRepeat' => 'longenoughpw',
        ]);

        $response = $controller->overwritePassword($request);

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    public function testRejectsZeroUserId(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'overwrite-password');

        $request = $this->jsonRequest([
            'userId' => 0,
            'csrf' => $csrf,
            'newPassword' => 'longenoughpw',
            'passwordRepeat' => 'longenoughpw',
        ]);

        $response = $controller->overwritePassword($request);

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testRejectsShortPassword(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'overwrite-password');

        $request = $this->jsonRequest([
            'userId' => 5,
            'csrf' => $csrf,
            'newPassword' => 'short',
            'passwordRepeat' => 'short',
        ]);

        $response = $controller->overwritePassword($request);

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testNonSuperAdminCannotChangeAnotherUsersPassword(): void
    {
        $session = new Session(new MockArraySessionStorage());
        // Acting user has USER_EDIT but is NOT a SuperAdmin.
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'overwrite-password');

        $request = $this->jsonRequest([
            'userId' => 1, // SuperAdmin target — the IDOR escalation case
            'csrf' => $csrf,
            'newPassword' => 'NewSuperAdminP@ss123!',
            'passwordRepeat' => 'NewSuperAdminP@ss123!',
        ]);

        $response = $controller->overwritePassword($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $this->assertStringContainsString('error', (string) $response->getContent());
    }

    public function testNonSuperAdminCannotChangeArbitraryOtherUsersPassword(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'overwrite-password');

        $request = $this->jsonRequest([
            'userId' => 42,
            'csrf' => $csrf,
            'newPassword' => 'longenoughpw',
            'passwordRepeat' => 'longenoughpw',
        ]);

        $response = $controller->overwritePassword($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    /**
     * Regression guard: self-service password overwrite is a step-up protected action.
     * A hijacked admin session must not be able to rotate the account password without
     * proving the current one (CWE-620).
     */
    public function testSelfServiceWithWrongCurrentPasswordIsForbiddenAndConsumesTheBudget(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $actingUser->method('isStepUpLockedOut')->willReturn(false);
        $actingUser->method('verifyPassword')->with('wrong')->willReturn(false);
        $actingUser->expects($this->once())->method('stepUpFailure')->willReturn(true);
        $actingUser->expects($this->never())->method('stepUpSuccess');
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'overwrite-password');

        $request = $this->jsonRequest([
            'userId' => 5,
            'csrf' => $csrf,
            'newPassword' => 'Attacker123!',
            'passwordRepeat' => 'Attacker123!',
            'currentPassword' => 'wrong',
        ]);

        $response = $controller->overwritePassword($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testSelfServiceWithoutCurrentPasswordIsForbidden(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: true);
        $actingUser->method('isStepUpLockedOut')->willReturn(false);
        $actingUser->method('verifyPassword')->with('')->willReturn(false);
        $actingUser->expects($this->once())->method('stepUpFailure')->willReturn(true);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'overwrite-password');

        $request = $this->jsonRequest([
            'userId' => 5,
            'csrf' => $csrf,
            'newPassword' => 'Attacker123!',
            'passwordRepeat' => 'Attacker123!',
        ]);

        $response = $controller->overwritePassword($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testSelfServiceIsThrottledWhileTheAccountIsLockedOut(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: true);
        $actingUser->method('isStepUpLockedOut')->willReturn(true);
        $actingUser->expects($this->never())->method('verifyPassword');
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'overwrite-password');

        $request = $this->jsonRequest([
            'userId' => 5,
            'csrf' => $csrf,
            'newPassword' => 'Attacker123!',
            'passwordRepeat' => 'Attacker123!',
            'currentPassword' => 'guess',
        ]);

        $response = $controller->overwritePassword($request);

        $this->assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
    }

    public function testEditUserNonSuperAdminCannotGrantSuperAdminFlag(): void
    {
        $session = new Session(new MockArraySessionStorage());
        // Acting user holds USER_EDIT but is NOT a SuperAdmin.
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-data');

        $request = $this->jsonRequest([
            'userId' => 5, // even self-service must not be able to escalate
            'csrfToken' => $csrf,
            'display_name' => 'Editor',
            'email' => 'editor@example.com',
            'last_modified' => '',
            'user_status' => 'active',
            'is_superadmin' => 'on', // privilege escalation attempt
            'overwrite_twofactor' => '',
        ]);

        $response = $controller->editUser($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testUpdateRightsNonSuperAdminCannotGrantRightTheyDoNotHold(): void
    {
        $session = new Session(new MockArraySessionStorage());

        // Acting user holds the permission gates (string-keyed rights such as 'edit_user')
        // but does NOT hold right id 42, which it tries to grant.
        $perm = $this->createMock(PermissionInterface::class);
        $perm->method('hasPermission')->willReturnCallback(
            static fn(int $userId, mixed $right): bool => is_string($right),
        );

        $actingUser = $this->createMock(CurrentUser::class);
        $actingUser->perm = $perm;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn(5);
        $actingUser->method('isSuperAdmin')->willReturn(false);

        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-rights');

        $request = $this->jsonRequest([
            'userId' => 7,
            'csrfToken' => $csrf,
            'userRights' => [42], // a right the acting user does not hold
        ]);

        $response = $controller->updateUserRights($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    /**
     * Builds a controller whose target user is loaded from a recording database stub,
     * so that the SQL issued by updateUserRights() can be inspected.
     *
     * @param string[] $executed
     */
    private function buildControllerWithRecordingDatabase(
        Session $session,
        CurrentUser $actingUser,
        int $targetUserId,
        array &$executed,
        string $authSource = 'ldap',
    ): UserController {
        $controller = $this->buildController($session, $actingUser);

        $database = $this->createStub(Sqlite3::class);
        $database
            ->method('query')
            ->willReturnCallback(static function (string $query) use (&$executed): bool {
                $executed[] = $query;
                return true;
            });
        $database->method('numRows')->willReturn(1);
        $database
            ->method('fetchArray')
            ->willReturn([
                'user_id' => $targetUserId,
                'login' => 'target_user',
                'account_status' => 'active',
                'is_superadmin' => 0,
                'auth_source' => $authSource,
                // the same stub row is also returned for faqright lookups
                'for_users' => 1,
                'for_groups' => 1,
                'for_sections' => 1,
            ]);

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($database);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['security.permLevel', 'basic'],
            ]);

        $parent = (new ReflectionClass(UserController::class))->getParentClass();
        $parent->getProperty('configuration')->setValue($controller, $configuration);

        return $controller;
    }

    /**
     * A passkey is a password-independent credential. When an administrator overwrites
     * another account's password, its passkeys are revoked with it, otherwise a passkey planted
     * during a session compromise would survive the reset.
     */
    public function testOverwritingAnotherUsersPasswordRevokesTheirPasskeys(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: true);
        $executed = [];
        $controller = $this->buildControllerWithRecordingDatabase($session, $actingUser, 7, $executed, 'local');
        $csrf = $this->primeCsrf($session, 'overwrite-password');

        $request = $this->jsonRequest([
            'userId' => 7,
            'csrf' => $csrf,
            'newPassword' => 'NewTarget123!',
            'passwordRepeat' => 'NewTarget123!',
        ]);

        $response = $controller->overwritePassword($request);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $revokes = array_filter($executed, static fn(string $query): bool => str_contains($query, "webauthnkeys = ''"));
        $this->assertCount(1, $revokes, 'Passkeys of the target account must be revoked.');
    }

    /**
     * Rotating the credential of a compromised account must evict whoever holds its
     * session: the stored session binding of the target is cleared with the password.
     */
    public function testOverwritingAnotherUsersPasswordTerminatesTheirSession(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: true);
        $actingUser->expects($this->never())->method('updateSessionId');
        $executed = [];
        $controller = $this->buildControllerWithRecordingDatabase($session, $actingUser, 7, $executed, 'local');
        $csrf = $this->primeCsrf($session, 'overwrite-password');

        $request = $this->jsonRequest([
            'userId' => 7,
            'csrf' => $csrf,
            'newPassword' => 'NewTarget123!',
            'passwordRepeat' => 'NewTarget123!',
        ]);

        $response = $controller->overwritePassword($request);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $revokes = array_filter(
            $executed,
            static fn(string $query): bool => str_contains($query, 'session_id = NULL') && str_contains($query, 'user_id = 7'),
        );
        $this->assertCount(1, $revokes, 'The session of the target account must be terminated.');
    }

    /**
     * A self-service change revokes every stored session too, but the session that
     * made the change is re-bound so the administrator is not logged out.
     */
    public function testSelfServicePasswordChangeRebindsOwnSession(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: true);
        $actingUser->method('isStepUpLockedOut')->willReturn(false);
        $actingUser->method('verifyPassword')->with('Current123!')->willReturn(true);
        $actingUser->method('stepUpSuccess')->willReturn(true);
        $actingUser->expects($this->once())->method('updateSessionId')->willReturn(true);
        $executed = [];
        $controller = $this->buildControllerWithRecordingDatabase($session, $actingUser, 5, $executed, 'local');
        $csrf = $this->primeCsrf($session, 'overwrite-password');

        $request = $this->jsonRequest([
            'userId' => 5,
            'csrf' => $csrf,
            'newPassword' => 'NewSelf123!',
            'passwordRepeat' => 'NewSelf123!',
            'currentPassword' => 'Current123!',
        ]);

        $response = $controller->overwritePassword($request);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $revokes = array_filter($executed, static fn(string $query): bool => str_contains($query, 'session_id = NULL'));
        $this->assertCount(1, $revokes, 'Sessions established under the old password must be terminated.');
    }

    public function testSelfServicePasswordChangeKeepsOwnPasskeys(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: true);
        $actingUser->method('isStepUpLockedOut')->willReturn(false);
        $actingUser->method('verifyPassword')->with('Current123!')->willReturn(true);
        $actingUser->method('stepUpSuccess')->willReturn(true);
        $executed = [];
        $controller = $this->buildControllerWithRecordingDatabase($session, $actingUser, 5, $executed, 'local');
        $csrf = $this->primeCsrf($session, 'overwrite-password');

        $request = $this->jsonRequest([
            'userId' => 5,
            'csrf' => $csrf,
            'newPassword' => 'NewSelf123!',
            'passwordRepeat' => 'NewSelf123!',
            'currentPassword' => 'Current123!',
        ]);

        $response = $controller->overwritePassword($request);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        foreach ($executed as $query) {
            $this->assertStringNotContainsString(
                'webauthnkeys',
                $query,
                'Proving the current password keeps passkeys.',
            );
        }
    }

    /**
     * Rights are re-read from the database on every request, so there is no need to
     * terminate the session of the acting admin - doing so logs them out right after
     * saving their own rights (see #4764).
     */
    public function testUpdateRightsDoesNotTerminateOwnSessionOnSelfEdit(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: true);
        $executed = [];
        $controller = $this->buildControllerWithRecordingDatabase($session, $actingUser, 5, $executed);
        $csrf = $this->primeCsrf($session, 'update-user-rights');

        $request = $this->jsonRequest([
            'userId' => 5,
            'csrfToken' => $csrf,
            'userRights' => [1, 2],
        ]);

        $response = $controller->updateUserRights($request);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        foreach ($executed as $query) {
            $this->assertStringNotContainsString('session_id', $query, 'Self-edit must keep the admin session alive.');
        }
    }

    public function testUpdateRightsTerminatesSessionOfOtherUser(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: true);
        $executed = [];
        $controller = $this->buildControllerWithRecordingDatabase($session, $actingUser, 7, $executed);
        $csrf = $this->primeCsrf($session, 'update-user-rights');

        $request = $this->jsonRequest([
            'userId' => 7,
            'csrfToken' => $csrf,
            'userRights' => [1],
        ]);

        $response = $controller->updateUserRights($request);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $sessionQueries = array_filter($executed, static fn(string $query): bool => str_contains(
            $query,
            'session_id = NULL',
        ));
        $this->assertCount(1, $sessionQueries, 'Editing another user must invalidate that user\'s session.');
    }

    /**
     * A failing session invalidation must not turn an otherwise successful rights
     * update into a raw exception page - the response has to stay valid JSON.
     */
    public function testUpdateRightsReturnsJsonWhenSessionTerminationFails(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: true);
        $executed = [];
        $controller = $this->buildControllerWithRecordingDatabase($session, $actingUser, 7, $executed);
        $csrf = $this->primeCsrf($session, 'update-user-rights');

        $logger = $this->createMock(\Monolog\Logger::class);
        $logger->expects($this->once())->method('error');

        $database = $this->createStub(Sqlite3::class);
        $database
            ->method('query')
            ->willReturnCallback(static function (string $query): bool {
                if (str_contains($query, 'session_id')) {
                    throw new \phpMyFAQ\Core\Exception("Duplicate entry '' for key 'session'");
                }
                return true;
            });
        $database->method('numRows')->willReturn(1);
        $database
            ->method('fetchArray')
            ->willReturn([
                'user_id' => 7,
                'login' => 'target_user',
                'account_status' => 'active',
                'is_superadmin' => 0,
                'auth_source' => 'ldap',
                // the same stub row is also returned for faqright lookups
                'for_users' => 1,
                'for_groups' => 1,
                'for_sections' => 1,
            ]);

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($database);
        $configuration->method('getLogger')->willReturn($logger);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['security.permLevel', 'basic'],
            ]);
        $parent = (new ReflectionClass(UserController::class))->getParentClass();
        $parent->getProperty('configuration')->setValue($controller, $configuration);

        $request = $this->jsonRequest([
            'userId' => 7,
            'csrfToken' => $csrf,
            'userRights' => [1],
        ]);

        $response = $controller->updateUserRights($request);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertJson((string) $response->getContent());
        $this->assertStringContainsString('success', (string) $response->getContent());
    }

    public function testAddUserNonSuperAdminCannotGrantSuperAdminFlag(): void
    {
        $session = new Session(new MockArraySessionStorage());
        // Acting user holds USER_ADD/EDIT/DELETE but is NOT a SuperAdmin.
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'add-user');

        $request = $this->jsonRequest([
            'csrf' => $csrf,
            'userName' => 'evil_superadmin',
            'realName' => 'Evil SA',
            'email' => 'evil@example.test',
            'automaticPassword' => false,
            'password' => 'Sup3rSecret!42',
            'passwordConfirm' => 'Sup3rSecret!42',
            'isSuperAdmin' => true, // privilege escalation attempt
        ]);

        $response = $controller->addUser($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testDeleteUserNonSuperAdminCannotDeleteSuperAdminAccount(): void
    {
        $session = new Session(new MockArraySessionStorage());
        // Acting user holds USER_DELETE but is NOT a SuperAdmin.
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'delete-user');

        // Target user 7 is a SuperAdmin, but neither protected nor user id 1,
        // so only the target-SuperAdmin guard can stop the deletion.
        $database = $this->createStub(Sqlite3::class);
        $database->method('query')->willReturn(true);
        $database->method('numRows')->willReturn(1);
        $database
            ->method('fetchArray')
            ->willReturn([
                'user_id' => 7,
                'login' => 'second_superadmin',
                'account_status' => 'active',
                'is_superadmin' => 1,
                'auth_source' => 'ldap', // non-'db' source: no password row lookup needed
            ]);

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($database);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['security.permLevel', 'basic'],
            ]);

        $parent = (new ReflectionClass(UserController::class))->getParentClass();
        $parent->getProperty('configuration')->setValue($controller, $configuration);

        $request = $this->jsonRequest([
            'userId' => 7,
            'csrfToken' => $csrf,
        ]);

        $response = $controller->deleteUser($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $this->assertStringContainsString('error', (string) $response->getContent());
    }

    /**
     * Builds an acting user that holds the string-keyed permission gates (such as 'edit_user')
     * but none of the integer right ids, so it never holds the rights of the target user.
     */
    private function buildNonSuperAdminHoldingNoRightIds(int $userId): CurrentUser
    {
        $perm = $this->createMock(PermissionInterface::class);
        $perm->method('hasPermission')->willReturnCallback(
            static fn(int $actingUserId, mixed $right): bool => is_string($right),
        );

        $actingUser = $this->createMock(CurrentUser::class);
        $actingUser->perm = $perm;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn($userId);
        $actingUser->method('isSuperAdmin')->willReturn(false);

        return $actingUser;
    }

    /**
     * Stubs a database in which the target user owns the single right id 42 and is neither
     * a SuperAdmin nor protected. The right is held through $rightsTable only: 'faquser_right'
     * makes it a direct user right, 'faqgroup_right' a right inherited from a group. All executed
     * queries are recorded in $executed.
     *
     * @param string[] $executed
     */
    private function buildConfigurationWithTargetHoldingRight(
        int $targetUserId,
        array &$executed,
        string $permLevel = 'basic',
        string $rightsTable = 'faquser_right',
    ): Configuration {
        $lastQuery = '';
        $rightsRows = [];
        $rowServed = false;

        $database = $this->createStub(Sqlite3::class);
        $database
            ->method('query')
            ->willReturnCallback(static function (string $query) use (
                &$executed,
                &$lastQuery,
                &$rightsRows,
                &$rowServed,
                $rightsTable,
            ): bool {
                $executed[] = $query;
                $lastQuery = $query;
                $rowServed = false;
                if (str_contains($query, 'faqright')) {
                    $rightsRows = str_contains($query, $rightsTable) ? [['right_id' => 42]] : [];
                }

                return true;
            });
        $database->method('numRows')->willReturn(1);
        $database
            ->method('fetchArray')
            ->willReturnCallback(static function () use (
                &$lastQuery,
                &$rightsRows,
                &$rowServed,
                $targetUserId,
            ): ?array {
                if (str_contains($lastQuery, 'faqright')) {
                    return array_shift($rightsRows);
                }

                // One row per query, so result loops terminate when a request is not refused.
                if ($rowServed) {
                    return null;
                }

                $rowServed = true;

                return [
                    'user_id' => $targetUserId,
                    'login' => 'privileged_admin',
                    'account_status' => 'active',
                    'is_superadmin' => 0,
                    'auth_source' => 'ldap',
                    'for_users' => 1,
                    'for_groups' => 1,
                    'for_sections' => 1,
                ];
            });

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($database);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['security.permLevel', $permLevel],
            ]);

        return $configuration;
    }

    /**
     * An empty rights list wipes every right of the target user. A non-SuperAdmin must not be able
     * to use that to destroy rights they could never grant.
     */
    public function testUpdateRightsNonSuperAdminCannotWipeRightsTheyDoNotHold(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildNonSuperAdminHoldingNoRightIds(userId: 5);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-rights');

        $executed = [];
        $parent = (new ReflectionClass(UserController::class))->getParentClass();
        $parent->getProperty('configuration')->setValue($controller, $this->buildConfigurationWithTargetHoldingRight(
            7,
            $executed,
        ));

        $request = $this->jsonRequest([
            'userId' => 7,
            'csrfToken' => $csrf,
            'userRights' => [], // empty list: every right the target holds would be removed
        ]);

        $response = $controller->updateUserRights($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        foreach ($executed as $query) {
            $this->assertStringNotContainsString(
                'DELETE FROM',
                $query,
                'No rights may be removed when the request is refused.',
            );
        }
    }

    /**
     * Deleting a user destroys all of their rights, so the same rule applies as for replacing
     * them: a non-SuperAdmin may not delete an account holding rights they do not hold.
     */
    public function testDeleteUserNonSuperAdminCannotDeleteMorePrivilegedAccount(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildNonSuperAdminHoldingNoRightIds(userId: 5);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'delete-user');

        $executed = [];
        $parent = (new ReflectionClass(UserController::class))->getParentClass();
        $parent->getProperty('configuration')->setValue($controller, $this->buildConfigurationWithTargetHoldingRight(
            7,
            $executed,
        ));

        $request = $this->jsonRequest([
            'userId' => 7,
            'csrfToken' => $csrf,
        ]);

        $response = $controller->deleteUser($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        foreach ($executed as $query) {
            $this->assertStringNotContainsString(
                'DELETE FROM',
                $query,
                'Nothing may be deleted when the request is refused.',
            );
        }
    }

    /**
     * Activating a blocked account reverses a block decision and rotates the account's password,
     * so a non-SuperAdmin may not activate an account holding rights they do not hold.
     */
    public function testActivateNonSuperAdminCannotActivateMorePrivilegedAccount(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildNonSuperAdminHoldingNoRightIds(userId: 5);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'activate-user');

        $executed = [];
        $parent = (new ReflectionClass(UserController::class))->getParentClass();
        $parent->getProperty('configuration')->setValue($controller, $this->buildConfigurationWithTargetHoldingRight(
            7,
            $executed,
        ));

        $request = $this->jsonRequest([
            'userId' => 7,
            'csrfToken' => $csrf,
        ]);

        $response = $controller->activate($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        foreach ($executed as $query) {
            $this->assertStringNotContainsString(
                'UPDATE',
                $query,
                'Neither the password nor the status may change when the request is refused.',
            );
        }
    }

    /**
     * Editing an account changes its recovery email and can wipe its TOTP secret, which hands the
     * password-reset flow of that account to the editor. A non-SuperAdmin must therefore not be
     * able to edit an account holding rights they do not hold themselves.
     */
    public function testEditUserNonSuperAdminCannotEditMorePrivilegedAccount(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildNonSuperAdminHoldingNoRightIds(userId: 5);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-data');

        $executed = [];
        $parent = (new ReflectionClass(UserController::class))->getParentClass();
        $parent->getProperty('configuration')->setValue($controller, $this->buildConfigurationWithTargetHoldingRight(
            7,
            $executed,
        ));

        $request = $this->jsonRequest([
            'userId' => 7,
            'csrfToken' => $csrf,
            'display_name' => 'Privileged Admin',
            'email' => 'attacker@example.org', // redirect the password-reset mail
            'last_modified' => '20261109000000',
            'user_status' => 'active',
            'is_superadmin' => false,
            'overwrite_twofactor' => 'on', // and drop the TOTP secret
        ]);

        $response = $controller->editUser($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        foreach ($executed as $query) {
            $this->assertStringNotContainsString(
                'UPDATE',
                $query,
                'Nothing may be changed when the request is refused.',
            );
        }
    }

    /**
     * With permLevel "medium" rights are usually inherited from groups. The "only rights you hold"
     * rule must count those as well, otherwise USER_EDIT alone allows taking over an administrator
     * whose rights come from a group membership.
     */
    public function testEditUserNonSuperAdminCannotEditAccountHoldingRightsViaGroup(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildNonSuperAdminHoldingNoRightIds(userId: 5);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'update-user-data');

        $executed = [];
        $parent = (new ReflectionClass(UserController::class))->getParentClass();
        $parent->getProperty('configuration')->setValue($controller, $this->buildConfigurationWithTargetHoldingRight(
            7,
            $executed,
            permLevel: 'medium',
            rightsTable: 'faqgroup_right',
        ));

        $request = $this->jsonRequest([
            'userId' => 7,
            'csrfToken' => $csrf,
            'display_name' => 'Group Admin',
            'email' => 'attacker@example.org',
            'last_modified' => '20261128000000',
            'user_status' => 'active',
            'is_superadmin' => false,
            'overwrite_twofactor' => 'on',
        ]);

        $response = $controller->editUser($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        foreach ($executed as $query) {
            $this->assertStringNotContainsString(
                'UPDATE',
                $query,
                'Nothing may be changed when the request is refused.',
            );
        }
    }

    /**
     * Deleting an account whose rights come from a group membership destroys privileges the
     * acting user does not hold, exactly like deleting one that holds them directly.
     */
    public function testDeleteUserNonSuperAdminCannotDeleteAccountHoldingRightsViaGroup(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildNonSuperAdminHoldingNoRightIds(userId: 5);
        $controller = $this->buildController($session, $actingUser);
        $csrf = $this->primeCsrf($session, 'delete-user');

        $executed = [];
        $parent = (new ReflectionClass(UserController::class))->getParentClass();
        $parent->getProperty('configuration')->setValue($controller, $this->buildConfigurationWithTargetHoldingRight(
            7,
            $executed,
            permLevel: 'medium',
            rightsTable: 'faqgroup_right',
        ));

        $request = $this->jsonRequest([
            'userId' => 7,
            'csrfToken' => $csrf,
        ]);

        $response = $controller->deleteUser($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        foreach ($executed as $query) {
            $this->assertStringNotContainsString(
                'DELETE FROM',
                $query,
                'Nothing may be deleted when the request is refused.',
            );
        }
    }

    /**
     * A logged-out caller must trigger UnauthorizedHttpException (translated to a
     * login redirect / 401 by Application::run()), not a bare 403, because the
     * user permission gate now authenticates first.
     */
    public function testListRejectsUnauthenticatedUser(): void
    {
        $session = new Session(new MockArraySessionStorage());

        $user = $this->createMock(CurrentUser::class);
        $user->method('isLoggedIn')->willReturn(false);

        $controller = $this->buildController($session, $user);

        $this->expectException(UnauthorizedHttpException::class);
        $controller->list(new Request());
    }

    /**
     * IDOR guard: a delegated admin who is not a SuperAdmin must not be able to read a
     * SuperAdmin account's data through GET admin/api/user/data/{userId}.
     */
    public function testUserDataNonSuperAdminCannotReadSuperAdminAccount(): void
    {
        $session = new Session(new MockArraySessionStorage());
        // Acting admin holds USER_ADD/EDIT/DELETE but is NOT a SuperAdmin.
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);

        // The requested target (user id 1) is a SuperAdmin.
        $targetUser = $this->createMock(CurrentUser::class);
        $targetUser->method('isSuperAdmin')->willReturn(true);
        $targetUser->method('getStatus')->willReturn('active');

        $controller = $this->buildController($session, $actingUser, $targetUser);

        $request = new Request();
        $request->attributes->set('userId', 1);

        $response = $controller->userData($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $this->assertStringContainsString('error', (string) $response->getContent());
    }

    /**
     * The admin read endpoint must never serialise secret material: the live TOTP seed
     * (secret) and the OIDC subject (keycloak_sub) have to be stripped from the response.
     */
    public function testUserDataStripsSecretAndKeycloakSubFromResponse(): void
    {
        $session = new Session(new MockArraySessionStorage());
        // A SuperAdmin acting user passes the target guard, isolating the field-stripping.
        $actingUser = $this->buildActingUser(userId: 1, isSuperAdmin: true);

        $userData = $this->createMock(UserData::class);
        $userData
            ->method('get')
            ->willReturn([
                'user_id' => 7,
                'last_modified' => '20260101000000',
                'display_name' => 'Jane Doe',
                'email' => 'jane@example.test',
                'is_visible' => 1,
                'twofactor_enabled' => 1,
                'secret' => 'TOPSECRETTOTPSEEDVALUE',
                'keycloak_sub' => 'kc-subject-uuid-123',
            ]);

        $targetUser = $this->createMock(CurrentUser::class);
        $targetUser->userdata = $userData;
        $targetUser->method('isSuperAdmin')->willReturn(false);
        $targetUser->method('getStatus')->willReturn('active');
        $targetUser->method('getUserId')->willReturn(7);
        $targetUser->method('getLogin')->willReturn('jane');
        $targetUser->method('getUserAuthSource')->willReturn('local');

        $controller = $this->buildController($session, $actingUser, $targetUser);

        $request = new Request();
        $request->attributes->set('userId', 7);

        $response = $controller->userData($request);
        $body = (string) $response->getContent();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        // The live TOTP seed and OIDC subject must never leave the server.
        $this->assertStringNotContainsString('TOPSECRETTOTPSEEDVALUE', $body);
        $this->assertStringNotContainsString('kc-subject-uuid-123', $body);
        $this->assertStringNotContainsString('secret', $body);
        $this->assertStringNotContainsString('keycloak_sub', $body);
        // Non-sensitive fields must still be present.
        $this->assertStringContainsString('jane@example.test', $body);
    }

    /**
     * IDOR guard: a non-SuperAdmin admin must not be able to read a SuperAdmin account's
     * permissions through GET admin/api/user/permissions/{userId}.
     */
    public function testUserPermissionsNonSuperAdminCannotReadSuperAdminAccount(): void
    {
        $session = new Session(new MockArraySessionStorage());
        // Acting admin holds USER_ADD/EDIT/DELETE but is NOT a SuperAdmin.
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $controller = $this->buildController($session, $actingUser);

        // CurrentUser::getCurrentUser() builds a fresh user and loads the target (id 7)
        // from the database; the stub returns a SuperAdmin row.
        $database = $this->createStub(Sqlite3::class);
        $database->method('query')->willReturn(true);
        $database->method('numRows')->willReturn(1);
        $database
            ->method('fetchArray')
            ->willReturn([
                'user_id' => 7,
                'login' => 'second_superadmin',
                'account_status' => 'active',
                'is_superadmin' => 1,
                'auth_source' => 'ldap',
            ]);

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($database);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['security.permLevel', 'basic'],
            ]);

        $parent = (new ReflectionClass(UserController::class))->getParentClass();
        $parent->getProperty('configuration')->setValue($controller, $configuration);

        $request = new Request();
        $request->attributes->set('userId', 7);

        $response = $controller->userPermissions($request);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $this->assertStringContainsString('error', (string) $response->getContent());
    }

    /**
     * Builds a controller whose database stub records every executed query, so the
     * enumeration SQL issued by list() / csvExport() can be inspected (see #4782).
     *
     * @param string[] $executed
     */
    private function buildControllerWithQueryRecorder(
        Session $session,
        CurrentUser $actingUser,
        array &$executed,
    ): UserController {
        $controller = $this->buildController($session, $actingUser);

        $database = $this->createStub(Sqlite3::class);
        $database->method('escape')->willReturnArgument(0);
        $database
            ->method('query')
            ->willReturnCallback(static function (string $query) use (&$executed): bool {
                $executed[] = $query;
                return true;
            });
        $database->method('numRows')->willReturn(0);
        $database->method('fetchArray')->willReturn(null);

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($database);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['security.permLevel', 'basic'],
            ]);

        $parent = (new ReflectionClass(UserController::class))->getParentClass();
        $parent->getProperty('configuration')->setValue($controller, $configuration);

        return $controller;
    }

    /**
     * @param string[] $executed
     */
    private function findUserEnumerationQuery(array $executed): string
    {
        foreach ($executed as $query) {
            if (str_contains($query, 'faquser') && str_contains($query, 'user_id')) {
                return $query;
            }
        }

        $this->fail('No user enumeration query was executed.');
    }

    /**
     * Enumeration must mirror the 403 guard on userData(): a non-SuperAdmin must not
     * receive SuperAdmin or protected accounts in the user list (see #4782).
     */
    public function testListNonSuperAdminDoesNotEnumeratePrivilegedAccounts(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $executed = [];
        $controller = $this->buildControllerWithQueryRecorder($session, $actingUser, $executed);

        $response = $controller->list(new Request());

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $query = $this->findUserEnumerationQuery($executed);
        $this->assertStringContainsString('COALESCE(is_superadmin, 0) = 0', $query);
        $this->assertStringContainsString("<> 'protected'", $query);
    }

    public function testListSuperAdminEnumeratesAllAccounts(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 1, isSuperAdmin: true);
        $executed = [];
        $controller = $this->buildControllerWithQueryRecorder($session, $actingUser, $executed);

        $response = $controller->list(new Request());

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $query = $this->findUserEnumerationQuery($executed);
        $this->assertStringNotContainsString('is_superadmin', $query);
        $this->assertStringNotContainsString('protected', $query);
    }

    public function testListSearchNonSuperAdminDoesNotEnumeratePrivilegedAccounts(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $executed = [];
        $controller = $this->buildControllerWithQueryRecorder($session, $actingUser, $executed);

        $response = $controller->list(new Request(['filter' => 'adm']));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $query = $this->findUserEnumerationQuery($executed);
        $this->assertStringContainsString('LIKE', $query);
        $this->assertStringContainsString('COALESCE(is_superadmin, 0) = 0', $query);
        $this->assertStringContainsString("<> 'protected'", $query);
    }

    public function testListSearchSuperAdminEnumeratesAllAccounts(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 1, isSuperAdmin: true);
        $executed = [];
        $controller = $this->buildControllerWithQueryRecorder($session, $actingUser, $executed);

        $response = $controller->list(new Request(['filter' => 'adm']));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $query = $this->findUserEnumerationQuery($executed);
        $this->assertStringContainsString('LIKE', $query);
        $this->assertStringNotContainsString('is_superadmin', $query);
    }

    public function testCsvExportNonSuperAdminDoesNotExportPrivilegedAccounts(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 5, isSuperAdmin: false);
        $executed = [];
        $controller = $this->buildControllerWithQueryRecorder($session, $actingUser, $executed);

        $response = $controller->csvExport();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $query = $this->findUserEnumerationQuery($executed);
        $this->assertStringContainsString('COALESCE(is_superadmin, 0) = 0', $query);
        $this->assertStringContainsString("<> 'protected'", $query);
    }

    public function testCsvExportSuperAdminExportsAllAccounts(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $actingUser = $this->buildActingUser(userId: 1, isSuperAdmin: true);
        $executed = [];
        $controller = $this->buildControllerWithQueryRecorder($session, $actingUser, $executed);

        $response = $controller->csvExport();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $query = $this->findUserEnumerationQuery($executed);
        $this->assertStringNotContainsString('is_superadmin', $query);
        $this->assertStringNotContainsString('protected', $query);
    }
}
