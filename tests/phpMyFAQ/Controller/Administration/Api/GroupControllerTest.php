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
use phpMyFAQ\Language;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[CoversClass(GroupController::class)]
#[UsesNamespace('phpMyFAQ')]
final class GroupControllerTest extends TestCase
{
    use AccessControlTestTrait;

    private const int TEST_GROUP_ID = 4242;

    /**
     * seedGroupFixtures() grants the group rights 1 and 2. Restrictions saved for a right the
     * group does not hold yet are a hand-out, judged by the scope being handed out; for a right
     * it holds, they are a change, judged by what is added and taken away.
     */
    private const int UNHELD_RIGHT_ID = 3;

    private Configuration $configuration;
    private Sqlite3 $dbHandle;
    private string $databasePath;
    private ?Configuration $previousConfiguration = null;
    private string $sessionId = '';

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();
        Token::resetInstanceForTests();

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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-group-controller-');
        self::assertNotFalse($databasePath);
        self::assertTrue(copy(PMF_TEST_DIR . '/test.db', $databasePath));
        $this->databasePath = $databasePath;

        $this->dbHandle = new Sqlite3();
        $this->dbHandle->connect($this->databasePath, '', '');
        $this->configuration = new Configuration($this->dbHandle);
        $this->configuration->set('security.permLevel', 'medium');

        $databaseReflection = new \ReflectionClass(Database::class);
        $databaseDriverProperty = $databaseReflection->getProperty('databaseDriver');
        $databaseDriverProperty->setValue(null, $this->dbHandle);
        $dbTypeProperty = $databaseReflection->getProperty('dbType');
        $dbTypeProperty->setValue(null, 'sqlite3');
        Database::setTablePrefix('');

        $language = new Language($this->configuration, new Session(new MockArraySessionStorage()));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $this->sessionId = 'pmf-admin-group-' . bin2hex(random_bytes(8));
        session_id($this->sessionId);
        session_start();
        $_SERVER['REQUEST_TIME'] = time();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    protected function tearDown(): void
    {
        $_COOKIE = [];
        Token::resetInstanceForTests();
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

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

    private function createAuthenticatedContainer(?Session $session = null, bool $isSuperAdmin = false): ContainerInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => $userId === 1
                && in_array(
                    $right,
                    [
                        PermissionType::USER_ADD->value,
                        PermissionType::USER_EDIT->value,
                        PermissionType::USER_DELETE->value,
                        PermissionType::GROUP_EDIT->value,
                    ],
                    true,
                ),
            );
        $permission->method('getScopeForRight')->willReturn(RightScope::unrestricted());

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('isSuperAdmin')->willReturn($isSuperAdmin);

