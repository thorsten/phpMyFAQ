<?php

namespace phpMyFAQ\Faq;

use phpMyFAQ\Configuration;
use phpMyFAQ\Configuration\DatabaseConfiguration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\PdoSqlite;
use phpMyFAQ\Language;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;

/**
 * The FAQ listings of Statistics have to respect the permissions of the category a FAQ is listed in.
 */
#[AllowMockObjectsWithoutExpectations]
class StatisticsCategoryPermissionTest extends TestCase
{
    private const int RESTRICTED_CATEGORY = 9201;
    private const int PUBLIC_CATEGORY = 9202;
    private const int RESTRICTED_FAQ = 9201;
    private const int PUBLIC_FAQ = 9202;
    private const int SHARED_FAQ = 9203;
    private const int ALLOWED_USER = 42;
    private const int ALLOWED_GROUP = 7;

    private PdoSqlite $db;

    private Configuration $configuration;

    protected function setUp(): void
    {
        parent::setUp();

        $_SERVER['HTTP_HOST'] = 'example.com';

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $dbConfig = new DatabaseConfiguration(PMF_TEST_DIR . '/content/core/config/database.php');
        Database::setTablePrefix($dbConfig->getPrefix());
        $this->db = Database::factory($dbConfig->getType());
        $this->db->connect(
            $dbConfig->getServer(),
            $dbConfig->getUser(),
            $dbConfig->getPassword(),
            $dbConfig->getDatabase(),
            $dbConfig->getPort(),
        );
        $this->configuration = new Configuration($this->db);
        $this->configuration->set('main.referenceURL', 'https://example.com/');
        $this->configuration->set('security.permLevel', 'basic');

        $language = new Language($this->configuration, $this->createStub(Session::class));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);

        $this->cleanUp();

        $this->db->query(
            'INSERT INTO faqdata '
                . '(id, lang, solution_id, sticky, thema, content, keywords, active, author, email, updated, date_start, date_end) VALUES '
                . sprintf(
                    "(%d, 'en', 9201, 0, 'Restricted question', 'restricted answer', '', 'yes', 'Author', 'test@example.org', '20260101000000', '00000000000000', '99991231235959'), ",
                    self::RESTRICTED_FAQ,
                )
                . sprintf(
                    "(%d, 'en', 9202, 0, 'Public question', 'public answer', '', 'yes', 'Author', 'test@example.org', '20260101000000', '00000000000000', '99991231235959'), ",
                    self::PUBLIC_FAQ,
                )
                . sprintf(
                    "(%d, 'en', 9203, 0, 'Shared question', 'shared answer', '', 'yes', 'Author', 'test@example.org', '20260101000000', '00000000000000', '99991231235959')",
                    self::SHARED_FAQ,
                ),
        );

        foreach ([self::RESTRICTED_FAQ, self::PUBLIC_FAQ, self::SHARED_FAQ] as $faqId) {
            // The permissions of the FAQ records themselves are public
            $this->db->query(sprintf('INSERT INTO faqdata_user (record_id, user_id) VALUES (%d, -1)', $faqId));
            $this->db->query(sprintf('INSERT INTO faqdata_group (record_id, group_id) VALUES (%d, -1)', $faqId));
            $this->db->query(sprintf(
                "INSERT INTO faqvisits (id, lang, visits, last_visit) VALUES (%d, 'en', 10, %d)",
                $faqId,
                time(),
            ));
            $this->db->query(sprintf(
                "INSERT INTO faqvoting (id, artikel, vote, usr, datum, ip) VALUES (%d, %d, 5, 1, '0', '')",
                $faqId,
                $faqId,
            ));
        }

        $this->db->query(sprintf(
            'INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES '
            . "(%d, 'en', %d, 'en'), (%d, 'en', %d, 'en'), (%d, 'en', %d, 'en'), (%d, 'en', %d, 'en')",
            self::RESTRICTED_CATEGORY,
            self::RESTRICTED_FAQ,
            self::PUBLIC_CATEGORY,
            self::PUBLIC_FAQ,
            self::RESTRICTED_CATEGORY,
            self::SHARED_FAQ,
            self::PUBLIC_CATEGORY,
            self::SHARED_FAQ,
        ));

