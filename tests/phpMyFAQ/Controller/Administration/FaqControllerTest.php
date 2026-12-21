<?php

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Category;
use phpMyFAQ\Category\Permission as CategoryPermission;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Entity\CategoryEntity;
use phpMyFAQ\Language;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Question;
use phpMyFAQ\Session\Token;
use phpMyFAQ\System;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[AllowMockObjectsWithoutExpectations]
class FaqControllerTest extends TestCase
{
    protected function setUp(): void
    {
        (new ReflectionProperty(Token::class, 'instance'))->setValue(null, null);
        $_COOKIE = [];

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(Token::class, 'instance'))->setValue(null, null);
        $_COOKIE = [];
    }

    private function buildController(
        Session $session,
        CurrentUser $actingUser,
        ?Configuration $configuration = null,
    ): FaqController {
        $controller = (new ReflectionClass(FaqController::class))->newInstanceWithoutConstructor();

        $container = $this->createMock(ContainerBuilder::class);
        $container
            ->method('get')
            ->willReturnCallback(static function (string $id) use ($session) {
                return $id === 'session' ? $session : null;
            });

        $reflection = new ReflectionClass(FaqController::class);
        $parent = $reflection->getParentClass();
        while ($parent !== false && !$parent->hasProperty('currentUser')) {
            $parent = $parent->getParentClass();
        }

        $parent->getProperty('container')->setValue($controller, $container);
        $parent->getProperty('currentUser')->setValue($controller, $actingUser);
        if ($configuration !== null) {
            $parent->getProperty('configuration')->setValue($controller, $configuration);
        }

        return $controller;
    }

    /**
     * Opening the translation editor must require the dedicated FAQ_TRANSLATE right, not FAQ_ADD:
     * a user holding only "add FAQ" must not be able to read the content of existing (possibly
     * inactive) FAQ records via the translate page.
     */
    public function testTranslateRequiresTranslatePermissionAndRejectsAddOnlyUser(): void
    {
        $session = new Session(new MockArraySessionStorage());

        // The acting user holds 'add_faq' but NOT 'translate_faq'.
        $perm = $this->createMock(PermissionInterface::class);
        $perm->method('hasPermission')->willReturnCallback(
            static fn(int $userId, mixed $right): bool => $right === PermissionType::FAQ_ADD->value,
        );

        $actingUser = $this->createMock(CurrentUser::class);
        $actingUser->perm = $perm;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn(5);

        $controller = $this->buildController($session, $actingUser);

        $request = new Request();
        $request->attributes->set('faqId', '1');
        $request->attributes->set('faqLanguage', 'en');

        $this->expectException(ForbiddenException::class);
        $controller->translate($request);
    }

    /**
     * Builds a controller whose container serves the given open question row for any id.
     *
     * @param array<string, int|string> $questionRow
     */
    private function controllerServingQuestion(array $questionRow, CurrentUser $actingUser): FaqController
    {
        $question = $this->createMock(Question::class);
        $question->method('get')->willReturn($questionRow);

        $controller = (new ReflectionClass(FaqController::class))->newInstanceWithoutConstructor();

        $container = $this->createMock(ContainerBuilder::class);
        $container
            ->method('get')
            ->willReturnCallback(static fn(string $id) => $id === 'phpmyfaq.question' ? $question : null);

        $parent = (new ReflectionClass(FaqController::class))->getParentClass();
        while ($parent !== false && !$parent->hasProperty('currentUser')) {
            $parent = $parent->getParentClass();
        }

        $parent->getProperty('container')->setValue($controller, $container);
        $parent->getProperty('currentUser')->setValue($controller, $actingUser);

        return $controller;
    }

    /**
     * @return array<string, int|string>
     */
    private static function openQuestionRow(string $isVisible): array
    {
        return [
            'id' => 42,
            'lang' => 'en',
            'username' => 'Questioner',
            'email' => 'questioner@example.org',
            'category_id' => 1,
            'question' => 'Hidden question text',
            'created' => '20261201000000',
            'is_visible' => $isVisible,
        ];
    }

    /**
     * Open questions waiting for moderation (is_visible = 'N') are only listed in the open questions
     * queue, which requires QUESTION_DELETE. The answer page must not hand their text to a user
     * holding only FAQ_ADD.
     */
    public function testAnswerRejectsHiddenQuestionForUserHoldingOnlyFaqAddPermission(): void
    {
        $controller = $this->controllerServingQuestion(
            self::openQuestionRow('N'),
            $this->userHolding([PermissionType::FAQ_ADD]),
        );

        $this->expectException(ForbiddenException::class);
        (new ReflectionMethod(FaqController::class, 'getAnswerableQuestion'))->invoke($controller, 42);
    }

    public function testAnswerReturnsHiddenQuestionForUserHoldingQuestionDeletePermission(): void
    {
        $controller = $this->controllerServingQuestion(
            self::openQuestionRow('N'),
            $this->userHolding([PermissionType::FAQ_ADD, PermissionType::QUESTION_DELETE]),
        );

        $questionData = (new ReflectionMethod(FaqController::class, 'getAnswerableQuestion'))->invoke($controller, 42);

        $this->assertSame('Hidden question text', $questionData['question']);
    }

    public function testAnswerReturnsVisibleQuestionForUserHoldingOnlyFaqAddPermission(): void
    {
        $controller = $this->controllerServingQuestion(
            self::openQuestionRow('Y'),
            $this->userHolding([PermissionType::FAQ_ADD]),
        );

        $questionData = (new ReflectionMethod(FaqController::class, 'getAnswerableQuestion'))->invoke($controller, 42);

        $this->assertSame('Hidden question text', $questionData['question']);
    }

    public function testAnswerReturnsEmptyResultForUnknownQuestion(): void
    {
        $controller = $this->controllerServingQuestion([], $this->userHolding([PermissionType::FAQ_ADD]));

        $questionData = (new ReflectionMethod(FaqController::class, 'getAnswerableQuestion'))->invoke($controller, 42);

        $this->assertSame([], $questionData);
    }

    /**
     * @param PermissionType[] $granted
     */
    private function userHolding(array $granted): CurrentUser
    {
        $grantedValues = array_map(static fn(PermissionType $type): string => $type->value, $granted);

        $perm = $this->createMock(PermissionInterface::class);
        $perm->method('hasPermission')->willReturnCallback(static fn(int $userId, mixed $right): bool => in_array(
            $right,
            $grantedValues,
            strict: true,
        ));

        $actingUser = $this->createMock(CurrentUser::class);
        $actingUser->perm = $perm;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn(87);

        return $actingUser;
    }

    /**
     * The FAQ overview is gated on FAQ_EDIT only: its menu entry, its data endpoint (admin.api.faqs)
     * and the edit links all require that right, while approving, deleting and adding are enforced
     * per action by the API. Requiring all four rights just to open the list made the menu entry and
     * the dashboard shortcut lead to a 403 for users holding FAQ_EDIT but e.g. not FAQ_APPROVE
     * (see GitHub issue #4691).
     */
    public function testIndexRequiresOnlyFaqEditPermission(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $controller = $this->buildController(
            $session,
            $this->userHolding([PermissionType::FAQ_EDIT, PermissionType::FAQ_DELETE]),
        );

        try {
            $controller->index(new Request());
        } catch (ForbiddenException $forbiddenException) {
            $this->fail('A user holding FAQ_EDIT must pass the permission gate of the FAQ overview.');
        } catch (\Throwable) {
            // Only the permission gate is under test; the controller's rendering dependencies
            // (category tree, Twig environment) are intentionally not wired up in this unit test.
        }

        $this->addToAssertionCount(1);
    }

    public function testIndexRejectsUserWithoutFaqEditPermission(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $controller = $this->buildController(
            $session,
            $this->userHolding([PermissionType::FAQ_ADD, PermissionType::FAQ_APPROVE, PermissionType::FAQ_DELETE]),
        );

        $this->expectException(ForbiddenException::class);
        $controller->index(new Request());
    }

    /**
     * Copying pre-fills the editor with the full source record, including inactive drafts,
     * restricted records and the private editor notes. FAQ_ADD only covers the copy that will be
     * created, so reading the source must require the same right as the edit page: FAQ_EDIT.
     */
    public function testCopyRejectsUserHoldingOnlyFaqAddPermission(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $controller = $this->buildController($session, $this->userHolding([PermissionType::FAQ_ADD]));

        $request = new Request();
        $request->attributes->set('faqId', '1');
        $request->attributes->set('faqLanguage', 'en');

        $this->expectException(ForbiddenException::class);
        $controller->copy($request);
    }

    public function testCopyRejectsUserHoldingOnlyFaqEditPermission(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $controller = $this->buildController($session, $this->userHolding([PermissionType::FAQ_EDIT]));

        $request = new Request();
        $request->attributes->set('faqId', '1');
        $request->attributes->set('faqLanguage', 'en');

        $this->expectException(ForbiddenException::class);
        $controller->copy($request);
    }

    public function testCopyAllowsUserHoldingFaqAddAndFaqEditPermission(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $controller = $this->buildController(
            $session,
            $this->userHolding([PermissionType::FAQ_ADD, PermissionType::FAQ_EDIT]),
        );

        $request = new Request();
        $request->attributes->set('faqId', '1');
        $request->attributes->set('faqLanguage', 'en');

        try {
            $controller->copy($request);
        } catch (ForbiddenException) {
            $this->fail('A user holding FAQ_ADD and FAQ_EDIT must pass the permission gate of the copy page.');
        } catch (\Throwable) {
            // Only the permission gate is under test; the rendering dependencies are not wired up.
        }

        $this->addToAssertionCount(1);
    }

    /**
     * The editor template renders the "allow comments" checkbox from the truthiness of
     * faqData['comment']. The database stores the flag as 'y'/'n' and the string 'n' is truthy
     * in Twig, so the raw record showed the checkbox as checked for every FAQ when editing,
     * copying or translating it (see GitHub issue #4751). The stored value must be mapped onto
     * the 'checked'/null contract that add() and answer() already use.
     */
    #[DataProvider('commentFlagProvider')]
    public function testNormalizeCommentFlagMapsStoredFlagOntoTemplateContract(mixed $stored, ?string $expected): void
    {
        $controller = (new ReflectionClass(FaqController::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(FaqController::class, 'normalizeCommentFlag');

        $faqData = ['id' => 1, 'title' => 'Question', 'comment' => $stored];
        $normalized = $method->invoke($controller, $faqData);

        static::assertSame($expected, $normalized['comment']);
        static::assertSame(1, $normalized['id']);
        static::assertSame('Question', $normalized['title']);
    }

    /**
     * @return array<string, array{mixed, ?string}>
     */
    public static function commentFlagProvider(): array
    {
        return [
            'comments allowed' => ['y', 'checked'],
            'comments disabled' => ['n', null],
            'empty placeholder record' => ['', null],
            'missing flag' => [null, null],
        ];
    }

    public function testNormalizeCommentFlagToleratesRecordWithoutCommentKey(): void
    {
        $controller = (new ReflectionClass(FaqController::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(FaqController::class, 'normalizeCommentFlag');

        $normalized = $method->invoke($controller, ['id' => 1]);

        static::assertArrayHasKey('comment', $normalized);
        static::assertNull($normalized['comment']);
    }

    /**
     * The "Create new revision?" radio buttons are the only way to create a FAQ revision, and the
     * update endpoint only honours them while 'records.enableAutoRevisions' is enabled. The editor
     * showed them in exactly the opposite case, so with versioning enabled the option was hidden and
     * no revision could ever be created, while with versioning disabled choosing "yes" did nothing.
     */
    #[DataProvider('autoRevisionsProvider')]
    public function testCanBeNewRevisionFollowsTheVersioningSetting(bool $enabled): void
    {
        $configuration = $this->createMock(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $item): mixed => match ($item) {
                'records.enableAutoRevisions' => $enabled,
                default => null,
            });

        $controller = $this->buildController(
            new Session(new MockArraySessionStorage()),
            $this->userHolding([PermissionType::FAQ_EDIT]),
            $configuration,
        );

        $templateVars = (new ReflectionMethod(FaqController::class, 'getBaseTemplateVars'))->invoke($controller);

        static::assertSame($enabled, $templateVars['canBeNewRevision']);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function autoRevisionsProvider(): array
    {
        return [
            'versioning enabled' => [true],
            'versioning disabled' => [false],
        ];
    }

    /**
     * Regression for GitHub issue #5019: the category tree of the FAQ editor must be built for the
     * logged-in admin. With the anonymous user (-1), categories restricted to the admin were missing,
     * so no category was selected and saving the FAQ failed. Categories restricted to other users and
     * categories without a user permission row stay hidden.
     */
    public function testCreateCategoryForCurrentAdminContainsCategoriesRestrictedToTheAdmin(): void
    {
        $dbHandle = new Sqlite3();
        $dbHandle->connect(PMF_TEST_DIR . '/test.db', '', '');
        $configuration = new Configuration($dbHandle);
        $configuration->set('main.currentVersion', System::getVersion());
        $language = new Language($configuration, $this->createStub(Session::class));
        $language->setLanguageFromConfiguration('en');
        $configuration->setLanguage($language);

        $categoryIds = [9321, 9322, 9323];
        $setup = new Category($configuration, [], false);
        foreach ($categoryIds as $categoryId) {
            $entity = new CategoryEntity();
            $entity
                ->setId($categoryId)
                ->setLang('en')
                ->setParentId(0)
                ->setName('Category ' . $categoryId)
                ->setDescription('')
                ->setUserId(1)
                ->setGroupId(-1)
                ->setActive(true)
                ->setShowHome(false)
                ->setImage('');
            $setup->create($entity);
        }

        $permission = new CategoryPermission($configuration);
        $permission->add(CategoryPermission::GROUP, $categoryIds, [-1]);
        // The acting admin built by userHolding() has the user ID 87.
        $permission->add(CategoryPermission::USER, [9321], [87]);
        $permission->add(CategoryPermission::USER, [9322], [88]);
        // 9323 has no user permission row at all.

        try {
            $session = new Session(new MockArraySessionStorage());
            $controller = $this->buildController(
                $session,
                $this->userHolding([PermissionType::FAQ_EDIT]),
                $configuration,
            );

            $method = new ReflectionMethod(FaqController::class, 'createCategoryForCurrentAdmin');
            /** @var Category $category */
            $category = $method->invoke($controller);

            $visibleIds = array_map(
                static fn(array $entry): int => (int) $entry['id'],
                $category->getCategoryTree(),
            );

            $this->assertContains(9321, $visibleIds);
            $this->assertNotContains(9322, $visibleIds);
            $this->assertNotContains(9323, $visibleIds);
        } finally {
            $permission->delete(CategoryPermission::GROUP, $categoryIds);
            $permission->delete(CategoryPermission::USER, $categoryIds);
            foreach ($categoryIds as $categoryId) {
                $setup->delete($categoryId, 'en');
            }
        }
    }
}
