<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Administration\AdminMenuBuilder;
use phpMyFAQ\Administration\Category as AdminCategory;
use phpMyFAQ\Category\Image;
use phpMyFAQ\Category\Order;
use phpMyFAQ\Category\Permission as CategoryPermission;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Helper\UserHelper;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Seo;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(CategoryController::class)]
#[UsesNamespace('phpMyFAQ')]
final class CategoryControllerTest extends TestCase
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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-category-page-controller-');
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
        unset(
            $_COOKIE[$this->getCsrfCookieName('save-category')],
            $_COOKIE[$this->getCsrfCookieName('update-category')],
            $_SERVER['HTTPS'],
        );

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

    private function createController(): CategoryController
    {
        return new CategoryController(
            $this->createStub(AdminCategory::class),
            $this->createStub(Order::class),
            $this->createStub(CategoryPermission::class),
            $this->createStub(Image::class),
            $this->createStub(Seo::class),
            $this->createStub(UserHelper::class),
        );
    }

    /**
     * @throws \Exception
     */
    public function testIndexRequiresAuthentication(): void
    {
        $this->insertTestCategory();

        $order = $this->createMock(Order::class);
        $order->method('getAllCategories')->willReturn([]);
        $order->expects($this->once())->method('getCategoryTree')->with([])->willReturn([]);

        $controller = new CategoryController(
            $this->createStub(AdminCategory::class),
            $order,
            $this->createStub(CategoryPermission::class),
            $this->createStub(Image::class),
            $this->createStub(Seo::class),
            $this->createStub(UserHelper::class),
        );
        $request = new Request();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->index($request);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('pmf-category-tree', (string) $response->getContent());
        self::assertStringContainsString('Parent Category', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testAddRequiresAuthentication(): void
    {
        $userHelper = $this->createMock(UserHelper::class);
        $userHelper
            ->method('getAllUsersForTemplate')
            ->willReturn([[
                'id' => 42,
                'selected' => true,
                'displayName' => 'Test User',
                'login' => 'testuser',
            ]]);

        $controller = new CategoryController(
            $this->createStub(AdminCategory::class),
            $this->createStub(Order::class),
            $this->createStub(CategoryPermission::class),
            $this->createStub(Image::class),
            $this->createStub(Seo::class),
            $userHelper,
        );
        $request = new Request();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->add($request);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('action="./category/create"', (string) $response->getContent());
        self::assertStringContainsString('name="user_id"', (string) $response->getContent());
        self::assertStringContainsString('name="serpTitle"', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testCreateRequiresAuthentication(): void
    {
        $request = new Request([], ['pmf-csrf-token' => 'test-token']);
        $controller = $this->createController();

        $this->expectException(\Exception::class);
        $controller->create($request);
    }

    /**
     * @throws \Exception
     */
    public function testCreateThrowsForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = new CategoryController(
            new AdminCategory($this->configuration),
            $this->createStub(Order::class),
            $this->createStub(CategoryPermission::class),
            $this->createStub(Image::class),
            $this->createStub(Seo::class),
            $this->createStub(UserHelper::class),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $request = new Request([], ['pmf-csrf-token' => 'invalid-token']);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid CSRF token');
        $controller->create($request);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateThrowsForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = new CategoryController(
            new AdminCategory($this->configuration),
            $this->createStub(Order::class),
            $this->createStub(CategoryPermission::class),
            $this->createStub(Image::class),
            $this->createStub(Seo::class),
            $this->createStub(UserHelper::class),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $request = new Request([], ['pmf-csrf-token' => 'invalid-token']);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid CSRF token');
        $controller->update($request);
    }

    /**
     * @throws \Exception
     */
    public function testIndexRendersOverviewWithPermissionFlagsAndTranslationData(): void
    {
        $this->insertTestCategory();

        $order = $this->createMock(Order::class);
        $order->method('getAllCategories')->willReturn([]);
        $order->expects($this->once())->method('getCategoryTree')->with([])->willReturn([]);

        $controller = new CategoryController(
            $this->createStub(AdminCategory::class),
            $order,
            $this->createStub(CategoryPermission::class),
            $this->createStub(Image::class),
            $this->createStub(Seo::class),
            $this->createStub(UserHelper::class),
        );
        $request = Request::create('/admin/category');
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->index($request);

        self::assertSame(200, $response->getStatusCode());
        $content = (string) $response->getContent();
        self::assertStringContainsString('id="pmf-category-filter"', $content);
        self::assertStringContainsString('id="pmf-category-expand-all"', $content);
        self::assertStringContainsString('id="pmf-category-collapse-all"', $content);
        self::assertStringContainsString('pmf-category-translations', $content);
        self::assertStringContainsString('data-bs-content=', $content);
        self::assertStringNotContainsString('data-bs-content="<ul', $content);
    }

    /**
     * @throws \Exception
     */
    public function testHierarchyRendersInCurrentAnonymousAdminContext(): void
    {
        $request = new Request();
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->hierarchy($request);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testTranslateRendersWithConfiguredPermissions(): void
    {
        $this->insertTestCategory();

        $categoryPermission = $this->createMock(CategoryPermission::class);
        $categoryPermission->method('get')->willReturn([-1]);

        $controller = new CategoryController(
            new AdminCategory($this->configuration),
            $this->createStub(Order::class),
            $categoryPermission,
            $this->createStub(Image::class),
            $this->createStub(Seo::class),
            $this->createStub(UserHelper::class),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $request = new Request(['translateTo' => 'de']);
        $request->attributes->set('categoryId', '1');

        $response = $controller->translate($request);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        // The translation endpoint verifies the "translate" token, which the page has to carry.
        self::assertMatchesRegularExpression(
            '/id="pmf-csrf-token-translate"\s+value="[^"]+"/',
            (string) $response->getContent(),
        );
    }

    /**
     * @throws \Exception
     */
    public function testEditRendersCategoryDataAndSeoFields(): void
    {
        $this->insertTestCategory();

        $categoryPermission = $this->createMock(CategoryPermission::class);
        $categoryPermission->method('get')->willReturnOnConsecutiveCalls([-1], [-1]);

        $seoData = new \phpMyFAQ\Entity\SeoEntity();
        $seoData->setTitle('SEO title')->setDescription('SEO description');

        $seo = $this->createMock(Seo::class);
        $seo->expects($this->once())->method('get')->willReturn($seoData);

        $userHelper = $this->createMock(UserHelper::class);
        $userHelper
            ->expects($this->once())
            ->method('getAllUsersForTemplate')
            ->willReturn([[
                'id' => 42,
                'selected' => true,
                'displayName' => 'Test User',
                'login' => 'testuser',
            ]]);

        $controller = new CategoryController(
            new AdminCategory($this->configuration),
            $this->createStub(Order::class),
            $categoryPermission,
            $this->createStub(Image::class),
            $seo,
            $userHelper,
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $request = new Request([], [], ['categoryId' => '1']);

        $response = $controller->edit($request);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Parent Category', (string) $response->getContent());
        self::assertStringContainsString('SEO title', (string) $response->getContent());
        self::assertStringContainsString('SEO description', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testEditReturnsForbiddenForRestrictedCategory(): void
    {
        $controller = new CategoryController(
            new AdminCategory($this->configuration),
            $this->createStub(Order::class),
            $this->createStub(CategoryPermission::class),
            $this->createStub(Image::class),
            $this->createStub(Seo::class),
            $this->createStub(UserHelper::class),
        );
        // The edit right is limited to category 1, the request targets category 666.
        $scope = RightScope::ofGrants(new RightGrant([1]));
        $controller->setContainer($this->createAuthenticatedContext(scope: $scope)['container']);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "CATEGORY_EDIT" permission for category 666.');

        $controller->edit(new Request([], [], ['categoryId' => '666']));
    }

    /**
     * @throws \Exception
     */
    public function testAddChildReturnsForbiddenForAParentOutsideTheScope(): void
    {
        $controller = $this->createControllerRestrictedToCategoryOne();

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "CATEGORY_ADD" permission for category 666.');

        $controller->addChild(new Request([], [], ['parentId' => '666']));
    }

    /**
     * @throws \Exception
     */
    public function testTranslateReturnsForbiddenForACategoryOutsideTheScope(): void
    {
        $controller = $this->createControllerRestrictedToCategoryOne();

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "CATEGORY_EDIT" permission for category 666.');

        $controller->translate(new Request(['translateTo' => 'de'], [], ['categoryId' => '666']));
    }

    /**
     * The language is covered, the parent category is not.
     *
     * @throws \Exception
     */
    public function testCreateReturnsForbiddenForAParentOutsideTheScope(): void
    {
        $context = $this->createAuthenticatedContext(scope: RightScope::ofGrants(new RightGrant([1])));
        $controller = $this->createControllerRestrictedToCategoryOne($context['container']);

        $request = new Request([], [
            'pmf-csrf-token' => $this->createCsrfToken($context['session'], 'save-category'),
            'parent_id' => '666',
            'lang' => 'en',
            'name' => 'Unauthorized child category',
            'description' => 'Description',
            'user_id' => '42',
            'group_id' => '-1',
            'active' => '1',
            'show_home' => '1',
            'userpermission' => 'all',
            'grouppermission' => 'all',
        ]);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "CATEGORY_ADD" permission for category 666 in language "en".');

        $controller->create($request);
    }

    /**
     * The language is covered, the category is not.
     *
     * @throws \Exception
     */
    public function testUpdateReturnsForbiddenForACategoryOutsideTheScope(): void
    {
        $context = $this->createAuthenticatedContext(scope: RightScope::ofGrants(new RightGrant([1])));
        $controller = $this->createControllerRestrictedToCategoryOne($context['container']);

        $request = new Request([], [
            'pmf-csrf-token' => $this->createCsrfToken($context['session'], 'update-category'),
            'id' => '666',
            'parent_id' => '0',
            'catlang' => 'en',
            'name' => 'Unauthorized category edit',
            'description' => 'Updated description',
            'user_id' => '42',
            'group_id' => '-1',
            'active' => '1',
            'show_home' => '1',
            'existing_image' => '',
            'userpermission' => 'all',
            'grouppermission' => 'all',
            'serpTitle' => '',
            'serpDescription' => '',
        ]);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "CATEGORY_EDIT" permission for category 666 in language "en".');

        $controller->update($request);
    }

    /**
     * Every right of the user is limited to category 1, the requests target category 666.
     */
    private function createControllerRestrictedToCategoryOne(?ContainerInterface $container = null): CategoryController
    {
        $controller = new CategoryController(
            new AdminCategory($this->configuration),
            $this->createStub(Order::class),
            $this->createStub(CategoryPermission::class),
            $this->createStub(Image::class),
            $this->createStub(Seo::class),
            $this->createStub(UserHelper::class),
        );
        $controller->setContainer(
            $container ?? $this->createAuthenticatedContext(scope: RightScope::ofGrants(new RightGrant([1])))['container'],
        );

        return $controller;
    }

    /**
     * @throws \Exception
     */
    public function testAddChildRendersParentCategoryDetailsInBasicMode(): void
    {
        $this->setConfigurationValues(['security.permLevel' => 'basic']);

        $adminCategory = $this->createMock(AdminCategory::class);
        $adminCategory->categoryName = [
            1 => ['lang' => 'en', 'name' => 'Parent Category'],
        ];
        $adminCategory->method('setUser')->willReturnSelf();
        $adminCategory->method('setGroups')->willReturnSelf();
        $adminCategory->method('setLanguage')->willReturnSelf();

        $categoryPermission = $this->createMock(CategoryPermission::class);
        $categoryPermission->method('get')->willReturnOnConsecutiveCalls([-1], [-1]);

        $controller = new CategoryController(
            $adminCategory,
            $this->createStub(Order::class),
            $categoryPermission,
            $this->createStub(Image::class),
            $this->createStub(Seo::class),
            $this->createStub(UserHelper::class),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $request = new Request([], [], ['parentId' => '1']);

        $response = $controller->addChild($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Parent Category', (string) $response->getContent());
        self::assertStringContainsString('value="-1"', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testAddChildRendersGroupOptionsInMediumMode(): void
    {
        $this->setConfigurationValues(['security.permLevel' => 'medium']);

        $adminCategory = $this->createMock(AdminCategory::class);
        $adminCategory->categoryName = [
            1 => ['lang' => 'en', 'name' => 'Parent Category'],
        ];
        $adminCategory->method('setUser')->willReturnSelf();
        $adminCategory->method('setGroups')->willReturnSelf();
        $adminCategory->method('setLanguage')->willReturnSelf();

        $categoryPermission = $this->createMock(CategoryPermission::class);
        $categoryPermission->method('get')->willReturnOnConsecutiveCalls([-1], [2]);

        $controller = new CategoryController(
            $adminCategory,
            $this->createStub(Order::class),
            $categoryPermission,
            $this->createStub(Image::class),
            $this->createStub(Seo::class),
            $this->createStub(UserHelper::class),
        );
        $controller->setContainer($this->createAuthenticatedContainer('<option value="2" selected>Editors</option>'));

        $request = new Request([], [], ['parentId' => '1']);

        $response = $controller->addChild($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('value="2"', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRendersSuccessForExistingCategory(): void
    {
        $this->insertTestCategory();
        $context = $this->createAuthenticatedContext();

        $seo = $this->createMock(Seo::class);
        $seo
            ->expects($this->once())
            ->method('get')
            ->willReturn(new \phpMyFAQ\Entity\SeoEntity());
        $seo->expects($this->once())->method('create');

        $controller = new CategoryController(
            new AdminCategory($this->configuration),
            $this->createStub(Order::class),
            $this->createStub(CategoryPermission::class),
            $this->createStub(Image::class),
            $seo,
            $this->createStub(UserHelper::class),
        );
        $controller->setContainer($context['container']);

        $csrfToken = $this->createCsrfToken($context['session'], 'update-category');
        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'id' => '1',
            'parent_id' => '0',
            'catlang' => 'en',
            'name' => 'Updated Category',
            'description' => 'Updated description',
            'user_id' => '42',
            'group_id' => '-1',
            'active' => '1',
            'show_home' => '1',
            'existing_image' => '',
            'userpermission' => 'all',
            'grouppermission' => 'all',
            'serpTitle' => 'Updated SEO title',
            'serpDescription' => 'Updated SEO description',
        ]);

        $response = $controller->update($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('alert alert-success', (string) $response->getContent());
    }

    /**
     * All instances share one content directory and deleting a category unlinks its stored
     * image: a file name from the request must never become the stored image.
     *
     * @throws \Exception
     */
    public function testUpdateIgnoresTheImageFileNameOfTheRequest(): void
    {
        $this->insertTestCategory();
        $this->configuration->getDb()->query("UPDATE faqcategories SET image = 'category-1-en.png' WHERE id = 1");

        $response = $this->updateTestCategoryWithExistingImage('1700000000_master-photo.png');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('category-1-en.png', $this->fetchCategoryImage(1, 'en'));
    }

    /**
     * @throws \Exception
     */
    public function testUpdateDoesNotGiveACategoryWithoutImageTheFileNameOfTheRequest(): void
    {
        $this->insertTestCategory();

        $this->updateTestCategoryWithExistingImage('1700000000_master-photo.png');

        self::assertSame('', $this->fetchCategoryImage(1, 'en'));
    }

    /**
     * @throws \Exception
     */
    public function testUpdateResetsTheImageWhenTheRequestClearsIt(): void
    {
        $this->insertTestCategory();
        $this->configuration->getDb()->query("UPDATE faqcategories SET image = 'category-1-en.png' WHERE id = 1");

        $this->updateTestCategoryWithExistingImage('');

        self::assertSame('', $this->fetchCategoryImage(1, 'en'));
    }

    /**
     * @throws \Exception
     */
    private function updateTestCategoryWithExistingImage(string $existingImage): Response
    {
        $context = $this->createAuthenticatedContext();

        $controller = new CategoryController(
            new AdminCategory($this->configuration),
            $this->createStub(Order::class),
            $this->createStub(CategoryPermission::class),
            $this->createStub(Image::class),
            $this->createStub(Seo::class),
            $this->createStub(UserHelper::class),
        );
        $controller->setContainer($context['container']);

        return $controller->update(new Request([], [
            'pmf-csrf-token' => $this->createCsrfToken($context['session'], 'update-category'),
            'id' => '1',
            'parent_id' => '0',
            'catlang' => 'en',
            'name' => 'Parent Category',
            'description' => 'Parent Description',
            'user_id' => '42',
            'group_id' => '-1',
            'active' => '1',
            'show_home' => '1',
            'existing_image' => $existingImage,
            'userpermission' => 'all',
            'grouppermission' => 'all',
            'serpTitle' => '',
            'serpDescription' => '',
        ]));
    }

    private function fetchCategoryImage(int $categoryId, string $language): ?string
    {
        $result = $this->configuration
            ->getDb()
            ->query(sprintf(
                "SELECT image FROM faqcategories WHERE id = %d AND lang = '%s'",
                $categoryId,
                $this->configuration->getDb()->escape($language),
            ));
        $row = $this->configuration->getDb()->fetchArray($result);

        return is_array($row) ? (string) $row['image'] : null;
    }

    /**
     * A CATEGORY_EDIT right restricted to one language must not let its holder edit the
     * translation of another language: the update targets the faqcategories row selected by
     * id *and* lang, so the submitted "catlang" decides which translation is written.
     */
    public function testUpdateIsForbiddenForALanguageTheUserMayNotEdit(): void
    {
        $this->insertTestCategory();
        // The right is limited to English and German, the request is for French.
        $scope = RightScope::ofGrants(new RightGrant(languages: ['en', 'de']));
        $context = $this->createAuthenticatedContext(scope: $scope);

        $controller = new CategoryController(
            new AdminCategory($this->configuration),
            $this->createStub(Order::class),
            $this->createStub(CategoryPermission::class),
            $this->createStub(Image::class),
            $this->createStub(Seo::class),
            $this->createStub(UserHelper::class),
        );
        $controller->setContainer($context['container']);

        // The attack edits an existing translation in a language the user may not touch.
        $this->configuration->getDb()->query(
            "INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active, show_home, image)
             VALUES (1, 'fr', 0, 'Categorie', 'Description', 42, -1, 1, 1, '')",
        );

        $csrfToken = $this->createCsrfToken($context['session'], 'update-category');
        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'id' => '1',
            'parent_id' => '0',
            'catlang' => 'fr',
            'name' => 'Unauthorized translation edit',
            'description' => 'Updated description',
            'user_id' => '42',
            'group_id' => '-1',
            'active' => '1',
            'show_home' => '1',
            'existing_image' => '',
            'userpermission' => 'all',
            'grouppermission' => 'all',
            'serpTitle' => '',
            'serpDescription' => '',
        ]);

        $thrown = null;
        try {
            $controller->update($request);
        } catch (ForbiddenException $exception) {
            $thrown = $exception;
        }

        self::assertInstanceOf(ForbiddenException::class, $thrown);
        // The guard must run before the row is written.
        self::assertSame('Categorie', $this->fetchCategoryName(1, 'fr'));
        self::assertSame('Parent Category', $this->fetchCategoryName(1, 'en'));
    }

    private function fetchCategoryName(int $categoryId, string $language): ?string
    {
        $database = $this->configuration->getDb();
        $result = $database->query(sprintf(
            "SELECT name FROM faqcategories WHERE id = %d AND lang = '%s'",
            $categoryId,
            $database->escape($language),
        ));
        $row = $database->fetchObject($result);

        return $row === false || $row === null ? null : (string) $row->name;
    }

    public function testCreateIsForbiddenForALanguageTheUserMayNotAdd(): void
    {
        // The right is limited to English and German, the request is for French.
        $scope = RightScope::ofGrants(new RightGrant(languages: ['en', 'de']));
        $context = $this->createAuthenticatedContext(scope: $scope);

        $controller = new CategoryController(
            new AdminCategory($this->configuration),
            $this->createStub(Order::class),
            $this->createStub(CategoryPermission::class),
            $this->createStub(Image::class),
            $this->createStub(Seo::class),
            $this->createStub(UserHelper::class),
        );
        $controller->setContainer($context['container']);

        $csrfToken = $this->createCsrfToken($context['session'], 'save-category');
        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'parent_id' => '0',
            'lang' => 'fr',
            'name' => 'Unauthorized new translation',
            'description' => 'Description',
            'user_id' => '42',
            'group_id' => '-1',
            'active' => '1',
            'show_home' => '1',
            'userpermission' => 'all',
            'grouppermission' => 'all',
        ]);

        $this->expectException(ForbiddenException::class);
        $controller->create($request);
    }

    /**
     * @throws \Exception
     */
    public function testCreateRendersSuccessForNewCategory(): void
    {
        $context = $this->createAuthenticatedContext();

        $createdCategoryId = null;
        $order = $this->createMock(Order::class);
        $order
            ->expects($this->once())
            ->method('add')
            ->willReturnCallback(static function (int $categoryId, int $parentId) use (&$createdCategoryId): bool {
                self::assertSame(0, $parentId);
                $createdCategoryId = $categoryId;
                return true;
            });

        $seo = $this->createMock(Seo::class);
        $seo->expects($this->once())->method('create');

        $userHelper = $this->createMock(UserHelper::class);
        $userHelper
            ->method('getAllUsersForTemplate')
            ->willReturn([[
                'id' => 42,
                'selected' => true,
                'displayName' => 'Test User',
                'login' => 'testuser',
            ]]);

        $controller = new CategoryController(
            new AdminCategory($this->configuration),
            $order,
            $this->createStub(CategoryPermission::class),
            $this->createStub(Image::class),
            $seo,
            $userHelper,
        );
        $controller->setContainer($context['container']);

        $csrfToken = $this->createCsrfToken($context['session'], 'save-category');
        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'parent_id' => '0',
            'lang' => 'en',
            'name' => 'Created Category',
            'description' => 'Created description',
            'user_id' => '42',
            'group_id' => '-1',
            'active' => '1',
            'show_home' => '1',
            'userpermission' => 'all',
            'grouppermission' => 'all',
            'serpTitle' => 'Created SEO title',
            'serpDescription' => 'Created SEO description',
        ]);

        $response = $controller->create($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('alert alert-success', (string) $response->getContent());
        self::assertStringContainsString('window.location = \'./category\'', (string) $response->getContent());

        self::assertIsInt($createdCategoryId);
        $result = $this->configuration
            ->getDb()
            ->query(sprintf(
                "SELECT name, description FROM faqcategories WHERE id = %d AND lang = 'en'",
                $createdCategoryId,
            ));
        $row = $this->configuration->getDb()->fetchObject($result);

        self::assertNotFalse($row);
        self::assertSame('Created Category', $row->name);
        self::assertSame('Created description', $row->description);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRendersTranslatedSuccessForNewLanguage(): void
    {
        $this->insertTestCategory();
        $context = $this->createAuthenticatedContext();

        $seo = $this->createMock(Seo::class);
        $seo
            ->expects($this->once())
            ->method('get')
            ->willReturn(new \phpMyFAQ\Entity\SeoEntity());
        $seo->expects($this->once())->method('create');
        $seo->expects($this->never())->method('update');

        $controller = new CategoryController(
            new AdminCategory($this->configuration),
            $this->createStub(Order::class),
            $this->createStub(CategoryPermission::class),
            $this->createStub(Image::class),
            $seo,
            $this->createStub(UserHelper::class),
        );
        $controller->setContainer($context['container']);

        $csrfToken = $this->createCsrfToken($context['session'], 'update-category');
        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'id' => '1',
            'parent_id' => '0',
            'catlang' => 'de',
            'name' => 'Uebersetzte Kategorie',
            'description' => 'Beschreibung',
            'user_id' => '42',
            'group_id' => '-1',
            'active' => '1',
            'show_home' => '1',
            'existing_image' => '',
            'userpermission' => 'all',
            'grouppermission' => 'all',
            'serpTitle' => 'SEO DE',
            'serpDescription' => 'SEO Beschreibung DE',
        ]);

        $response = $controller->update($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('alert alert-success', (string) $response->getContent());
        self::assertStringContainsString('The category has been translated.', (string) $response->getContent());

        $result = $this->configuration
            ->getDb()
            ->query("SELECT name, description FROM faqcategories WHERE id = 1 AND lang = 'de'");
        $row = $this->configuration->getDb()->fetchObject($result);

        self::assertNotFalse($row);
        self::assertSame('Uebersetzte Kategorie', $row->name);
    }

    private function insertTestCategory(): void
    {
        $this->configuration
            ->getDb()
            ->query("INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active, show_home, image)
             VALUES (1, 'en', 0, 'Parent Category', 'Parent Description', 42, -1, 1, 1, '')");
    }

    private function createAuthenticatedContainer(): ContainerInterface
    {
        return $this->createAuthenticatedContext()['container'];
    }

    /**
     * @param RightScope|null $scope the scope every right is granted in, null for an unrestricted one
     * @return array{container: ContainerInterface, session: Session}
     */
    private function createAuthenticatedContext(string $groupsOptions = '', ?RightScope $scope = null): array
    {
        $permission = $this->createMock(MediumPermission::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission->method('getScopeForRight')->willReturn($scope ?? RightScope::unrestricted());
        $permission->method('getAllGroupsOptions')->willReturn($groupsOptions);

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);
        $currentUser->method('isSuperAdmin')->willReturn(false);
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

        return [
            'container' => $container,
            'session' => $session,
        ];
    }

    private function setConfigurationValues(array $values): void
    {
        $configurationReflection = new \ReflectionClass(Configuration::class);
        $configProperty = $configurationReflection->getProperty('config');
        $currentConfig = $configProperty->getValue($this->configuration);
        self::assertIsArray($currentConfig);
        $configProperty->setValue($this->configuration, array_merge($currentConfig, $values));
    }

    /**
     * @throws \Exception
     */
    private function createCsrfToken(Session $session, string $page): string
    {
        Token::resetInstanceForTests();

        $_SERVER['SCRIPT_NAME'] = '/admin/index.php';
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'localhost';

        $token = Token::getInstance($session)->getTokenString($page);
        $_COOKIE[$this->getCsrfCookieName($page)] = $token;
        Token::resetInstanceForTests();

        return $token;
    }

    private function getCsrfCookieName(string $page): string
    {
        return sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5($page), 0, 10));
    }

    /**
     * @throws \Exception
     */
    public function testCreateAssignsRestrictedUsersAndGroups(): void
    {
        $context = $this->createAuthenticatedContext();

        // The controller resolves the permission service itself, so the stored rows are checked.
        $controller = new CategoryController(
            new AdminCategory($this->configuration),
            $this->createStub(Order::class),
            $this->createStub(CategoryPermission::class),
            $this->createStub(Image::class),
            $this->createStub(Seo::class),
            $this->createStub(UserHelper::class),
        );
        $controller->setContainer($context['container']);

        $csrfToken = $this->createCsrfToken($context['session'], 'save-category');
        $response = $controller->create(new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'parent_id' => '0',
            'lang' => 'en',
            'name' => 'Restricted Category',
            'description' => '',
            'user_id' => '42',
            'group_id' => '-1',
            'active' => '1',
            'show_home' => '0',
            'userpermission' => 'restricted',
            'restricted_users' => '42',
            'grouppermission' => 'restricted',
            'restricted_groups' => ['3', 'not-a-number', '5'],
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('alert alert-success', (string) $response->getContent());

        $db = $this->configuration->getDb();
        $category = $db->fetchObject($db->query("SELECT id FROM faqcategories WHERE name = 'Restricted Category'"));
        self::assertIsObject($category);
        $categoryId = (int) $category->id;

        $users = $db->fetchAll($db->query('SELECT user_id FROM faqcategory_user WHERE category_id = ' . $categoryId));
        self::assertSame([42], array_map(static fn(object $row): int => (int) $row->user_id, $users ?? []));

        $groups = $db->fetchAll($db->query(
            'SELECT group_id FROM faqcategory_group WHERE category_id = ' . $categoryId . ' ORDER BY group_id',
        ));
        self::assertSame([3, 5], array_map(static fn(object $row): int => (int) $row->group_id, $groups ?? []));
    }

    /**
     * @throws \Exception
     */
    public function testCreateWarnsWhenTheImageUploadFails(): void
    {
        $context = $this->createAuthenticatedContext();

        $sourceFile = tempnam(sys_get_temp_dir(), 'pmf-category-image-');
        self::assertNotFalse($sourceFile);
        file_put_contents($sourceFile, 'not really an image');
        $uploadedFile = new UploadedFile($sourceFile, 'category.png', 'image/png', null, true);

        $image = $this->createMock(Image::class);
        $image->expects($this->once())->method('setUploadedFile')->with($uploadedFile);
        $image->expects($this->once())->method('upload')->willThrowException(new \RuntimeException('The image is too large.'));

        $controller = new CategoryController(
            new AdminCategory($this->configuration),
            $this->createStub(Order::class),
            $this->createStub(CategoryPermission::class),
            $image,
            $this->createStub(Seo::class),
            $this->createStub(UserHelper::class),
        );
        $controller->setContainer($context['container']);

        $csrfToken = $this->createCsrfToken($context['session'], 'save-category');
        try {
            $response = $controller->create(new Request([], [
                'pmf-csrf-token' => $csrfToken,
                'parent_id' => '0',
                'lang' => 'en',
                'name' => 'Illustrated Category',
                'description' => '',
                'user_id' => '42',
                'group_id' => '-1',
                'active' => '1',
                'show_home' => '0',
                'userpermission' => 'all',
                'grouppermission' => 'all',
            ], [], [], ['image' => $uploadedFile]));
        } finally {
            @unlink($sourceFile);
        }

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('The image is too large.', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testCreateReportsAnAlreadyExistingCategory(): void
    {
        $this->insertTestCategory();
        $context = $this->createAuthenticatedContext();

        $controller = new CategoryController(
            new AdminCategory($this->configuration),
            $this->createStub(Order::class),
            $this->createStub(CategoryPermission::class),
            $this->createStub(Image::class),
            $this->createStub(Seo::class),
            $this->createStub(UserHelper::class),
        );
        $controller->setContainer($context['container']);

        $csrfToken = $this->createCsrfToken($context['session'], 'save-category');
        $response = $controller->create(new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'parent_id' => '0',
            'lang' => 'en',
            'name' => 'Parent Category',
            'description' => 'Duplicate of the seeded category',
            'user_id' => '42',
            'group_id' => '-1',
            'active' => '1',
            'show_home' => '1',
            'userpermission' => 'all',
            'grouppermission' => 'all',
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString(Translation::get('ad_categ_existing'), (string) $response->getContent());
        self::assertStringNotContainsString('alert alert-success', (string) $response->getContent());

        $db = $this->configuration->getDb();
        $row = $db->fetchArray($db->query("SELECT COUNT(*) AS n FROM faqcategories WHERE name = 'Parent Category'"));
        self::assertSame(1, (int) $row['n'], 'The existing category must not be duplicated.');
    }
}
