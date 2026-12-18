<?php

declare(strict_types=1);

namespace phpMyFAQ\Faq;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\System;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Session\Session;

/**
 * A FAQ that carries no restriction of its own is still only readable through a category the
 * requester may enter: the permissions of the category override those of the FAQ.
 */
#[AllowMockObjectsWithoutExpectations]
#[CoversClass(FaqRepository::class)]
#[CoversClass(QueryHelper::class)]
#[UsesNamespace('phpMyFAQ')]
final class CategoryPermissionReadTest extends TestCase
{
    use TestDatabaseTrait;

    private const int RESTRICTED_CATEGORY = 101;
    private const int PUBLIC_CATEGORY = 102;
    private const int MEMBER_GROUP = 5;
    private const int OTHER_GROUP = 6;

    private const int RESTRICTED_FAQ = 9101;
    private const int PUBLIC_FAQ = 9102;
    private const int FAQ_IN_BOTH = 9103;

    private const array ANONYMOUS = [-1, [-1]];
    private const array NON_MEMBER = [7, [-1]];
    private const array MEMBER_OF_ANOTHER_GROUP = [8, [-1, self::OTHER_GROUP]];
    private const array MEMBER = [9, [-1, self::MEMBER_GROUP]];

    private Configuration $configuration;

    private FaqRepository $faqRepository;