        $this->db->query(sprintf(
            'INSERT INTO faqcategory_user (category_id, user_id) VALUES (%d, %d), (%d, -1)',
            self::RESTRICTED_CATEGORY,
            self::ALLOWED_USER,
            self::PUBLIC_CATEGORY,
        ));
        $this->db->query(sprintf(
            'INSERT INTO faqcategory_group (category_id, group_id) VALUES (%d, %d), (%d, -1)',
            self::RESTRICTED_CATEGORY,
            self::ALLOWED_GROUP,
            self::PUBLIC_CATEGORY,
        ));
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->configuration->set('security.permLevel', 'basic');
        $_SERVER['HTTP_HOST'] = 'localhost';
    }

    private function cleanUp(): void
    {
        $faqIds = implode(', ', [self::RESTRICTED_FAQ, self::PUBLIC_FAQ, self::SHARED_FAQ]);
        $categoryIds = implode(', ', [self::RESTRICTED_CATEGORY, self::PUBLIC_CATEGORY]);

        $this->db->query(sprintf('DELETE FROM faqdata WHERE id IN (%s)', $faqIds));
        $this->db->query(sprintf('DELETE FROM faqdata_user WHERE record_id IN (%s)', $faqIds));
        $this->db->query(sprintf('DELETE FROM faqdata_group WHERE record_id IN (%s)', $faqIds));
        $this->db->query(sprintf('DELETE FROM faqvisits WHERE id IN (%s)', $faqIds));
        $this->db->query(sprintf('DELETE FROM faqvoting WHERE id IN (%s)', $faqIds));
        $this->db->query(sprintf('DELETE FROM faqcategoryrelations WHERE record_id IN (%s)', $faqIds));
        $this->db->query(sprintf('DELETE FROM faqcategory_user WHERE category_id IN (%s)', $categoryIds));
        $this->db->query(sprintf('DELETE FROM faqcategory_group WHERE category_id IN (%s)', $categoryIds));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function listingProvider(): array
    {
        return [
            'latest' => ['getLatestData'],
            'trending' => ['getTrendingData'],
            'top ten' => ['getTopTenData'],
            'top voted' => ['getTopVotedData'],
        ];
    }

    /**
     * @param int[] $groups
     * @return array<int, array<string, mixed>>
     */
    private function fetch(string $method, int $userId, array $groups = [-1]): array
    {
        $statistics = new Statistics($this->configuration);
        $statistics->setUser($userId)->setGroups($groups);

        return array_values($statistics->$method(100));
    }

    /**
     * @param array<int, array<string, mixed>> $listing
     * @return string[]
     */
    private function questions(array $listing): array
    {
        return array_column($listing, 'question');
    }

    #[DataProvider('listingProvider')]
    public function testGuestDoesNotSeeFaqOfUserRestrictedCategory(string $method): void
    {
        $listing = $this->fetch($method, -1);
        $questions = $this->questions($listing);

        $this->assertNotContains('Restricted question', $questions);
        $this->assertContains('Public question', $questions);
        $this->assertContains('Shared question', $questions);
    }

    #[DataProvider('listingProvider')]
    public function testSharedFaqLinksToReadableCategoryOnly(string $method): void
    {
        foreach ($this->fetch($method, -1) as $entry) {
            $this->assertStringNotContainsString('content/' . self::RESTRICTED_CATEGORY . '/', $entry['url']);
        }
    }

    #[DataProvider('listingProvider')]
    public function testAllowedUserSeesFaqOfUserRestrictedCategory(string $method): void
    {
        $questions = $this->questions($this->fetch($method, self::ALLOWED_USER));

        $this->assertContains('Restricted question', $questions);
        $this->assertContains('Public question', $questions);
    }

    #[DataProvider('listingProvider')]
    public function testGroupRestrictedCategoryWithGroupSupport(string $method): void
    {
        $this->configuration->set('security.permLevel', 'medium');
        // With group support, the user dimension of the restricted category is public, the group is not
        $this->db->query(sprintf(
            'UPDATE faqcategory_user SET user_id = -1 WHERE category_id = %d',
            self::RESTRICTED_CATEGORY,
        ));

        $guest = $this->questions($this->fetch($method, -1, [-1]));
        $member = $this->questions($this->fetch($method, self::ALLOWED_USER, [-1, self::ALLOWED_GROUP]));

        $this->assertNotContains('Restricted question', $guest);
        $this->assertContains('Public question', $guest);
        $this->assertContains('Restricted question', $member);
    }
}
