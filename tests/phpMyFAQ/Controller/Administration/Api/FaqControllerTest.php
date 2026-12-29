<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Administration\Changelog;
use phpMyFAQ\Administration\Faq as FaqAdministration;
use phpMyFAQ\CategoryAccessTestTrait;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\EventListener\AccessControlListener;
use phpMyFAQ\EventListener\ObjectCheckListener;
use phpMyFAQ\Faq;
use phpMyFAQ\Language;
use phpMyFAQ\Notification;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Push\WebPushService;
use phpMyFAQ\Question;
use phpMyFAQ\Question\QuestionHistoryRepository;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Seo;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Tags;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use phpMyFAQ\Visits;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(FaqController::class)]
#[UsesClass(AccessControlListener::class)]
#[UsesNamespace('phpMyFAQ')]
final class FaqControllerTest extends TestCase
{
    use AccessControlTestTrait;
    use CategoryAccessTestTrait;

    private const string HTML_ANSWER = '<p>Logitech Harmony Fehlercode:</p><p><img src="https://localhost/content/user/images/1792833065_IMG_1350.png" width="300"></p><pre><code>&lt;?php echo 1; ?&gt;</code></pre><p><iframe width="400" height="345" src="https://www.youtube.com/embed/abc" frameborder="0" allowfullscreen></iframe></p><iframe src="https://evil.example.com/x"></iframe>';

    private const string HTML_ANSWER_SAVED = '<p>Logitech Harmony Fehlercode:</p><p><img src="https://localhost/content/user/images/1792833065_IMG_1350.png" width="300" /></p><pre><code>&lt;?php echo 1; ?&gt;</code></pre><p><iframe width="400" height="345" src="https://www.youtube.com/embed/abc" allowfullscreen></iframe></p><iframe></iframe>';

    private Configuration $configuration;
    private Sqlite3 $dbHandle;
    private string $databasePath;

    /** @var list<string> */
    private array $temporaryFiles = [];
    private ?Configuration $previousConfiguration = null;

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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-faq-controller-');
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

