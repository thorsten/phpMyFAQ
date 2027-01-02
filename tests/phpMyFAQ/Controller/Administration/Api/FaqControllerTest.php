<?php

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[AllowMockObjectsWithoutExpectations]
class FaqControllerTest extends TestCase
{
    private const int USER_ID = 23;

    private function resolveActiveState(mixed $active, bool $canApprove): string
    {
        $reflection = new ReflectionClass(FaqController::class);
        $controller = $reflection->newInstanceWithoutConstructor();

        // A user holding every right except, optionally, the "approve FAQ" right.
        $permission = $this->createMock(BasicPermission::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right) => $canApprove || $right !== PermissionType::FAQ_APPROVE->value,
            );

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('getUserId')->willReturn(self::USER_ID);
        $currentUser->perm = $permission;

        $reflection->getParentClass()->getProperty('currentUser')->setValue($controller, $currentUser);

        return $reflection->getMethod('resolveActiveState')->invoke($controller, $active);
    }

    /**
     * Security regression: the create and update endpoints must not publish a FAQ for users
     * who only hold the "add FAQ" or "edit FAQ" right, publishing requires "approve FAQ".
     */
    #[DataProvider('activeStateProvider')]
    public function testResolveActiveStateRequiresApprovePermission(
        mixed $active,
        bool $canApprove,
        string $expected,
    ): void {
        $this->assertSame($expected, $this->resolveActiveState($active, $canApprove));
    }

    public static function activeStateProvider(): array
    {
        return [
            'publish without approve right is refused' => ['yes', false, 'no'],
            'publish with approve right is kept' => ['yes', true, 'yes'],
            'inactive without approve right stays inactive' => ['no', false, 'no'],
            'inactive with approve right stays inactive' => ['no', true, 'no'],
            'unknown value is treated as inactive' => ['1', true, 'no'],
            'missing value is treated as inactive' => [null, true, 'no'],
        ];
    }

    private function invokeAuthorization(string $method, bool $isSuperAdmin, mixed ...$arguments): bool
    {
        $reflection = new ReflectionClass(FaqController::class);
        $controller = $reflection->newInstanceWithoutConstructor();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $dbHandle = new Sqlite3();
        $dbHandle->connect(PMF_TEST_DIR . '/test.db', '', '');
        $configuration = new Configuration($dbHandle);
        $configuration->set('security.permLevel', 'basic');

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('getUserId')->willReturn(self::USER_ID);
        $currentUser->method('isSuperAdmin')->willReturn($isSuperAdmin);
        $currentUser->perm = $this->createMock(BasicPermission::class);

        $parent = $reflection->getParentClass();
        $parent->getProperty('currentUser')->setValue($controller, $currentUser);
        $parent->getProperty('configuration')->setValue($controller, $configuration);

        return $reflection->getMethod($method)->invoke($controller, ...$arguments);
    }

    /**
     * Security regression: the global FAQ rights must not be sufficient to modify, activate, mark as
     * sticky or delete a FAQ the user has no access to (BOLA on the admin FAQ API).
     */
    public function testCanManageFaqsRefusesNonExistingOrInaccessibleFaq(): void
    {
        $this->assertFalse($this->invokeAuthorization('canManageFaqs', false, [987654321], 'en'));
        $this->assertFalse($this->invokeAuthorization('canManageFaqs', false, ['987654321', 987654322], 'en'));
    }

    public function testCanManageFaqsAllowsSuperAdmin(): void
    {
        $this->assertTrue($this->invokeAuthorization('canManageFaqs', true, [987654321], 'en'));
    }

    public function testCanManageCategoriesRefusesNonExistingCategory(): void
    {
        $this->assertFalse($this->invokeAuthorization('canManageCategories', false, [987654]));
    }

    public function testCanManageCategoriesIgnoresInvalidIds(): void
    {
        $this->assertTrue($this->invokeAuthorization('canManageCategories', false, [false, null, 0, -3]));
    }

    public function testCanManageCategoriesAllowsSuperAdmin(): void
    {
        $this->assertTrue($this->invokeAuthorization('canManageCategories', true, [987654]));
    }

    /**
     * Regression for #5019: a payload without "categories[]" must not raise an undefined property error.
     */
    #[DataProvider('selectedCategoriesProvider')]
    public function testGetSelectedCategories(object $data, array $expected): void
    {
        $reflection = new ReflectionClass(FaqController::class);
        $controller = $reflection->newInstanceWithoutConstructor();

        $this->assertSame($expected, $reflection->getMethod('getSelectedCategories')->invoke($controller, $data));
    }

    public static function selectedCategoriesProvider(): array
    {
        return [
            'missing key' => [(object) [], []],
            'single category' => [(object) ['categories[]' => '3'], [3]],
            'multiple categories' => [(object) ['categories[]' => ['3', '7']], [3, 7]],
            'invalid values are dropped' => [(object) ['categories[]' => ['abc', '0', '-2', '5']], [5]],
            'empty string' => [(object) ['categories[]' => ''], []],
        ];
    }

    /**
     * Security regression: the FAQ endpoints are gated by the FAQ rights only, so they must never write
     * the category permission tables. Changing a category ACL requires the "edit category" right.
     */
    public function testFaqEndpointsDoNotWriteCategoryPermissions(): void
    {
        $source = file_get_contents((new ReflectionClass(FaqController::class))->getFileName());

        $this->assertStringNotContainsString('phpMyFAQ\\Category\\Permission', $source);
        $this->assertStringNotContainsString('faqcategory_user', $source);
        $this->assertStringNotContainsString('faqcategory_group', $source);
    }
}
