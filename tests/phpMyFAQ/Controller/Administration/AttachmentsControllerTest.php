<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Administration\AdminMenuBuilder;
use phpMyFAQ\Attachment\AttachmentCollection;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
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

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(AttachmentsController::class)]
#[UsesNamespace('phpMyFAQ')]
final class AttachmentsControllerTest extends TestCase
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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-attachments-controller-');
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
    public function testIndexRendersSecondPageOfAttachments(): void
    {
        $collection = $this->createMock(AttachmentCollection::class);
        $collection->method('getBreadcrumbs')->willReturn($this->buildBreadcrumbs());

        $controller = new AttachmentsController($collection);
        $controller->setContainer($this->createControllerContainer());

        $request = Request::create('https://localhost/admin/attachments?page=2');
        $request->attributes->set('_route', 'admin.attachments');
        $response = $controller->index($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('attachment_25', (string) $response->getContent());
        self::assertStringNotContainsString('attachment_24', (string) $response->getContent());
        self::assertStringContainsString('page=2', (string) $response->getContent());
    }

    /**
     * A restricted user only sees attachments of FAQs that lie entirely within the
     * categories their delete right is restricted to; uncategorized FAQs stay hidden.
     *
     * @throws \Exception
     */
    public function testIndexHidesAttachmentsOutsideAllowedCategoriesForRestrictedUser(): void
    {
        $this->seedCategoryRelation(3, 1, 'en');
        $this->seedCategoryRelation(666, 2, 'en');
        $this->seedCategoryRelation(3, 4, 'en');
        $this->seedCategoryRelation(666, 4, 'en');
        // FAQ 3 stays uncategorized.

        $collection = $this->createMock(AttachmentCollection::class);
        $collection->method('getBreadcrumbs')->willReturn(array_slice($this->buildBreadcrumbs(), 0, 4));

        $controller = new AttachmentsController($collection);
        $controller->setContainer($this->createControllerContainer([3]));

        $request = Request::create('https://localhost/admin/attachments');
        $request->attributes->set('_route', 'admin.attachments');
        $response = $controller->index($request);
        $content = (string) $response->getContent();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('file1.pdf', $content);
        self::assertStringNotContainsString('file2.pdf', $content);
        self::assertStringNotContainsString('file3.pdf', $content);
        self::assertStringNotContainsString('file4.pdf', $content);
    }

    /**
     * @throws \Exception
     */
    public function testIndexHidesAllAttachmentsWhenRestrictedUserHasNoAllowedCategory(): void
    {
        $this->seedCategoryRelation(3, 1, 'en');

        $collection = $this->createMock(AttachmentCollection::class);
        $collection->method('getBreadcrumbs')->willReturn(array_slice($this->buildBreadcrumbs(), 0, 2));

        $controller = new AttachmentsController($collection);
        $controller->setContainer($this->createControllerContainer([]));

        $request = Request::create('https://localhost/admin/attachments');
        $request->attributes->set('_route', 'admin.attachments');
        $response = $controller->index($request);
        $content = (string) $response->getContent();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringNotContainsString('file1.pdf', $content);
        self::assertStringNotContainsString('file2.pdf', $content);
    }

    /**
     * Callers may pass plain array rows instead of the objects the database drivers return.
     *
     * @throws \Exception
     */
    public function testIndexRestrictsPlainArrayRowsForRestrictedUser(): void
    {
        $this->seedCategoryRelation(3, 1, 'en');
        $this->seedCategoryRelation(666, 2, 'en');

        $rows = array_map(static fn(object $row): array => (array) $row, array_slice($this->buildBreadcrumbs(), 0, 2));
        $collection = $this->createMock(AttachmentCollection::class);
        $collection->method('getBreadcrumbs')->willReturn($rows);

        $controller = new AttachmentsController($collection);
        $controller->setContainer($this->createControllerContainer([3]));

        $request = Request::create('https://localhost/admin/attachments');
        $request->attributes->set('_route', 'admin.attachments');
        $response = $controller->index($request);
        $content = (string) $response->getContent();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('file1.pdf', $content);
        self::assertStringNotContainsString('file2.pdf', $content);
    }

    /**
     * The voter covers a language code that is not supported for nobody but superadmins, so a
     * row with such a code is hidden from everybody else, even with an unrestricted delete right.
     *
     * @throws \Exception
     */
    public function testIndexHidesAttachmentWithUnsupportedLanguageFromNonSuperadmin(): void
    {
        $collection = $this->createMock(AttachmentCollection::class);
        $collection->method('getBreadcrumbs')->willReturn($this->buildBreadcrumbsWithUnsupportedLanguage());

        $controller = new AttachmentsController($collection);
        $controller->setContainer($this->createControllerContainer(isSuperAdmin: false));

        $request = Request::create('https://localhost/admin/attachments');
        $request->attributes->set('_route', 'admin.attachments');
        $response = $controller->index($request);
        $content = (string) $response->getContent();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('file1.pdf', $content);
        self::assertStringNotContainsString('file2.pdf', $content);
    }

    /**
     * @throws \Exception
     */
    public function testIndexShowsAttachmentWithUnsupportedLanguageToSuperadmin(): void
    {
        $collection = $this->createMock(AttachmentCollection::class);
        $collection->method('getBreadcrumbs')->willReturn($this->buildBreadcrumbsWithUnsupportedLanguage());

        $controller = new AttachmentsController($collection);
        $controller->setContainer($this->createControllerContainer());

        $request = Request::create('https://localhost/admin/attachments');
        $request->attributes->set('_route', 'admin.attachments');
        $response = $controller->index($request);
        $content = (string) $response->getContent();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('file1.pdf', $content);
        self::assertStringContainsString('file2.pdf', $content);
    }

    private function seedCategoryRelation(int $categoryId, int $recordId, string $recordLang): void
    {
        self::assertNotFalse($this->dbHandle->query(sprintf(
            'INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang)'
            . " VALUES (%d, '%s', %d, '%s')",
            $categoryId,
            $recordLang,
            $recordId,
            $recordLang,
        )));
    }

    /**
     * @param int[]|null $allowedCategories null grants an unrestricted delete right
     */
    private function createControllerContainer(
        ?array $allowedCategories = null,
        bool $isSuperAdmin = true,
    ): ContainerInterface {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission->method('getScopeForRight')->willReturn($this->scopeOfCategories($allowedCategories));

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('isSuperAdmin')->willReturn($isSuperAdmin);
        $currentUser->method('getUserId')->willReturn(99);
        $currentUser
            ->method('getUserData')
            ->willReturnMap([
                ['display_name', 'Admin User'],
                ['email',        'admin@example.com'],
            ]);

        $session = new Session(new MockArraySessionStorage());
        $adminLog = $this->createStub(AdminLog::class);
        $adminHelper = $this->createStub(AdminMenuBuilder::class);
        $adminHelper->method('canAccessContent')->willReturn(true);
        $adminHelper->method('addMenuEntry')->willReturn('');
        $adminHelper->method('setUser')->willReturnSelf();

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

    /**
     * Rows are objects, the shape the database drivers' fetchAll() returns.
     *
     * @return list<object>
     */
    private function buildBreadcrumbs(): array
    {
        $items = [];
        for ($id = 1; $id <= 25; $id++) {
            $items[] = (object) [
                'id' => $id,
                'filename' => 'file' . $id . '.pdf',
                'record_lang' => 'en',
                'filesize' => 1024 * $id,
                'mime_type' => 'application/pdf',
                'record_id' => $id,
                'thema' => 'Attachment ' . $id,
            ];
        }

        return $items;
    }

    /**
     * Two uncategorized attachments, the second of an FAQ in the unsupported language "xx".
     *
     * @return list<object>
     */
    private function buildBreadcrumbsWithUnsupportedLanguage(): array
    {
        $rows = array_slice($this->buildBreadcrumbs(), 0, 2);
        $rows[1]->record_lang = 'xx';

        return $rows;
    }

    /**
     * @param list<int>|null $categoryIds null for every category, an empty list for no grant at all
     */
    private function scopeOfCategories(?array $categoryIds): RightScope
    {
        if ($categoryIds === null) {
            return RightScope::unrestricted();
        }

        if ($categoryIds === []) {
            return RightScope::none();
        }

        return RightScope::ofGrants(new RightGrant($categoryIds));
    }
}