        // create() and update() reject categories that do not exist; category 1 is the one the
        // requests of this test case file their FAQs in.
        $this->seedCategory();
    }

    private function seedCategory(int $categoryId = 1, string $language = 'en'): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "INSERT OR IGNORE INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active, image, show_home)
             VALUES (%d, '%s', 0, 'Seeded Category', '', 1, -1, 1, '', 0)",
                $categoryId,
                $language,
            ));
    }

    protected function tearDown(): void
    {
        Token::resetInstanceForTests();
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

        foreach ($this->temporaryFiles as $temporaryFile) {
            if (is_file($temporaryFile)) {
                unlink($temporaryFile);
            }
        }

        $this->temporaryFiles = [];

        parent::tearDown();
    }

    private function createController(): FaqController
    {
        $faq = $this->createStub(Faq::class);
        $faq->method('getStatus')->willReturn(FaqStatus::Draft);

        return new FaqController(
            $faq,
            $this->createStub(FaqAdministration::class),
            $this->createStub(Tags::class),
            $this->createStub(Notification::class),
            $this->createStub(Changelog::class),
            $this->createStub(Visits::class),
            $this->createStub(Seo::class),
            $this->createStub(Question::class),
            $this->createStub(AdminLog::class),
            $this->createStub(WebPushService::class),
            $this->createStub(QuestionHistoryRepository::class),
        );
    }

    private function createControllerWithAdminFaq(FaqAdministration $adminFaq): FaqController
    {
        return new FaqController(
            $this->createStub(Faq::class),
            $adminFaq,
            $this->createStub(Tags::class),
            $this->createStub(Notification::class),
            $this->createStub(Changelog::class),
            $this->createStub(Visits::class),
            $this->createStub(Seo::class),
            $this->createStub(Question::class),
            $this->createStub(AdminLog::class),
            $this->createStub(WebPushService::class),
            $this->createStub(QuestionHistoryRepository::class),
        );
    }

    private function createControllerWithFaq(Faq $faq): FaqController
    {
        return new FaqController(
            $faq,
            $this->createStub(FaqAdministration::class),
            $this->createStub(Tags::class),
            $this->createStub(Notification::class),
            $this->createStub(Changelog::class),
            $this->createStub(Visits::class),
            $this->createStub(Seo::class),
            $this->createStub(Question::class),
            $this->createStub(AdminLog::class),
            $this->createStub(WebPushService::class),
            $this->createStub(QuestionHistoryRepository::class),
        );
    }

    private function createControllerWithDependencies(
        ?Faq $faq = null,
        ?FaqAdministration $adminFaq = null,
        ?Tags $tags = null,
        ?Notification $notification = null,
        ?Changelog $changelog = null,
        ?Visits $visits = null,
        ?Seo $seo = null,
        ?Question $question = null,
        ?AdminLog $adminLog = null,
        ?WebPushService $webPushService = null,
        ?QuestionHistoryRepository $questionHistory = null,
    ): FaqController {
        return new FaqController(
            $faq ?? $this->createStub(Faq::class),
            $adminFaq ?? $this->createStub(FaqAdministration::class),
            $tags ?? $this->createStub(Tags::class),
            $notification ?? $this->createStub(Notification::class),
            $changelog ?? $this->createStub(Changelog::class),
            $visits ?? $this->createStub(Visits::class),
            $seo ?? $this->createStub(Seo::class),
            $question ?? $this->createStub(Question::class),
            $adminLog ?? $this->createStub(AdminLog::class),
            $webPushService ?? $this->createStub(WebPushService::class),
            $questionHistory ?? $this->createStub(QuestionHistoryRepository::class),
        );
    }

    private function createAuthenticatedContainer(?Session $session = null): ContainerInterface
    {
        return $this->createAuthenticatedContainerWithAllowedCategories($session, null);
    }

    /**
     * A user whose rights are restricted to category 1, so the sentinel category 666 lies outside
     * of every grant.
     */
    private function createAuthenticatedContainerRestrictedToCategoryOne(?Session $session = null): ContainerInterface
    {
        return $this->createAuthenticatedContainerWithAllowedCategories($session, [1]);
    }

    /**
     * @param int[]|null $allowedCategories null = unrestricted, int[] = category-restricted
     * @param PermissionInterface|null $permission pre-built permission mock, e.g. a MediumPermission
     *                                             mock when group membership matters
     * @param bool $isSuperAdmin superadmins are the only users an unsupported language code is
     *                           not refused for at the permission check
     */
    private function createAuthenticatedContainerWithAllowedCategories(
        ?Session $session,
        ?array $allowedCategories,
        ?PermissionInterface $permission = null,
        bool $isSuperAdmin = false,
    ): ContainerInterface {
        $permission ??= $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => $userId === 42
                && in_array(
                    $right,
                    [
                        PermissionType::FAQ_ADD->value,
                        PermissionType::FAQ_EDIT->value,
                        PermissionType::FAQ_DELETE->value,
                        PermissionType::FAQ_PUBLISH->value,
                        PermissionType::FAQ_TRANSLATE->value,
                    ],
                    true,
                ),
            );
        // Every language except the sentinel forbidden language 'fr'; the scope can only say so
        // as the list of languages the tests work in.
        $permission
            ->method('getScopeForRight')
            ->willReturnCallback(static fn(int $userId, mixed $right): RightScope => match (true) {
                $userId !== 42,
                !in_array(
                    $right,
                    [
                        PermissionType::FAQ_ADD->value,
                        PermissionType::FAQ_EDIT->value,
                        PermissionType::FAQ_DELETE->value,
                        PermissionType::FAQ_PUBLISH->value,
                        PermissionType::FAQ_TRANSLATE->value,
                    ],
                    true,
                ),
                    => RightScope::none(),
                $isSuperAdmin => RightScope::unrestricted(),
                default => RightScope::ofGrants(new RightGrant($allowedCategories, ['en', 'de'])),
            });

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);
        $currentUser->method('getLogin')->willReturn('admin');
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

    private function seedFaqRecord(
        int $categoryId = 1,
        int $faqId = 1,
        string $language = 'en',
        string $question = 'Seeded FAQ',
    ): void {
        $this->seedCategory($categoryId, $language);
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, email, comment, updated, date_start, date_end)
             VALUES (%d, '%s', %d, 0, 'draft', 0, '', '%s', 'Answer', 'Admin', 'admin@example.com', 'y', '20260301120000', '00000000000000', '99991231235959')",
                $faqId,
                $language,
                $faqId + 1000,
                str_replace("'", "''", $question),
            ));
        $this->configuration
            ->getDb()
            ->query(sprintf("INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang)
             VALUES (%d, '%s', %d, '%s')", $categoryId, $language, $faqId, $language));
    }

    /**
     * Seeds rows that are keyed by the record id alone and therefore shared by every
     * translation of the record.
     */
    private function seedSharedFaqRows(int $faqId): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf('INSERT INTO faqdata_user (record_id, user_id) VALUES (%d, -1)', $faqId));
        $this->configuration
            ->getDb()
            ->query(sprintf('INSERT INTO faqdata_tags (record_id, tagging_id) VALUES (%d, 77)', $faqId));
    }

    private function countRows(string $table, string $column, int $id): int
    {
        $database = $this->configuration->getDb();
        $result = $database->query(sprintf('SELECT %s FROM %s WHERE %s = %d', $column, $table, $column, $id));
        self::assertNotFalse($result);

        return $database->numRows($result);
    }

    private function getPersistedFaqStatus(int $faqId, string $language): string
    {
        $result = $this->configuration
            ->getDb()
            ->query(sprintf("SELECT status FROM faqdata WHERE id = %d AND lang = '%s'", $faqId, $language));
        self::assertNotFalse($result);
        $row = $this->configuration->getDb()->fetchObject($result);
        self::assertIsObject($row);

        return (string) $row->status;
    }

    private function countFaqRevisions(int $faqId, string $language): int
    {
        $result = $this->configuration
            ->getDb()
            ->query(sprintf(
                "SELECT COUNT(*) AS number FROM faqdata_revisions WHERE id = %d AND lang = '%s'",
                $faqId,
                $language,
            ));
        self::assertNotFalse($result);
        $row = $this->configuration->getDb()->fetchObject($result);
        self::assertIsObject($row);

        return (int) $row->number;
    }

    /**
     * @throws \Exception
     */
    public function testCreateRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => 'test-token',
            ],
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'create', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testListPermissionsRequiresAuthentication(): void
    {
        $request = new Request([], [], ['faqId' => 1]);
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'listPermissions', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testListByCategoryRequiresAuthentication(): void
    {
        $request = new Request([], [], ['categoryId' => 1]);
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'listByCategory', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testStatusRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['csrfToken' => 'test-token'], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'status', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testStickyRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['csrfToken' => 'test-token'], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'sticky', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['csrfToken' => 'test-token'], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'delete', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testSearchRequiresAuthentication(): void
    {
        $request = new Request(['search' => 'foo']);
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'search', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testSaveOrderOfStickyFaqsRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['faqIds' => [1, 2]], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'saveOrderOfStickyFaqs', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testImportRequiresAuthentication(): void
    {
        $request = new Request();
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'import', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testListPermissionsReturnsPermissionArraysForAuthenticatedUser(): void
    {
        $this->seedFaqRecord();

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->listPermissions(new Request([], [], ['faqId' => 1]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('user', $payload);
        self::assertArrayHasKey('group', $payload);
        self::assertIsArray($payload['user']);
        self::assertIsArray($payload['group']);
    }

    public function testListPermissionsReturnsForbiddenForAnFaqOutsideTheCategoryScope(): void
    {
        $this->seedFaqRecord(categoryId: 666);

        $request = new Request();
        $request->attributes->set('faqId', 1);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne());

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for category 666 in language "en".');
        $controller->listPermissions($request);
    }

    public function testListPermissionsAnswersForAnFaqInsideTheCategoryScope(): void
    {
        $this->seedFaqRecord(categoryId: 1);

        $request = new Request();
        $request->attributes->set('faqId', 1);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne());

        self::assertSame(Response::HTTP_OK, $controller->listPermissions($request)->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => 'invalid-token',
                'question' => 'Question?',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => '',
                'status' => 'published',
                'answer' => 'Answer',
                'keywords' => '',
                'author' => 'Author',
                'email' => 'author@example.com',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => 'Initial import',
                'notes' => '',
                'serpTitle' => '',
                'serpDescription' => '',
                'openQuestionId' => 0,
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsForbiddenForRestrictedCategory(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'question' => 'Restricted question',
                'categories[]' => [666],
                'lang' => 'en',
                'tags' => '',
                'status' => 'published',
                'answer' => 'Restricted answer',
                'keywords' => '',
                'author' => 'Author',
                'email' => 'author@example.com',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => '',
                'notes' => '',
                'serpTitle' => '',
                'serpDescription' => '',
                'openQuestionId' => 0,
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_ADD" permission for category 666 in language "en".');
        $controller->create($request);
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsForbiddenForRestrictedLanguage(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'question' => 'Restricted question',
                'categories[]' => [1],
                'lang' => 'fr',
                'tags' => '',
                'status' => 'published',
                'answer' => 'Restricted answer',
                'keywords' => '',
                'author' => 'Author',
                'email' => 'author@example.com',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => '',
                'notes' => '',
                'serpTitle' => '',
                'serpDescription' => '',
                'openQuestionId' => 0,
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_ADD" permission for language "fr".');
        $controller->create($request);
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsConflictWhenQuestionAndAnswerAreEmpty(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'question' => '',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => '',
                'status' => 'published',
                'answer' => '',
                'keywords' => '',
                'author' => 'Author',
                'email' => 'author@example.com',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => 'Initial import',
                'notes' => '',
                'serpTitle' => '',
                'serpDescription' => '',
                'openQuestionId' => 0,
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoQuestionAndAnswer'), $payload['error']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsBadRequestWhenFaqCreationDoesNotReturnAnId(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq
            ->expects($this->once())
            ->method('create')
            ->willReturn(new \phpMyFAQ\Entity\FaqEntity());

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'question' => 'Question?',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => '',
                'status' => 'published',
                'answer' => 'Answer',
                'keywords' => '',
                'author' => 'Author',
                'email' => 'author@example.com',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => 'Initial import',
                'notes' => '',
                'serpTitle' => '',
                'serpDescription' => '',
                'openQuestionId' => 0,
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedfail'), $payload['error']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsSuccessForActiveFaq(): void
    {
        self::assertTrue($this->configuration->set('security.permLevel', 'basic'));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faqEntity = new \phpMyFAQ\Entity\FaqEntity()
            ->setId(123)
            ->setLanguage('en')
            ->setSolutionId(1123)
            ->setStatus(FaqStatus::Published)
            ->setSticky(false)
            ->setQuestion('Created FAQ')
            ->setAnswer('Created answer')
            ->setKeywords('created')
            ->setAuthor('Author')
            ->setEmail('author@example.com')
            ->setComment(true)
            ->setCreatedDate(new \DateTime())
            ->setNotes('');

        $faq = $this->createMock(Faq::class);
        $faq->expects($this->once())->method('create')->willReturn($faqEntity);

        $tags = $this->createMock(Tags::class);
        $tags->expects($this->once())->method('create')->with(123, ['first-tag', ' second-tag']);

        $changelog = $this->createMock(Changelog::class);
        $changelog->expects($this->once())->method('add');

        $visits = $this->createMock(Visits::class);
        $visits->expects($this->once())->method('logViews')->with(123);

        $seo = $this->createMock(Seo::class);
        $seo->expects($this->once())->method('create');

        $notification = $this->createMock(Notification::class);
        $notification->expects($this->once())->method('sendNewFaqAdded');

        $webPushService = $this->createMock(WebPushService::class);
        $webPushService->expects($this->once())->method('sendToAll');

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'question' => 'Created FAQ',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => 'first-tag, second-tag',
                'status' => 'published',
                'sticky' => 'no',
                'answer' => 'Created answer',
                'keywords' => 'created',
                'author' => 'Author',
                'email' => 'author@example.com',
                'comment' => 'y',
                'userpermission' => 'all',
                'grouppermission' => 'all',
                'changed' => 'Initial import',
                'notes' => '',
                'serpTitle' => 'Created title',
                'serpDescription' => 'Created description',
                'openQuestionId' => 0,
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createControllerWithDependencies(
            faq: $faq,
            tags: $tags,
            notification: $notification,
            changelog: $changelog,
            visits: $visits,
            seo: $seo,
            webPushService: $webPushService,
        );
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedsuc'), $payload['success']);
        self::assertStringContainsString('"id":123', $payload['data']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * A published FAQ restricted to specific users must not be broadcast: the push
     * payload carries the question and the slug, which the ACL protects everywhere else.
     */
    public function testCreatePushesUserRestrictedFaqOnlyToThePermittedUsers(): void
    {
        self::assertTrue($this->configuration->set('security.permLevel', 'basic'));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq->method('create')->willReturn($this->createPublishedFaqEntity());

        $webPushService = $this->createMock(WebPushService::class);
        $webPushService->expects($this->never())->method('sendToAll');
        $webPushService
            ->expects($this->once())
            ->method('sendToUsers')
            ->with([7, 9], $this->anything(), 'Created FAQ', $this->anything(), 'new-faq-123');

        $request = $this->createPublishedFaqRequest($csrfToken, [
            'userpermission' => 'restricted',
            'restricted_users' => [7, 9],
            'grouppermission' => 'all',
        ]);

        $controller = $this->createControllerWithDependencies(faq: $faq, webPushService: $webPushService);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * With group permissions in force, the recipients are the explicitly permitted users
     * plus the members of the permitted groups, mirroring the "user OR group" frontend ACL.
     */
    public function testCreatePushesGroupRestrictedFaqOnlyToUsersAndGroupMembers(): void
    {
        self::assertTrue($this->configuration->set('security.permLevel', 'medium'));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq->method('create')->willReturn($this->createPublishedFaqEntity());

        $permission = $this->createMock(MediumPermission::class);
        $permission
            ->expects($this->atLeast(2))
            ->method('getGroupMembers')
            ->willReturnMap([[5, [7, 11]], [6, [11, 13]]]);

        $webPushService = $this->createMock(WebPushService::class);
        $webPushService->expects($this->never())->method('sendToAll');
        $webPushService
            ->expects($this->once())
            ->method('sendToUsers')
            ->with([7, 11, 13], $this->anything(), 'Created FAQ', $this->anything(), 'new-faq-123');

        $request = $this->createPublishedFaqRequest($csrfToken, [
            'userpermission' => 'restricted',
            'restricted_users' => [7],
            'grouppermission' => 'restricted',
            'restricted_groups' => [5, 6],
        ]);

        $controller = $this->createControllerWithDependencies(faq: $faq, webPushService: $webPushService);
        $controller->setContainer($this->createAuthenticatedContainerWithAllowedCategories(
            $session,
            null,
            $permission,
        ));

        $response = $controller->create($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * A restricted FAQ that names nobody is readable by nobody, so no push leaves at all.
     */
    public function testCreateDoesNotPushAFaqRestrictedToNobody(): void
    {
        self::assertTrue($this->configuration->set('security.permLevel', 'basic'));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq->method('create')->willReturn($this->createPublishedFaqEntity());

        $webPushService = $this->createMock(WebPushService::class);
        $webPushService->expects($this->never())->method('sendToAll');
        $webPushService->expects($this->never())->method('sendToUsers');

        $request = $this->createPublishedFaqRequest($csrfToken, [
            'userpermission' => 'restricted',
            'restricted_users' => [],
            'grouppermission' => 'restricted',
            'restricted_groups' => [],
        ]);

        $controller = $this->createControllerWithDependencies(faq: $faq, webPushService: $webPushService);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * In basic permission mode groups do not exist, so an "all users" FAQ is unrestricted
     * no matter what the (ignored) group field says.
     */
    public function testCreateBroadcastsUnrestrictedFaqInBasicModeRegardlessOfGroupField(): void
    {
        self::assertTrue($this->configuration->set('security.permLevel', 'basic'));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq->method('create')->willReturn($this->createPublishedFaqEntity());

        $webPushService = $this->createMock(WebPushService::class);
        $webPushService->expects($this->once())->method('sendToAll');
        $webPushService->expects($this->never())->method('sendToUsers');

        $request = $this->createPublishedFaqRequest($csrfToken, [
            'userpermission' => 'all',
            'grouppermission' => 'restricted',
            'restricted_groups' => [5],
        ]);

        $controller = $this->createControllerWithDependencies(faq: $faq, webPushService: $webPushService);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    private function createPublishedFaqEntity(): \phpMyFAQ\Entity\FaqEntity
    {
        return new \phpMyFAQ\Entity\FaqEntity()
            ->setId(123)
            ->setLanguage('en')
            ->setSolutionId(1123)
            ->setStatus(FaqStatus::Published)
            ->setSticky(false)
            ->setQuestion('Created FAQ')
            ->setAnswer('Created answer')
            ->setKeywords('created')
            ->setAuthor('Author')
            ->setEmail('author@example.com')
            ->setComment(true)
            ->setCreatedDate(new \DateTime())
            ->setNotes('');
    }

    /**
     * @param array<string, mixed> $permissionFields the userpermission/grouppermission payload fields
     */
    private function createPublishedFaqRequest(string $csrfToken, array $permissionFields): Request
    {
        return new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'question' => 'Created FAQ',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => '',
                'status' => 'published',
                'sticky' => 'no',
                'answer' => 'Created answer',
                'keywords' => 'created',
                'author' => 'Author',
                'email' => 'author@example.com',
                'comment' => 'y',
                'changed' => '',
                'notes' => '',
                'serpTitle' => '',
                'serpDescription' => '',
                'openQuestionId' => 0,
                ...$permissionFields,
            ],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @throws \Exception
     */
    public function testCreateAnsweringOpenQuestionRecordsHistoryAndDeletesQuestionWhenEnabled(): void
    {
        self::assertTrue($this->configuration->set('security.permLevel', 'basic'));
        self::assertTrue($this->configuration->set('records.enableDeleteQuestion', true));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faqEntity = new \phpMyFAQ\Entity\FaqEntity()
            ->setId(321)
            ->setLanguage('en')
            ->setSolutionId(1321)
            ->setStatus(FaqStatus::Published)
            ->setSticky(false)
            ->setQuestion('Answered FAQ')
            ->setAnswer('Answered answer')
            ->setKeywords('answered')
            ->setAuthor('Author')
            ->setEmail('author@example.com')
            ->setComment(true)
            ->setCreatedDate(new \DateTime())
            ->setNotes('');

        $faq = $this->createMock(Faq::class);
        $faq->expects($this->once())->method('create')->willReturn($faqEntity);

        $question = $this->createMock(Question::class);
        $question->expects($this->once())->method('get')->with(55)->willReturn($this->openQuestionRow(55));
        $question->expects($this->once())->method('delete')->with(55);
        $question->expects($this->never())->method('updateQuestionAnswer');

        $questionHistory = new QuestionHistoryRepository($this->configuration);

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'question' => 'Answered FAQ',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => '',
                'status' => 'published',
                'sticky' => 'no',
                'answer' => 'Answered answer',
                'keywords' => 'answered',
                'author' => 'Author',
                'email' => 'author@example.com',
                'comment' => 'y',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => 'Initial import',
                'notes' => '',
                'serpTitle' => '',
                'serpDescription' => '',
                'openQuestionId' => 55,
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createControllerWithDependencies(
            faq: $faq,
            question: $question,
            questionHistory: $questionHistory,
        );
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $events = $questionHistory->getByQuestion(55, 'en');
        self::assertCount(1, $events);
        self::assertSame('answered', $events[0]['event_type']);
        self::assertSame(321, $events[0]['faq_id']);
        self::assertSame(42, $events[0]['user_id']);
        self::assertSame('admin', $events[0]['username']);

        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testCreateAnsweringOpenQuestionRecordsHistoryAndUpdatesQuestionWhenDisabled(): void
    {
        self::assertTrue($this->configuration->set('security.permLevel', 'basic'));
        self::assertTrue($this->configuration->set('records.enableDeleteQuestion', false));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faqEntity = new \phpMyFAQ\Entity\FaqEntity()
            ->setId(322)
            ->setLanguage('en')
            ->setSolutionId(1322)
            ->setStatus(FaqStatus::Published)
            ->setSticky(false)
            ->setQuestion('Answered FAQ 2')
            ->setAnswer('Answered answer 2')
            ->setKeywords('answered')
            ->setAuthor('Author')
            ->setEmail('author@example.com')
            ->setComment(true)
            ->setCreatedDate(new \DateTime())
            ->setNotes('');

        $faq = $this->createMock(Faq::class);
        $faq->expects($this->once())->method('create')->willReturn($faqEntity);

        $question = $this->createMock(Question::class);
        $question->expects($this->once())->method('get')->with(56)->willReturn($this->openQuestionRow(56));
        $question->expects($this->never())->method('delete');
        $question->expects($this->once())->method('updateQuestionAnswer')->with(56, 322, 1);

        $questionHistory = new QuestionHistoryRepository($this->configuration);

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'question' => 'Answered FAQ 2',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => '',
                'status' => 'published',
                'sticky' => 'no',
                'answer' => 'Answered answer 2',
                'keywords' => 'answered',
                'author' => 'Author',
                'email' => 'author@example.com',
                'comment' => 'y',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => 'Initial import',
                'notes' => '',
                'serpTitle' => '',
                'serpDescription' => '',
                'openQuestionId' => 56,
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createControllerWithDependencies(
            faq: $faq,
            question: $question,
            questionHistory: $questionHistory,
        );
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $events = $questionHistory->getByQuestion(56, 'en');
        self::assertCount(1, $events);
        self::assertSame('answered', $events[0]['event_type']);
        self::assertSame(322, $events[0]['faq_id']);
        self::assertSame(42, $events[0]['user_id']);
        self::assertSame('admin', $events[0]['username']);

        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testListByCategoryReturnsFaqsForAuthenticatedUser(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->listByCategory(new Request([], [], ['categoryId' => 1, 'language' => 'en']));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('faqs', $payload);
        self::assertArrayHasKey('isAllowedToTranslate', $payload);
        self::assertIsArray($payload['faqs']);
        self::assertTrue($payload['isAllowedToTranslate']);
    }

    /**
     * @throws \Exception
     */
    public function testListByCategoryFiltersByStatusQueryParameter(): void
    {
        $this->seedFaqRecord(faqId: 1, question: 'Draft FAQ');

        $this->configuration
            ->getDb()
            ->query(
                "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, email, comment, updated, date_start, date_end)
             VALUES (2, 'en', 1002, 0, 'published', 0, '', 'Published FAQ', 'Answer', 'Admin', 'admin@example.com', 'y', '20260301120000', '00000000000000', '99991231235959')",
            );
        $this->configuration->getDb()->query("INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang)
             VALUES (1, 'en', 2, 'en')");

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->listByCategory(
            new Request(['status' => 'published'], [], ['categoryId' => 1, 'language' => 'en']),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertCount(1, $payload['faqs']);
        self::assertSame(2, $payload['faqs'][0]['id']);
        self::assertSame('published', $payload['faqs'][0]['status']);
    }

    /**
     * @throws \Exception
     */
    public function testStatusReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
            'faqIds' => [1],
            'faqLanguage' => 'en',
            'status' => 'published',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->status($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testStickyReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
            'faqIds' => [1],
            'faqLanguage' => 'en',
            'checked' => true,
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->sticky($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
            'faqId' => 1,
            'faqLanguage' => 'en',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame('CSRF Token - ' . Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testSearchReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
            'search' => 'admin',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->search($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => 'invalid-token',
                'faqId' => 1,
                'solutionId' => 1,
                'revisionId' => 0,
                'question' => 'Updated question?',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => '',
                'status' => 'published',
                'answer' => 'Updated answer',
                'keywords' => '',
                'author' => 'Author',
                'email' => 'author@example.com',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => 'Updated',
                'date' => '2026-03-08 10:00:00',
                'notes' => '',
                'revision' => 'no',
                'recordDateHandling' => 'keepDate',
                'serpTitle' => '',
                'serpDescription' => '',
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->update($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsConflictWhenQuestionAndAnswerAreEmpty(): void
    {
        $this->seedFaqRecord(categoryId: 1, faqId: 1, language: 'en');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'faqId' => 1,
                'solutionId' => 1,
                'revisionId' => 0,
                'question' => '',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => '',
                'status' => 'published',
                'answer' => '',
                'keywords' => '',
                'author' => 'Author',
                'email' => 'author@example.com',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => 'Updated',
                'date' => '2026-03-08 10:00:00',
                'notes' => '',
                'revision' => 'no',
                'recordDateHandling' => 'keepDate',
                'serpTitle' => '',
                'serpDescription' => '',
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->update($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoQuestionAndAnswer'), $payload['error']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsSuccessAndCreatesRevisionWhenEnabled(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');
        self::assertTrue($this->configuration->set('records.enableAutoRevisions', 'true'));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'faqId' => 1,
                'solutionId' => 1001,
                'revisionId' => 0,
                'question' => 'Updated FAQ',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => '',
                'status' => 'published',
                'sticky' => 'no',
                'answer' => 'Updated answer',
                'keywords' => 'updated',
                'author' => 'Author',
                'email' => 'author@example.com',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => 'Updated',
                'date' => '2026-03-08 10:00:00',
                'notes' => 'Updated notes',
                'revision' => 'yes',
                'recordDateHandling' => 'manualDate',
                'serpTitle' => 'Updated title',
                'serpDescription' => 'Updated description',
            ],
        ], JSON_THROW_ON_ERROR));

        $faq = $this->createMock(Faq::class);
        $faq->method('getStatus')->willReturn(FaqStatus::Draft);
        $faq->expects($this->exactly(2))->method('hasTranslation')->with(1, 'en')->willReturn(true);
        $faq
            ->expects($this->once())
            ->method('update')
            ->willReturnCallback(static function (\phpMyFAQ\Entity\FaqEntity $faqEntity): \phpMyFAQ\Entity\FaqEntity {
                return $faqEntity;
            });

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->update($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedsuc'), $payload['success']);
        self::assertSame(1, $this->countFaqRevisions(1, 'en'));
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * A malformed manual date used to throw after the revision and the admin log entry had
     * been written. It is rejected before any write.
     *
     * @throws \Exception
     */
    public function testUpdateRejectsAMalformedManualDateBeforeWritingAnything(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');
        self::assertTrue($this->configuration->set('records.enableAutoRevisions', 'true'));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'faqId' => 1,
                'solutionId' => 1001,
                'revisionId' => 0,
                'question' => 'Updated FAQ',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => '',
                'status' => 'published',
                'sticky' => 'no',
                'answer' => 'Updated answer',
                'keywords' => 'updated',
                'author' => 'Author',
                'email' => 'author@example.com',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => 'Updated',
                'date' => 'not a date at all',
                'notes' => 'Updated notes',
                'revision' => 'yes',
                'recordDateHandling' => 'manualDate',
                'serpTitle' => 'Updated title',
                'serpDescription' => 'Updated description',
            ],
        ], JSON_THROW_ON_ERROR));

        $faq = $this->createMock(Faq::class);
        $faq->method('getStatus')->willReturn(FaqStatus::Draft);
        $faq->expects($this->never())->method('update');
        $faq->expects($this->never())->method('create');

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->update($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgInvalidFaqDate'), $payload['error']);
        self::assertSame(0, $this->countFaqRevisions(1, 'en'));
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsSuccessAndDeletesTagsWhenEmpty(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');
        self::assertTrue($this->configuration->set('security.permLevel', 'basic'));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faqEntity = new \phpMyFAQ\Entity\FaqEntity()
            ->setId(1)
            ->setLanguage('en')
            ->setRevisionId(0)
            ->setSolutionId(1001)
            ->setStatus(FaqStatus::Draft)
            ->setSticky(false)
            ->setQuestion('Updated FAQ')
            ->setAnswer('Updated answer')
            ->setKeywords('updated')
            ->setAuthor('Author')
            ->setEmail('author@example.com')
            ->setComment(false)
            ->setNotes('Updated notes');

        $faq = $this->createMock(Faq::class);
        $faq->method('getStatus')->willReturn(FaqStatus::Draft);
        $faq->expects($this->exactly(2))->method('hasTranslation')->with(1, 'en')->willReturn(true);
        $faq->expects($this->once())->method('update')->willReturn($faqEntity);

        $tags = $this->createMock(Tags::class);
        $tags->expects($this->never())->method('create');
        $tags->expects($this->once())->method('deleteByRecordId')->with(1);

        $seoEntity = new \phpMyFAQ\Entity\SeoEntity()->setId(5);
        $seo = $this->createMock(Seo::class);
        $seo->expects($this->exactly(2))->method('get')->willReturn($seoEntity);
        $seo->expects($this->never())->method('create');
        $seo->expects($this->once())->method('update');

        $changelog = $this->createMock(Changelog::class);
        $changelog->expects($this->once())->method('add');

        $visits = $this->createMock(Visits::class);
        $visits->expects($this->once())->method('logViews')->with(1);

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'faqId' => 1,
                'solutionId' => 1001,
                'revisionId' => 0,
                'question' => 'Updated FAQ',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => '',
                'status' => 'draft',
                'sticky' => 'no',
                'answer' => 'Updated answer',
                'keywords' => 'updated',
                'author' => 'Author',
                'email' => 'author@example.com',
                'comment' => 'n',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => 'Updated',
                'date' => '2026-03-08 10:00:00',
                'notes' => 'Updated notes',
                'revision' => 'no',
                'recordDateHandling' => 'keepDate',
                'serpTitle' => 'Updated title',
                'serpDescription' => 'Updated description',
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createControllerWithDependencies(
            faq: $faq,
            tags: $tags,
            changelog: $changelog,
            visits: $visits,
            seo: $seo,
        );
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->update($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedsuc'), $payload['success']);
        self::assertStringContainsString('"id":1', $payload['data']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testSaveOrderOfStickyFaqsReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
            'faqIds' => [1, 2],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->saveOrderOfStickyFaqs($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testStatusReturnsBadRequestWhenFaqIdsAreMissingWithValidCsrf(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [],
            'faqLanguage' => 'en',
            'status' => 'published',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->status($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('No FAQ IDs provided.', $payload['error']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testStatusReturnsBadRequestForInvalidStatusValueWithValidCsrf(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'en',
            'status' => 'not-a-real-status',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->status($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgInvalidFaqStatus'), $payload['error']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testStatusReturnsBadRequestWhenStatusValueIsMissingWithValidCsrf(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'en',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->status($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgInvalidFaqStatus'), $payload['error']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testStickyReturnsBadRequestWhenFaqIdsAreMissingWithValidCsrf(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [],
            'faqLanguage' => 'en',
            'checked' => true,
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->sticky($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('No FAQ IDs provided.', $payload['error']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testStatusReturnsBadRequestWhenLanguageIsUnsupportedWithValidCsrf(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'zz',
            'status' => 'published',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->status($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedfail'), $payload['error']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testStatusReturnsSuccessWithValidCsrf(): void
    {
        $this->seedFaqRecord(question: 'Publishable FAQ');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'en',
            'status' => 'review',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->status($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedsuc'), $payload['success']);
        self::assertSame(FaqStatus::Review->value, $this->getPersistedFaqStatus(1, 'en'));
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * Draft to review is an editorial step, not a publication one — the edit right is enough.
     *
     * @throws \Exception
     */
    public function testStatusAllowsDraftToReviewWithoutPublishPermission(): void
    {
        $this->seedFaqRecord(question: 'Publishable FAQ');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'en',
            'status' => 'review',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createContainerWithoutPublishPermission($session));

        $response = $controller->status($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedsuc'), $payload['success']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * Review to published is a gated transition; a user holding the publish right may complete it.
     *
     * @throws \Exception
     */
    public function testStatusAllowsReviewToPublishedWithPublishPermission(): void
    {
        $this->seedFaqRecord(question: 'Publishable FAQ');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq->method('getStatus')->willReturn(FaqStatus::Review);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'en',
            'status' => 'published',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->status($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedsuc'), $payload['success']);
        self::assertSame(FaqStatus::Published->value, $this->getPersistedFaqStatus(1, 'en'));
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * Publishing must source the search-index document via the language-scoped
     * getFaqResult($faqId, $faqLanguage, ...), never via getFaq() — getFaq() resolves against
     * the admin's own configured UI language (with a default-language fallback), which is not
     * necessarily the $faqLanguage being published, and would index either the wrong
     * language's content or the placeholder record under the wrong language.
     *
     * @throws \Exception
     */
    public function testStatusPublishFetchesDocumentContentForTheRequestedLanguageNotGetFaq(): void
    {
        $this->seedFaqRecord(question: 'Publishable FAQ');
        self::assertTrue($this->configuration->set('search.enableElasticsearch', true));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq->method('getStatus')->willReturn(FaqStatus::Review);
        $faq->method('getSolutionIdFromId')->willReturn(1001);
        $faq->expects($this->never())->method('getFaq');
        // A real one-row result so the controller actually builds the index document from the
        // language-scoped row instead of silently falling through to the delete branch.
        $englishRow = $this->configuration
            ->getDb()
            ->query("SELECT 'Publishable FAQ' AS thema, 'Answer' AS content, '' AS keywords");
        self::assertNotFalse($englishRow);
        $faq->expects($this->once())->method('getFaqResult')->with(1, 'en', null, true)->willReturn($englishRow);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'en',
            'status' => 'published',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        // No Elasticsearch client is registered on Configuration, so constructing the
        // Elasticsearch wrapper throws — but only after the language-scoped row above has been
        // fetched and the index document built from it; the assertions on the Faq mock are what
        // this test actually verifies.
        try {
            $controller->status($request);
        } catch (\LogicException) {
        }

        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testStickyReturnsBadRequestWhenLanguageIsUnsupportedWithValidCsrf(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'zz',
            'checked' => true,
        ], JSON_THROW_ON_ERROR));

        // Anyone but a superadmin is refused at the language permission check already, so only a
        // superadmin reaches the language validation this test is about.
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerWithAllowedCategories(
            $session,
            null,
            isSuperAdmin: true,
        ));

        $response = $controller->sticky($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedfail'), $payload['error']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testStickyReturnsSuccessWithValidCsrf(): void
    {
        $this->seedFaqRecord(question: 'Sticky FAQ');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'en',
            'checked' => true,
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->sticky($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedsuc'), $payload['success']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * Regression test: FAQ_EDIT can be limited to categories. The admin search matches the answer
     * text of drafts, so an editor restricted to category 1 must not get a hit for a draft in
     * category 2 — otherwise the search tells them which words that draft contains (CWE-863).
     *
     * @throws \Exception
     */
    public function testSearchDropsDraftsOutsideTheEditScopeOfTheUser(): void
    {
        $this->seedFaqRecord(categoryId: 1, faqId: 95001, question: 'IN-SCOPE-MARKER draft');
        $this->seedFaqRecord(categoryId: 2, faqId: 95002, question: 'OUT-OF-SCOPE-MARKER draft');
        $this->seedSharedFaqRows(95001);
        $this->seedSharedFaqRows(95002);
        // Both categories are open to every reader, so only the edit scope can drop the second draft.
        $this->grantCategoryAccess($this->configuration->getDb(), 1);
        $this->grantCategoryAccess($this->configuration->getDb(), 2);
        $this->dbHandle->query("UPDATE faqdata SET content = 'The salarymarker answer' WHERE id IN (95001, 95002)");
        $this->seedStoredUserWithUnrestrictedReadRight(42);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'search' => 'salarymarker',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerWithAllowedCategories($session, [1]));

        $response = $controller->search($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->removeCsrfCookie('pmf-csrf-token');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['IN-SCOPE-MARKER draft'], array_column($payload['success'], 'question'));
        self::assertStringEndsWith('admin/faq/edit/95001/en', $payload['success'][0]['adminUrl']);
    }

    /**
     * The search result review resolves the FAQ read right from the stored account, not from the
     * permission mock. Without a stored grant every hit is dropped there, and a test about the
     * edit scope would pass for the wrong reason.
     */
    private function seedStoredUserWithUnrestrictedReadRight(int $userId): void
    {
        $database = $this->configuration->getDb();
        $database->query(sprintf(
            'INSERT INTO faquser (user_id, login, account_status, is_superadmin, auth_source)'
            . " VALUES (%d, 'scoped-editor', 'active', 0, 'local')",
            $userId,
        ));
        $database->query(sprintf(
            'INSERT INTO faquser_right (user_id, right_id) SELECT %d, right_id FROM faqright WHERE name = \'%s\'',
            $userId,
            PermissionType::FAQS_VIEW->value,
        ));
    }

    /**
     * @throws \Exception
     */
    public function testSearchReturnsBadRequestWhenSearchStringIsBlankWithValidCsrf(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'search' => '   ',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->search($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsSuccessWithValidCsrf(): void
    {
        $this->seedFaqRecord(question: 'Deletable FAQ');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqId' => 1,
            'faqLanguage' => 'en',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_delsuc'), $payload['success']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * A FAQ that is not translated into the requested language has no category
     * relation in that language, so the category guard sees an empty list and passes.
     * The delete must stop at the missing translation: the rows keyed by the record id
     * alone are shared with the translations the caller may not touch.
     *
     * @throws \Exception
     */
    public function testDeleteReturnsNotFoundForALanguageTheFaqIsNotTranslatedInto(): void
    {
        $this->seedFaqRecord(language: 'fr', question: 'Seulement en français');
        $this->seedSharedFaqRows(1);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqId' => 1,
            'faqLanguage' => 'en',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_delfail'), $payload['error']);
        self::assertSame('draft', $this->getPersistedFaqStatus(1, 'fr'));
        self::assertSame(1, $this->countRows('faqdata_user', 'record_id', 1));
        self::assertSame(1, $this->countRows('faqdata_tags', 'record_id', 1));
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testSaveOrderOfStickyFaqsReturnsSuccessWithValidCsrf(): void
    {
        foreach ([5, 3, 1] as $faqId) {
            $this->seedFaqRecord(faqId: $faqId);
        }

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('order-stickyfaqs');
        $this->setCsrfCookie('order-stickyfaqs', $csrfToken);

        foreach ([5, 3, 1] as $faqId) {
            $this->seedFaqRecord(faqId: $faqId);
        }

        $adminFaq = $this->createMock(FaqAdministration::class);
        $adminFaq->expects($this->once())->method('setStickyFaqOrder')->with([5, 3, 1], 42, [-1])->willReturn(true);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [5, 3, 1],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createControllerWithAdminFaq($adminFaq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->saveOrderOfStickyFaqs($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
        $this->removeCsrfCookie('order-stickyfaqs');
    }

    /**
     * @throws \Exception
     */
    public function testSaveOrderOfStickyFaqsReturnsUnauthorizedForInaccessibleFaqs(): void
    {
        foreach ([5, 3, 1] as $faqId) {
            $this->seedFaqRecord(faqId: $faqId);
        }

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('order-stickyfaqs');
        $this->setCsrfCookie('order-stickyfaqs', $csrfToken);

        foreach ([5, 3, 1] as $faqId) {
            $this->seedFaqRecord(faqId: $faqId);
        }

        $adminFaq = $this->createMock(FaqAdministration::class);
        $adminFaq->expects($this->once())->method('setStickyFaqOrder')->with([5, 3, 1], 42, [-1])->willReturn(false);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [5, 3, 1],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createControllerWithAdminFaq($adminFaq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->saveOrderOfStickyFaqs($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
        $this->removeCsrfCookie('order-stickyfaqs');
    }

    public function testSaveOrderOfStickyFaqsReturnsForbiddenForAnFaqOutsideTheCategoryScope(): void
    {
        $this->seedFaqRecord(categoryId: 666);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('order-stickyfaqs');
        $this->setCsrfCookie('order-stickyfaqs', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
        ], JSON_THROW_ON_ERROR));

        $adminFaq = $this->createMock(FaqAdministration::class);
        $adminFaq->expects($this->never())->method('setStickyFaqOrder');

        $controller = $this->createControllerWithAdminFaq($adminFaq);
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for category 666 in language "en".');
        $controller->saveOrderOfStickyFaqs($request);
    }

    public function testSaveOrderOfStickyFaqsSavesTheOrderOfFaqsInsideTheCategoryScope(): void
    {
        $this->seedFaqRecord(categoryId: 1, faqId: 1);
        $this->seedFaqRecord(categoryId: 1, faqId: 2);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('order-stickyfaqs');
        $this->setCsrfCookie('order-stickyfaqs', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [2, 1],
        ], JSON_THROW_ON_ERROR));

        $adminFaq = $this->createMock(FaqAdministration::class);
        $adminFaq->expects($this->once())->method('setStickyFaqOrder')->with([2, 1], 42, [-1])->willReturn(true);

        $controller = $this->createControllerWithAdminFaq($adminFaq);
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne($session));

        self::assertSame(Response::HTTP_OK, $controller->saveOrderOfStickyFaqs($request)->getStatusCode());
        $this->removeCsrfCookie('order-stickyfaqs');
    }

    public function testSaveOrderOfStickyFaqsStillAnswersAnEmptyListForARestrictedUser(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('order-stickyfaqs');
        $this->setCsrfCookie('order-stickyfaqs', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [],
        ], JSON_THROW_ON_ERROR));

        $adminFaq = $this->createMock(FaqAdministration::class);
        $adminFaq->expects($this->once())->method('setStickyFaqOrder')->with([], 42, [-1])->willReturn(true);

        $controller = $this->createControllerWithAdminFaq($adminFaq);
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne($session));

        self::assertSame(Response::HTTP_OK, $controller->saveOrderOfStickyFaqs($request)->getStatusCode());
        $this->removeCsrfCookie('order-stickyfaqs');
    }

    /**
     * @throws \Exception
     */
    public function testImportReturnsBadRequestWhenNoFileSubmittedForAuthenticatedUser(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->import(new Request());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Bad request: There is no file submitted.', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testImportReturnsUnauthorizedForInvalidCsrfWithSubmittedFile(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'pmf-faq-import-');
        self::assertNotFalse($tempFile);
        $this->temporaryFiles[] = $tempFile;
        file_put_contents($tempFile, "question,answer\nQ,A\n");
        $uploadedFile = new UploadedFile($tempFile, 'faq.csv', null, null, true);

        $request = new Request([], ['csrf' => 'invalid-token'], [], [], ['file' => $uploadedFile]);
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->import($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testImportReturnsBadRequestWhenSubmittedFileIsNotCsv(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('importfaqs');
        $this->setCsrfCookie('importfaqs', $csrfToken);

        $tempFile = tempnam(sys_get_temp_dir(), 'pmf-faq-import-');
        self::assertNotFalse($tempFile);
        $this->temporaryFiles[] = $tempFile;
        file_put_contents($tempFile, 'not a csv import');
        $uploadedFile = new UploadedFile($tempFile, 'faq.txt', null, null, true);

        $request = new Request([], ['csrf' => $csrfToken], [], [], ['file' => $uploadedFile]);
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->import($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Bad request: The file is not a CSV file.', $payload['error']);
        $this->removeCsrfCookie('importfaqs');
    }

    /**
     * @throws \Exception
     */
    public function testImportReturnsBadRequestWhenCsvValidationFails(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('importfaqs');
        $this->setCsrfCookie('importfaqs', $csrfToken);

        $tempFile = tempnam(sys_get_temp_dir(), 'pmf-faq-import-');
        self::assertNotFalse($tempFile);
        $this->temporaryFiles[] = $tempFile;
        file_put_contents($tempFile, "1,Question,Answer,keywords,en,Author,author@example.com,true\n");
        $uploadedFile = new UploadedFile($tempFile, 'faq.csv', null, null, true);

        $request = new Request([], ['csrf' => $csrfToken], [], [], ['file' => $uploadedFile]);
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->import($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertFalse($payload['storedAll']);
        self::assertSame(Translation::get('msgCSVFileNotValidated'), $payload['error']);
        $this->removeCsrfCookie('importfaqs');
    }

    /**
     * @throws \Exception
     */
    public function testImportReturnsSuccessForValidCsvFile(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('importfaqs');
        $this->setCsrfCookie('importfaqs', $csrfToken);

        $tempFile = tempnam(sys_get_temp_dir(), 'pmf-faq-import-');
        self::assertNotFalse($tempFile);
        $this->temporaryFiles[] = $tempFile;
        file_put_contents(
            $tempFile,
            "1,Imported question,Imported answer,keywords,en,Author,author@example.com,true,false\n",
        );
        $uploadedFile = new UploadedFile($tempFile, 'faq.csv', null, null, true);

        $request = new Request([], ['csrf' => $csrfToken], [], [], ['file' => $uploadedFile]);
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->import($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['storedAll']);
        self::assertSame(Translation::get('msgImportSuccessful'), $payload['success']);
        $this->removeCsrfCookie('importfaqs');
    }

    /**
     * Import::import() takes the target language from the row, so a language-restricted
     * user must not be able to create out-of-scope records through a CSV upload.
     *
     * @throws \Exception
     */
    public function testImportReturnsForbiddenForRowInRestrictedLanguage(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('importfaqs');
        $this->setCsrfCookie('importfaqs', $csrfToken);

        $tempFile = tempnam(sys_get_temp_dir(), 'pmf-faq-import-');
        self::assertNotFalse($tempFile);
        $this->temporaryFiles[] = $tempFile;
        // Row 2 targets the sentinel forbidden language 'fr'.
        file_put_contents(
            $tempFile,
            "1,Allowed question,Allowed answer,keywords,en,Author,author@example.com,true,false\n"
            . "1,Blocked question,Blocked answer,keywords,fr,Author,author@example.com,true,false\n",
        );
        $uploadedFile = new UploadedFile($tempFile, 'faq.csv', null, null, true);

        $request = new Request([], ['csrf' => $csrfToken], [], [], ['file' => $uploadedFile]);
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->import($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertFalse($payload['storedAll']);
        self::assertSame(['Row 2: no "FAQ_ADD" permission for language "fr".'], $payload['messages']);

        // The whole upload is refused, so the in-scope row must not have been stored either.
        self::assertSame(0, $this->countFaqsWithQuestion('Allowed question'));
        $this->removeCsrfCookie('importfaqs');
    }

    /**
     * @throws \Exception
     */
    public function testImportReturnsForbiddenForRowInRestrictedCategory(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('importfaqs');
        $this->setCsrfCookie('importfaqs', $csrfToken);

        $tempFile = tempnam(sys_get_temp_dir(), 'pmf-faq-import-');
        self::assertNotFalse($tempFile);
        $this->temporaryFiles[] = $tempFile;
        file_put_contents(
            $tempFile,
            "666,Blocked question,Blocked answer,keywords,en,Author,author@example.com,true,false\n",
        );
        $uploadedFile = new UploadedFile($tempFile, 'faq.csv', null, null, true);

        $request = new Request([], ['csrf' => $csrfToken], [], [], ['file' => $uploadedFile]);
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne($session));

        $response = $controller->import($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(['Row 1: no "FAQ_ADD" permission for category 666.'], $payload['messages']);
        $this->removeCsrfCookie('importfaqs');
    }

    /**
     * Column 8 of a CSV row makes the FAQ public at once, so it is a publish decision:
     * a user with faq_add but without faq_publish must not get it past the import.
     *
     * @throws \Exception
     */
    public function testImportReturnsForbiddenForPublishedRowWithoutPublishPermission(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('importfaqs');
        $this->setCsrfCookie('importfaqs', $csrfToken);

        $tempFile = tempnam(sys_get_temp_dir(), 'pmf-faq-import-');
        self::assertNotFalse($tempFile);
        $this->temporaryFiles[] = $tempFile;
        file_put_contents(
            $tempFile,
            "1,Draft question,Draft answer,keywords,en,Author,author@example.com,false,false\n"
            . "1,Published question,Published answer,keywords,en,Author,author@example.com,true,false\n",
        );
        $uploadedFile = new UploadedFile($tempFile, 'faq.csv', null, null, true);

        $request = new Request([], ['csrf' => $csrfToken], [], [], ['file' => $uploadedFile]);
        $controller = $this->createController();
        $controller->setContainer($this->createContainerWithoutPublishPermission($session));

        $response = $controller->import($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertFalse($payload['storedAll']);
        self::assertSame(['Row 2: no "FAQ_PUBLISH" permission to import this row as published.'], $payload['messages']);

        // The whole upload is refused, so the draft row must not have been stored either.
        self::assertSame(0, $this->countFaqsWithQuestion('Draft question'));
        self::assertSame(0, $this->countFaqsWithQuestion('Published question'));
        $this->removeCsrfCookie('importfaqs');
    }

    /**
     * Draft rows are plain creates: the missing publish right must not block them.
     *
     * @throws \Exception
     */
    public function testImportStoresDraftRowsWithoutPublishPermission(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('importfaqs');
        $this->setCsrfCookie('importfaqs', $csrfToken);

        $tempFile = tempnam(sys_get_temp_dir(), 'pmf-faq-import-');
        self::assertNotFalse($tempFile);
        $this->temporaryFiles[] = $tempFile;
        file_put_contents(
            $tempFile,
            "1,Imported draft question,Imported draft answer,keywords,en,Author,author@example.com,false,false\n",
        );
        $uploadedFile = new UploadedFile($tempFile, 'faq.csv', null, null, true);

        $request = new Request([], ['csrf' => $csrfToken], [], [], ['file' => $uploadedFile]);
        $controller = $this->createController();
        $controller->setContainer($this->createContainerWithoutPublishPermission($session));

        $response = $controller->import($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['storedAll']);
        self::assertSame(1, $this->countFaqsWithQuestion('Imported draft question'));
        $this->removeCsrfCookie('importfaqs');
    }

    private function countFaqsWithQuestion(string $question): int
    {
        $result = $this->configuration
            ->getDb()
            ->query(sprintf(
                "SELECT COUNT(*) AS total FROM faqdata WHERE thema = '%s'",
                $this->configuration->getDb()->escape($question),
            ));
        $row = $this->configuration->getDb()->fetchArray($result);

        return (int) ($row['total'] ?? 0);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsForbiddenWhenTargetCategoryIsRestricted(): void
    {
        $this->seedFaqRecord(categoryId: 1, faqId: 1, language: 'en');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'faqId' => 1,
                'solutionId' => 1,
                'revisionId' => 0,
                'question' => 'Updated question?',
                'categories[]' => [666],
                'lang' => 'en',
                'tags' => '',
                'status' => 'published',
                'answer' => 'Updated answer',
                'keywords' => '',
                'author' => 'Author',
                'email' => 'author@example.com',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => 'Updated',
                'date' => '2026-03-08 10:00:00',
                'notes' => '',
                'revision' => 'no',
                'recordDateHandling' => 'keepDate',
                'serpTitle' => '',
                'serpDescription' => '',
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for category 666 in language "en".');
        $controller->update($request);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsForbiddenWhenTargetLanguageIsRestricted(): void
    {
        $this->seedFaqRecord(categoryId: 1, faqId: 1, language: 'en');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'faqId' => 1,
                'solutionId' => 1,
                'revisionId' => 0,
                'question' => 'Updated question?',
                'categories[]' => [1],
                'lang' => 'fr',
                'tags' => '',
                'status' => 'published',
                'answer' => 'Updated answer',
                'keywords' => '',
                'author' => 'Author',
                'email' => 'author@example.com',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => 'Updated',
                'date' => '2026-03-08 10:00:00',
                'notes' => '',
                'revision' => 'no',
                'recordDateHandling' => 'keepDate',
                'serpTitle' => '',
                'serpDescription' => '',
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for language "fr".');
        $controller->update($request);
    }

    /**
     * The ACL and tag rows of an FAQ are shared by all of its translations, so a request for a
     * language the FAQ does not exist in yet must still be checked against the categories of
     * the existing translations.
     *
     * @throws \Exception
     */
    public function testUpdateReturnsForbiddenWhenExistingTranslationIsInRestrictedCategory(): void
    {
        $this->seedFaqRecord(categoryId: 666, faqId: 42, language: 'de');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => $this->buildUpdatePayload($csrfToken, faqId: 42, language: 'en', categories: [1]),
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for category 666 in language "de".');
        $controller->update($request);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsForbiddenWhenExistingTranslationIsInRestrictedLanguage(): void
    {
        $this->seedFaqRecord(categoryId: 1, faqId: 42, language: 'fr');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => $this->buildUpdatePayload($csrfToken, faqId: 42, language: 'en', categories: [1]),
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for language "fr".');
        $controller->update($request);
    }

    /**
     * Naming an allowed category in the request must not make an uncategorized FAQ editable
     * for a category-restricted user.
     *
     * @throws \Exception
     */
    public function testUpdateReturnsForbiddenForUncategorizedFaqWhenUserIsCategoryRestricted(): void
    {
        $this->seedFaqRecord(categoryId: 1, faqId: 77);
        $this->configuration->getDb()->query('DELETE FROM faqcategoryrelations WHERE record_id = 77');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => $this->buildUpdatePayload($csrfToken, faqId: 77, language: 'en', categories: [1]),
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerWithAllowedCategories($session, [1]));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for uncategorized content in language "en".');
        $controller->update($request);
    }

    /**
     * An FAQ id without any translation has no placement to verify. A user whose edit right is
     * restricted must not learn from the answer whether the id exists.
     *
     * @throws \Exception
     */
    public function testUpdateReturnsForbiddenForAnUnknownFaqIdWhenTheRightIsRestricted(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => $this->buildUpdatePayload($csrfToken, faqId: 999999, language: 'en', categories: [1]),
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for FAQ 999999.');
        $controller->update($request);
    }

    /**
     * A category without FAQs asks the publish question for no row; the route declares that
     * question as optional, so the object check listener lets the empty list through.
     *
     * @throws \Exception
     */
    public function testListByCategoryReturnsAnEmptyListForACategoryWithoutFaqs(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $controller->setContainer($container);

        $request = new Request([], [], ['categoryId' => 1, 'language' => 'en']);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $listener = new ObjectCheckListener($container);
        $listener->onKernelController(
            new ControllerEvent($kernel, [$controller, 'listByCategory'], $request, HttpKernelInterface::MAIN_REQUEST),
        );

        $response = $controller->listByCategory($request);
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([], $payload['faqs']);
    }

    /**
     * @param int[] $categories
     * @return array<string, mixed>
     */
    private function buildUpdatePayload(string $csrfToken, int $faqId, string $language, array $categories): array
    {
        return [
            'pmf-csrf-token' => $csrfToken,
            'faqId' => $faqId,
            'solutionId' => 1,
            'revisionId' => 0,
            'question' => 'Updated question?',
            'categories[]' => $categories,
            'lang' => $language,
            'tags' => '',
            'answer' => 'Updated answer',
            'keywords' => '',
            'author' => 'Author',
            'email' => 'author@example.com',
            'userpermission' => 'all',
            'grouppermission' => 'all',
            'changed' => 'Updated',
            'date' => '2026-03-08 10:00:00',
            'notes' => '',
            'revision' => 'no',
            'recordDateHandling' => 'keepDate',
            'serpTitle' => '',
            'serpDescription' => '',
        ];
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsForbiddenWhenFaqIsInRestrictedCategory(): void
    {
        $this->seedFaqRecord(categoryId: 666);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqId' => 1,
            'faqLanguage' => 'en',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_DELETE" permission for category 666 in language "en".');
        $controller->delete($request);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsForbiddenWhenFaqIsInRestrictedLanguage(): void
    {
        $this->seedFaqRecord(categoryId: 1, language: 'fr');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqId' => 1,
            'faqLanguage' => 'fr',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_DELETE" permission for language "fr".');
        $controller->delete($request);
    }

    /**
     * @throws \Exception
     */
    public function testStatusReturnsForbiddenWhenFaqIsInRestrictedCategory(): void
    {
        $this->seedFaqRecord(categoryId: 666);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'en',
            'status' => 'published',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_PUBLISH" permission for category 666 in language "en".');
        $controller->status($request);
    }

    /**
     * @throws \Exception
     */
    public function testStatusReturnsForbiddenWhenLanguageIsRestricted(): void
    {
        $this->seedFaqRecord(categoryId: 1, language: 'fr');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'fr',
            'status' => 'published',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_PUBLISH" permission for language "fr".');
        $controller->status($request);
    }

    /**
     * Publishing without the publish right must fail even when the user otherwise holds
     * FAQ_EDIT and every category/language right — the transition itself is gated.
     *
     * @throws \Exception
     */
    public function testStatusReturnsForbiddenWhenPublishingWithoutPublishPermission(): void
    {
        $this->seedFaqRecord(question: 'Publishable FAQ');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'en',
            'status' => 'published',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createContainerWithoutPublishPermission($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_PUBLISH" permission.');
        $controller->status($request);
    }

    /**
     * Unpublishing without the publish right must also fail — going from Published to any
     * other status is a publication decision, not an ordinary edit.
     *
     * @throws \Exception
     */
    public function testStatusReturnsForbiddenWhenUnpublishingWithoutPublishPermission(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq->method('getStatus')->willReturn(FaqStatus::Published);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'en',
            'status' => 'draft',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createContainerWithoutPublishPermission($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_PUBLISH" permission.');
        $controller->status($request);
    }

    /**
     * A batch status change must validate every FAQ before mutating any of them. When the
     * second FAQ in the batch sits in a category the user has no right in, the request must
     * 403 and the first FAQ — which passed its own check and would previously have already
     * been persisted and index-synced by the time the second one was rejected — must be left
     * completely untouched.
     *
     * @throws \Exception
     */
    public function testStatusRejectsWholeBatchAndLeavesEarlierFaqUnchangedWhenALaterFaqIsForbidden(): void
    {
        $this->seedFaqRecord(categoryId: 1, faqId: 1, question: 'First FAQ');
        $this->seedFaqRecord(categoryId: 666, faqId: 2, question: 'Second FAQ');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1, 2],
            'faqLanguage' => 'en',
            'status' => 'review',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne($session));

        try {
            $controller->status($request);
            self::fail('Expected a ForbiddenException for the restricted second FAQ.');
        } catch (ForbiddenException $exception) {
            self::assertSame(
                'User has no "FAQ_EDIT" permission for category 666 in language "en".',
                $exception->getMessage(),
            );
        } finally {
            $this->removeCsrfCookie('pmf-csrf-token');
        }

        self::assertSame(
            'draft',
            $this->getPersistedFaqStatus(1, 'en'),
            'The first FAQ must stay unchanged once a later FAQ in the same batch is rejected.',
        );
    }

    /**
     * @throws \Exception
     */
    public function testStickyReturnsForbiddenWhenFaqIsInRestrictedCategory(): void
    {
        $this->seedFaqRecord(categoryId: 666);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'en',
            'checked' => true,
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for category 666 in language "en".');
        $controller->sticky($request);
    }

    /**
     * Two grants must not be combined: "German only" from one grant and "category 1 only" from
     * another do not add up to category 2 in English, although each restriction on its own
     * (the category union and the language union) would let the request through.
     *
     * @throws \Exception
     */
    public function testStickyReturnsForbiddenWhenCategoryAndLanguageComeFromDifferentGrants(): void
    {
        $this->seedFaqRecord(categoryId: 2);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'en',
            'checked' => true,
        ], JSON_THROW_ON_ERROR));

        // Stubbed before the helper adds its own scope, so this one answers.
        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('getScopeForRight')
            ->willReturn(RightScope::ofGrants(new RightGrant(languages: ['de']), new RightGrant([1])));

        $adminFaq = $this->createMock(FaqAdministration::class);
        $adminFaq->expects($this->never())->method('updateRecordFlag');

        $controller = $this->createControllerWithAdminFaq($adminFaq);
        $controller->setContainer($this->createAuthenticatedContainerWithAllowedCategories(
            $session,
            null,
            $permission,
        ));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for category 2 in language "en".');
        $controller->sticky($request);
    }

    /**
     * @throws \Exception
     */
    public function testStickyReturnsForbiddenWhenLanguageIsRestricted(): void
    {
        $this->seedFaqRecord(categoryId: 1, language: 'fr');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'fr',
            'checked' => true,
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for language "fr".');
        $controller->sticky($request);
    }

    /**
     * @throws \Exception
     */
    public function testListPermissionsReturnsForbiddenWhenFaqIsInRestrictedCategory(): void
    {
        $this->seedFaqRecord(categoryId: 666);
        $this->seedSharedFaqRows(1);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne());

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for category 666 in language "en".');
        $controller->listPermissions(new Request([], [], ['faqId' => 1]));
    }

    /**
     * @throws \Exception
     */
    public function testListPermissionsReturnsForbiddenWhenFaqIsInRestrictedLanguage(): void
    {
        $this->seedFaqRecord(language: 'fr');

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne());

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for language "fr".');
        $controller->listPermissions(new Request([], [], ['faqId' => 1]));
    }

    /**
     * @throws \Exception
     */
    public function testListPermissionsReturnsForbiddenForMissingFaqWhenUserIsRestricted(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne());

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for FAQ 4711.');
        $controller->listPermissions(new Request([], [], ['faqId' => 4711]));
    }

    /**
     * The permissions belong to the record and apply to every translation of it, so the editor
     * of one translation does not read them while another translation lies outside the scope.
     *
     * @throws \Exception
     */
    public function testListPermissionsReturnsForbiddenWhenOnlyOneTranslationIsInScope(): void
    {
        $this->seedFaqRecord(categoryId: 666, language: 'fr');
        $this->seedFaqRecord(categoryId: 1, language: 'en');
        $this->seedSharedFaqRows(1);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne());

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for category 666');
        $controller->listPermissions(new Request([], [], ['faqId' => 1]));
    }

    /**
     * @throws \Exception
     */
    public function testSaveOrderOfStickyFaqsReturnsForbiddenWhenAFaqIsInRestrictedCategory(): void
    {
        $this->seedFaqRecord(categoryId: 1, faqId: 1);
        $this->seedFaqRecord(categoryId: 666, faqId: 2);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('order-stickyfaqs');
        $this->setCsrfCookie('order-stickyfaqs', $csrfToken);

        $adminFaq = $this->createMock(FaqAdministration::class);
        $adminFaq->expects($this->never())->method('setStickyFaqOrder');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [2, 1],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createControllerWithAdminFaq($adminFaq);
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne($session));

        try {
            $controller->saveOrderOfStickyFaqs($request);
            self::fail('Expected a ForbiddenException for the FAQ outside the edit scope.');
        } catch (ForbiddenException $exception) {
            self::assertSame(
                'User has no "FAQ_EDIT" permission for category 666 in language "en".',
                $exception->getMessage(),
            );
        } finally {
            $this->removeCsrfCookie('order-stickyfaqs');
        }
    }

    /**
     * @throws \Exception
     */
    public function testSaveOrderOfStickyFaqsReturnsSuccessWhenEveryFaqIsInScope(): void
    {
        $this->seedFaqRecord(categoryId: 1, faqId: 1);
        $this->seedFaqRecord(categoryId: 1, faqId: 2);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('order-stickyfaqs');
        $this->setCsrfCookie('order-stickyfaqs', $csrfToken);

        $adminFaq = $this->createMock(FaqAdministration::class);
        $adminFaq->expects($this->once())->method('setStickyFaqOrder')->with([2, 1], 42, [-1])->willReturn(true);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [2, 1],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createControllerWithAdminFaq($adminFaq);
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne($session));

        $response = $controller->saveOrderOfStickyFaqs($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('order-stickyfaqs');
    }

    /**
     * @throws \Exception
     */
    public function testListByCategoryReturnsForbiddenForRestrictedCategory(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne());

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for category 666 in language "en".');
        $controller->listByCategory(new Request([], [], ['categoryId' => 666, 'language' => 'en']));
    }

    /**
     * @throws \Exception
     */
    public function testListByCategoryReturnsForbiddenForRestrictedLanguage(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for language "fr".');
        $controller->listByCategory(new Request([], [], ['categoryId' => 1, 'language' => 'fr']));
    }

    /**
     * isAllowedToTranslate must combine category and language restrictions
     * with AND: a user allowed to translate category 1 but not language 'en'
     * must not be reported as allowed to translate.
     *
     * @throws \Exception
     */
    public function testListByCategoryIsAllowedToTranslateCombinesCategoryAndLanguage(): void
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission->method('getScopeForRight')->willReturnCallback(static fn(
            int $userId,
            mixed $right,
        ): RightScope => (
            $right === PermissionType::FAQ_TRANSLATE->value
                ? RightScope::ofGrants(new RightGrant(languages: ['de']))
                : RightScope::unrestricted()
        ));

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

        $session = new Session(new MockArraySessionStorage());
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

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->listByCategory(new Request([], [], ['categoryId' => 1, 'language' => 'en']));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertFalse($payload['isAllowedToTranslate']);
    }

    private function seedOrphanedFaqRecord(int $faqId = 1, string $language = 'en'): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, email, comment, updated, date_start, date_end)
             VALUES (%d, '%s', %d, 0, 'draft', 0, '', 'Orphaned FAQ', 'Answer', 'Admin', 'admin@example.com', 'y', '20260301120000', '00000000000000', '99991231235959')",
                $faqId,
                $language,
                $faqId + 1000,
            ));

        // Intentionally no faqcategoryrelations row — this is the orphaned-FAQ case.
    }

    /**
     * A category-restricted user must be denied when attempting to delete an
     * orphaned FAQ (one with no category relations), because the guard cannot
     * verify category membership and must err on the side of restriction.
     *
     * @throws \Exception
     */
    public function testDeleteReturnsForbiddenForRestrictedUserWithOrphanedFaq(): void
    {
        $this->seedOrphanedFaqRecord();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqId' => 1,
            'faqLanguage' => 'en',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerWithAllowedCategories($session, [10]));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage(
            'User has no "FAQ_DELETE" permission for uncategorized content in language "en".',
        );
        $controller->delete($request);
    }

    /**
     * An unrestricted user (a scope without category restriction) must
     * succeed when deleting an orphaned FAQ — the guard passes on empty lists
     * only when the right is not category-restricted.
     *
     * @throws \Exception
     */
    public function testDeleteSucceedsForUnrestrictedUserWithOrphanedFaq(): void
    {
        $this->seedOrphanedFaqRecord();

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqId' => 1,
            'faqLanguage' => 'en',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_delsuc'), $payload['success']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    // =====================================================================
    // Read / write / publish matrix
    //
    // Writing and publishing are separate rights: holding edit_faq lets a user change an FAQ,
    // but only faq_publish decides whether it goes live.
    // =====================================================================

    public function testCreateReturnsForbiddenForPublishedFaqWithoutPublishPermission(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = $this->createRequestForNewFaq($csrfToken, status: 'published');

        $controller = $this->createController();
        $controller->setContainer($this->createContainerWithoutPublishPermission($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_PUBLISH" permission.');

        try {
            $controller->create($request);
        } finally {
            $this->removeCsrfCookie('pmf-csrf-token');
        }
    }

    public function testCreateSucceedsForDraftFaqWithoutPublishPermission(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = $this->createRequestForNewFaq($csrfToken, status: 'draft');

        $faq = $this->createMock(Faq::class);
        $faq
            ->expects($this->once())
            ->method('create')
            ->willReturnCallback(
                static fn(\phpMyFAQ\Entity\FaqEntity $faqEntity): \phpMyFAQ\Entity\FaqEntity => $faqEntity->setId(1),
            );

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createContainerWithoutPublishPermission($session));

        $response = $controller->create($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * A present but unsupported status value is a malformed request — it must 400 instead
     * of silently creating a draft; only an absent field falls back to Draft.
     */
    public function testCreateRejectsUnsupportedStatusValue(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = $this->createRequestForNewFaq($csrfToken, status: 'bogus');

        $faq = $this->createMock(Faq::class);
        $faq->expects($this->never())->method('create');

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($request);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * A newly created draft/review FAQ must not become publicly findable via search before
     * its first publish: create() must not index it into Elasticsearch or OpenSearch. No
     * search client is registered on Configuration in this test, so reaching either indexing
     * branch would throw a LogicException when constructing the client wrapper — a clean OK
     * response is proof neither branch ran.
     *
     * @throws \Exception
     */
    public function testCreateDoesNotIndexDraftOrReviewFaqWhenSearchIsEnabled(): void
    {
        self::assertTrue($this->configuration->set('search.enableElasticsearch', true));
        self::assertTrue($this->configuration->set('search.enableOpenSearch', true));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq
            ->expects($this->exactly(2))
            ->method('create')
            ->willReturnCallback(
                static fn(\phpMyFAQ\Entity\FaqEntity $faqEntity): \phpMyFAQ\Entity\FaqEntity => $faqEntity->setId(1),
            );

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        foreach (['draft', 'review'] as $status) {
            $request = $this->createRequestForNewFaq($csrfToken, status: $status);

            $response = $controller->create($request);

            self::assertSame(Response::HTTP_OK, $response->getStatusCode(), 'status: ' . $status);
        }

        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * A newly published FAQ is public content and must be indexed immediately: create() must
     * attempt to index it into Elasticsearch when the created FAQ's status is Published. No
     * Elasticsearch client is registered on Configuration in this test, so the attempt itself
     * surfaces as a LogicException from the client wrapper's constructor.
     *
     * @throws \Exception
     */
    public function testCreateAttemptsToIndexPublishedFaqIntoElasticsearchWhenEnabled(): void
    {
        self::assertTrue($this->configuration->set('search.enableElasticsearch', true));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = $this->createRequestForNewFaq($csrfToken, status: 'published');

        $faq = $this->createMock(Faq::class);
        $faq
            ->expects($this->once())
            ->method('create')
            ->willReturnCallback(
                static fn(\phpMyFAQ\Entity\FaqEntity $faqEntity): \phpMyFAQ\Entity\FaqEntity => $faqEntity->setId(1),
            );

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $this->expectException(\LogicException::class);

        try {
            $controller->create($request);
        } finally {
            $this->removeCsrfCookie('pmf-csrf-token');
        }
    }

    /**
     * The editor omits the "status" field for a user without the publish right, and an absent
     * field must not be read as "draft" — that would unpublish a live FAQ on an ordinary save.
     */
    public function testUpdateKeepsAPublishedFaqLiveWhenTheFieldIsOmitted(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = $this->createRequestForFaqUpdate($csrfToken, status: null);

        $persisted = null;
        $faq = $this->createMock(Faq::class);
        $faq->method('hasTranslation')->willReturn(true);
        $faq->method('getStatus')->willReturn(FaqStatus::Published);
        $faq
            ->expects($this->once())
            ->method('update')
            ->willReturnCallback(static function (\phpMyFAQ\Entity\FaqEntity $faqEntity) use (
                &$persisted,
            ): \phpMyFAQ\Entity\FaqEntity {
                $persisted = $faqEntity;

                return $faqEntity;
            });

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createContainerWithoutPublishPermission($session));

        $response = $controller->update($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertInstanceOf(\phpMyFAQ\Entity\FaqEntity::class, $persisted);
        self::assertSame(
            FaqStatus::Published,
            $persisted->getStatus(),
            'A save without the publish right must not unpublish the FAQ.',
        );
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * Submitting the FAQ's current status is a no-op: it must succeed even without the
     * publish right, because resolveStatusChange() only gates an actual transition.
     */
    public function testUpdateSucceedsWhenSubmittedStatusMatchesTheCurrentStatus(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = $this->createRequestForFaqUpdate($csrfToken, status: 'draft');

        $faq = $this->createMock(Faq::class);
        $faq->method('hasTranslation')->willReturn(true);
        $faq->method('getStatus')->willReturn(FaqStatus::Draft);
        $faq
            ->expects($this->once())
            ->method('update')
            ->willReturnCallback(
                static fn(\phpMyFAQ\Entity\FaqEntity $faqEntity): \phpMyFAQ\Entity\FaqEntity => $faqEntity,
            );

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createContainerWithoutPublishPermission($session));

        $response = $controller->update($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * A present but unsupported status value is a malformed request — it must 400 instead
     * of being silently ignored; only an absent field keeps the stored state.
     */
    public function testUpdateRejectsUnsupportedStatusValue(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = $this->createRequestForFaqUpdate($csrfToken, status: 'PUBLISHED');

        $faq = $this->createMock(Faq::class);
        $faq->method('hasTranslation')->willReturn(true);
        $faq->method('getStatus')->willReturn(FaqStatus::Draft);
        $faq->expects($this->never())->method('update');

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createContainerWithoutPublishPermission($session));

        $response = $controller->update($request);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * Draft to review is an editorial step, not a publication one — the edit right is enough.
     */
    public function testUpdateAllowsDraftToReviewWithoutPublishPermission(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = $this->createRequestForFaqUpdate($csrfToken, status: 'review');

        $persisted = null;
        $faq = $this->createMock(Faq::class);
        $faq->method('hasTranslation')->willReturn(true);
        $faq->method('getStatus')->willReturn(FaqStatus::Draft);
        $faq
            ->expects($this->once())
            ->method('update')
            ->willReturnCallback(static function (\phpMyFAQ\Entity\FaqEntity $faqEntity) use (
                &$persisted,
            ): \phpMyFAQ\Entity\FaqEntity {
                $persisted = $faqEntity;

                return $faqEntity;
            });

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createContainerWithoutPublishPermission($session));

        $response = $controller->update($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertInstanceOf(\phpMyFAQ\Entity\FaqEntity::class, $persisted);
        self::assertSame(FaqStatus::Review, $persisted->getStatus());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    public function testUpdateReturnsForbiddenWhenPublishingWithoutPublishPermission(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = $this->createRequestForFaqUpdate($csrfToken, status: 'published');

        $faq = $this->createMock(Faq::class);
        $faq->method('hasTranslation')->willReturn(true);
        $faq->method('getStatus')->willReturn(FaqStatus::Draft);
        $faq->expects($this->never())->method('update');

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createContainerWithoutPublishPermission($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_PUBLISH" permission.');

        try {
            $controller->update($request);
        } finally {
            $this->removeCsrfCookie('pmf-csrf-token');
        }
    }

    public function testUpdateReturnsForbiddenWhenUnpublishingWithoutPublishPermission(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = $this->createRequestForFaqUpdate($csrfToken, status: 'draft');

        $faq = $this->createMock(Faq::class);
        $faq->method('hasTranslation')->willReturn(true);
        $faq->method('getStatus')->willReturn(FaqStatus::Published);
        $faq->expects($this->never())->method('update');

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createContainerWithoutPublishPermission($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_PUBLISH" permission.');

        try {
            $controller->update($request);
        } finally {
            $this->removeCsrfCookie('pmf-csrf-token');
        }
    }

    /**
     * Review to published is a gated transition; a user holding the publish right may complete it.
     */
    public function testUpdateAllowsReviewToPublishedWithPublishPermission(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = $this->createRequestForFaqUpdate($csrfToken, status: 'published');

        $persisted = null;
        $faq = $this->createMock(Faq::class);
        $faq->method('hasTranslation')->willReturn(true);
        $faq->method('getStatus')->willReturn(FaqStatus::Review);
        $faq
            ->expects($this->once())
            ->method('update')
            ->willReturnCallback(static function (\phpMyFAQ\Entity\FaqEntity $faqEntity) use (
                &$persisted,
            ): \phpMyFAQ\Entity\FaqEntity {
                $persisted = $faqEntity;

                return $faqEntity;
            });

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->update($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertInstanceOf(\phpMyFAQ\Entity\FaqEntity::class, $persisted);
        self::assertSame(FaqStatus::Published, $persisted->getStatus());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * Submitting the FAQ's current status is a no-op that must succeed without the publish
     * right, since transitionRequiresPublishRight() only gates an actual transition.
     *
     * @throws \Exception
     */
    public function testStatusSucceedsWhenSubmittedStatusMatchesTheCurrentStatusWithoutPublishPermission(): void
    {
        $this->seedFaqRecord(question: 'Publishable FAQ');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'en',
            'status' => 'draft',
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createController();
        $controller->setContainer($this->createContainerWithoutPublishPermission($session));

        $response = $controller->status($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedsuc'), $payload['success']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * A user holding every FAQ right except faq_publish: everything that is not publishing has
     * to keep working for them.
     */
    private function createContainerWithoutPublishPermission(Session $session): ContainerInterface
    {
        $writeRights = [
            PermissionType::FAQ_ADD->value,
            PermissionType::FAQ_EDIT->value,
            PermissionType::FAQ_DELETE->value,
            PermissionType::FAQ_TRANSLATE->value,
            PermissionType::FAQS_VIEW->value,
        ];

        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => $userId === 42 && in_array($right, $writeRights, true),
            );
        $permission->method('getScopeForRight')->willReturnCallback(static fn(
            int $userId,
            mixed $right,
        ): RightScope => $userId === 42 && in_array($right, $writeRights, true)
            ? RightScope::unrestricted()
            : RightScope::none());

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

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

    private function createRequestForNewFaq(string $csrfToken, string $status): Request
    {
        return new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'question' => 'New question',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => '',
                'status' => $status,
                'sticky' => 'no',
                'answer' => 'New answer',
                'keywords' => '',
                'author' => 'Author',
                'email' => 'author@example.com',
                'userpermission' => 'all',
                'restricted_users' => [],
                'grouppermission' => 'all',
                'restricted_groups' => [],
                'changed' => '',
                'notes' => '',
                'serpTitle' => '',
                'serpDescription' => '',
                'openQuestionId' => 0,
            ],
        ], JSON_THROW_ON_ERROR));
    }

    private function createRequestForFaqUpdate(string $csrfToken, ?string $status, int $solutionId = 1001): Request
    {
        $data = [
            'pmf-csrf-token' => $csrfToken,
            'faqId' => 1,
            'solutionId' => $solutionId,
            'revisionId' => 0,
            'question' => 'Updated FAQ',
            'categories[]' => 1,
            'lang' => 'en',
            'tags' => '',
            'sticky' => 'no',
            'answer' => 'Updated answer',
            'keywords' => 'updated',
            'author' => 'Author',
            'email' => 'author@example.com',
            'userpermission' => 'all',
            'restricted_users' => [],
            'grouppermission' => 'all',
            'restricted_groups' => [],
            'changed' => 'Updated',
            'notes' => 'Updated notes',
            'revision' => 'no',
            'serpTitle' => '',
            'serpDescription' => '',
        ];

        // A null $status omits the field entirely, which is what the editor sends for a user
        // without the publish right.
        if ($status !== null) {
            $data['status'] = $status;
        }

        return new Request([], [], [], [], [], [], json_encode(['data' => $data], JSON_THROW_ON_ERROR));
    }

    private function setCsrfCookie(string $page, string $token): void
    {
        $_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)] = $token;
    }

    private function removeCsrfCookie(string $page): void
    {
        unset($_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)]);
    }

    /**
     * @throws \Exception
     */
    public function testCreateRejectsABodyWithoutADataObject(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $controller = $this->createControllerWithDependencies();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create(new Request([], [], [], [], [], [], '{"data":"not an object"}'));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('The request body must contain a data object.', $payload['error']);
    }

    /**
     * The row Question::get() returns for an open question.
     *
     * @return array<string, int|string>
     */
    private function openQuestionRow(int $questionId, string $isVisible = 'Y'): array
    {
        return [
            'id' => $questionId,
            'lang' => 'en',
            'username' => 'Asker',
            'email' => 'asker@example.com',
            'category_id' => 1,
            'question' => 'An open question',
            'created' => '20260101120000',
            'is_visible' => $isVisible,
        ];
    }

    /**
     * The open question id used to be trusted as sent: any id closed that question and mailed
     * the "question answered" notice to the address given in the request. An id no question
     * is stored under must close nothing and notify nobody.
     *
     * @throws \Exception
     */
    public function testCreateNeitherClosesNorNotifiesForAnOpenQuestionThatDoesNotExist(): void
    {
        self::assertTrue($this->configuration->set('security.permLevel', 'basic'));
        self::assertTrue($this->configuration->set('records.enableDeleteQuestion', true));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faqEntity = new \phpMyFAQ\Entity\FaqEntity()
            ->setId(655)
            ->setLanguage('en')
            ->setSolutionId(1655)
            ->setStatus(FaqStatus::Published)
            ->setSticky(false)
            ->setQuestion('Answered FAQ')
            ->setAnswer('Answered answer')
            ->setKeywords('answered')
            ->setAuthor('Author')
            ->setEmail('author@example.com')
            ->setComment(true)
            ->setCreatedDate(new \DateTime())
            ->setNotes('');

        $faq = $this->createMock(Faq::class);
        $faq->expects($this->once())->method('create')->willReturn($faqEntity);

        $question = $this->createMock(Question::class);
        $question->expects($this->once())->method('get')->with(999)->willReturn([]);
        $question->expects($this->never())->method('delete');
        $question->expects($this->never())->method('updateQuestionAnswer');

        $questionHistory = $this->createMock(QuestionHistoryRepository::class);
        $questionHistory->expects($this->never())->method('add');

        $notification = $this->createMock(Notification::class);
        $notification->expects($this->never())->method('sendOpenQuestionAnswered');

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'question' => 'Answered FAQ',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => '',
                'status' => 'published',
                'sticky' => 'no',
                'answer' => 'Answered answer',
                'keywords' => 'answered',
                'author' => 'Author',
                'email' => 'author@example.com',
                'comment' => 'y',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => 'Initial import',
                'notes' => '',
                'serpTitle' => '',
                'serpDescription' => '',
                'openQuestionId' => 999,
                'notifyEmail' => 'victim@example.org',
                'notifyUser' => 'Victim',
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createControllerWithDependencies(
            faq: $faq,
            notification: $notification,
            question: $question,
            questionHistory: $questionHistory,
        );
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * A question still waiting for moderation (is_visible = 'N') belongs to the open questions
     * queue, which requires QUESTION_DELETE. A user holding FAQ_ADD only must neither close it
     * nor have its author notified by sending its id along with a new FAQ.
     *
     * @throws \Exception
     */
    public function testCreateNeitherClosesNorNotifiesForAHiddenOpenQuestionWithoutQuestionRight(): void
    {
        self::assertTrue($this->configuration->set('security.permLevel', 'basic'));
        self::assertTrue($this->configuration->set('records.enableDeleteQuestion', true));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faqEntity = new \phpMyFAQ\Entity\FaqEntity()
            ->setId(656)
            ->setLanguage('en')
            ->setSolutionId(1656)
            ->setStatus(FaqStatus::Published)
            ->setSticky(false)
            ->setQuestion('Answered FAQ')
            ->setAnswer('Answered answer')
            ->setKeywords('answered')
            ->setAuthor('Author')
            ->setEmail('author@example.com')
            ->setComment(true)
            ->setCreatedDate(new \DateTime())
            ->setNotes('');

        $faq = $this->createMock(Faq::class);
        $faq->expects($this->once())->method('create')->willReturn($faqEntity);

        $question = $this->createMock(Question::class);
        $question->expects($this->once())->method('get')->with(56)->willReturn($this->openQuestionRow(56, 'N'));
        $question->expects($this->never())->method('delete');
        $question->expects($this->never())->method('updateQuestionAnswer');

        $questionHistory = $this->createMock(QuestionHistoryRepository::class);
        $questionHistory->expects($this->never())->method('add');

        $notification = $this->createMock(Notification::class);
        $notification->expects($this->never())->method('sendOpenQuestionAnswered');

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'question' => 'Answered FAQ',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => '',
                'status' => 'published',
                'sticky' => 'no',
                'answer' => 'Answered answer',
                'keywords' => 'answered',
                'author' => 'Author',
                'email' => 'author@example.com',
                'comment' => 'y',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => 'Initial import',
                'notes' => '',
                'serpTitle' => '',
                'serpDescription' => '',
                'openQuestionId' => 56,
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createControllerWithDependencies(
            faq: $faq,
            notification: $notification,
            question: $question,
            questionHistory: $questionHistory,
        );
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * The permissions of a FAQ are requested by id; the route lost its placeholder when the
     * routes moved to attributes, so the handler could never receive one.
     */
    public function testListPermissionsRouteCarriesTheFaqId(): void
    {
        $attributes = new \ReflectionMethod(FaqController::class, 'listPermissions')->getAttributes(
            \Symfony\Component\Routing\Attribute\Route::class,
        );

        self::assertCount(1, $attributes);
        self::assertSame('faq/permissions/{faqId}', $attributes[0]->newInstance()->path);
    }

    /**
     * Failing history recording and failing notifications are logged, never surfaced: the FAQ
     * has already been created at that point.
     *
     * @throws \Exception
     */
    public function testCreateLogsFailedHistoryRecordingAndNotificationsInsteadOfFailing(): void
    {
        self::assertTrue($this->configuration->set('security.permLevel', 'basic'));
        self::assertTrue($this->configuration->set('records.enableDeleteQuestion', false));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faqEntity = new \phpMyFAQ\Entity\FaqEntity()
            ->setId(654)
            ->setLanguage('en')
            ->setSolutionId(1654)
            ->setStatus(FaqStatus::Published)
            ->setSticky(false)
            ->setQuestion('Answered FAQ')
            ->setAnswer('Answered answer')
            ->setKeywords('answered')
            ->setAuthor('Author')
            ->setEmail('author@example.com')
            ->setComment(true)
            ->setCreatedDate(new \DateTime())
            ->setNotes('');

        $faq = $this->createMock(Faq::class);
        $faq->expects($this->once())->method('create')->willReturn($faqEntity);

        $question = $this->createMock(Question::class);
        $question->expects($this->once())->method('get')->with(56)->willReturn($this->openQuestionRow(56));
        $question->expects($this->once())->method('updateQuestionAnswer')->with(56, 654, 1);

        $questionHistory = $this->createMock(QuestionHistoryRepository::class);
        $questionHistory
            ->expects($this->once())
            ->method('add')
            ->willThrowException(new \InvalidArgumentException('history table missing'));

        $notification = $this->createMock(Notification::class);
        $notification
            ->expects($this->once())
            ->method('sendOpenQuestionAnswered')
            ->with('asker@example.com', 'Asker', $this->stringContains('/content/1/654/en/'))
            ->willThrowException(new \phpMyFAQ\Core\Exception('mail server down'));
        $notification
            ->expects($this->once())
            ->method('sendNewFaqAdded')
            ->willThrowException(new \phpMyFAQ\Core\Exception('mail server still down'));

        $request = new Request(
            [],
            [],
            [],
            [],
            [],
            [],
            json_encode(
                [
                    'data' => [
                        'pmf-csrf-token' => $csrfToken,
                        'question' => 'Answered FAQ',
                        'categories[]' => 1,
                        'lang' => 'en',
                        'tags' => '',
                        'status' => 'published',
                        'sticky' => 'no',
                        'answer' => 'Answered answer',
                        'keywords' => 'answered',
                        'author' => 'Author',
                        'email' => 'author@example.com',
                        'comment' => 'y',
                        'userpermission' => 'restricted',
                        'restricted_users' => [],
                        'grouppermission' => 'restricted',
                        'restricted_groups' => [],
                        'changed' => 'Initial import',
                        'notes' => '',
                        'serpTitle' => '',
                        'serpDescription' => '',
                        'openQuestionId' => 56,
                        // Recipient and name come from the stored question, never from the request.
                        'notifyEmail' => 'someone-else@example.org',
                        'notifyUser' => 'Someone Else',
                    ],
                ],
                JSON_THROW_ON_ERROR,
            ),
        );

        $controller = $this->createControllerWithDependencies(
            faq: $faq,
            notification: $notification,
            question: $question,
            questionHistory: $questionHistory,
        );
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedsuc'), $payload['success']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * Registers a mocked OpenSearch client on the configuration and enables the engine.
     */
    private function enableOpenSearch(): \OpenSearch\Client&\PHPUnit\Framework\MockObject\MockObject
    {
        $client = $this->createMock(\OpenSearch\Client::class);
        $openSearchConfiguration = $this->createStub(\phpMyFAQ\Configuration\OpenSearchConfiguration::class);
        $openSearchConfiguration->method('getIndex')->willReturn('phpmyfaq-test');

        $this->configuration->setOpenSearch($client);
        $this->configuration->setOpenSearchConfig($openSearchConfiguration);
        self::assertTrue($this->configuration->set('search.enableOpenSearch', true));

        return $client;
    }

    /**
     * @throws \Exception
     */
    public function testCreateIndexesAPublishedFaqIntoOpenSearch(): void
    {
        $client = $this->enableOpenSearch();
        $client
            ->expects($this->once())
            ->method('index')
            ->with($this->callback(
                static fn(array $params): bool => (
                    $params['index'] === 'phpmyfaq-test'
                    && $params['body']['id'] === 1
                    && $params['body']['question'] === 'New question'
                    && $params['body']['content_type'] === 'faq'
                ),
            ))
            ->willReturn(['result' => 'created']);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq
            ->expects($this->once())
            ->method('create')
            ->willReturnCallback(
                static fn(\phpMyFAQ\Entity\FaqEntity $faqEntity): \phpMyFAQ\Entity\FaqEntity => $faqEntity->setId(1),
            );

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($this->createRequestForNewFaq($csrfToken, status: 'published'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testUpdateUpsertsAPublishedFaqInOpenSearch(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');
        $client = $this->enableOpenSearch();
        $client->expects($this->never())->method('delete');
        $client->expects($this->never())->method('update');
        $client
            ->expects($this->once())
            ->method('index')
            ->with($this->callback(
                static fn(array $params): bool => (
                    $params['id'] === '1001'
                    && $params['body']['question'] === 'Updated FAQ'
                ),
            ))
            ->willReturn(['result' => 'created']);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq->method('hasTranslation')->willReturn(true);
        $faq->method('getStatus')->willReturn(FaqStatus::Published);
        $faq->expects($this->once())->method('getSolutionIdFromId')->with(1, 'en')->willReturn(1001);
        $faq->expects($this->once())->method('update')->willReturnArgument(0);

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->update($this->createRequestForFaqUpdate($csrfToken, status: 'published'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRemovesAnUnpublishedFaqFromOpenSearch(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');
        $client = $this->enableOpenSearch();
        $client->expects($this->never())->method('index');
        $client
            ->expects($this->once())
            ->method('delete')
            ->with(['index' => 'phpmyfaq-test', 'id' => '1001'])
            ->willReturn(['result' => 'deleted']);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq->method('hasTranslation')->willReturn(true);
        $faq->method('getStatus')->willReturn(FaqStatus::Published);
        $faq->expects($this->once())->method('getSolutionIdFromId')->with(1, 'en')->willReturn(1001);
        $faq->expects($this->once())->method('update')->willReturnArgument(0);

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->update($this->createRequestForFaqUpdate($csrfToken, status: 'draft'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testStatusPublishUpsertsTheLanguageScopedDocumentInOpenSearch(): void
    {
        $this->seedFaqRecord(question: 'Publishable FAQ');
        $client = $this->enableOpenSearch();
        $client->expects($this->never())->method('update');
        $client
            ->expects($this->once())
            ->method('index')
            ->with($this->callback(
                static fn(array $params): bool => (
                    $params['id'] === '1001'
                    && $params['body']['question'] === 'Publishable FAQ'
                    && $params['body']['lang'] === 'en'
                ),
            ))
            ->willReturn(['result' => 'created']);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq->method('getStatus')->willReturn(FaqStatus::Review);
        $faq->method('getSolutionIdFromId')->willReturn(1001);
        $englishRow = $this->configuration
            ->getDb()
            ->query("SELECT 'Publishable FAQ' AS thema, 'Answer' AS content, '' AS keywords");
        self::assertNotFalse($englishRow);
        $faq->method('getFaqResult')->willReturn($englishRow);

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->status(new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'en',
            'status' => 'published',
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * Registers an Elasticsearch client whose transport talks to a mocked PSR-18 HTTP client
     * (the client class is final) and enables the engine.
     */
    private function enableElasticsearch(): \Psr\Http\Client\ClientInterface&\PHPUnit\Framework\MockObject\MockObject
    {
        $httpClient = $this->createMock(\Psr\Http\Client\ClientInterface::class);
        $nodePool = $this->createStub(\Elastic\Transport\NodePool\NodePoolInterface::class);
        $nodePool->method('nextNode')->willReturn(new \Elastic\Transport\NodePool\Node('http://localhost:9200'));

        $clientClass = new \ReflectionClass(\Elastic\Elasticsearch\Client::class);
        $client = $clientClass->newInstanceWithoutConstructor();
        $clientClass->getProperty('namespace')->setValue($client, []);
        $clientClass->getProperty('transport')->setValue(
            $client,
            new \Elastic\Transport\Transport($httpClient, $nodePool, new \Psr\Log\NullLogger()),
        );
        $clientClass->getProperty('logger')->setValue($client, new \Psr\Log\NullLogger());
        $clientClass->getProperty('responseException')->setValue($client, true);
        $clientClass->getProperty('elasticMetaHeader')->setValue($client, false);
        $clientClass->getProperty('async')->setValue($client, false);

        $elasticsearchConfiguration = $this->createStub(\phpMyFAQ\Configuration\ElasticsearchConfiguration::class);
        $elasticsearchConfiguration->method('getIndex')->willReturn('phpmyfaq-test');

        $this->configuration->setElasticsearch($client);
        $this->configuration->setElasticsearchConfig($elasticsearchConfiguration);
        self::assertTrue($this->configuration->set('search.enableElasticsearch', true));

        return $httpClient;
    }

    private function elasticsearchResponse(int $statusCode, array $body): \GuzzleHttp\Psr7\Response
    {
        return new \GuzzleHttp\Psr7\Response(
            $statusCode,
            ['Content-Type' => 'application/json', 'X-Elastic-Product' => 'Elasticsearch'],
            json_encode($body, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @throws \Exception
     */
    public function testCreateIndexesAPublishedFaqIntoElasticsearch(): void
    {
        $httpClient = $this->enableElasticsearch();
        $httpClient
            ->expects($this->once())
            ->method('sendRequest')
            ->with($this->callback(static function (\Psr\Http\Message\RequestInterface $request): bool {
                $body = json_decode((string) $request->getBody(), true);

                return (
                    $request->getMethod() === 'PUT'
                    && $request->getUri()->getPath() === '/phpmyfaq-test/_doc/1'
                    && $body['question'] === 'New question'
                    && $body['content_type'] === 'faq'
                );
            }))
            ->willReturn($this->elasticsearchResponse(201, ['result' => 'created']));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq
            ->expects($this->once())
            ->method('create')
            ->willReturnCallback(
                static fn(\phpMyFAQ\Entity\FaqEntity $faqEntity): \phpMyFAQ\Entity\FaqEntity => $faqEntity
                    ->setId(1)
                    ->setSolutionId(1),
            );

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($this->createRequestForNewFaq($csrfToken, status: 'published'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testUpdateUpsertsAPublishedFaqInElasticsearch(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');
        $httpClient = $this->enableElasticsearch();
        $httpClient
            ->expects($this->once())
            ->method('sendRequest')
            ->with($this->callback(static function (\Psr\Http\Message\RequestInterface $request): bool {
                $body = json_decode((string) $request->getBody(), true);

                return (
                    $request->getMethod() === 'PUT'
                    && $request->getUri()->getPath() === '/phpmyfaq-test/_doc/1001'
                    && $body['question'] === 'Updated FAQ'
                );
            }))
            ->willReturn($this->elasticsearchResponse(200, ['result' => 'created']));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq->method('hasTranslation')->willReturn(true);
        $faq->method('getStatus')->willReturn(FaqStatus::Published);
        $faq->expects($this->once())->method('getSolutionIdFromId')->with(1, 'en')->willReturn(1001);
        $faq->expects($this->once())->method('update')->willReturnArgument(0);

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->update($this->createRequestForFaqUpdate($csrfToken, status: 'published'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRemovesAnUnpublishedFaqFromElasticsearch(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');
        $httpClient = $this->enableElasticsearch();
        $httpClient
            ->expects($this->once())
            ->method('sendRequest')
            ->with($this->callback(
                static fn(\Psr\Http\Message\RequestInterface $request): bool => (
                    $request->getMethod() === 'DELETE'
                    && $request->getUri()->getPath() === '/phpmyfaq-test/_doc/1001'
                ),
            ))
            ->willReturn($this->elasticsearchResponse(200, ['result' => 'deleted']));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq->method('hasTranslation')->willReturn(true);
        $faq->method('getStatus')->willReturn(FaqStatus::Published);
        $faq->expects($this->once())->method('getSolutionIdFromId')->with(1, 'en')->willReturn(1001);
        $faq->expects($this->once())->method('update')->willReturnArgument(0);

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->update($this->createRequestForFaqUpdate($csrfToken, status: 'draft'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * The solution id is the document id in the search engines. A client-supplied value must be
     * ignored: with it, an editor could delete the search document of any FAQ, including one
     * outside the editor's category and language scope, by saving an own draft FAQ.
     *
     * @throws \Exception
     */
    public function testUpdateIgnoresTheRequestSolutionIdWhenRemovingAnUnpublishedFaqFromOpenSearch(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');
        $client = $this->enableOpenSearch();
        $client->expects($this->never())->method('index');
        $client
            ->expects($this->once())
            ->method('delete')
            ->with(['index' => 'phpmyfaq-test', 'id' => '1001'])
            ->willReturn(['result' => 'deleted']);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq->method('hasTranslation')->willReturn(true);
        $faq->method('getStatus')->willReturn(FaqStatus::Draft);
        $faq->expects($this->once())->method('getSolutionIdFromId')->with(1, 'en')->willReturn(1001);
        $faq
            ->expects($this->once())
            ->method('update')
            ->with($this->callback(static function (\phpMyFAQ\Entity\FaqEntity $faqEntity): bool {
                self::assertSame(1001, $faqEntity->getSolutionId());
                return true;
            }))
            ->willReturnArgument(0);

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->update($this->createRequestForFaqUpdate($csrfToken, status: null, solutionId: 1042));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * Same for the upsert: a client-supplied solution id must not let an editor overwrite
     * another FAQ's search document, or plant one under an id no FAQ owns.
     *
     * @throws \Exception
     */
    public function testUpdateIgnoresTheRequestSolutionIdWhenUpsertingAPublishedFaqInElasticsearch(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');
        $httpClient = $this->enableElasticsearch();
        $httpClient
            ->expects($this->once())
            ->method('sendRequest')
            ->with($this->callback(static function (\Psr\Http\Message\RequestInterface $request): bool {
                $body = json_decode((string) $request->getBody(), true);

                return (
                    $request->getMethod() === 'PUT'
                    && $request->getUri()->getPath() === '/phpmyfaq-test/_doc/1001'
                    && $body['id'] === 1
                );
            }))
            ->willReturn($this->elasticsearchResponse(200, ['result' => 'updated']));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq->method('hasTranslation')->willReturn(true);
        $faq->method('getStatus')->willReturn(FaqStatus::Published);
        $faq->expects($this->once())->method('getSolutionIdFromId')->with(1, 'en')->willReturn(1001);
        $faq->expects($this->once())->method('update')->willReturnArgument(0);

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->update($this->createRequestForFaqUpdate(
            $csrfToken,
            status: 'published',
            solutionId: 999999,
        ));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * Regression guard for the editor save returning 500 with OpenSearch enabled: the FAQ is
     * written before the search document is synced, so whatever the engine answers (a
     * rejected document, an engine that is not running) must not turn the save into an error.
     *
     * @throws \Exception
     */
    public function testUpdateStillSucceedsWhenOpenSearchRejectsTheDocument(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');
        $client = $this->enableOpenSearch();
        $client
            ->expects($this->once())
            ->method('index')
            ->willThrowException(new \OpenSearch\Exception\NotFoundHttpException('no such index [phpmyfaq-test]'));

        $response = $this->updatePublishedFaqWithSearchEngineEnabled();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(Translation::get('ad_entry_savedsuc'), $payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateStillSucceedsWhenOpenSearchIsUnreachable(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');
        $client = $this->enableOpenSearch();
        $client->expects($this->once())->method('index')->willThrowException($this->searchNetworkException());

        $response = $this->updatePublishedFaqWithSearchEngineEnabled();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testUpdateStillSucceedsWhenElasticsearchIsUnreachable(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');
        $httpClient = $this->enableElasticsearch();
        $httpClient->expects($this->once())->method('sendRequest')->willThrowException($this->searchNetworkException());

        $response = $this->updatePublishedFaqWithSearchEngineEnabled();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testStatusPublishStillSucceedsWhenOpenSearchIsUnreachable(): void
    {
        $this->seedFaqRecord(question: 'Publishable FAQ');
        $client = $this->enableOpenSearch();
        $client->expects($this->once())->method('index')->willThrowException($this->searchNetworkException());

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq->method('getStatus')->willReturn(FaqStatus::Draft);
        $faq->method('getSolutionIdFromId')->willReturn(1001);
        $englishRow = $this->configuration
            ->getDb()
            ->query("SELECT 'Publishable FAQ' AS thema, 'Answer' AS content, '' AS keywords");
        self::assertNotFalse($englishRow);
        $faq->method('getFaqResult')->willReturn($englishRow);

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->status(new Request([], [], [], [], [], [], json_encode([
            'csrf' => $csrfToken,
            'faqIds' => [1],
            'faqLanguage' => 'en',
            'status' => 'published',
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * Saves the seeded FAQ as published through the update endpoint with a search engine
     * already registered on the configuration.
     */
    private function updatePublishedFaqWithSearchEngineEnabled(): Response
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createMock(Faq::class);
        $faq->method('hasTranslation')->willReturn(true);
        $faq->method('getStatus')->willReturn(FaqStatus::Published);
        $faq->expects($this->once())->method('getSolutionIdFromId')->with(1, 'en')->willReturn(1001);
        $faq->expects($this->once())->method('update')->willReturnArgument(0);

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->update($this->createRequestForFaqUpdate($csrfToken, status: 'published'));
        $this->removeCsrfCookie('pmf-csrf-token');

        return $response;
    }

    /**
     * What a PSR-18 HTTP client throws when the search engine cannot be reached.
     */
    private function searchNetworkException(): \Psr\Http\Client\NetworkExceptionInterface
    {
        return new class('Connection refused') extends \RuntimeException implements
            \Psr\Http\Client\NetworkExceptionInterface {
            public function getRequest(): \Psr\Http\Message\RequestInterface
            {
                return new \GuzzleHttp\Psr7\Request('PUT', '/phpmyfaq-test/_doc/1001');
            }
        };
    }

    /**
     * @throws \Exception
     */
    public function testCreateKeepsTheHtmlOfTheAnswer(): void
    {
        self::assertTrue($this->configuration->set('security.permLevel', 'basic'));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faqEntity = new \phpMyFAQ\Entity\FaqEntity()
            ->setId(123)
            ->setLanguage('en')
            ->setSolutionId(1123)
            ->setStatus(FaqStatus::Published)
            ->setSticky(false)
            ->setQuestion('Created FAQ')
            ->setAnswer('Created answer')
            ->setKeywords('created')
            ->setAuthor('Author')
            ->setEmail('author@example.com')
            ->setComment(true)
            ->setCreatedDate(new \DateTime())
            ->setNotes('');

        $faq = $this->createMock(Faq::class);
        $faq
            ->expects($this->once())
            ->method('create')
            ->with($this->callback(static function (\phpMyFAQ\Entity\FaqEntity $entity): bool {
                self::assertSame(self::HTML_ANSWER_SAVED, $entity->getAnswer());
                return true;
            }))
            ->willReturn($faqEntity);

        $tags = $this->createMock(Tags::class);
        $tags->expects($this->once())->method('create')->with(123, ['first-tag', ' second-tag']);

        $changelog = $this->createMock(Changelog::class);
        $changelog->expects($this->once())->method('add');

        $visits = $this->createMock(Visits::class);
        $visits->expects($this->once())->method('logViews')->with(123);

        $seo = $this->createMock(Seo::class);
        $seo->expects($this->once())->method('create');

        $notification = $this->createMock(Notification::class);
        $notification->expects($this->once())->method('sendNewFaqAdded');

        $webPushService = $this->createMock(WebPushService::class);
        $webPushService->expects($this->once())->method('sendToAll');

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'question' => 'Created FAQ',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => 'first-tag, second-tag',
                'status' => 'published',
                'sticky' => 'no',
                'answer' => self::HTML_ANSWER,
                'keywords' => 'created',
                'author' => 'Author',
                'email' => 'author@example.com',
                'comment' => 'y',
                'userpermission' => 'all',
                'grouppermission' => 'all',
                'changed' => 'Initial import',
                'notes' => '',
                'serpTitle' => 'Created title',
                'serpDescription' => 'Created description',
                'openQuestionId' => 0,
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createControllerWithDependencies(
            faq: $faq,
            tags: $tags,
            notification: $notification,
            changelog: $changelog,
            visits: $visits,
            seo: $seo,
            webPushService: $webPushService,
        );
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedsuc'), $payload['success']);
        self::assertStringContainsString('"id":123', $payload['data']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @throws \Exception
     */
    public function testUpdateKeepsTheHtmlOfTheAnswer(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');
        self::assertTrue($this->configuration->set('security.permLevel', 'basic'));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faqEntity = new \phpMyFAQ\Entity\FaqEntity()
            ->setId(1)
            ->setLanguage('en')
            ->setRevisionId(0)
            ->setSolutionId(1001)
            ->setStatus(FaqStatus::Draft)
            ->setSticky(false)
            ->setQuestion('Updated FAQ')
            ->setAnswer('Updated answer')
            ->setKeywords('updated')
            ->setAuthor('Author')
            ->setEmail('author@example.com')
            ->setComment(false)
            ->setNotes('Updated notes');

        $faq = $this->createMock(Faq::class);
        $faq->method('getStatus')->willReturn(FaqStatus::Draft);
        $faq->expects($this->exactly(2))->method('hasTranslation')->with(1, 'en')->willReturn(true);
        $faq
            ->expects($this->once())
            ->method('update')
            ->with($this->callback(static function (\phpMyFAQ\Entity\FaqEntity $entity): bool {
                self::assertSame(self::HTML_ANSWER_SAVED, $entity->getAnswer());
                return true;
            }))
            ->willReturn($faqEntity);

        $tags = $this->createMock(Tags::class);
        $tags->expects($this->never())->method('create');
        $tags->expects($this->once())->method('deleteByRecordId')->with(1);

        $seoEntity = new \phpMyFAQ\Entity\SeoEntity()->setId(5);
        $seo = $this->createMock(Seo::class);
        $seo->expects($this->exactly(2))->method('get')->willReturn($seoEntity);
        $seo->expects($this->never())->method('create');
        $seo->expects($this->once())->method('update');

        $changelog = $this->createMock(Changelog::class);
        $changelog->expects($this->once())->method('add');

        $visits = $this->createMock(Visits::class);
        $visits->expects($this->once())->method('logViews')->with(1);

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $csrfToken,
                'faqId' => 1,
                'solutionId' => 1001,
                'revisionId' => 0,
                'question' => 'Updated FAQ',
                'categories[]' => 1,
                'lang' => 'en',
                'tags' => '',
                'status' => 'draft',
                'sticky' => 'no',
                'answer' => self::HTML_ANSWER,
                'keywords' => 'updated',
                'author' => 'Author',
                'email' => 'author@example.com',
                'comment' => 'n',
                'userpermission' => 'restricted',
                'restricted_users' => [],
                'grouppermission' => 'restricted',
                'restricted_groups' => [],
                'changed' => 'Updated',
                'date' => '2026-03-08 10:00:00',
                'notes' => 'Updated notes',
                'revision' => 'no',
                'recordDateHandling' => 'keepDate',
                'serpTitle' => 'Updated title',
                'serpDescription' => 'Updated description',
            ],
        ], JSON_THROW_ON_ERROR));

        $controller = $this->createControllerWithDependencies(
            faq: $faq,
            tags: $tags,
            changelog: $changelog,
            visits: $visits,
            seo: $seo,
        );
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->update($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entry_savedsuc'), $payload['success']);
        self::assertStringContainsString('"id":1', $payload['data']);
        $this->removeCsrfCookie('pmf-csrf-token');
    }

    /**
     * @param array<string, mixed> $fields fields to add to, or replace in, the "data" object
     */
    private function withDataFields(Request $request, array $fields): Request
    {
        $body = json_decode((string) $request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $body['data'] = [...$body['data'], ...$fields];

        return new Request([], [], [], [], [], [], json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function storePublicationWindow(int $faqId, string $dateStart, string $dateEnd): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "UPDATE faqdata SET date_start = '%s', date_end = '%s' WHERE id = %d",
                $dateStart,
                $dateEnd,
                $faqId,
            ));
    }

    /**
     * @return array{0: string, 1: string} the stored date_start and date_end
     */
    private function storedPublicationWindow(int $faqId): array
    {
        $database = $this->configuration->getDb();
        $row = $database->fetchObject($database->query(sprintf(
            'SELECT date_start, date_end FROM faqdata WHERE id = %d',
            $faqId,
        )));
        self::assertIsObject($row);

        return [(string) $row->date_start, (string) $row->date_end];
    }

    private function storedQuestion(int $faqId): string
    {
        $database = $this->configuration->getDb();
        $row = $database->fetchObject($database->query(sprintf('SELECT thema FROM faqdata WHERE id = %d', $faqId)));
        self::assertIsObject($row);

        return (string) $row->thema;
    }

    /**
     * Runs update() against the real FAQ storage, so the test sees what ends up in faqdata.
     *
     * @param array<string, mixed> $fields
     */
    private function updateSeededFaq(array $fields, bool $mayPublish = true): Response
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = $this->withDataFields($this->createRequestForFaqUpdate($csrfToken, status: null), $fields);

        $controller = $this->createControllerWithFaq(new Faq($this->configuration));
        $controller->setContainer(
            $mayPublish
                ? $this->createAuthenticatedContainer($session)
                : $this->createContainerWithoutPublishPermission($session),
        );

        try {
            return $controller->update($request);
        } finally {
            $this->removeCsrfCookie('pmf-csrf-token');
        }
    }

    /**
     * The security-relevant case: every save used to write "from now on, until 9999" over the
     * stored window, so an expired or a scheduled FAQ went public as soon as anyone saved it.
     * A request that carries no window, here from an editor who may not publish, keeps it.
     */
    public function testUpdateKeepsTheStoredPublicationWindowWhenTheRequestCarriesNone(): void
    {
        $this->seedFaqRecord(question: 'Expired FAQ');
        $this->storePublicationWindow(1, '20000101000000', '20001231235959');

        $response = $this->updateSeededFaq([], mayPublish: false);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('Updated FAQ', $this->storedQuestion(1));
        self::assertSame(['20000101000000', '20001231235959'], $this->storedPublicationWindow(1));
    }

    public function testUpdateKeepsAScheduledFaqScheduledWhenTheRequestCarriesNoWindow(): void
    {
        $this->seedFaqRecord(question: 'Scheduled FAQ');
        $this->storePublicationWindow(1, '29990101000000', '99991231235959');

        $response = $this->updateSeededFaq([]);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['29990101000000', '99991231235959'], $this->storedPublicationWindow(1));
    }

    public function testUpdatePersistsTheSubmittedPublicationWindow(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');

        $response = $this->updateSeededFaq(['dateStart' => '2999-01-02T03:04', 'dateEnd' => '2999-12-31T23:59:59']);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['29990102030400', '29991231235959'], $this->storedPublicationWindow(1));
    }

    public function testUpdateStoresNoLimitForEmptyWindowFields(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');
        $this->storePublicationWindow(1, '20000101000000', '20001231235959');

        $response = $this->updateSeededFaq(['dateStart' => '', 'dateEnd' => '']);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['00000000000000', '99991231235959'], $this->storedPublicationWindow(1));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function rejectedPublicationWindows(): array
    {
        return [
            'start is no date' => [['dateStart' => 'soon', 'dateEnd' => ''], 'msgInvalidFaqDate'],
            'end is no date' => [['dateStart' => '', 'dateEnd' => '2999-02-30T00:00'], 'msgInvalidFaqDate'],
            'end is not a string' => [['dateStart' => '', 'dateEnd' => ['2999-01-01T00:00']], 'msgInvalidFaqDate'],
            'end before start' => [
                ['dateStart' => '2999-01-02T00:00', 'dateEnd' => '2999-01-01T00:00'],
                'msgInvalidFaqDateRange',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('rejectedPublicationWindows')]
    public function testUpdateRejectsAnInvalidPublicationWindowBeforeWritingAnything(
        array $fields,
        string $translationKey,
    ): void {
        $this->seedFaqRecord(question: 'Original FAQ');
        $this->storePublicationWindow(1, '20000101000000', '20001231235959');

        $response = $this->updateSeededFaq([...$fields, 'revision' => 'yes']);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get($translationKey), $payload['error']);
        self::assertSame('Original FAQ', $this->storedQuestion(1));
        self::assertSame(['20000101000000', '20001231235959'], $this->storedPublicationWindow(1));
        self::assertSame(0, $this->countFaqRevisions(1, 'en'));
    }

    /**
     * The window decides when a published FAQ is public, so it is part of the publish right:
     * an editor without it must not be able to put an expired FAQ back online.
     */
    public function testUpdateReturnsForbiddenWhenSettingTheWindowWithoutPublishPermission(): void
    {
        $this->seedFaqRecord(question: 'Expired FAQ');
        $this->storePublicationWindow(1, '20000101000000', '20001231235959');

        try {
            $this->updateSeededFaq(['dateStart' => '', 'dateEnd' => ''], mayPublish: false);
            self::fail('Expected the window change to be forbidden.');
        } catch (ForbiddenException $exception) {
            self::assertSame('User has no "FAQ_PUBLISH" permission.', $exception->getMessage());
        }

        self::assertSame('Expired FAQ', $this->storedQuestion(1));
        self::assertSame(['20000101000000', '20001231235959'], $this->storedPublicationWindow(1));
    }

    public function testUpdateRejectsACategoryThatDoesNotExist(): void
    {
        $this->seedFaqRecord(question: 'Original FAQ');

        $response = $this->updateSeededFaq(['categories[]' => [1, 4711]]);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgInvalidFaqCategory'), $payload['error']);
        self::assertSame('Original FAQ', $this->storedQuestion(1));
    }

    /**
     * Runs create() with a Faq double that records the entity it is asked to store.
     *
     * @param array<string, mixed> $fields
     * @return array{0: Response, 1: ?\phpMyFAQ\Entity\FaqEntity}
     */
    private function createFaqAndCaptureEntity(
        array $fields,
        string $status = 'draft',
        ?WebPushService $webPushService = null,
    ): array {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = $this->withDataFields($this->createRequestForNewFaq($csrfToken, $status), $fields);

        $stored = null;
        $faq = $this->createStub(Faq::class);
        $faq->method('create')->willReturnCallback(static function (\phpMyFAQ\Entity\FaqEntity $faqEntity) use (
            &$stored,
        ): \phpMyFAQ\Entity\FaqEntity {
            $stored = $faqEntity;

            return $faqEntity->setId(123)->setSolutionId(1123);
        });

        $controller = $this->createControllerWithDependencies(faq: $faq, webPushService: $webPushService);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        try {
            return [$controller->create($request), $stored];
        } finally {
            $this->removeCsrfCookie('pmf-csrf-token');
        }
    }

    public function testCreateStoresTheSubmittedPublicationWindow(): void
    {
        [$response, $stored] = $this->createFaqAndCaptureEntity([
            'dateStart' => '2999-01-02T03:04',
            'dateEnd' => '',
        ]);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertInstanceOf(\phpMyFAQ\Entity\FaqEntity::class, $stored);
        self::assertSame('29990102030400', $stored->getPublicationWindow()?->storedStart());
        self::assertSame('99991231235959', $stored->getPublicationWindow()?->storedEnd());
    }

    public function testCreateLeavesTheWindowUndecidedWhenTheRequestCarriesNone(): void
    {
        [$response, $stored] = $this->createFaqAndCaptureEntity([]);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertInstanceOf(\phpMyFAQ\Entity\FaqEntity::class, $stored);
        self::assertNull($stored->getPublicationWindow());
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('rejectedPublicationWindows')]
    public function testCreateRejectsAnInvalidPublicationWindow(array $fields, string $translationKey): void
    {
        [$response, $stored] = $this->createFaqAndCaptureEntity($fields);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get($translationKey), $payload['error']);
        self::assertNull($stored, 'Nothing may be stored for a rejected request.');
    }

    public function testCreateReturnsForbiddenWhenSettingTheWindowWithoutPublishPermission(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $request = $this->withDataFields($this->createRequestForNewFaq($csrfToken, status: 'draft'), [
            'dateStart' => '',
            'dateEnd' => '2999-01-01T00:00',
        ]);

        $faq = $this->createMock(Faq::class);
        $faq->expects($this->never())->method('create');

        $controller = $this->createControllerWithFaq($faq);
        $controller->setContainer($this->createContainerWithoutPublishPermission($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_PUBLISH" permission.');

        try {
            $controller->create($request);
        } finally {
            $this->removeCsrfCookie('pmf-csrf-token');
        }
    }

    /**
     * The push carries the question; a published FAQ that only goes public later, or that has
     * already expired, must not be announced.
     */
    public function testCreateDoesNotPushAPublishedFaqOutsideItsPublicationWindow(): void
    {
        self::assertTrue($this->configuration->set('security.permLevel', 'basic'));

        $webPushService = $this->createMock(WebPushService::class);
        $webPushService->expects($this->never())->method('sendToAll');
        $webPushService->expects($this->never())->method('sendToUsers');

        [$response] = $this->createFaqAndCaptureEntity(
            ['dateStart' => '2999-01-01T00:00', 'dateEnd' => ''],
            status: 'published',
            webPushService: $webPushService,
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testCreatePushesAPublishedFaqInsideItsPublicationWindow(): void
    {
        self::assertTrue($this->configuration->set('security.permLevel', 'basic'));

        $webPushService = $this->createMock(WebPushService::class);
        $webPushService->expects($this->once())->method('sendToAll');

        [$response] = $this->createFaqAndCaptureEntity(
            ['dateStart' => '2000-01-01T00:00', 'dateEnd' => '2999-01-01T00:00'],
            status: 'published',
            webPushService: $webPushService,
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testCreateRejectsACategoryThatDoesNotExist(): void
    {
        [$response, $stored] = $this->createFaqAndCaptureEntity(['categories[]' => [1, 4711]]);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgInvalidFaqCategory'), $payload['error']);
        self::assertNull($stored, 'Nothing may be stored for a rejected request.');
    }

    /**
     * A category that only exists in another language than the FAQ is a valid target: the
     * category tree falls back to the translation that exists.
     */
    public function testCreateAcceptsACategoryThatExistsInAnotherLanguage(): void
    {
        $this->seedCategory(categoryId: 7, language: 'de');

        [$response, $stored] = $this->createFaqAndCaptureEntity(['categories[]' => [7]]);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertInstanceOf(\phpMyFAQ\Entity\FaqEntity::class, $stored);
    }

    /**
     * The history is read by the language of the question. An open question answered by an FAQ
     * written in another language used to get its "answered" event filed under the language of
     * the FAQ, where the history of the question never showed it.
     *
     * @throws \Exception
     */
    public function testCreateRecordsTheAnsweredEventInTheLanguageOfTheQuestion(): void
    {
        self::assertTrue($this->configuration->set('security.permLevel', 'basic'));
        self::assertTrue($this->configuration->set('records.enableDeleteQuestion', false));

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('pmf-csrf-token');
        $this->setCsrfCookie('pmf-csrf-token', $csrfToken);

        $faq = $this->createStub(Faq::class);
        $faq->method('create')->willReturnCallback(
            static fn(\phpMyFAQ\Entity\FaqEntity $faqEntity): \phpMyFAQ\Entity\FaqEntity => $faqEntity->setId(321),
        );

        $question = $this->createMock(Question::class);
        $question->expects($this->once())->method('get')->with(55)->willReturn($this->openQuestionRow(55));
        $question->expects($this->once())->method('updateQuestionAnswer')->with(55, 321, 1);

        $questionHistory = new QuestionHistoryRepository($this->configuration);

        $request = $this->withDataFields($this->createRequestForNewFaq($csrfToken, status: 'draft'), [
            'lang' => 'de',
            'openQuestionId' => 55,
        ]);

        $controller = $this->createControllerWithDependencies(
            faq: $faq,
            question: $question,
            questionHistory: $questionHistory,
        );
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($request);
        $this->removeCsrfCookie('pmf-csrf-token');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertCount(1, $questionHistory->getByQuestion(55, 'en'));
        self::assertCount(0, $questionHistory->getByQuestion(55, 'de'));
    }
}
