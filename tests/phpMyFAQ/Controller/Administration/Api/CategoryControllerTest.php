<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Category\Image;
use phpMyFAQ\Category\Order;
use phpMyFAQ\Category\Permission;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\EventListener\AccessControlListener;
use phpMyFAQ\Language;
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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(CategoryController::class)]
#[UsesClass(AccessControlListener::class)]
#[UsesNamespace('phpMyFAQ')]
final class CategoryControllerTest extends TestCase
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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-category-controller-');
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

    private function createController(): CategoryController
    {
        return new CategoryController(
            $this->createStub(Image::class),
            $this->createStub(Order::class),
            $this->createStub(Permission::class),
        );
    }

    private function createControllerWithPermissionStub(Permission $categoryPermission): CategoryController
    {
        return new CategoryController(
            $this->createStub(Image::class),
            $this->createStub(Order::class),
            $categoryPermission,
        );
    }

    private function createControllerWithOrderStub(Order $categoryOrder): CategoryController
    {
        return new CategoryController(
            $this->createStub(Image::class),
            $categoryOrder,
            $this->createStub(Permission::class),
        );
    }

    private function createControllerWithDependencies(
        Image $categoryImage,
        Order $categoryOrder,
        Permission $categoryPermission,
    ): CategoryController {
        return new CategoryController($categoryImage, $categoryOrder, $categoryPermission);
    }

    /**
     * @param array<string>|null $allowedLanguages languages the rights are restricted to (null = unrestricted)
     */
    private function createAuthenticatedContainer(
        ?Session $session = null,
        ?array $allowedLanguages = ['en', 'de'],
    ): ContainerInterface {
        return $this->createAuthenticatedContainerWithAllowedCategories($session, null, $allowedLanguages);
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
     * @param array<int>|null $allowedCategories categories the rights are restricted to (null = unrestricted)
     * @param array<string>|null $allowedLanguages languages the rights are restricted to (null = unrestricted)
     */
    private function createAuthenticatedContainerWithAllowedCategories(
        ?Session $session,
        ?array $allowedCategories,
        ?array $allowedLanguages = ['en', 'de'],
    ): ContainerInterface {
        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => $userId === 42
                && in_array(
                    $right,
                    [
                        PermissionType::CATEGORY_ADD->value,
                        PermissionType::CATEGORY_DELETE->value,
                        PermissionType::CATEGORY_EDIT->value,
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
                        PermissionType::CATEGORY_ADD->value,
                        PermissionType::CATEGORY_DELETE->value,
                        PermissionType::CATEGORY_EDIT->value,
                    ],
                    true,
                ),
                    => RightScope::none(),
                default => RightScope::ofGrants(new RightGrant($allowedCategories, $allowedLanguages)),
            });

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

        $session ??= new Session(new MockArraySessionStorage());
        $adminLog = $this->createStub(\phpMyFAQ\Administration\AdminLog::class);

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
    public function testDeleteRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'test-token',
            'categoryId' => 1,
            'language' => 'en',
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'delete', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testPermissionsRequiresAuthentication(): void
    {
        $request = new Request([], [], ['categories' => '1,2']);
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'permissions', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testTranslationsRequiresAuthentication(): void
    {
        $request = new Request([], [], ['categoryId' => 1]);
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'translations', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateOrderRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'test-token',
            'categoryTree' => [],
            'categoryId' => 1,
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'updateOrder', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testPermissionsReturnsBadRequestForNonIntegerCategoriesWhenAuthenticated(): void
    {
        $request = new Request([], [], ['categories' => 'foo,bar']);
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->permissions($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Only integer values are valid.', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateOrderReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'invalid-token',
            'categoryTree' => [],
            'categoryId' => 1,
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->updateOrder($request);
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
            'csrfToken' => 'invalid-token',
            'categoryId' => 1,
            'language' => 'en',
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testPermissionsReturnsUserAndGroupPermissionsWhenAuthenticated(): void
    {
        $categoryPermission = $this->createMock(Permission::class);
        $categoryPermission
            ->expects($this->exactly(2))
            ->method('get')
            ->willReturnCallback(static function (string $type, array $categories): array {
                if ($type === Permission::USER) {
                    return ['user' => $categories];
                }

                return ['group' => $categories];
            });

        $controller = $this->createControllerWithPermissionStub($categoryPermission);
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->permissions(new Request([], [], ['categories' => '1']));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['user' => [1]], $payload['user']);
        self::assertSame(['group' => [1]], $payload['group']);
    }

    /**
     * @throws \Exception
     */
    public function testPermissionsUsesDefaultAllCategoriesWhenAttributeMissing(): void
    {
        $categoryPermission = $this->createMock(Permission::class);
        $categoryPermission
            ->expects($this->exactly(2))
            ->method('get')
            ->willReturnCallback(static function (string $type, array $categories): array {
                return match ($type) {
                    Permission::USER => ['user' => $categories],
                    Permission::GROUP => ['group' => $categories],
                };
            });

        $controller = $this->createControllerWithPermissionStub($categoryPermission);
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->permissions(new Request());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['user' => [-1]], $payload['user']);
        self::assertSame(['group' => [-1]], $payload['group']);
    }

    /**
     * @throws \Exception
     */
    public function testTranslationsReturnsArrayWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->translations(new Request([], [], ['categoryId' => 1]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertIsArray($payload);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateOrderReturnsSuccessForValidCsrfWhenAuthenticated(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('category');
        $this->setCsrfCookie('category', $csrfToken);

        $categoryOrder = $this->createMock(Order::class);
        $categoryOrder
            ->expects($this->once())
            ->method('setCategoryTree')
            ->with($this->callback(static function (array $tree): bool {
                return isset($tree[0]) && is_object($tree[0]) && $tree[0]->id === 1;
            }));
        $categoryOrder->expects($this->once())->method('getParentId')->willReturn(0);

        $controller = $this->createControllerWithOrderStub($categoryOrder);
        $controller->setContainer($this->createAuthenticatedContainer($session, null));

        $response = $controller->updateOrder(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
            'categoryTree' => [['id' => 1, 'children' => []]],
            'categoryId' => 1,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
        $this->removeCsrfCookie('category');
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsSuccessForValidCsrfWhenAuthenticated(): void
    {
        $this->configuration->getDb()->query("INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active, image, show_home)
             VALUES (99, 'en', 0, 'Delete Me', '', 1, -1, 1, '', 0)");

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('category');
        $this->setCsrfCookie('category', $csrfToken);

        $categoryImage = $this->createMock(Image::class);
        $categoryImage->expects($this->once())->method('setFileName')->with('');
        $categoryImage->expects($this->once())->method('delete');

        $categoryOrder = $this->createMock(Order::class);
        $categoryOrder->expects($this->once())->method('remove')->with(99);

        $categoryPermission = $this->createMock(Permission::class);
        $categoryPermission->expects($this->exactly(2))->method('delete')->willReturn(true);

        $controller = $this->createControllerWithDependencies($categoryImage, $categoryOrder, $categoryPermission);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
            'categoryId' => 99,
            'language' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_categ_deleted'), $payload['success']);
        $this->removeCsrfCookie('category');
    }

    /**
     * Position, permissions and image belong to the category, not to one translation. Deleting
     * one of several translations used to drop the order row, so the category lost its place.
     *
     * @throws \Exception
     */
    public function testDeleteKeepsOrderPermissionsAndImageWhileAnotherTranslationRemains(): void
    {
        $this->configuration->getDb()->query("INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active, image, show_home)
             VALUES (98, 'en', 0, 'Keep Me', '', 1, -1, 1, '', 0)");
        $this->configuration->getDb()->query("INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active, image, show_home)
             VALUES (98, 'de', 0, 'Behalte mich', '', 1, -1, 1, '', 0)");

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('category');
        $this->setCsrfCookie('category', $csrfToken);

        $categoryImage = $this->createMock(Image::class);
        $categoryImage->expects($this->never())->method('delete');

        $categoryOrder = $this->createMock(Order::class);
        $categoryOrder->expects($this->never())->method('remove');

        $categoryPermission = $this->createMock(Permission::class);
        $categoryPermission->expects($this->never())->method('delete');

        $controller = $this->createControllerWithDependencies($categoryImage, $categoryOrder, $categoryPermission);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
            'categoryId' => 98,
            'language' => 'de',
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->removeCsrfCookie('category');
    }

    /**
     * The delete removes the faqcategories row selected by id and lang, so a CATEGORY_DELETE
     * right restricted to one language must not reach another language's translation.
     *
     * @throws \Exception
     */
    public function testDeleteIsForbiddenForALanguageTheUserMayNotDelete(): void
    {
        $this->configuration->getDb()->query("INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active, image, show_home)
             VALUES (99, 'en', 0, 'Keep Me', '', 1, -1, 1, '', 0)");
        $this->configuration->getDb()->query("INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active, image, show_home)
             VALUES (99, 'fr', 0, 'Gardez Moi', '', 1, -1, 1, '', 0)");

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('category');
        $this->setCsrfCookie('category', $csrfToken);

        $categoryPermission = $this->createMock(Permission::class);
        $categoryPermission->expects($this->never())->method('delete');

        $controller = $this->createControllerWithDependencies(
            $this->createStub(Image::class),
            $this->createStub(Order::class),
            $categoryPermission,
        );
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
            'categoryId' => 99,
            'language' => 'fr',
        ], JSON_THROW_ON_ERROR));

        $thrown = null;
        try {
            $controller->delete($request);
        } catch (ForbiddenException $exception) {
            $thrown = $exception;
        }

        self::assertInstanceOf(ForbiddenException::class, $thrown);
        $result = $this->configuration->getDb()->query('SELECT COUNT(*) AS total FROM faqcategories WHERE id = 99');
        self::assertSame(2, (int) $this->configuration->getDb()->fetchObject($result)->total);
        $this->removeCsrfCookie('category');
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsInternalServerErrorWhenTheRelationsCannotBeDeleted(): void
    {
        $this->configuration->getDb()->query("INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active, image, show_home)
             VALUES (99, 'en', 0, 'Delete Me', '', 1, -1, 1, '', 0)");
        // Without the relations table the second DELETE statement fails.
        $this->configuration->getDb()->query('DROP TABLE faqcategoryrelations');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('category');
        $this->setCsrfCookie('category', $csrfToken);

        $controller = $this->createControllerWithDependencies(
            $this->createStub(Image::class),
            $this->createStub(Order::class),
            $this->createStub(Permission::class),
        );
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
            'categoryId' => 99,
            'language' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame(Translation::get('ad_adus_dberr'), $payload['error']);
        $this->removeCsrfCookie('category');
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsForbiddenForRestrictedCategory(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('category');
        $this->setCsrfCookie('category', $csrfToken);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne($session));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "CATEGORY_DELETE" permission for category 666 in language "en".');

        $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
            'categoryId' => 666,
            'language' => 'en',
        ], JSON_THROW_ON_ERROR)));

        $this->removeCsrfCookie('category');
    }

    /**
     * @throws \Exception
     */
    public function testUpdateOrderReturnsForbiddenForCategoryRestrictedUser(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('category');
        $this->setCsrfCookie('category', $csrfToken);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerWithAllowedCategories($session, [10]));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "CATEGORY_EDIT" permission to reorder the category tree.');

        $controller->updateOrder(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
            'categoryTree' => [['id' => 10, 'children' => []]],
            'categoryId' => 10,
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * The order of the category tree applies to every language, so a right restricted to
     * languages is refused like a right restricted to categories, and nothing is reordered.
     *
     * @throws \Exception
     */
    public function testUpdateOrderReturnsForbiddenForLanguageRestrictedUser(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('category');
        $this->setCsrfCookie('category', $csrfToken);

        $categoryOrder = $this->createMock(Order::class);
        $categoryOrder->expects($this->never())->method('setCategoryTree');
        $categoryOrder->expects($this->never())->method('getParentId');

        $controller = $this->createControllerWithOrderStub($categoryOrder);
        $controller->setContainer($this->createAuthenticatedContainerWithAllowedCategories($session, null, ['en']));

        try {
            $controller->updateOrder(new Request([], [], [], [], [], [], json_encode([
                'csrfToken' => $csrfToken,
                'categoryTree' => [['id' => 1, 'children' => []]],
                'categoryId' => 1,
            ], JSON_THROW_ON_ERROR)));
            self::fail('A language-restricted right must not reorder the category tree.');
        } catch (ForbiddenException $exception) {
            self::assertSame(
                'User has no "CATEGORY_EDIT" permission to reorder the category tree.',
                $exception->getMessage(),
            );
        } finally {
            $this->removeCsrfCookie('category');
        }
    }

    public function testTranslationsReturnsForbiddenForACategoryOutsideTheScope(): void
    {
        $request = new Request();
        $request->attributes->set('categoryId', 666);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne());

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "CATEGORY_EDIT" permission for category 666.');
        $controller->translations($request);
    }

    public function testTranslationsAnswersForACategoryInsideTheScope(): void
    {
        $request = new Request();
        $request->attributes->set('categoryId', 1);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne());

        self::assertSame(Response::HTTP_OK, $controller->translations($request)->getStatusCode());
    }

    public function testPermissionsReturnsForbiddenForACategoryOutsideTheScope(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne());

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "CATEGORY_EDIT" permission for category 666.');
        $controller->permissions(new Request([], [], ['categories' => '1,666']));
    }

    public function testPermissionsAnswersForACategoryInsideTheScope(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne());

        self::assertSame(
            Response::HTTP_OK,
            $controller->permissions(new Request([], [], ['categories' => '1']))->getStatusCode(),
        );
    }

    public function testPermissionsWithoutCategoriesStillAnswersForARestrictedUser(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne());

        self::assertSame(Response::HTTP_OK, $controller->permissions(new Request())->getStatusCode());
    }

    /**
     * Ids <= 0 name no category, so the question becomes "uncategorized", which only a holder
     * without category restriction may ask.
     */
    #[TestWith(['-1'])]
    #[TestWith(['0'])]
    public function testPermissionsReturnsForbiddenForIdsThatNameNoCategoryForARestrictedUser(string $categories): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne());

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "CATEGORY_EDIT" permission for uncategorized content.');
        $controller->permissions(new Request([], [], ['categories' => $categories]));
    }

    /**
     * The check asks category 1 only, because id 0 names no category; the read must not return
     * the rows stored under id 0 either.
     */
    public function testPermissionsReadsOnlyTheCheckedCategoriesForARestrictedUser(): void
    {
        $categoryPermission = new Permission($this->configuration);
        $categoryPermission->add(Permission::USER, [1], [4711]);
        $categoryPermission->add(Permission::USER, [0], [4712]);
        $categoryPermission->add(Permission::GROUP, [1], [815]);
        $categoryPermission->add(Permission::GROUP, [0], [816]);

        $controller = $this->createControllerWithPermissionStub($categoryPermission);
        $controller->setContainer($this->createAuthenticatedContainerRestrictedToCategoryOne());

        $response = $controller->permissions(new Request([], [], ['categories' => '1,0']));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertContains(4711, $payload['user']);
        self::assertNotContains(4712, $payload['user']);
        self::assertContains(815, $payload['group']);
        self::assertNotContains(816, $payload['group']);
    }

    #[TestWith(['-1'])]
    #[TestWith(['0'])]
    public function testPermissionsAnswersIdsThatNameNoCategoryForAnUnrestrictedUser(string $categories): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        self::assertSame(
            Response::HTTP_OK,
            $controller->permissions(new Request([], [], ['categories' => $categories]))->getStatusCode(),
        );
    }

    private function setCsrfCookie(string $page, string $token): void
    {
        $_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)] = $token;
    }

    private function removeCsrfCookie(string $page): void
    {
        unset($_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)]);
    }
}