    protected function setUp(): void
    {
        parent::setUp();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        new ReflectionProperty(Configuration::class, 'configuration')->setValue(null, null);

        $this->configuration = new Configuration($this->connectToTestDatabaseCopy(new Sqlite3()));
        $this->configuration->set('main.currentVersion', System::getVersion());
        $this->configuration->set('main.language', 'language_en.php');
        $this->configuration->set('security.permLevel', 'medium');

        $this->configuration->setLanguage(new Language($this->configuration, $this->createStub(Session::class)));
        Language::$language = 'en';

        $this->faqRepository = new FaqRepository($this->configuration);
        // These tests exercise the category ACL, not the FAQ read right.
        $this->faqRepository->setReadScope(ReadScope::unrestricted());

        $this->seedCategory(self::RESTRICTED_CATEGORY, self::MEMBER_GROUP);
        $this->seedCategory(self::PUBLIC_CATEGORY, -1);
        $this->seedUnrestrictedFaq(self::RESTRICTED_FAQ, [self::RESTRICTED_CATEGORY]);
        $this->seedUnrestrictedFaq(self::PUBLIC_FAQ, [self::PUBLIC_CATEGORY]);
        $this->seedUnrestrictedFaq(self::FAQ_IN_BOTH, [self::RESTRICTED_CATEGORY, self::PUBLIC_CATEGORY]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        Language::$language = '';
    }

    private function seedCategory(int $categoryId, int $groupId): void
    {
        $database = $this->configuration->getDb();
        $prefix = Database::getTablePrefix();

        $database->query(sprintf(
            "INSERT INTO %sfaqcategories (id, lang, parent_id, name, description, user_id, group_id, active, show_home, image)
             VALUES (%d, 'en', 0, 'Category %d', '', 1, -1, 1, 0, '')",
            $prefix,
            $categoryId,
            $categoryId,
        ));
        $database->query(sprintf(
            'INSERT INTO %sfaqcategory_group (category_id, group_id) VALUES (%d, %d)',
            $prefix,
            $categoryId,
            $groupId,
        ));
        $database->query(sprintf(
            'INSERT INTO %sfaqcategory_user (category_id, user_id) VALUES (%d, -1)',
            $prefix,
            $categoryId,
        ));
    }

    /**
     * @param list<int> $categoryIds
     */
    private function seedUnrestrictedFaq(int $faqId, array $categoryIds): void
    {
        $database = $this->configuration->getDb();
        $prefix = Database::getTablePrefix();

        $database->query(sprintf(
            "INSERT INTO %sfaqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, email, comment, updated, date_start, date_end, created, notes, sticky_order)
             VALUES (%d, 'en', %d, 0, '%s', 1, 'Keywords', 'Question %d', 'Answer %d', 'Author', 'author@example.com', 'y', '20260301010101', '00000000000000', '99991231235959', '2026-03-01 01:01:01', '', 0)",
            $prefix,
            $faqId,
            $faqId,
            FaqStatus::Published->value,
            $faqId,
            $faqId,
        ));
        $database->query(sprintf(
            "INSERT INTO %sfaqvisits (id, lang, visits, last_visit) VALUES (%d, 'en', 1, 0)",
            $prefix,
            $faqId,
        ));
        $database->query(sprintf('INSERT INTO %sfaqdata_user (record_id, user_id) VALUES (%d, -1)', $prefix, $faqId));
        $database->query(sprintf('INSERT INTO %sfaqdata_group (record_id, group_id) VALUES (%d, -1)', $prefix, $faqId));

        foreach ($categoryIds as $categoryId) {
            $database->query(sprintf(
                "INSERT INTO %sfaqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (%d, 'en', %d, 'en')",
                $prefix,
                $categoryId,
                $faqId,
            ));
        }
    }

    /**
     * @return array<string, array{0: array{0: int, 1: list<int>}}>
     */
    public static function requesterWithoutCategoryAccessProvider(): array
    {
        return [
            'anonymous' => [self::ANONYMOUS],
            'registered non-member' => [self::NON_MEMBER],
            'member of another group' => [self::MEMBER_OF_ANOTHER_GROUP],
        ];
    }

    /**
     * Every way the repository hands out a single FAQ or a list of them.
     *
     * @param array{0: int, 1: list<int>} $requester
     * @return array<string, list<int>> the FAQ ids each read path returns
     */
    private function readableFaqIds(array $requester): array
    {
        [$userId, $groups] = $requester;
        $faqIds = [self::RESTRICTED_FAQ, self::PUBLIC_FAQ, self::FAQ_IN_BOTH];
        $database = $this->configuration->getDb();

        $read = [];
        foreach ($faqIds as $faqId) {
            $result = $this->faqRepository->getFaqResult($faqId, 'en', null, false, $userId, $groups, true);
            if ($database->fetchObject($result) instanceof \stdClass) {
                $read['getFaqResult'][] = $faqId;
            }

            if ($this->faqRepository->isFaqVisibleForUser($faqId, 'en', $userId, $groups, true)) {
                $read['isFaqVisibleForUser'][] = $faqId;
            }

            if ($this->faqRepository->fetchRowBySolutionId($faqId, $userId, $groups, true) instanceof \stdClass) {
                $read['fetchRowBySolutionId'][] = $faqId;
            }

            if ($this->faqRepository->getIdFromSolutionId($faqId, $userId, $groups, true) !== []) {
                $read['getIdFromSolutionId'][] = $faqId;
            }
        }

        $read['fetchFaqByIdAndCategoryId'] = [];
        foreach ([self::RESTRICTED_CATEGORY, self::PUBLIC_CATEGORY] as $categoryId) {
            foreach ($faqIds as $faqId) {
                $row = $this->faqRepository->fetchFaqByIdAndCategoryId(
                    $faqId,
                    $categoryId,
                    true,
                    $userId,
                    $groups,
                    true,
                );
                if ($row !== null) {
                    $read['fetchFaqByIdAndCategoryId'][] = $faqId;
                }
            }
        }

        $read['fetchStickyFaqs'] = array_map(
            static fn(\stdClass $row): int => (int) $row->id,
            $this->faqRepository->fetchStickyFaqs($userId, $groups, true),
        );
        $read['fetchFaqsByIds'] = array_map(
            static fn(\stdClass $row): int => (int) $row->id,
            $this->faqRepository->fetchFaqsByIds(implode(',', $faqIds), true, $userId, $groups, true),
        );

        return array_map(static function (array $ids): array {
            $ids = array_values(array_unique($ids));
            sort($ids);

            return $ids;
        }, $read);
    }

    /**
     * @param array{0: int, 1: list<int>} $requester
     */
    #[DataProvider('requesterWithoutCategoryAccessProvider')]
    public function testFaqInARestrictedCategoryIsHiddenFromARequesterOutsideTheGroup(array $requester): void
    {
        foreach ($this->readableFaqIds($requester) as $readPath => $faqIds) {
            self::assertSame([self::PUBLIC_FAQ, self::FAQ_IN_BOTH], $faqIds, $readPath);
        }
    }

    public function testFaqInARestrictedCategoryIsReadableForAMemberOfTheGroup(): void
    {
        foreach ($this->readableFaqIds(self::MEMBER) as $readPath => $faqIds) {
            self::assertSame([self::RESTRICTED_FAQ, self::PUBLIC_FAQ, self::FAQ_IN_BOTH], $faqIds, $readPath);
        }
    }

    /**
     * A FAQ that also sits in a public category is public, but not under the restricted one.
     *
     * @param array{0: int, 1: list<int>} $requester
     */
    #[DataProvider('requesterWithoutCategoryAccessProvider')]
    public function testRestrictedCategoryDoesNotHandOutAFaqThatIsPublicElsewhere(array $requester): void
    {
        [$userId, $groups] = $requester;

        self::assertNull($this->faqRepository->fetchFaqByIdAndCategoryId(
            self::FAQ_IN_BOTH,
            self::RESTRICTED_CATEGORY,
            true,
            $userId,
            $groups,
            true,
        ));
        self::assertNotNull($this->faqRepository->fetchFaqByIdAndCategoryId(
            self::FAQ_IN_BOTH,
            self::PUBLIC_CATEGORY,
            true,
            $userId,
            $groups,
            true,
        ));
    }

    public function testCategoryRestrictedToAUserHidesItsFaqsFromEveryoneElse(): void
    {
        $database = $this->configuration->getDb();
        $database->query(sprintf(
            'UPDATE %sfaqcategory_user SET user_id = 9 WHERE category_id = %d',
            Database::getTablePrefix(),
            self::PUBLIC_CATEGORY,
        ));

        self::assertFalse($this->faqRepository->isFaqVisibleForUser(self::PUBLIC_FAQ, 'en', -1, [-1], true));
        self::assertFalse($this->faqRepository->isFaqVisibleForUser(self::PUBLIC_FAQ, 'en', 7, [-1], true));
        self::assertTrue($this->faqRepository->isFaqVisibleForUser(self::PUBLIC_FAQ, 'en', 9, [-1], true));
    }

    public function testBasicPermissionLevelIgnoresTheGroupsOfACategory(): void
    {
        $this->configuration->set('security.permLevel', 'basic');

        self::assertTrue($this->faqRepository->isFaqVisibleForUser(self::RESTRICTED_FAQ, 'en', -1, [-1], false));
    }

    /**
     * The FAQ page and the PDF export name the category in their URL.
     *
     * @param array{0: int, 1: list<int>} $requester
     */
    #[DataProvider('requesterWithoutCategoryAccessProvider')]
    public function testFaqIsNotReadableInACategoryTheRequesterMayNotEnter(array $requester): void
    {
        [$userId, $groups] = $requester;

        self::assertFalse($this->faqRepository->isFaqReadableInCategory(
            self::FAQ_IN_BOTH,
            'en',
            self::RESTRICTED_CATEGORY,
            $userId,
            $groups,
            true,
        ));
        self::assertTrue($this->faqRepository->isFaqReadableInCategory(
            self::FAQ_IN_BOTH,
            'en',
            self::PUBLIC_CATEGORY,
            $userId,
            $groups,
            true,
        ));
    }

    public function testFaqIsReadableInARestrictedCategoryForAMemberOfTheGroup(): void
    {
        [$userId, $groups] = self::MEMBER;

        self::assertTrue($this->faqRepository->isFaqReadableInCategory(
            self::RESTRICTED_FAQ,
            'en',
            self::RESTRICTED_CATEGORY,
            $userId,
            $groups,
            true,
        ));
    }

    public function testFaqIsNotReadableInACategoryItIsNotListedIn(): void
    {
        self::assertFalse($this->faqRepository->isFaqReadableInCategory(
            self::PUBLIC_FAQ,
            'en',
            self::RESTRICTED_CATEGORY,
            9,
            [-1, self::MEMBER_GROUP],
            true,
        ));
    }

    /**
     * The category listing reads a category without a user row as open to all users; its FAQs
     * must not disappear from a category the reader still sees.
     */
    public function testCategoryWithoutAUserRowAdmitsAllUsers(): void
    {
        $this->configuration->getDb()->query(sprintf(
            'DELETE FROM %sfaqcategory_user WHERE category_id = %d',
            Database::getTablePrefix(),
            self::PUBLIC_CATEGORY,
        ));

        self::assertTrue($this->faqRepository->isFaqVisibleForUser(self::PUBLIC_FAQ, 'en', -1, [-1], true));
        self::assertTrue($this->faqRepository->isFaqVisibleForUser(self::PUBLIC_FAQ, 'en', 7, [-1], true));
        self::assertFalse($this->faqRepository->isFaqVisibleForUser(self::RESTRICTED_FAQ, 'en', 7, [-1], true));
    }

    public function testLanguageOnlyReadScopeHidesTheCategoryOfAnotherLanguage(): void
    {
        $this->faqRepository->setReadScope($this->languageOnlyScope('de'));

        self::assertFalse($this->faqRepository->isFaqReadableInCategory(
            self::PUBLIC_FAQ,
            'en',
            self::PUBLIC_CATEGORY,
            7,
            [-1],
            true,
        ));
        self::assertNull($this->faqRepository->fetchReadableCategoryId(self::PUBLIC_FAQ, 'en', 7, [-1], true));
    }

    public function testLanguageOnlyReadScopeKeepsTheCategoryOfItsLanguage(): void
    {
        $this->faqRepository->setReadScope($this->languageOnlyScope('en'));

        self::assertTrue($this->faqRepository->isFaqReadableInCategory(
            self::PUBLIC_FAQ,
            'en',
            self::PUBLIC_CATEGORY,
            7,
            [-1],
            true,
        ));
        self::assertSame(
            self::PUBLIC_CATEGORY,
            $this->faqRepository->fetchReadableCategoryId(self::PUBLIC_FAQ, 'en', 7, [-1], true),
        );
    }

    private function languageOnlyScope(string $language): ReadScope
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission->method('getScopeForRight')->willReturn(RightScope::ofGrants(new RightGrant(languages: [$language])));

        return ReadScope::forUser($permission, 7);
    }
}