        $session ??= new Session(new MockArraySessionStorage());
        $adminLog = $this->createStub(AdminLog::class);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session, $adminLog) {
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

    private function createContainerForUser(CurrentUser $currentUser, ?Session $session = null): ContainerInterface
    {
        $session ??= new Session(new MockArraySessionStorage());
        $adminLog = $this->createStub(AdminLog::class);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session, $adminLog) {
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

    private function seedCurrentUserSession(): void
    {
        $_SESSION[CurrentUser::SESSION_CURRENT_USER] = 1;
        $_SESSION[CurrentUser::SESSION_ID_TIMESTAMP] = (int) $_SERVER['REQUEST_TIME'];

        $this->dbHandle->query(sprintf(
            "UPDATE faquser SET session_id = '%s', session_timestamp = %d, ip = '127.0.0.1' WHERE user_id = 1",
            $this->sessionId,
            (int) $_SERVER['REQUEST_TIME'],
        ));
    }

    private function seedGroupFixtures(): void
    {
        $this->dbHandle->query(
            "INSERT OR REPLACE INTO faquser
                (user_id, login, session_id, session_timestamp, ip, account_status, last_login, auth_source, member_since, remember_me, success, is_superadmin, login_attempts, refresh_token, access_token, code_verifier, jwt, webauthnkeys)
             VALUES
                (2, 'testUser', NULL, NULL, NULL, 'active', NULL, 'local', NULL, NULL, 1, 0, 0, NULL, NULL, NULL, NULL, NULL)",
        );
        $this->dbHandle->query("INSERT OR REPLACE INTO faquserdata (user_id, last_modified, display_name, email, is_visible, twofactor_enabled, secret)
             VALUES (2, '20260302120000', 'testUser', '', 1, 0, '')");
        $this->dbHandle->query(sprintf(
            "INSERT INTO faqgroup (group_id, name, description, auto_join) VALUES (%d, 'Editors', 'Editorial team', 0)",
            self::TEST_GROUP_ID,
        ));
        $this->dbHandle->query(sprintf(
            'INSERT INTO faquser_group (user_id, group_id) VALUES (1, %1$d), (2, %1$d)',
            self::TEST_GROUP_ID,
        ));
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqgroup_right (group_id, right_id) VALUES (%1$d, 1), (%1$d, 2)',
            self::TEST_GROUP_ID,
        ));
    }

    private function seedCategoryFixtures(): void
    {
        // Each category exists in English and French; only the language of the
        // current UI ('en' in this test setup) may be returned. 'fr' sorts
        // after 'en', so without a language filter the French rows would win
        // the per-id overwrite in loadCategories().
        $this->dbHandle->query("INSERT INTO faqcategories
                (id, lang, parent_id, name, description, user_id, group_id, active, image, show_home)
             VALUES
                (1, 'en', 0, 'News', '', -1, -1, 1, '', 1),
                (2, 'en', 0, 'Guides', '', -1, -1, 1, '', 1),
                (3, 'en', 2, 'Setup', '', -1, -1, 1, '', 1),
                (4, 'en', 99, 'Orphan', '', -1, -1, 1, '', 1),
                (1, 'fr', 0, 'Nouvelles', '', -1, -1, 1, '', 1),
                (2, 'fr', 0, 'Tutoriels', '', -1, -1, 1, '', 1),
                (3, 'fr', 2, 'Installation', '', -1, -1, 1, '', 1)");
        // The category order (same source the category overview page uses)
        // puts 'Guides' before 'News'; positions restart per parent level.
        $this->dbHandle->query('INSERT INTO faqcategory_order (category_id, parent_id, position)
             VALUES (2, 0, 1), (3, 2, 1), (1, 0, 2), (4, 99, 3)');
        // group_id -1 marks a category as visible to everyone.
        $this->dbHandle->query('INSERT INTO faqcategory_group (category_id, group_id)
             VALUES (1, -1), (2, -1), (3, -1), (4, -1)');
    }

    private function setCsrfCookie(string $page, string $token): void
    {
        $_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)] = $token;
    }

    private function removeCsrfCookie(string $page): void
    {
        unset($_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)]);
    }

    private function createSuperAdminContainer(?Session $session = null): ContainerInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('isSuperAdmin')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);

        $session ??= new Session(new MockArraySessionStorage());
        $adminLog = $this->createStub(AdminLog::class);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session, $adminLog) {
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

    /**
     * @throws \Exception
     */
    public function testListGroupsRequiresGroupPermission(): void
    {
        $controller = new GroupController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'listGroups', $this->createGuestContainer(), new Request());
        $controller->listGroups();
    }

    /**
     * @throws \Exception
     */
    public function testListUsersRequiresGroupPermission(): void
    {
        $controller = new GroupController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'listUsers', $this->createGuestContainer(), new Request());
        $controller->listUsers();
    }

    /**
     * @throws \Exception
     */
    public function testGroupDataRequiresGroupPermission(): void
    {
        $request = new Request([], [], ['groupId' => 1]);
        $controller = new GroupController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'groupData', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testListMembersRequiresGroupPermission(): void
    {
        $request = new Request([], [], ['groupId' => 1]);
        $controller = new GroupController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'listMembers', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testListPermissionsRequiresGroupPermission(): void
    {
        $request = new Request([], [], ['groupId' => 1]);
        $controller = new GroupController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'listPermissions', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testListGroupsReturnsSeededGroupsForAuthenticatedUser(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $controller = new GroupController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->listGroups();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertContains(['group_id' => self::TEST_GROUP_ID, 'name' => 'Editors'], $payload);
    }

    /**
     * @throws \Exception
     */
    public function testListUsersReturnsAvailableUsersForAuthenticatedUser(): void
    {
        $this->seedCurrentUserSession();

        $controller = new GroupController();
        $controller->setContainer($this->createAuthenticatedContainer(isSuperAdmin: true));

        $response = $controller->listUsers();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertNotEmpty($payload);
        self::assertContains(['user_id' => 1, 'login' => 'admin'], $payload);
    }

    /**
     * @throws \Exception
     */
    public function testGroupDataReturnsSeededGroupForAuthenticatedUser(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $controller = new GroupController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->groupData(new Request([], [], ['groupId' => self::TEST_GROUP_ID]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::TEST_GROUP_ID, $payload['group_id']);
        self::assertSame('Editors', $payload['name']);
        self::assertSame('Editorial team', $payload['description']);
    }

    /**
     * @throws \Exception
     */
    public function testListMembersReturnsGroupMembersForAuthenticatedUser(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $controller = new GroupController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->listMembers(new Request([], [], ['groupId' => self::TEST_GROUP_ID]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertContains(1, array_column($payload, 'user_id'));
        self::assertContains(2, array_column($payload, 'user_id'));
    }

    /**
     * @throws \Exception
     */
    public function testListPermissionsReturnsGroupRightsForAuthenticatedUser(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $controller = new GroupController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->listPermissions(new Request([], [], ['groupId' => self::TEST_GROUP_ID]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([1, 2], $payload);
    }

    /**
     * @throws \Exception
     */
    public function testListLanguageRestrictionsRequiresGroupPermission(): void
    {
        $request = new Request([], [], ['groupId' => self::TEST_GROUP_ID]);
        $controller = new GroupController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'listLanguageRestrictions', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testListLanguageRestrictionsReturnsEmptyWhenNoneSet(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $controller = new GroupController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->listLanguageRestrictions(new Request([], [], ['groupId' => self::TEST_GROUP_ID]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([], $payload);
    }

    /**
     * @throws \Exception
     */
    public function testSaveLanguageRestrictionsRequiresGroupPermission(): void
    {
        $controller = new GroupController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'saveLanguageRestrictions', $this->createGuestContainer(), new Request(content: '{}'));
    }

    /**
     * @throws \Exception
     */
    public function testSaveLanguageRestrictionsRejectsInvalidCsrfToken(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $controller = new GroupController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->saveLanguageRestrictions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightId' => 1,
                'languages' => ['en'],
                'csrfToken' => 'invalid-token',
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Invalid CSRF token.', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testSaveLanguageRestrictionsSavesAndSkipsUnsupportedLanguages(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-language-restrictions');
        $this->setCsrfCookie('save-language-restrictions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->saveLanguageRestrictions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightId' => 1,
                'languages' => ['en', 'not-a-language'],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);

        $listResponse = $controller->listLanguageRestrictions(new Request([], [], ['groupId' => self::TEST_GROUP_ID]));
        $listPayload = json_decode((string) $listResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['1' => ['en']], $listPayload);
        $this->removeCsrfCookie('save-language-restrictions');
    }

    /**
     * A list of only unsupported codes filters down to an empty set, which would
     * otherwise be persisted as "unrestricted".
     *
     * @throws \Exception
     */
    public function testSaveLanguageRestrictionsRejectsOnlyUnsupportedLanguageCodes(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-language-restrictions');
        $this->setCsrfCookie('save-language-restrictions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->saveLanguageRestrictions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightId' => 1,
                'languages' => ['not-a-language'],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('No supported language code provided.', $payload['error']);
        $this->removeCsrfCookie('save-language-restrictions');
    }

    /**
     * Group rights are inherited by every member, so a language-restricted admin must
     * not be able to scope a group right to a language they do not hold themselves.
     *
     * @throws \Exception
     */
    public function testSaveLanguageRestrictionsRejectsLanguageNotHeldByNonSuperAdmin(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-language-restrictions');
        $this->setCsrfCookie('save-language-restrictions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createRestrictedContainer($session, ['de']));

        $response = $controller->saveLanguageRestrictions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightId' => self::UNHELD_RIGHT_ID,
                'languages' => ['fr'],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        $this->removeCsrfCookie('save-language-restrictions');
    }

    /**
     * An empty language list clears every restriction row, which the permission model
     * reads as "all languages" — a grant, not a narrowing.
     *
     * @throws \Exception
     */
    public function testSaveLanguageRestrictionsRejectsEmptyListFromRestrictedNonSuperAdmin(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-language-restrictions');
        $this->setCsrfCookie('save-language-restrictions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createRestrictedContainer($session, ['de']));

        $response = $controller->saveLanguageRestrictions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightId' => self::UNHELD_RIGHT_ID,
                'languages' => [],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        $this->removeCsrfCookie('save-language-restrictions');
    }

    /**
     * @throws \Exception
     */
    public function testSaveCategoryRestrictionsRequiresGroupPermission(): void
    {
        $controller = new GroupController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'saveCategoryRestrictions', $this->createGuestContainer(), new Request(content: '{}'));
    }

    /**
     * @throws \Exception
     */
    public function testSaveCategoryRestrictionsSavesSubsetForSuperAdmin(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-category-restrictions');
        $this->setCsrfCookie('save-category-restrictions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        $response = $controller->saveCategoryRestrictions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightId' => 1,
                'categoryIds' => [3, 3, 'abc', 0],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);

        $listResponse = $controller->listCategoryRestrictions(new Request([], [], ['groupId' => self::TEST_GROUP_ID]));
        $listPayload = json_decode((string) $listResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertEquals(['1' => [3]], $listPayload);
        $this->removeCsrfCookie('save-category-restrictions');
    }

    /**
     * A list of only invalid IDs filters down to an empty set, which would otherwise be
     * persisted as "unrestricted".
     *
     * @throws \Exception
     */
    public function testSaveCategoryRestrictionsRejectsOnlyInvalidCategoryIds(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-category-restrictions');
        $this->setCsrfCookie('save-category-restrictions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        $response = $controller->saveCategoryRestrictions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightId' => 1,
                'categoryIds' => ['abc', 0, -5],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_category_restrictions_no_category'), $payload['error']);
        $this->removeCsrfCookie('save-category-restrictions');
    }

    /**
     * Group rights are inherited by every member, so a category-restricted admin must
     * not be able to scope a group right to a category they do not hold themselves.
     *
     * @throws \Exception
     */
    public function testSaveCategoryRestrictionsRejectsCategoryNotHeldByNonSuperAdmin(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-category-restrictions');
        $this->setCsrfCookie('save-category-restrictions', $csrfToken);

        // The group's right applies to German only, the one language the acting user holds.
        new MediumPermission($this->configuration)->setLanguageRestrictions(
            self::TEST_GROUP_ID,
            self::UNHELD_RIGHT_ID,
            ['de'],
        );

        $controller = new GroupController();
        $controller->setContainer($this->createRestrictedContainer($session, ['de'], [1, 2]));

        $response = $controller->saveCategoryRestrictions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightId' => self::UNHELD_RIGHT_ID,
                'categoryIds' => [1, 3],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        $this->removeCsrfCookie('save-category-restrictions');
    }

    /**
     * An empty category list clears every restriction row, which the permission model
     * reads as "all categories" — a grant, not a narrowing.
     *
     * @throws \Exception
     */
    public function testSaveCategoryRestrictionsRejectsEmptyListFromRestrictedNonSuperAdmin(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-category-restrictions');
        $this->setCsrfCookie('save-category-restrictions', $csrfToken);

        // The group's right applies to German only, the one language the acting user holds.
        new MediumPermission($this->configuration)->setLanguageRestrictions(
            self::TEST_GROUP_ID,
            self::UNHELD_RIGHT_ID,
            ['de'],
        );

        $controller = new GroupController();
        $controller->setContainer($this->createRestrictedContainer($session, ['de'], [1, 2]));

        $response = $controller->saveCategoryRestrictions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightId' => self::UNHELD_RIGHT_ID,
                'categoryIds' => [],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        $this->removeCsrfCookie('save-category-restrictions');
    }

    /**
     * @throws \Exception
     */
    public function testSaveCategoryRestrictionsAcceptsSubsetHeldByNonSuperAdmin(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-category-restrictions');
        $this->setCsrfCookie('save-category-restrictions', $csrfToken);

        // The group's right applies to German only, the one language the acting user holds.
        new MediumPermission($this->configuration)->setLanguageRestrictions(
            self::TEST_GROUP_ID,
            self::UNHELD_RIGHT_ID,
            ['de'],
        );

        $controller = new GroupController();
        $controller->setContainer($this->createRestrictedContainer($session, ['de'], [1, 2]));

        $response = $controller->saveCategoryRestrictions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightId' => self::UNHELD_RIGHT_ID,
                'categoryIds' => [2],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);
        $this->removeCsrfCookie('save-category-restrictions');
    }

    /**
     * "German only" through one grant and "category 1 only" through another must not add up
     * to a right for every category: with the group's right applying to every language, an
     * empty category list would make it unrestricted.
     *
     * @throws \Exception
     */
    public function testSaveCategoryRestrictionsRejectsEmptyListFromSeparatelyGrantedNonSuperAdmin(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        $permission = new MediumPermission($this->configuration);
        self::assertSame([], $permission->getLanguageRestrictions(self::TEST_GROUP_ID, self::UNHELD_RIGHT_ID));

        $response = $this->saveCategoryRestrictionsAsSeparatelyGrantedUser([]);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * Unticking a right keeps its restrictions and the panel then submits an empty list for it.
     * The refusal has to say what stays stored instead of a bare "not authorized".
     *
     * @throws \Exception
     */
    public function testSaveCategoryRestrictionsNamesTheStoredRestrictionsThatMayNotBeCleared(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        $this->seedCategoryFixtures();
        $permission = new MediumPermission($this->configuration);
        $permission->setCategoryRestrictions(self::TEST_GROUP_ID, self::UNHELD_RIGHT_ID, [1, 99]);

        $response = $this->saveCategoryRestrictionsAsSeparatelyGrantedUser([]);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(
            sprintf(
                Translation::get('ad_category_restrictions_kept'),
                $this->translatedRightName($permission, self::UNHELD_RIGHT_ID),
                'News, #99',
            ),
            $payload['error'],
        );
        self::assertEquals([1, 99], $permission->getCategoryRestrictions(self::TEST_GROUP_ID, self::UNHELD_RIGHT_ID));
    }

    /**
     * @throws \Exception
     */
    public function testSaveLanguageRestrictionsNamesTheStoredRestrictionsThatMayNotBeCleared(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        $permission = new MediumPermission($this->configuration);
        $permission->setLanguageRestrictions(self::TEST_GROUP_ID, self::UNHELD_RIGHT_ID, ['de', 'fr']);

        $response = $this->saveLanguageRestrictionsAsSeparatelyGrantedUser([]);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(
            sprintf(
                Translation::get('ad_language_restrictions_kept'),
                $this->translatedRightName($permission, self::UNHELD_RIGHT_ID),
                'Deutsch, Français',
            ),
            $payload['error'],
        );
        $languages = $permission->getLanguageRestrictions(self::TEST_GROUP_ID, self::UNHELD_RIGHT_ID);
        sort($languages);
        self::assertSame(['de', 'fr'], $languages);
    }

    /**
     * Stale restriction rows of a group that no longer exists do not turn an unknown group into
     * the answer that the stored restrictions stay.
     *
     * @throws \Exception
     */
    public function testSaveCategoryRestrictionsAnswersAnUnknownGroupWithStaleRowsAsUnknown(): void
    {
        $this->seedCurrentUserSession();
        $permission = new MediumPermission($this->configuration);
        self::assertTrue($permission->setCategoryRestrictions(987654, 1, [1]));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-category-restrictions');
        $this->setCsrfCookie('save-category-restrictions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        $response = $controller->saveCategoryRestrictions(
            new Request(content: json_encode([
                'groupId' => 987654,
                'rightId' => 1,
                'categoryIds' => [],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->removeCsrfCookie('save-category-restrictions');

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_group_error_unknown'), $payload['error']);
        self::assertSame([1], $permission->getCategoryRestrictions(987654, 1));
    }

    /**
     * @throws \Exception
     */
    public function testSaveLanguageRestrictionsAnswersAnUnknownGroupWithStaleRowsAsUnknown(): void
    {
        $this->seedCurrentUserSession();
        $permission = new MediumPermission($this->configuration);
        self::assertTrue($permission->setLanguageRestrictions(987654, 1, ['de']));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-language-restrictions');
        $this->setCsrfCookie('save-language-restrictions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        $response = $controller->saveLanguageRestrictions(
            new Request(content: json_encode([
                'groupId' => 987654,
                'rightId' => 1,
                'languages' => [],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->removeCsrfCookie('save-language-restrictions');

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_group_error_unknown'), $payload['error']);
        self::assertSame(['de'], $permission->getLanguageRestrictions(987654, 1));
    }

    /**
     * A failed member save fails only after it started writing, so the change is logged as
     * incomplete while the answer stays the error it was.
     *
     * @throws \Exception
     */
    public function testUpdateMembersLogsAPartlyWrittenSave(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        self::assertNotFalse($this->dbHandle->query(
            "CREATE TRIGGER refuse_member_removal BEFORE DELETE ON faquser_group BEGIN SELECT RAISE(ABORT, 'refused'); END",
        ));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-members');
        $this->setCsrfCookie('update-group-members', $csrfToken);

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->once())
            ->method('log')
            ->with($this->anything(), 'group-edit (members, incomplete):' . self::TEST_GROUP_ID);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainerWithAdminLog($session, $adminLog));

        $response = $controller->updateMembers(new Request(content: json_encode([
            'groupId' => self::TEST_GROUP_ID,
            'memberIds' => [1],
            'csrfToken' => $csrfToken,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->removeCsrfCookie('update-group-members');

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame(Translation::get('ad_msg_mysqlerr'), $payload['error']);
    }

    /**
     * A failed rights save has already revoked the group's rights, so the change is logged as
     * incomplete while the answer stays the error it was.
     *
     * @throws \Exception
     */
    public function testUpdatePermissionsLogsAPartlyWrittenSave(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        self::assertNotFalse($this->dbHandle->query(
            "CREATE TRIGGER refuse_group_grant BEFORE INSERT ON faqgroup_right BEGIN SELECT RAISE(ABORT, 'refused'); END",
        ));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-permissions');
        $this->setCsrfCookie('update-group-permissions', $csrfToken);

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->once())
            ->method('log')
            ->with($this->anything(), 'group-change-permissions (incomplete):' . self::TEST_GROUP_ID);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainerWithAdminLog($session, $adminLog));

        $response = $controller->updatePermissions(new Request(content: json_encode([
            'groupId' => self::TEST_GROUP_ID,
            'rightIds' => [1, 3],
            'csrfToken' => $csrfToken,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->removeCsrfCookie('update-group-permissions');

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame(Translation::get('ad_msg_mysqlerr'), $payload['error']);
    }

    /**
     * A failed deletion may have removed part of what the group carries, so it is logged as
     * incomplete while the answer stays the error it was.
     *
     * @throws \Exception
     */
    public function testDeleteGroupLogsAFailedDeletionAsIncomplete(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        self::assertNotFalse($this->dbHandle->query(
            "CREATE TRIGGER refuse_group_row_removal BEFORE DELETE ON faqgroup BEGIN SELECT RAISE(ABORT, 'refused'); END",
        ));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('delete-group');
        $this->setCsrfCookie('delete-group', $csrfToken);

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->once())
            ->method('log')
            ->with($this->anything(), 'group-delete (incomplete):' . self::TEST_GROUP_ID);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainerWithAdminLog($session, $adminLog));

        $response = $controller->deleteGroup(new Request(content: json_encode([
            'groupId' => self::TEST_GROUP_ID,
            'csrfToken' => $csrfToken,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->removeCsrfCookie('delete-group');

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame(Translation::get('ad_group_error_delete'), $payload['error']);
    }

    /**
     * A member list that cannot be read fails the save before anything is written, so nothing is
     * logged as changed while the answer stays the error it was.
     *
     * @throws \Exception
     */
    public function testUpdateMembersLogsNothingWhenTheMemberListCannotBeRead(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        self::assertNotFalse($this->dbHandle->query('ALTER TABLE faquser_group RENAME TO faquser_group_stored'));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-members');
        $this->setCsrfCookie('update-group-members', $csrfToken);

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog->expects($this->never())->method('log');

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainerWithAdminLog($session, $adminLog));

        $response = $controller->updateMembers(new Request(content: json_encode([
            'groupId' => self::TEST_GROUP_ID,
            'memberIds' => [1],
            'csrfToken' => $csrfToken,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->removeCsrfCookie('update-group-members');
        self::assertNotFalse($this->dbHandle->query('ALTER TABLE faquser_group_stored RENAME TO faquser_group'));

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame(Translation::get('ad_msg_mysqlerr'), $payload['error']);
    }

    /**
     * A member list that cannot be read fails the deletion before anything is deleted, so nothing
     * is logged as deleted while the answer stays the error it was.
     *
     * @throws \Exception
     */
    public function testDeleteGroupLogsNothingWhenTheMemberListCannotBeRead(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        self::assertNotFalse($this->dbHandle->query('ALTER TABLE faquser_group RENAME TO faquser_group_stored'));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('delete-group');
        $this->setCsrfCookie('delete-group', $csrfToken);

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog->expects($this->never())->method('log');

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainerWithAdminLog($session, $adminLog));

        $response = $controller->deleteGroup(new Request(content: json_encode([
            'groupId' => self::TEST_GROUP_ID,
            'csrfToken' => $csrfToken,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->removeCsrfCookie('delete-group');
        self::assertNotFalse($this->dbHandle->query('ALTER TABLE faquser_group_stored RENAME TO faquser_group'));

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame(Translation::get('ad_group_error_delete'), $payload['error']);
        self::assertSame(1, $this->dbHandle->numRows($this->dbHandle->query(sprintf(
            'SELECT group_id FROM faqgroup WHERE group_id = %d',
            self::TEST_GROUP_ID,
        ))));
    }

    private function createSuperAdminContainerWithAdminLog(Session $session, AdminLog $adminLog): ContainerInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('isSuperAdmin')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session, $adminLog) {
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

    private function translatedRightName(MediumPermission $permission, int $rightId): string
    {
        $translated = Translation::get('permission::' . $permission->getRightData($rightId)['name']);
        self::assertIsString($translated);
        self::assertNotSame('', $translated);

        return $translated;
    }

    /**
     * Category 2 is held in German only, so it must not be handed out for an English group right.
     *
     * @throws \Exception
     */
    public function testSaveCategoryRestrictionsRejectsCategoryHeldInAnotherLanguageOnly(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        $permission = new MediumPermission($this->configuration);
        $permission->setLanguageRestrictions(self::TEST_GROUP_ID, self::UNHELD_RIGHT_ID, ['en']);

        $response = $this->saveCategoryRestrictionsAsSeparatelyGrantedUser([2]);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        self::assertSame([], $permission->getCategoryRestrictions(self::TEST_GROUP_ID, self::UNHELD_RIGHT_ID));
    }

    /**
     * The category-1 grant is not language-restricted, so category 1 may be handed out for an
     * English group right.
     *
     * @throws \Exception
     */
    public function testSaveCategoryRestrictionsAcceptsCombinationCoveredByOneGrant(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        $permission = new MediumPermission($this->configuration);
        $permission->setLanguageRestrictions(self::TEST_GROUP_ID, self::UNHELD_RIGHT_ID, ['en']);

        $response = $this->saveCategoryRestrictionsAsSeparatelyGrantedUser([1]);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);
        self::assertEquals([1], $permission->getCategoryRestrictions(self::TEST_GROUP_ID, self::UNHELD_RIGHT_ID));
    }

    /**
     * With the group's right applying to every category, an empty language list would make it
     * unrestricted, which neither of the acting user's grants covers.
     *
     * @throws \Exception
     */
    public function testSaveLanguageRestrictionsRejectsEmptyListFromSeparatelyGrantedNonSuperAdmin(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        $permission = new MediumPermission($this->configuration);
        self::assertSame([], $permission->getCategoryRestrictions(self::TEST_GROUP_ID, self::UNHELD_RIGHT_ID));

        $response = $this->saveLanguageRestrictionsAsSeparatelyGrantedUser([]);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * English is held in category 1 only, so it must not be handed out for a group right that
     * applies to every category.
     *
     * @throws \Exception
     */
    public function testSaveLanguageRestrictionsRejectsLanguageHeldInAnotherCategoryOnly(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        $permission = new MediumPermission($this->configuration);

        $response = $this->saveLanguageRestrictionsAsSeparatelyGrantedUser(['en']);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        self::assertSame([], $permission->getLanguageRestrictions(self::TEST_GROUP_ID, self::UNHELD_RIGHT_ID));
    }

    /**
     * The German grant is not category-restricted, so German may be handed out for a group
     * right that applies to every category.
     *
     * @throws \Exception
     */
    public function testSaveLanguageRestrictionsAcceptsCombinationCoveredByOneGrant(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        $permission = new MediumPermission($this->configuration);
        self::assertSame([], $permission->getCategoryRestrictions(self::TEST_GROUP_ID, self::UNHELD_RIGHT_ID));

        $response = $this->saveLanguageRestrictionsAsSeparatelyGrantedUser(['de']);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);
        self::assertSame(['de'], $permission->getLanguageRestrictions(self::TEST_GROUP_ID, self::UNHELD_RIGHT_ID));
    }

    /**
     * A group holding a right in every category lies outside the scope of an administrator
     * restricted to categories 1 and 2: narrowing it would take the right away in categories
     * they have no say in.
     *
     * @throws \Exception
     */
    public function testSaveCategoryRestrictionsRejectsNarrowingAGroupRightWiderThanOwnScope(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        $permission = new MediumPermission($this->configuration);
        $permission->setLanguageRestrictions(self::TEST_GROUP_ID, 1, ['de']);

        $response = $this->saveHeldRightCategoryRestrictions([2], ['de'], [1, 2]);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('ad_permission_scope_exceeded'), $payload['error']);
        self::assertSame([], $permission->getCategoryRestrictions(self::TEST_GROUP_ID, 1));
    }

    /**
     * The restrictions panel submits the full list of every right, so a list that comes back
     * unchanged has to be accepted even where it exceeds the acting user's scope.
     *
     * @throws \Exception
     */
    public function testSaveCategoryRestrictionsAcceptsUnchangedListWiderThanOwnScope(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        $permission = new MediumPermission($this->configuration);
        $permission->setLanguageRestrictions(self::TEST_GROUP_ID, 1, ['de']);
        $permission->setCategoryRestrictions(self::TEST_GROUP_ID, 1, [1, 5]);

        $response = $this->saveHeldRightCategoryRestrictions([5, 1], ['de'], [1, 2]);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertEquals([1, 5], $permission->getCategoryRestrictions(self::TEST_GROUP_ID, 1));

        // The same holds for a group right that is not category-restricted at all.
        $permission->setCategoryRestrictions(self::TEST_GROUP_ID, 1, []);
        $response = $this->saveHeldRightCategoryRestrictions([], ['de'], [1, 2]);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([], $permission->getCategoryRestrictions(self::TEST_GROUP_ID, 1));
    }

    /**
     * Within their own scope the acting user may add and remove categories; category 5, which
     * they do not hold, stays as it is - and cannot be removed.
     *
     * @throws \Exception
     */
    public function testSaveCategoryRestrictionsChangesOnlyCategoriesWithinOwnScope(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        $permission = new MediumPermission($this->configuration);
        $permission->setLanguageRestrictions(self::TEST_GROUP_ID, 1, ['de']);
        $permission->setCategoryRestrictions(self::TEST_GROUP_ID, 1, [1, 5]);

        $response = $this->saveHeldRightCategoryRestrictions([2, 5], ['de'], [1, 2]);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertEquals([2, 5], $permission->getCategoryRestrictions(self::TEST_GROUP_ID, 1));

        $response = $this->saveHeldRightCategoryRestrictions([2], ['de'], [1, 2]);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('ad_permission_scope_exceeded'), $payload['error']);
        self::assertEquals([2, 5], $permission->getCategoryRestrictions(self::TEST_GROUP_ID, 1));

        // Neither may the group's right be widened: to a category outside their scope, or to all.
        foreach ([[2, 5, 6], []] as $categoryIds) {
            $response = $this->saveHeldRightCategoryRestrictions($categoryIds, ['de'], [1, 2]);

            self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
            self::assertEquals([2, 5], $permission->getCategoryRestrictions(self::TEST_GROUP_ID, 1));
        }
    }

    /**
     * A group holding a right in every language lies outside the scope of an administrator
     * restricted to German: narrowing it to German would take every other language away.
     *
     * @throws \Exception
     */
    public function testSaveLanguageRestrictionsRejectsNarrowingAGroupRightWiderThanOwnScope(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        $permission = new MediumPermission($this->configuration);

        $response = $this->saveHeldRightLanguageRestrictions(['de'], ['de']);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('ad_permission_scope_exceeded'), $payload['error']);
        self::assertSame([], $permission->getLanguageRestrictions(self::TEST_GROUP_ID, 1));

        // Submitting the list back unchanged is not a change and goes through.
        $response = $this->saveHeldRightLanguageRestrictions([], ['de']);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([], $permission->getLanguageRestrictions(self::TEST_GROUP_ID, 1));
    }

    /**
     * Within their own scope the acting user may add and remove languages; French, which they
     * do not hold, stays as it is - and cannot be removed.
     *
     * @throws \Exception
     */
    public function testSaveLanguageRestrictionsChangesOnlyLanguagesWithinOwnScope(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        $permission = new MediumPermission($this->configuration);
        $permission->setLanguageRestrictions(self::TEST_GROUP_ID, 1, ['de', 'fr']);

        $response = $this->saveHeldRightLanguageRestrictions(['en', 'fr'], ['de', 'en']);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $languages = $permission->getLanguageRestrictions(self::TEST_GROUP_ID, 1);
        sort($languages);
        self::assertSame(['en', 'fr'], $languages);

        // Clearing the list is refused too, with a message that names what stays stored
        $refusals = [
            [['en'], Translation::get('ad_permission_scope_exceeded')],
            [['en', 'fr', 'es'], Translation::get('ad_permission_scope_exceeded')],
            [
                [],
                sprintf(
                    Translation::get('ad_language_restrictions_kept'),
                    $this->translatedRightName($permission, 1),
                    'English, Français',
                ),
            ],
        ];

        foreach ($refusals as [$submitted, $expectedError]) {
            $response = $this->saveHeldRightLanguageRestrictions($submitted, ['de', 'en']);
            $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

            self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
            $languages = $permission->getLanguageRestrictions(self::TEST_GROUP_ID, 1);
            sort($languages);
            self::assertSame(['en', 'fr'], $languages);

            // The stored languages come back in no particular order
            $payloadError = str_replace('Français, English', 'English, Français', (string) $payload['error']);
            self::assertSame($expectedError, $payloadError);
        }
    }

    /**
     * Saves category restrictions for right 1, which the fixture group holds, as a non-SuperAdmin
     * holding every right for the given languages and categories.
     *
     * @param array<int>      $categoryIds
     * @param array<string>   $ownLanguages
     * @param array<int>|null $ownCategories
     * @throws \Exception
     */
    private function saveHeldRightCategoryRestrictions(
        array $categoryIds,
        array $ownLanguages,
        ?array $ownCategories,
    ): Response {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-category-restrictions');
        $this->setCsrfCookie('save-category-restrictions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createRestrictedContainer($session, $ownLanguages, $ownCategories));

        try {
            return $controller->saveCategoryRestrictions(
                new Request(content: json_encode([
                    'groupId' => self::TEST_GROUP_ID,
                    'rightId' => 1,
                    'categoryIds' => $categoryIds,
                    'csrfToken' => $csrfToken,
                ], JSON_THROW_ON_ERROR)),
            );
        } finally {
            $this->removeCsrfCookie('save-category-restrictions');
        }
    }

    /**
     * Saves language restrictions for right 1, which the fixture group holds, as a non-SuperAdmin
     * holding every right for the given languages in every category.
     *
     * @param array<string> $languages
     * @param array<string> $ownLanguages
     * @throws \Exception
     */
    private function saveHeldRightLanguageRestrictions(array $languages, array $ownLanguages): Response
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-language-restrictions');
        $this->setCsrfCookie('save-language-restrictions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createRestrictedContainer($session, $ownLanguages));

        try {
            return $controller->saveLanguageRestrictions(
                new Request(content: json_encode([
                    'groupId' => self::TEST_GROUP_ID,
                    'rightId' => 1,
                    'languages' => $languages,
                    'csrfToken' => $csrfToken,
                ], JSON_THROW_ON_ERROR)),
            );
        } finally {
            $this->removeCsrfCookie('save-language-restrictions');
        }
    }

    /**
     * @param array<int> $categoryIds
     * @throws \Exception
     */
    private function saveCategoryRestrictionsAsSeparatelyGrantedUser(array $categoryIds): Response
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-category-restrictions');
        $this->setCsrfCookie('save-category-restrictions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSeparatelyGrantedContainer($session));

        try {
            return $controller->saveCategoryRestrictions(
                new Request(content: json_encode([
                    'groupId' => self::TEST_GROUP_ID,
                    'rightId' => self::UNHELD_RIGHT_ID,
                    'categoryIds' => $categoryIds,
                    'csrfToken' => $csrfToken,
                ], JSON_THROW_ON_ERROR)),
            );
        } finally {
            $this->removeCsrfCookie('save-category-restrictions');
        }
    }

    /**
     * @param array<string> $languages
     * @throws \Exception
     */
    private function saveLanguageRestrictionsAsSeparatelyGrantedUser(array $languages): Response
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-language-restrictions');
        $this->setCsrfCookie('save-language-restrictions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSeparatelyGrantedContainer($session));

        try {
            return $controller->saveLanguageRestrictions(
                new Request(content: json_encode([
                    'groupId' => self::TEST_GROUP_ID,
                    'rightId' => self::UNHELD_RIGHT_ID,
                    'languages' => $languages,
                    'csrfToken' => $csrfToken,
                ], JSON_THROW_ON_ERROR)),
            );
        } finally {
            $this->removeCsrfCookie('save-language-restrictions');
        }
    }

    /**
     * Builds a container whose acting user holds the group-permission gate but is a
     * non-SuperAdmin restricted to $allowedLanguages (and, if given, $allowedCategories)
     * for every right, through one single grant.
     *
     * @param array<string>  $allowedLanguages
     * @param array<int>|null $allowedCategories null means unrestricted
     */
    private function createRestrictedContainer(
        Session $session,
        array $allowedLanguages,
        ?array $allowedCategories = null,
    ): ContainerInterface {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission
            ->method('getScopeForRight')
            ->willReturn(RightScope::ofGrants(new RightGrant($allowedCategories, $allowedLanguages)));

        return $this->createNonSuperAdminContainer($session, $permission);
    }

    /**
     * Builds a container whose acting user holds the group-permission gate but is a
     * non-SuperAdmin holding every right through two separate grants: one limited to German,
     * one limited to category 1.
     */
    private function createSeparatelyGrantedContainer(Session $session): ContainerInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission
            ->method('getScopeForRight')
            ->willReturn(RightScope::ofGrants(new RightGrant(languages: ['de']), new RightGrant([1])));

        return $this->createNonSuperAdminContainer($session, $permission);
    }

    private function createNonSuperAdminContainer(Session $session, PermissionInterface $permission): ContainerInterface
    {
        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('isSuperAdmin')->willReturn(false);

        $adminLog = $this->createStub(AdminLog::class);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session, $adminLog) {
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

    /**
     * Acting user 1 as a non-SuperAdmin backed by the real MediumPermission, so the
     * language and category scopes the controller consults come from the database.
     */
    private function createScopedContainer(Session $session, MediumPermission $permission): ContainerInterface
    {
        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(1);
        $currentUser->method('isSuperAdmin')->willReturn(false);

        $adminLog = $this->createStub(AdminLog::class);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session, $adminLog) {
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

    /**
     * Turns user 1 into a non-SuperAdmin group administrator without any content right,
     * and creates the empty group the tests grant rights to.
     */
    private function seedScopedGroupAdministrator(): void
    {
        $this->seedCurrentUserSession();
        $this->dbHandle->query("UPDATE faquser SET is_superadmin = 0, account_status = 'active' WHERE user_id = 1");
        $this->dbHandle->query('DELETE FROM faquser_right WHERE user_id = 1');
        $this->dbHandle->query('DELETE FROM faquser_group WHERE user_id = 1');
        foreach ([
            PermissionType::USER_ADD,
            PermissionType::USER_EDIT,
            PermissionType::USER_DELETE,
            PermissionType::GROUP_EDIT,
        ] as $permissionType) {
            $this->dbHandle->query(sprintf(
                'INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)',
                $this->rightId($permissionType),
            ));
        }

        $this->dbHandle->query(sprintf(
            "INSERT INTO faqgroup (group_id, name, description, auto_join) VALUES (%d, 'Editors', '', 0)",
            self::TEST_GROUP_ID,
        ));
    }

    private function seedMemberOfTestGroup(int $userId, string $status, int $isSuperAdmin): void
    {
        self::assertNotFalse($this->dbHandle->query(sprintf(
            "INSERT INTO faquser
                (user_id, login, session_id, session_timestamp, ip, account_status, last_login, auth_source, member_since, remember_me, success, is_superadmin, login_attempts, refresh_token, access_token, code_verifier, jwt, webauthnkeys)
             VALUES
                (%d, 'member%d', NULL, NULL, NULL, '%s', NULL, 'local', NULL, NULL, 1, %d, 0, NULL, NULL, NULL, NULL, NULL)",
            $userId,
            $userId,
            $status,
            $isSuperAdmin,
        )));
        self::assertNotFalse($this->dbHandle->query(sprintf(
            "INSERT INTO faquserdata (user_id, last_modified, display_name, email, is_visible, twofactor_enabled, secret)
             VALUES (%d, '20260302120000', 'member%d', '', 1, 0, '')",
            $userId,
            $userId,
        )));
        self::assertNotFalse($this->dbHandle->query(sprintf(
            'INSERT INTO faquser_group (user_id, group_id) VALUES (%d, %d)',
            $userId,
            self::TEST_GROUP_ID,
        )));
    }

    /**
     * @return array<int>
     */
    private function memberIdsOfTestGroup(): array
    {
        $memberIds = [];
        $result = $this->dbHandle->query(sprintf(
            'SELECT user_id FROM faquser_group WHERE group_id = %d ORDER BY user_id',
            self::TEST_GROUP_ID,
        ));
        while ($row = $this->dbHandle->fetchArray($result)) {
            $memberIds[] = (int) $row['user_id'];
        }

        return $memberIds;
    }

    /**
     * @param array<int> $memberIds
     *
     * @throws \Exception
     */
    private function updateMembersAsScopedAdministrator(array $memberIds): Response
    {
        $session = new Session(new MockArraySessionStorage());
        $controller = new GroupController();
        $controller->setContainer($this->createScopedContainer($session, new MediumPermission($this->configuration)));

        $csrfToken = Token::getInstance($session)->getTokenString('update-group-members');
        $this->setCsrfCookie('update-group-members', $csrfToken);
        $response = $controller->updateMembers(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'memberIds' => $memberIds,
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $this->removeCsrfCookie('update-group-members');

        return $response;
    }

    /**
     * @throws \Exception
     */
    public function testUpdateMembersCannotRemoveASuperAdminOrAddAProtectedAccount(): void
    {
        $this->seedScopedGroupAdministrator();
        $this->seedMemberOfTestGroup(77, 'active', 1);
        $this->dbHandle->query(
            "INSERT INTO faquser
                (user_id, login, session_id, session_timestamp, ip, account_status, last_login, auth_source, member_since, remember_me, success, is_superadmin, login_attempts, refresh_token, access_token, code_verifier, jwt, webauthnkeys)
             VALUES
                (78, 'protected78', NULL, NULL, NULL, 'protected', NULL, 'local', NULL, NULL, 1, 0, 0, NULL, NULL, NULL, NULL, NULL)",
        );

        $response = $this->updateMembersAsScopedAdministrator([]);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        self::assertSame([77], $this->memberIdsOfTestGroup());

        $response = $this->updateMembersAsScopedAdministrator([77, 78]);
        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame([77], $this->memberIdsOfTestGroup());
    }

    /**
     * @throws \Exception
     */
    public function testUpdateMembersCanRemoveAnOrdinaryAccountAsANonSuperAdmin(): void
    {
        $this->seedScopedGroupAdministrator();
        $this->seedMemberOfTestGroup(77, 'active', 0);

        $response = $this->updateMembersAsScopedAdministrator([]);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([], $this->memberIdsOfTestGroup());
    }

    private function rightId(PermissionType $permissionType): int
    {
        $result = $this->dbHandle->query(sprintf(
            "SELECT right_id FROM faqright WHERE name = '%s'",
            $permissionType->value,
        ));
        $row = $this->dbHandle->fetchArray($result);
        self::assertIsArray($row);

        return (int) $row['right_id'];
    }

    /**
     * @throws \Exception
     */
    public function testListLanguagesRequiresGroupPermission(): void
    {
        $controller = new GroupController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'listLanguages', $this->createGuestContainer(), new Request());
        $controller->listLanguages();
    }

    /**
     * @throws \Exception
     */
    public function testListLanguagesReturnsAvailableLanguages(): void
    {
        $this->seedCurrentUserSession();

        $controller = new GroupController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->listLanguages();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertNotEmpty($payload);
        self::assertContains(['code' => 'en', 'label' => 'English'], $payload);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateGroupRequiresGroupEditPermission(): void
    {
        $controller = new GroupController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'updateGroup', $this->createGuestContainer(), new Request(content: '{}'));
    }

    /**
     * @throws \Exception
     */
    public function testUpdateGroupRejectsInvalidCsrfToken(): void
    {
        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer());

        $response = $controller->updateGroup(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'name' => 'Editors',
                'csrfToken' => 'invalid-token',
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Invalid CSRF token.', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateGroupRejectsEmptyName(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group');
        $this->setCsrfCookie('update-group', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        $response = $controller->updateGroup(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'name' => '   ',
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
        $this->removeCsrfCookie('update-group');
    }

    /**
     * @throws \Exception
     */
    public function testUpdateGroupUpdatesGroupData(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group');
        $this->setCsrfCookie('update-group', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        $response = $controller->updateGroup(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'name' => 'Editors renamed',
                'description' => 'Updated description',
                'autoJoin' => true,
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);

        $dataResponse = $controller->groupData(new Request([], [], ['groupId' => self::TEST_GROUP_ID]));
        $dataPayload = json_decode((string) $dataResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Editors renamed', $dataPayload['name']);
        self::assertSame('Updated description', $dataPayload['description']);
        self::assertSame(1, (int) $dataPayload['auto_join']);
        $this->removeCsrfCookie('update-group');
    }

    /**
     * @throws \Exception
     */
    public function testUpdateMembersRequiresGroupEditPermission(): void
    {
        $controller = new GroupController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'updateMembers', $this->createGuestContainer(), new Request(content: '{}'));
    }

    /**
     * @throws \Exception
     */
    public function testUpdateMembersRejectsInvalidCsrfToken(): void
    {
        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer());

        $response = $controller->updateMembers(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'memberIds' => [1],
                'csrfToken' => 'invalid-token',
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Invalid CSRF token.', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateMembersFailsClosedForNonSuperAdminWithoutMediumPermission(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-members');
        $this->setCsrfCookie('update-group-members', $csrfToken);

        // createAuthenticatedContainer(): isSuperAdmin() is an unconfigured stub → false,
        // and perm is a PermissionInterface stub, NOT MediumPermission → must fail closed.
        $controller = new GroupController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->updateMembers(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'memberIds' => [1],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Cannot manage group membership without group permission support.', $payload['error']);
        $this->removeCsrfCookie('update-group-members');
    }

    /**
     * @throws \Exception
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testUpdateMembersRejectsNonSuperAdminLackingGroupRight(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-members');
        $this->setCsrfCookie('update-group-members', $csrfToken);

        // The target group holds right id 42, which the acting user does NOT hold. Managing its
        // membership would let the acting user inherit that right via group membership, so it must
        // be refused. hasPermission() returns true for the string-keyed permission gate but false
        // for the integer right id 42 the target group holds.
        $perm = $this->getMockBuilder(MediumPermission::class)->disableOriginalConstructor()->getMock();
        $perm->method('getGroupRights')->willReturn([42]);
        $perm->method('hasPermission')->willReturnCallback(
            static fn(int $userId, mixed $right): bool => is_string($right),
        );

        $actingUser = $this->createStub(CurrentUser::class);
        $actingUser->perm = $perm;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn(5);
        $actingUser->method('isSuperAdmin')->willReturn(false);

        $adminLog = $this->createStub(AdminLog::class);
        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($actingUser, $session, $adminLog) {
                return match ($id) {
                    'phpmyfaq.configuration' => $this->configuration,
                    'phpmyfaq.user.current_user' => $actingUser,
                    'session' => $session,
                    'phpmyfaq.admin.admin-log' => $adminLog,
                    default => null,
                };
            });

        $controller = new GroupController();
        $controller->setContainer($container);

        $response = $controller->updateMembers(
            new Request(content: json_encode([
                'groupId' => 1,
                'memberIds' => [5],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Cannot manage a group whose rights you do not hold.', $payload['error']);
        $this->removeCsrfCookie('update-group-members');
    }

    /**
     * @throws \Exception
     */
    public function testUpdateMembersReplacesMembersForSuperAdmin(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-members');
        $this->setCsrfCookie('update-group-members', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        // Fixtures seed members 1 and 2; replace with just member 2.
        $response = $controller->updateMembers(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'memberIds' => [2],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);

        $membersResponse = $controller->listMembers(new Request([], [], ['groupId' => self::TEST_GROUP_ID]));
        $membersPayload = json_decode((string) $membersResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $memberIds = array_column($membersPayload, 'user_id');
        self::assertContains(2, $memberIds);
        self::assertNotContains(1, $memberIds);
        $this->removeCsrfCookie('update-group-members');
    }

    /**
     * @throws \Exception
     */
    public function testUpdatePermissionsRequiresGroupEditPermission(): void
    {
        $controller = new GroupController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'updatePermissions', $this->createGuestContainer(), new Request(content: '{}'));
    }

    /**
     * @throws \Exception
     */
    public function testUpdatePermissionsRejectsInvalidCsrfToken(): void
    {
        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer());

        $response = $controller->updatePermissions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightIds' => [1],
                'csrfToken' => 'invalid-token',
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Invalid CSRF token.', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdatePermissionsRejectsRightNotHeldByNonSuperAdmin(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-permissions');
        $this->setCsrfCookie('update-group-permissions', $csrfToken);

        // createAuthenticatedContainer(): non-SuperAdmin whose perm stub only holds
        // USER_ADD/USER_EDIT/USER_DELETE/GROUP_EDIT — right 999 is not among them.
        $controller = new GroupController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->updatePermissions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightIds' => [999],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Cannot grant a right you do not hold.', $payload['error']);
        $this->removeCsrfCookie('update-group-permissions');
    }

    /**
     * updatePermissions() replaces the group's rights, so an empty list revokes all of them.
     * The "only rights you hold" check loops over the submitted rights and therefore never runs
     * for an empty list: a GROUP_EDIT holder must still be refused when the group holds a right
     * they do not hold, exactly as deleteGroup() refuses it.
     *
     * @throws \Exception
     */
    public function testUpdatePermissionsRejectsEmptyRightsListForGroupRightNotHeld(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-permissions');
        $this->setCsrfCookie('update-group-permissions', $csrfToken);

        // The target group holds right id 42, which the acting user does NOT hold.
        // hasPermission() returns true for the string-keyed permission gate but false for 42.
        $perm = $this->getMockBuilder(MediumPermission::class)->disableOriginalConstructor()->getMock();
        $perm->method('getGroupRights')->willReturn([42]);
        $perm->method('hasPermission')->willReturnCallback(
            static fn(int $userId, mixed $right): bool => is_string($right),
        );
        $perm->expects(self::never())->method('refuseAllGroupRights');

        $actingUser = $this->createStub(CurrentUser::class);
        $actingUser->perm = $perm;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn(5);
        $actingUser->method('isSuperAdmin')->willReturn(false);

        $controller = new GroupController();
        $controller->setContainer($this->createContainerForUser($actingUser, $session));

        $response = $controller->updatePermissions(
            new Request(content: json_encode([
                'groupId' => 1,
                'rightIds' => [],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Cannot change the permissions of a group whose rights you do not hold.', $payload['error']);
        $this->removeCsrfCookie('update-group-permissions');
    }

    /**
     * Rights written for a group id that does not exist yet would be inherited by the group
     * created with that id later.
     *
     * @throws \Exception
     */
    public function testUpdatePermissionsRejectsAGroupThatDoesNotExist(): void
    {
        $this->seedCurrentUserSession();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-permissions');
        $this->setCsrfCookie('update-group-permissions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        $response = $controller->updatePermissions(
            new Request(content: json_encode([
                'groupId' => 987654,
                'rightIds' => [3, 4],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->removeCsrfCookie('update-group-permissions');

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_group_error_unknown'), $payload['error']);
        $row = $this->dbHandle->fetchObject($this->dbHandle->query(
            'SELECT COUNT(*) AS count FROM faqgroup_right WHERE group_id = 987654',
        ));
        self::assertSame(0, (int) $row->count);
    }

    /**
     * @throws \Exception
     */
    public function testUpdatePermissionsReplacesRightsForSuperAdmin(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-permissions');
        $this->setCsrfCookie('update-group-permissions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        // Fixtures seed rights [1, 2]; replace with [3, 4].
        $response = $controller->updatePermissions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightIds' => [3, 4],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);

        $rightsResponse = $controller->listPermissions(new Request([], [], ['groupId' => self::TEST_GROUP_ID]));
        $rightsPayload = json_decode((string) $rightsResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([3, 4], $rightsPayload);
        $this->removeCsrfCookie('update-group-permissions');
    }

    /**
     * A non-SuperAdmin holding a right for one language only must not be able to grant that
     * right to a group unrestricted and then inherit it for every language by joining the group.
     *
     * @throws \Exception
     */
    public function testUpdatePermissionsNarrowsGrantToLanguageScopeOfNonSuperAdmin(): void
    {
        $this->seedScopedGroupAdministrator();
        $faqEdit = $this->rightId(PermissionType::FAQ_EDIT);
        $this->dbHandle->query(sprintf('INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)', $faqEdit));
        $this->dbHandle->query(sprintf(
            "INSERT INTO faquser_right_language (user_id, right_id, language) VALUES (1, %d, 'en')",
            $faqEdit,
        ));

        $permission = new MediumPermission($this->configuration);
        self::assertFalse($permission->getScopeForRight(1, $faqEdit)->allowsLanguageInAnyCategory('de'));

        $session = new Session(new MockArraySessionStorage());
        $controller = new GroupController();
        $controller->setContainer($this->createScopedContainer($session, $permission));

        $csrfToken = Token::getInstance($session)->getTokenString('update-group-permissions');
        $this->setCsrfCookie('update-group-permissions', $csrfToken);
        $response = $controller->updatePermissions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightIds' => [$faqEdit],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([$faqEdit], $permission->getGroupRights(self::TEST_GROUP_ID));
        self::assertSame(['en'], $permission->getLanguageRestrictions(self::TEST_GROUP_ID, $faqEdit));
        $this->removeCsrfCookie('update-group-permissions');

        // The group now holds the right in the acting user's own scope, so joining it is allowed
        // and widens nothing.
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-members');
        $this->setCsrfCookie('update-group-members', $csrfToken);
        $response = $controller->updateMembers(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'memberIds' => [1],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('update-group-members');

        self::assertTrue($permission->getScopeForRight(1, $faqEdit)->allowsLanguageInAnyCategory('en'));
        self::assertFalse($permission->getScopeForRight(1, $faqEdit)->allowsLanguageInAnyCategory('de'));
        self::assertSame(['en'], $permission->getScopeForRight(1, $faqEdit)->languagesInAnyCategory());
    }

    /**
     * Saving permissions resets the group's language scope, so a restriction set earlier is
     * replaced by the acting user's own scope, never by "unrestricted".
     *
     * @throws \Exception
     */
    public function testUpdatePermissionsReplacesGroupRestrictionsWithNonSuperAdminScope(): void
    {
        $this->seedScopedGroupAdministrator();
        $faqEdit = $this->rightId(PermissionType::FAQ_EDIT);
        $this->dbHandle->query(sprintf('INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)', $faqEdit));
        $this->dbHandle->query(sprintf(
            "INSERT INTO faquser_right_language (user_id, right_id, language) VALUES (1, %d, 'en'), (1, %d, 'de')",
            $faqEdit,
            $faqEdit,
        ));
        $this->dbHandle->query(sprintf(
            "INSERT INTO faqgroup_right_language (group_id, right_id, language) VALUES (%d, %d, 'fr')",
            self::TEST_GROUP_ID,
            $faqEdit,
        ));

        $permission = new MediumPermission($this->configuration);
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-permissions');
        $this->setCsrfCookie('update-group-permissions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createScopedContainer($session, $permission));

        $response = $controller->updatePermissions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightIds' => [$faqEdit],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $restrictions = $permission->getLanguageRestrictions(self::TEST_GROUP_ID, $faqEdit);
        sort($restrictions);
        self::assertSame(['de', 'en'], $restrictions);
        $this->removeCsrfCookie('update-group-permissions');
    }

    /**
     * Saving the rights revokes and re-grants them, which drops the language restriction rows.
     * A right that stays granted used to come back unrestricted for a SuperAdmin, silently
     * widening a group limited to German to every language.
     *
     * @throws \Exception
     */
    public function testUpdatePermissionsKeepsLanguageRestrictionOfARightThatStaysGrantedForSuperAdmin(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $permission = new MediumPermission($this->configuration);
        self::assertTrue($permission->setLanguageRestrictions(self::TEST_GROUP_ID, 1, ['de']));
        self::assertTrue($permission->setLanguageRestrictions(self::TEST_GROUP_ID, 2, ['fr']));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-permissions');
        $this->setCsrfCookie('update-group-permissions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        // Fixtures seed rights [1, 2]: right 1 stays, right 2 goes, right 3 is new.
        $response = $controller->updatePermissions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightIds' => [1, 3],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([1, 3], $permission->getGroupRights(self::TEST_GROUP_ID));
        self::assertSame(['de'], $permission->getLanguageRestrictions(self::TEST_GROUP_ID, 1));
        self::assertSame([], $permission->getLanguageRestrictions(self::TEST_GROUP_ID, 3));
        // The restriction of a revoked right must not survive and re-apply on a later grant.
        self::assertSame([], $permission->getLanguageRestrictions(self::TEST_GROUP_ID, 2));
        $this->removeCsrfCookie('update-group-permissions');
    }

    /**
     * A group restriction narrower than the acting user's own scope is kept as it is instead
     * of being widened to everything the acting user holds.
     *
     * @throws \Exception
     */
    public function testUpdatePermissionsKeepsNarrowerGroupRestrictionWithinNonSuperAdminScope(): void
    {
        $this->seedScopedGroupAdministrator();
        $faqEdit = $this->rightId(PermissionType::FAQ_EDIT);
        $this->dbHandle->query(sprintf('INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)', $faqEdit));
        $this->dbHandle->query(sprintf(
            "INSERT INTO faquser_right_language (user_id, right_id, language) VALUES (1, %d, 'en'), (1, %d, 'de')",
            $faqEdit,
            $faqEdit,
        ));

        $permission = new MediumPermission($this->configuration);
        self::assertTrue($permission->setLanguageRestrictions(self::TEST_GROUP_ID, $faqEdit, ['de']));
        self::assertTrue($permission->grantGroupRight(self::TEST_GROUP_ID, $faqEdit));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-permissions');
        $this->setCsrfCookie('update-group-permissions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createScopedContainer($session, $permission));

        $response = $controller->updatePermissions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightIds' => [$faqEdit],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['de'], $permission->getLanguageRestrictions(self::TEST_GROUP_ID, $faqEdit));
        $this->removeCsrfCookie('update-group-permissions');
    }

    /**
     * A group grant carries one set of languages and one set of categories. An acting user who
     * holds the right directly for German and via a group for category 7 holds neither
     * "category 7 in every language" nor "every category", so nothing can be handed out.
     *
     * @throws \Exception
     */
    public function testUpdatePermissionsRejectsRightHeldThroughSeparatelyScopedGrants(): void
    {
        $this->seedScopedGroupAdministrator();
        $faqEdit = $this->rightId(PermissionType::FAQ_EDIT);
        $this->dbHandle->query(sprintf('INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)', $faqEdit));
        $this->dbHandle->query(sprintf(
            "INSERT INTO faquser_right_language (user_id, right_id, language) VALUES (1, %d, 'de')",
            $faqEdit,
        ));
        $this->dbHandle->query(
            "INSERT INTO faqgroup (group_id, name, description, auto_join) VALUES (4243, 'News', '', 0)",
        );
        $this->dbHandle->query('INSERT INTO faquser_group (user_id, group_id) VALUES (1, 4243)');
        $this->dbHandle->query(sprintf('INSERT INTO faqgroup_right (group_id, right_id) VALUES (4243, %d)', $faqEdit));
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqgroup_right_category (group_id, right_id, category_id) VALUES (4243, %d, 7)',
            $faqEdit,
        ));

        $permission = new MediumPermission($this->configuration);
        self::assertEquals(
            RightScope::ofGrants(new RightGrant(languages: ['de']), new RightGrant([7])),
            $permission->getScopeForRight(1, $faqEdit),
        );

        $session = new Session(new MockArraySessionStorage());
        $controller = new GroupController();
        $controller->setContainer($this->createScopedContainer($session, $permission));

        $csrfToken = Token::getInstance($session)->getTokenString('update-group-permissions');
        $this->setCsrfCookie('update-group-permissions', $csrfToken);
        $response = $controller->updatePermissions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightIds' => [$faqEdit],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->removeCsrfCookie('update-group-permissions');

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertStringContainsString('separate grants', $payload['error']);
        self::assertSame([], $permission->getGroupRights(self::TEST_GROUP_ID));
    }

    /**
     * Category scope can only come from a group grant, so the acting user holds the right via
     * another group restricted to one category and must not widen it via a fresh group.
     *
     * @throws \Exception
     */
    public function testUpdatePermissionsNarrowsGrantToCategoryScopeOfNonSuperAdmin(): void
    {
        $this->seedScopedGroupAdministrator();
        $faqEdit = $this->rightId(PermissionType::FAQ_EDIT);
        $this->dbHandle->query(
            "INSERT INTO faqgroup (group_id, name, description, auto_join) VALUES (4243, 'News', '', 0)",
        );
        $this->dbHandle->query('INSERT INTO faquser_group (user_id, group_id) VALUES (1, 4243)');
        $this->dbHandle->query(sprintf('INSERT INTO faqgroup_right (group_id, right_id) VALUES (4243, %d)', $faqEdit));
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqgroup_right_category (group_id, right_id, category_id) VALUES (4243, %d, 7)',
            $faqEdit,
        ));

        $permission = new MediumPermission($this->configuration);
        self::assertFalse($permission->getScopeForRight(1, $faqEdit)->allowsCategoryInAnyLanguage(8));

        $session = new Session(new MockArraySessionStorage());
        $controller = new GroupController();
        $controller->setContainer($this->createScopedContainer($session, $permission));

        $csrfToken = Token::getInstance($session)->getTokenString('update-group-permissions');
        $this->setCsrfCookie('update-group-permissions', $csrfToken);
        $response = $controller->updatePermissions(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'rightIds' => [$faqEdit],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([7], $permission->getCategoryRestrictions(self::TEST_GROUP_ID, $faqEdit));
        $this->removeCsrfCookie('update-group-permissions');

        $csrfToken = Token::getInstance($session)->getTokenString('update-group-members');
        $this->setCsrfCookie('update-group-members', $csrfToken);
        $response = $controller->updateMembers(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'memberIds' => [1],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('update-group-members');

        self::assertTrue($permission->getScopeForRight(1, $faqEdit)->allowsCategoryInAnyLanguage(7));
        self::assertFalse($permission->getScopeForRight(1, $faqEdit)->allowsCategoryInAnyLanguage(8));
    }

    /**
     * A right the group keeps is not granted again. Held in every language, it lies outside the
     * scope of an administrator holding it for English only, and saving the group's rights must
     * leave it exactly as it is instead of narrowing it to English.
     *
     * @throws \Exception
     */
    public function testUpdatePermissionsKeepsGroupRightWiderThanNonSuperAdminScope(): void
    {
        $this->seedScopedGroupAdministrator();
        $faqEdit = $this->rightId(PermissionType::FAQ_EDIT);
        $groupEdit = $this->rightId(PermissionType::GROUP_EDIT);
        $this->dbHandle->query(sprintf('INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)', $faqEdit));
        $this->dbHandle->query(sprintf(
            "INSERT INTO faquser_right_language (user_id, right_id, language) VALUES (1, %d, 'en')",
            $faqEdit,
        ));

        $permission = new MediumPermission($this->configuration);
        self::assertTrue($permission->grantGroupRight(self::TEST_GROUP_ID, $faqEdit));

        // The form submits the full set: the right the group holds, plus a new one.
        $response = $this->updatePermissionsAsScopedAdministrator($permission, [$faqEdit, $groupEdit]);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertEqualsCanonicalizing([$faqEdit, $groupEdit], $permission->getGroupRights(self::TEST_GROUP_ID));
        self::assertSame([], $permission->getLanguageRestrictions(self::TEST_GROUP_ID, $faqEdit));
        self::assertSame([], $permission->getCategoryRestrictions(self::TEST_GROUP_ID, $faqEdit));
    }

    /**
     * Nobody revokes what they could not grant: taking a right away from a group that holds it
     * in a wider scope than the acting user is refused, and nothing is written.
     *
     * @throws \Exception
     */
    public function testUpdatePermissionsRejectsRevokingGroupRightWiderThanNonSuperAdminScope(): void
    {
        $this->seedScopedGroupAdministrator();
        $faqEdit = $this->rightId(PermissionType::FAQ_EDIT);
        $groupEdit = $this->rightId(PermissionType::GROUP_EDIT);
        $this->dbHandle->query(sprintf('INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)', $faqEdit));
        $this->dbHandle->query(sprintf(
            "INSERT INTO faquser_right_language (user_id, right_id, language) VALUES (1, %d, 'en')",
            $faqEdit,
        ));

        $permission = new MediumPermission($this->configuration);
        self::assertTrue($permission->setLanguageRestrictions(self::TEST_GROUP_ID, $faqEdit, ['en', 'de']));
        self::assertTrue($permission->grantGroupRight(self::TEST_GROUP_ID, $faqEdit));

        foreach ([[], [$groupEdit]] as $rightIds) {
            $response = $this->updatePermissionsAsScopedAdministrator($permission, $rightIds);
            $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

            self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
            self::assertSame(Translation::get('ad_permission_scope_exceeded'), $payload['error']);
            self::assertSame([$faqEdit], $permission->getGroupRights(self::TEST_GROUP_ID));
            self::assertEqualsCanonicalizing(
                ['de', 'en'],
                $permission->getLanguageRestrictions(self::TEST_GROUP_ID, $faqEdit),
            );
        }

        // A group right within the acting user's scope can be taken away.
        self::assertTrue($permission->setLanguageRestrictions(self::TEST_GROUP_ID, $faqEdit, ['en']));
        $response = $this->updatePermissionsAsScopedAdministrator($permission, []);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([], $permission->getGroupRights(self::TEST_GROUP_ID));
    }

    /**
     * Saving a group's rights must not rewrite the category restriction of a right the group
     * keeps: neither widen it to everything the acting user holds, nor cut away what lies
     * outside their scope.
     *
     * @param array<int> $groupCategoryIds
     * @throws \Exception
     */
    #[DataProvider('keptCategoryRestrictions')]
    public function testUpdatePermissionsKeepsCategoryRestrictionOfARightThatStaysGranted(array $groupCategoryIds): void
    {
        $this->seedScopedGroupAdministrator();
        $faqEdit = $this->rightId(PermissionType::FAQ_EDIT);
        $groupEdit = $this->rightId(PermissionType::GROUP_EDIT);
        $this->dbHandle->query(
            "INSERT INTO faqgroup (group_id, name, description, auto_join) VALUES (4243, 'News', '', 0)",
        );
        $this->dbHandle->query('INSERT INTO faquser_group (user_id, group_id) VALUES (1, 4243)');
        $this->dbHandle->query(sprintf('INSERT INTO faqgroup_right (group_id, right_id) VALUES (4243, %d)', $faqEdit));
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqgroup_right_category (group_id, right_id, category_id) VALUES (4243, %1$d, 7), (4243, %1$d, 8)',
            $faqEdit,
        ));

        $permission = new MediumPermission($this->configuration);
        self::assertTrue($permission->setCategoryRestrictions(self::TEST_GROUP_ID, $faqEdit, $groupCategoryIds));
        self::assertTrue($permission->grantGroupRight(self::TEST_GROUP_ID, $faqEdit));

        $response = $this->updatePermissionsAsScopedAdministrator($permission, [$faqEdit, $groupEdit]);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertEqualsCanonicalizing([$faqEdit, $groupEdit], $permission->getGroupRights(self::TEST_GROUP_ID));
        self::assertEquals($groupCategoryIds, $permission->getCategoryRestrictions(self::TEST_GROUP_ID, $faqEdit));
    }

    /**
     * @return array<string, array{array<int>}>
     */
    public static function keptCategoryRestrictions(): array
    {
        // The acting user holds the right for categories 7 and 8.
        return [
            'narrower than the acting user\'s scope' => [[7]],
            'reaching outside the acting user\'s scope' => [[7, 9]],
            'every category' => [[]],
        ];
    }

    /**
     * @param array<int> $rightIds
     * @throws \Exception
     */
    private function updatePermissionsAsScopedAdministrator(MediumPermission $permission, array $rightIds): Response
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-permissions');
        $this->setCsrfCookie('update-group-permissions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createScopedContainer($session, $permission));

        try {
            return $controller->updatePermissions(
                new Request(content: json_encode([
                    'groupId' => self::TEST_GROUP_ID,
                    'rightIds' => $rightIds,
                    'csrfToken' => $csrfToken,
                ], JSON_THROW_ON_ERROR)),
            );
        } finally {
            $this->removeCsrfCookie('update-group-permissions');
        }
    }

    /**
     * A group holding a right unrestricted lies outside the scope of an acting user who holds
     * that right for one language only, so they may not manage its membership.
     *
     * @throws \Exception
     */
    public function testUpdateMembersRejectsGroupRightWiderThanNonSuperAdminScope(): void
    {
        $this->seedScopedGroupAdministrator();
        $faqEdit = $this->rightId(PermissionType::FAQ_EDIT);
        $this->dbHandle->query(sprintf('INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)', $faqEdit));
        $this->dbHandle->query(sprintf(
            "INSERT INTO faquser_right_language (user_id, right_id, language) VALUES (1, %d, 'en')",
            $faqEdit,
        ));
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqgroup_right (group_id, right_id) VALUES (%d, %d)',
            self::TEST_GROUP_ID,
            $faqEdit,
        ));

        $permission = new MediumPermission($this->configuration);
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-members');
        $this->setCsrfCookie('update-group-members', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createScopedContainer($session, $permission));

        $response = $controller->updateMembers(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'memberIds' => [1],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Cannot manage a group whose rights you do not hold.', $payload['error']);
        self::assertFalse($permission->getScopeForRight(1, $faqEdit)->allowsLanguageInAnyCategory('de'));
        $this->removeCsrfCookie('update-group-members');
    }

    /**
     * @throws \Exception
     */
    public function testUpdateGroupRejectsAutoJoinOnGroupRightWiderThanNonSuperAdminScope(): void
    {
        $this->seedScopedGroupAdministrator();
        $faqEdit = $this->rightId(PermissionType::FAQ_EDIT);
        $this->dbHandle->query(sprintf('INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)', $faqEdit));
        $this->dbHandle->query(sprintf(
            "INSERT INTO faquser_right_language (user_id, right_id, language) VALUES (1, %d, 'en')",
            $faqEdit,
        ));
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqgroup_right (group_id, right_id) VALUES (%d, %d)',
            self::TEST_GROUP_ID,
            $faqEdit,
        ));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group');
        $this->setCsrfCookie('update-group', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createScopedContainer($session, new MediumPermission($this->configuration)));

        $response = $controller->updateGroup(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'name' => 'Editors',
                'autoJoin' => true,
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Cannot enable auto-join on a group whose rights you do not hold.', $payload['error']);
        $this->removeCsrfCookie('update-group');
    }

    /**
     * @throws \Exception
     */
    public function testUpdateGroupRenamesAGroupOnlyWhenTheNonSuperAdminHoldsItsRights(): void
    {
        $this->seedScopedGroupAdministrator();
        $faqEdit = $this->rightId(PermissionType::FAQ_EDIT);
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqgroup_right (group_id, right_id) VALUES (%d, %d)',
            self::TEST_GROUP_ID,
            $faqEdit,
        ));

        $session = new Session(new MockArraySessionStorage());
        $controller = new GroupController();
        $controller->setContainer($this->createScopedContainer($session, new MediumPermission($this->configuration)));

        $rename = function () use ($controller, $session): \Symfony\Component\HttpFoundation\JsonResponse {
            $csrfToken = Token::getInstance($session)->getTokenString('update-group');
            $this->setCsrfCookie('update-group', $csrfToken);
            $response = $controller->updateGroup(
                new Request(content: json_encode([
                    'groupId' => self::TEST_GROUP_ID,
                    'name' => 'Renamed',
                    'autoJoin' => false,
                    'csrfToken' => $csrfToken,
                ], JSON_THROW_ON_ERROR)),
            );
            $this->removeCsrfCookie('update-group');

            return $response;
        };
        $storedName = fn(): string => (new MediumPermission($this->configuration))->getGroupName(self::TEST_GROUP_ID);

        $response = $rename();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Cannot change a group whose rights you do not hold.', $payload['error']);
        self::assertSame('Editors', $storedName());

        // The same request succeeds once the acting user holds the group's right.
        $this->dbHandle->query(sprintf('INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)', $faqEdit));
        $response = $rename();
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('Renamed', $storedName());
    }

    /**
     * @throws \Exception
     */
    public function testDeleteGroupRequiresGroupDeletePermission(): void
    {
        $controller = new GroupController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'deleteGroup', $this->createGuestContainer(), new Request(content: '{}'));
    }

    /**
     * @throws \Exception
     */
    public function testDeleteGroupRejectsInvalidCsrfToken(): void
    {
        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer());

        $response = $controller->deleteGroup(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'csrfToken' => 'invalid-token',
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Invalid CSRF token.', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteGroupRejectsUserWithoutGroupDeletePermission(): void
    {
        $controller = new GroupController();
        $container = $this->createAuthenticatedContainer();
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->callWithAccessControl(
            $controller,
            'deleteGroup',
            $container,
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'csrfToken' => 'irrelevant',
            ], JSON_THROW_ON_ERROR)),
        );
    }

    /**
     * @throws \Exception
     */
    public function testUpdateGroupRejectsAutoJoinForNonSuperAdminWithoutMediumPermission(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group');
        $this->setCsrfCookie('update-group', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->updateGroup(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'name' => 'Editors',
                'autoJoin' => true,
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Cannot enable auto-join without group permission support.', $payload['error']);
        $this->removeCsrfCookie('update-group');
    }

    /**
     * @throws \Exception
     */
    public function testDeleteGroupFailsClosedForNonSuperAdminWithoutMediumPermission(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('delete-group');
        $this->setCsrfCookie('delete-group', $csrfToken);

        // The acting user holds GROUP_DELETE, but perm is a PermissionInterface stub, NOT
        // MediumPermission, so the group's rights cannot be enumerated and it must fail closed.
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);

        $actingUser = $this->createStub(CurrentUser::class);
        $actingUser->perm = $permission;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn(1);
        $actingUser->method('isSuperAdmin')->willReturn(false);

        $controller = new GroupController();
        $controller->setContainer($this->createContainerForUser($actingUser, $session));

        $response = $controller->deleteGroup(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Cannot delete a group without group permission support.', $payload['error']);
        $this->removeCsrfCookie('delete-group');
    }

    /**
     * @throws \Exception
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDeleteGroupRejectsNonSuperAdminLackingGroupRight(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('delete-group');
        $this->setCsrfCookie('delete-group', $csrfToken);

        // The target group holds right id 42, which the acting user does NOT hold. Deleting the
        // group would destroy a privilege the acting user neither holds nor could grant, so it
        // must be refused. hasPermission() returns true for the string-keyed permission gate but
        // false for the integer right id 42 the target group holds.
        $perm = $this->getMockBuilder(MediumPermission::class)->disableOriginalConstructor()->getMock();
        $perm->method('getGroupRights')->willReturn([42]);
        $perm->method('hasPermission')->willReturnCallback(
            static fn(int $userId, mixed $right): bool => is_string($right),
        );
        $perm->expects(self::never())->method('deleteGroup');

        $actingUser = $this->createStub(CurrentUser::class);
        $actingUser->perm = $perm;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn(5);
        $actingUser->method('isSuperAdmin')->willReturn(false);

        $controller = new GroupController();
        $controller->setContainer($this->createContainerForUser($actingUser, $session));

        $response = $controller->deleteGroup(
            new Request(content: json_encode([
                'groupId' => 1,
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Cannot delete a group whose rights you do not hold.', $payload['error']);
        $this->removeCsrfCookie('delete-group');
    }

    /**
     * A group holding a right unrestricted lies outside the scope of an acting user who holds
     * that right for one language only, so they may not delete it either.
     *
     * @throws \Exception
     */
    public function testDeleteGroupRejectsGroupRightWiderThanNonSuperAdminScope(): void
    {
        $this->seedScopedGroupAdministrator();
        $this->dbHandle->query(sprintf(
            'INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)',
            $this->rightId(PermissionType::GROUP_DELETE),
        ));
        $faqEdit = $this->rightId(PermissionType::FAQ_EDIT);
        $this->dbHandle->query(sprintf('INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)', $faqEdit));
        $this->dbHandle->query(sprintf(
            "INSERT INTO faquser_right_language (user_id, right_id, language) VALUES (1, %d, 'en')",
            $faqEdit,
        ));
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqgroup_right (group_id, right_id) VALUES (%d, %d)',
            self::TEST_GROUP_ID,
            $faqEdit,
        ));

        $permission = new MediumPermission($this->configuration);
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('delete-group');
        $this->setCsrfCookie('delete-group', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createScopedContainer($session, $permission));

        $response = $controller->deleteGroup(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Cannot delete a group whose rights you do not hold.', $payload['error']);
        self::assertSame([$faqEdit], array_map(intval(...), $permission->getGroupRights(self::TEST_GROUP_ID)));
        $this->removeCsrfCookie('delete-group');
    }

    /**
     * @throws \Exception
     */
    public function testDeleteGroupAllowsNonSuperAdminHoldingEveryGroupRight(): void
    {
        $this->seedScopedGroupAdministrator();
        $this->dbHandle->query(sprintf(
            'INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)',
            $this->rightId(PermissionType::GROUP_DELETE),
        ));
        $faqEdit = $this->rightId(PermissionType::FAQ_EDIT);
        $this->dbHandle->query(sprintf('INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)', $faqEdit));
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqgroup_right (group_id, right_id) VALUES (%d, %d)',
            self::TEST_GROUP_ID,
            $faqEdit,
        ));

        $permission = new MediumPermission($this->configuration);
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('delete-group');
        $this->setCsrfCookie('delete-group', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createScopedContainer($session, $permission));

        $response = $controller->deleteGroup(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_group_deleted'), $payload['success']);
        self::assertSame([], $permission->getGroupRights(self::TEST_GROUP_ID));
        $this->removeCsrfCookie('delete-group');
    }

    /**
     * @throws \Exception
     */
    public function testDeleteGroupDeletesSeededGroup(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('delete-group');
        $this->setCsrfCookie('delete-group', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        $response = $controller->deleteGroup(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_group_deleted'), $payload['success']);

        $listResponse = $controller->listGroups();
        $listPayload = json_decode((string) $listResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotContains(self::TEST_GROUP_ID, array_column($listPayload, 'group_id'));
        $this->removeCsrfCookie('delete-group');
    }

    /**
     * @throws \Exception
     */
    public function testListCategoriesReturnsDepthFirstOrderWithLevels(): void
    {
        $this->seedCurrentUserSession();
        $this->seedCategoryFixtures();

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer());

        $response = $controller->listCategories();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        // Sibling order follows faqcategory_order (same as the category
        // overview page), subcategories directly follow their parent, only the
        // current UI language is returned, and categories with an unreachable
        // parent are appended as roots.
        self::assertSame(['Guides', 'Setup', 'News', 'Orphan'], array_column($payload, 'name'));
        self::assertSame([0, 1, 0, 0], array_column($payload, 'level'));
    }

    /**
     * A logged-out caller must trigger UnauthorizedHttpException (translated to a login
     * redirect / 401 by the application), not a bare 403, because the group permission gate
     * authenticates first.
     *
     * @throws \Exception
     */
    public function testListGroupsRejectsUnauthenticatedUser(): void
    {
        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(false);

        $controller = new GroupController();
        $container = $this->createContainerForUser($currentUser);
        $controller->setContainer($container);

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'listGroups', $container, new Request());
        $controller->listGroups();
    }

    /**
     * A logged-in caller without the group permissions is still rejected with
     * ForbiddenException (403): authentication passes, the permission gate fails.
     *
     * @throws \Exception
     */
    public function testListGroupsForbidsAuthenticatedUserWithoutPermission(): void
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(false);

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(5);

        $controller = new GroupController();
        $container = $this->createContainerForUser($currentUser);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->enforceAccessControl($controller, 'listGroups', $container, new Request());
        $controller->listGroups();
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>|string, string}>
     */
    public static function invalidPayloadProvider(): iterable
    {
        yield 'updateGroup: invalid json' => ['updateGroup', 'update-group', 'not json', 'Invalid JSON payload.'];
        yield 'updateGroup: no group' => [
            'updateGroup',
            'update-group',
            ['groupId' => 0, 'name' => 'x'],
            'Invalid group ID.',
        ];

        yield 'updateMembers: invalid json' => ['updateMembers', 'update-group-members', '[', 'Invalid JSON payload.'];
        yield 'updateMembers: no group' => [
            'updateMembers',
            'update-group-members',
            ['groupId' => 0],
            'Invalid group ID.',
        ];
        yield 'updateMembers: members not a list' => [
            'updateMembers',
            'update-group-members',
            ['groupId' => self::TEST_GROUP_ID, 'memberIds' => '1,2'],
            'memberIds must be an array.',
        ];

        yield 'updatePermissions: invalid json' => [
            'updatePermissions',
            'update-group-permissions',
            '',
            'Invalid JSON payload.',
        ];
        yield 'updatePermissions: no group' => [
            'updatePermissions',
            'update-group-permissions',
            ['groupId' => -5],
            'Invalid group ID.',
        ];
        yield 'updatePermissions: rights not a list' => [
            'updatePermissions',
            'update-group-permissions',
            ['groupId' => self::TEST_GROUP_ID, 'rightIds' => 7],
            'rightIds must be an array.',
        ];

        yield 'deleteGroup: invalid json' => ['deleteGroup', 'delete-group', 'null', 'Invalid JSON payload.'];
        yield 'deleteGroup: no group' => ['deleteGroup', 'delete-group', ['groupId' => 0], 'Invalid group ID.'];

        yield 'saveCategoryRestrictions: invalid json' => [
            'saveCategoryRestrictions',
            'save-category-restrictions',
            'not json',
            'Invalid JSON payload.',
        ];
        yield 'saveCategoryRestrictions: no ids' => [
            'saveCategoryRestrictions',
            'save-category-restrictions',
            ['groupId' => self::TEST_GROUP_ID, 'rightId' => 0],
            'Invalid group or right ID.',
        ];
        yield 'saveCategoryRestrictions: categories not a list' => [
            'saveCategoryRestrictions',
            'save-category-restrictions',
            ['groupId' => self::TEST_GROUP_ID, 'rightId' => 1, 'categoryIds' => 'all'],
            'categoryIds must be an array.',
        ];

        yield 'saveLanguageRestrictions: invalid json' => [
            'saveLanguageRestrictions',
            'save-language-restrictions',
            'not json',
            'Invalid JSON payload.',
        ];
        yield 'saveLanguageRestrictions: no ids' => [
            'saveLanguageRestrictions',
            'save-language-restrictions',
            ['groupId' => 0, 'rightId' => 1],
            'Invalid group or right ID.',
        ];
        yield 'saveLanguageRestrictions: languages not a list' => [
            'saveLanguageRestrictions',
            'save-language-restrictions',
            ['groupId' => self::TEST_GROUP_ID, 'rightId' => 1, 'languages' => 'en'],
            'languages must be an array.',
        ];
    }

    /**
     * @param array<string, mixed>|string $payload
     * @throws \Exception
     */
    #[DataProvider('invalidPayloadProvider')]
    public function testWriteEndpointsRejectMalformedPayloads(
        string $method,
        string $page,
        array|string $payload,
        string $expectedError,
    ): void {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString($page);
        $this->setCsrfCookie($page, $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        $content = is_array($payload)
            ? json_encode($payload + ['csrfToken' => $csrfToken], JSON_THROW_ON_ERROR)
            : $payload;
        $response = $controller->{$method}(new Request(content: $content));
        $decoded = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame($expectedError, $decoded['error']);
        $this->removeCsrfCookie($page);
    }

    /**
     * Deleting a group takes every member out of it, so a non-SuperAdmin who covers the rights
     * of the group still may not delete it while a SuperAdmin is a member.
     *
     * @throws \Exception
     */
    public function testDeleteGroupRejectsAGroupWithASuperAdminMemberForANonSuperAdmin(): void
    {
        $this->seedScopedGroupAdministrator();
        $this->dbHandle->query(sprintf(
            'INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)',
            $this->rightId(PermissionType::GROUP_DELETE),
        ));
        $this->seedMemberOfTestGroup(77, 'active', 1);

        $permission = new MediumPermission($this->configuration);
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('delete-group');
        $this->setCsrfCookie('delete-group', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createScopedContainer($session, $permission));

        $response = $controller->deleteGroup(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->removeCsrfCookie('delete-group');

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        self::assertSame('Editors', $permission->getGroupName(self::TEST_GROUP_ID));
        self::assertSame([77], $this->memberIdsOfTestGroup());
    }

    /**
     * A membership written for an id that loads no account would be inherited by an account
     * created with that id later, so even a SuperAdmin cannot add one.
     *
     * @throws \Exception
     */
    public function testUpdateMembersRejectsAnAccountThatDoesNotExist(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-members');
        $this->setCsrfCookie('update-group-members', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        $response = $controller->updateMembers(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'memberIds' => [1, 2, 987654],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->removeCsrfCookie('update-group-members');

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_user_error_noId'), $payload['error']);
        self::assertSame([1, 2], $this->memberIdsOfTestGroup());
    }

    /**
     * The member list stays complete for a non-SuperAdmin: the client sends it back on save.
     *
     * @throws \Exception
     */
    public function testListMembersListsPrivilegedMembersForANonSuperAdmin(): void
    {
        $this->seedScopedGroupAdministrator();
        $this->seedMemberOfTestGroup(77, 'active', 1);
        $this->seedMemberOfTestGroup(78, 'protected', 0);

        $controller = new GroupController();
        $controller->setContainer($this->createScopedContainer(
            new Session(new MockArraySessionStorage()),
            new MediumPermission($this->configuration),
        ));

        $response = $controller->listMembers(new Request([], [], ['groupId' => self::TEST_GROUP_ID]));
        $userIds = array_column(json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR), 'user_id');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([77, 78], $userIds);
    }

    /**
     * The member list says which members the acting user may take out of the group, so the client
     * offers no Remove control the save would refuse.
     *
     * @throws \Exception
     */
    public function testListMembersSaysWhichMembersANonSuperAdminMayRemove(): void
    {
        $this->seedScopedGroupAdministrator();
        $this->seedMemberOfTestGroup(77, 'active', 1);
        $this->seedMemberOfTestGroup(78, 'protected', 0);
        $this->seedMemberOfTestGroup(79, 'active', 0);
        $this->seedMemberOfTestGroup(80, 'Protected', 0);

        $controller = new GroupController();
        $controller->setContainer($this->createScopedContainer(
            new Session(new MockArraySessionStorage()),
            new MediumPermission($this->configuration),
        ));

        $response = $controller->listMembers(new Request([], [], ['groupId' => self::TEST_GROUP_ID]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(
            [77 => false, 78 => false, 79 => true, 80 => false],
            array_column($payload, 'removable', 'user_id'),
        );
    }

    /**
     * @throws \Exception
     */
    public function testListMembersLetsASuperAdminRemoveEveryMember(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        $this->seedMemberOfTestGroup(77, 'active', 1);
        $this->seedMemberOfTestGroup(78, 'protected', 0);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer());

        $response = $controller->listMembers(new Request([], [], ['groupId' => self::TEST_GROUP_ID]));
        $removable = array_column(
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
            'removable',
            'user_id',
        );
        ksort($removable);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([1 => true, 2 => true, 77 => true, 78 => true], $removable);
    }

    /**
     * A non-SuperAdmin cannot add a SuperAdmin or protected account to a group, so the list of
     * accounts offered as members leaves them out, whatever the case of the status.
     *
     * @throws \Exception
     */
    public function testListUsersLeavesPrivilegedAccountsOutForANonSuperAdmin(): void
    {
        $this->seedCurrentUserSession();
        $this->seedMemberOfTestGroup(77, 'active', 0);
        $this->seedMemberOfTestGroup(78, 'protected', 0);
        $this->seedMemberOfTestGroup(79, 'Protected', 0);
        $this->seedMemberOfTestGroup(80, 'active', 1);

        $controller = new GroupController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->listUsers();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([77], array_column($payload, 'user_id'));
        self::assertNotContains(['user_id' => 1, 'login' => 'admin'], $payload);
    }

    /**
     * @throws \Exception
     */
    public function testListUsersListsPrivilegedAccountsForASuperAdmin(): void
    {
        $this->seedCurrentUserSession();
        $this->seedMemberOfTestGroup(77, 'active', 0);
        $this->seedMemberOfTestGroup(78, 'protected', 0);
        $this->seedMemberOfTestGroup(80, 'active', 1);

        $controller = new GroupController();
        $controller->setContainer($this->createAuthenticatedContainer(isSuperAdmin: true));

        $response = $controller->listUsers();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([1, 77, 78, 80], array_column($payload, 'user_id'));
        self::assertContains(['user_id' => 1, 'login' => 'admin'], $payload);
    }

    /**
     * A stored member id that does not load as one account is left out instead of repeating the
     * account loaded before it. A leftover membership of a deleted account is one such id; the
     * members query already drops it, so an account row the user table answers twice for stands
     * in for an account that vanishes between the two reads.
     *
     * @throws \Exception
     */
    public function testListMembersLeavesOutAMemberThatDoesNotLoad(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();
        self::assertNotFalse($this->dbHandle->query(sprintf(
            'INSERT INTO faquser_group (user_id, group_id) VALUES (987654, %d)',
            self::TEST_GROUP_ID,
        )));
        $this->seedMemberOfTestGroup(79, 'active', 0);
        self::assertNotFalse($this->dbHandle->query('ALTER TABLE faquser RENAME TO faquser_stored'));
        self::assertNotFalse($this->dbHandle->query(
            'CREATE VIEW faquser AS SELECT * FROM faquser_stored UNION ALL SELECT * FROM faquser_stored WHERE user_id = 79',
        ));

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer());

        $response = $controller->listMembers(new Request([], [], ['groupId' => self::TEST_GROUP_ID]));
        $userIds = array_column(json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR), 'user_id');
        sort($userIds);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([1, 2], $userIds);
    }

    /**
     * A duplicated member id would hit the primary key of the membership table and fail the save.
     *
     * @throws \Exception
     */
    public function testUpdateMembersStoresADuplicatedMemberOnce(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-members');
        $this->setCsrfCookie('update-group-members', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        $response = $controller->updateMembers(
            new Request(content: json_encode([
                'groupId' => self::TEST_GROUP_ID,
                'memberIds' => [2, 2, 1],
                'csrfToken' => $csrfToken,
            ], JSON_THROW_ON_ERROR)),
        );
        $this->removeCsrfCookie('update-group-members');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([1, 2], $this->memberIdsOfTestGroup());
    }

    /**
     * An account that does not load as one account is left out instead of repeating the account
     * loaded before it. An account row the user table answers twice for stands in for an account
     * that vanishes between the two reads.
     *
     * @throws \Exception
     */
    public function testListUsersLeavesOutAnAccountThatDoesNotLoad(): void
    {
        $this->seedCurrentUserSession();
        $this->seedMemberOfTestGroup(77, 'active', 0);
        $this->seedMemberOfTestGroup(79, 'active', 0);
        self::assertNotFalse($this->dbHandle->query('ALTER TABLE faquser RENAME TO faquser_stored'));
        self::assertNotFalse($this->dbHandle->query(
            'CREATE VIEW faquser AS SELECT * FROM faquser_stored UNION ALL SELECT * FROM faquser_stored WHERE user_id = 79',
        ));

        $controller = new GroupController();
        $controller->setContainer($this->createAuthenticatedContainer(isSuperAdmin: true));

        $response = $controller->listUsers();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([1, 77], array_column($payload, 'user_id'));
    }

    /**
     * A right listed twice would hit the primary key of faqgroup_right on its second grant and
     * fail a save that stored exactly what was asked for.
     *
     * @throws \Exception
     */
    public function testUpdatePermissionsStoresADuplicatedRightOnce(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('update-group-permissions');
        $this->setCsrfCookie('update-group-permissions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        $response = $controller->updatePermissions(new Request(content: json_encode([
            'groupId' => self::TEST_GROUP_ID,
            'rightIds' => [2, 2, 1],
            'csrfToken' => $csrfToken,
        ], JSON_THROW_ON_ERROR)));
        $this->removeCsrfCookie('update-group-permissions');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $rightsResponse = $controller->listPermissions(new Request([], [], ['groupId' => self::TEST_GROUP_ID]));
        $rightIds = json_decode((string) $rightsResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
        sort($rightIds);

        self::assertSame([1, 2], $rightIds);
    }

    /**
     * A language listed twice would hit the primary key of the group-right language table, roll
     * the replace back and leave the restriction unsaved.
     *
     * @throws \Exception
     */
    public function testSaveLanguageRestrictionsStoresADuplicatedLanguageOnce(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-language-restrictions');
        $this->setCsrfCookie('save-language-restrictions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        $response = $controller->saveLanguageRestrictions(new Request(content: json_encode([
            'groupId' => self::TEST_GROUP_ID,
            'rightId' => 1,
            'languages' => ['en', 'en'],
            'csrfToken' => $csrfToken,
        ], JSON_THROW_ON_ERROR)));
        $this->removeCsrfCookie('save-language-restrictions');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $listResponse = $controller->listLanguageRestrictions(
            new Request([], [], ['groupId' => self::TEST_GROUP_ID]),
        );

        self::assertSame(
            ['1' => ['en']],
            json_decode((string) $listResponse->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * The supported-language lookup folds the case of the submitted code, so "en" and "EN" both
     * pass the filter and reach the table as two rows for one language.
     *
     * @throws \Exception
     */
    public function testSaveLanguageRestrictionsStoresACaseVariantLanguageOnce(): void
    {
        $this->seedCurrentUserSession();
        $this->seedGroupFixtures();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('save-language-restrictions');
        $this->setCsrfCookie('save-language-restrictions', $csrfToken);

        $controller = new GroupController();
        $controller->setContainer($this->createSuperAdminContainer($session));

        $response = $controller->saveLanguageRestrictions(new Request(content: json_encode([
            'groupId' => self::TEST_GROUP_ID,
            'rightId' => 1,
            'languages' => ['en', 'EN'],
            'csrfToken' => $csrfToken,
        ], JSON_THROW_ON_ERROR)));
        $this->removeCsrfCookie('save-language-restrictions');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $listResponse = $controller->listLanguageRestrictions(
            new Request([], [], ['groupId' => self::TEST_GROUP_ID]),
        );

        self::assertSame(
            ['1' => ['en']],
            json_decode((string) $listResponse->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }
}
