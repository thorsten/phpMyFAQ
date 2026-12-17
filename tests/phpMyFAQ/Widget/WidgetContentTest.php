<?php

declare(strict_types=1);

namespace phpMyFAQ\Widget;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Language;
use phpMyFAQ\Search;
use phpMyFAQ\Strings;
use phpMyFAQ\Tags;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[CoversClass(WidgetContent::class)]
#[CoversClass(WidgetFaq::class)]
#[UsesNamespace('phpMyFAQ')]
final class WidgetContentTest extends TestCase
{
    use TestDatabaseTrait;

    private const int PUBLIC_CATEGORY = 1;
    private const int RESTRICTED_CATEGORY = 77;
    private const int GROUP_CATEGORY = 78;

    private Configuration $configuration;

    protected function setUp(): void
    {
        parent::setUp();

        Strings::init();
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $this->configuration = $this->createTestConfiguration();
        $language = new Language($this->configuration, new Session(new MockArraySessionStorage()));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);

        // Public: 801 (sticky), 802, 803. Not for guests: 811 restricted category,
        // 812 inactive, 813 restricted to user 5. 804 is in a public and a restricted category.
        $this->seedFaq(801, 'Public sticky question', '<p>Sticky answer</p>', sticky: true);
        $this->seedFaq(802, 'How do I reset my password?', '<p>Use the <a href="index.php">form</a>.</p>');
        $this->seedFaq(803, 'Where is my invoice?', '<p>In your account.</p>');
        $this->seedFaq(804, 'Shared question', '<p>Shared answer</p>');
        $this->seedFaq(811, 'Restricted category question', '<p>Secret password policy</p>');
        $this->seedFaq(812, 'Inactive question', '<p>Draft password text</p>', active: false);
        $this->seedFaq(813, 'User restricted question', '<p>Private password note</p>', userId: 5);

        $db = $this->configuration->getDb();
        foreach ([801, 802, 803, 804, 812, 813] as $faqId) {
            $this->placeFaqInPublicCategory($db, $faqId, 'en', self::PUBLIC_CATEGORY);
        }

        $this->placeFaqInRestrictedCategory(811);
        $this->placeFaqInRestrictedCategory(804);
    }

    /**
     * @param list<int> $searchHits ids the search engine returns, in order
     * @param array<string, list<int>> $tagHits ids per tag name
     * @param list<int> $mostVisited
     */
    private function content(array $searchHits = [], array $tagHits = [], array $mostVisited = []): WidgetContent
    {
        $search = $this->createStub(Search::class);
        $search->method('search')->willReturn(array_map(static function (int $id): stdClass {
            $hit = new stdClass();
            $hit->id = $id;
            $hit->lang = 'en';
            return $hit;
        }, $searchHits));

        $tags = $this->createStub(Tags::class);
        $tags->method('getFaqsByIntersectionTags')->willReturnCallback(
            static fn(array $names): array => $tagHits[$names[0]] ?? [],
        );

        // WidgetFaqRepository is final: the test seeds the visits it reads instead of doubling it.
        $db = $this->configuration->getDb();
        $db->query(sprintf('DELETE FROM %sfaqvisits', Database::getTablePrefix()));
        foreach ($mostVisited as $position => $faqId) {
            $db->query(sprintf(
                "INSERT INTO %sfaqvisits (id, lang, visits, last_visit) VALUES (%d, 'en', %d, %d)",
                Database::getTablePrefix(),
                $faqId,
                1000 - $position,
                time(),
            ));
        }

        return new WidgetContent($this->configuration, $search, $tags, new WidgetFaqRepository($this->configuration));
    }

    /** @param list<WidgetFaq> $faqs */
    private function ids(array $faqs): array
    {
        return array_map(static fn(WidgetFaq $faq): int => $faq->id, $faqs);
    }

    public function testSearchReturnsOnlyFaqsAGuestMayRead(): void
    {
        $faqs = $this->content(searchHits: [811, 802, 812, 813, 803])->search('password', []);

        $this->assertSame([802, 803], $this->ids($faqs));
    }

    public function testSearchKeepsTheOrderOfTheSearchEngine(): void
    {
        $this->assertSame([803, 802], $this->ids($this->content(searchHits: [803, 802])->search('invoice', [])));
    }

    public function testAShortTermYieldsNothingAndDoesNotSearch(): void
    {
        $this->assertSame([], $this->content(searchHits: [802])->search('pa', []));
        $this->assertSame([], $this->content(searchHits: [802])->search('  pa  ', []));
    }

    public function testSearchCanBeLimitedToCategories(): void
    {
        $content = $this->content(searchHits: [802, 803]);

        $this->assertSame([802, 803], $this->ids($content->search('question', [self::PUBLIC_CATEGORY])));
        $this->assertSame([], $content->search('question', [self::RESTRICTED_CATEGORY]));
    }

    public function testACustomPageHitIsNotMistakenForAFaq(): void
    {
        $search = $this->createStub(Search::class);
        $page = new stdClass();
        $page->id = 802;
        $page->content_type = 'page';
        $search->method('search')->willReturn([$page]);

        $content = new WidgetContent(
            $this->configuration,
            $search,
            $this->createStub(Tags::class),
            new WidgetFaqRepository($this->configuration),
        );

        $this->assertSame([], $content->search('password', []));
    }

    public function testSearchReturnsAtMostTenFaqs(): void
    {
        $ids = [];
        for ($id = 820; $id < 835; ++$id) {
            $this->seedFaq($id, 'Bulk question ' . $id, '<p>Bulk</p>');
            $this->placeFaqInPublicCategory($this->configuration->getDb(), $id, 'en', self::PUBLIC_CATEGORY);
            $ids[] = $id;
        }

        $this->assertCount(WidgetContent::MAX_FAQS, $this->content(searchHits: $ids)->search('bulk', []));
    }

    public function testTheStartListPutsContextFirstThenStickyThenMostVisited(): void
    {
        $content = $this->content(searchHits: [803], tagHits: ['billing' => [802]], mostVisited: [804, 803]);

        $faqs = $content->startList([], ['billing'], 'invoice');

        $this->assertSame([803, 802, 801, 804], $this->ids($faqs));
    }

    public function testTheStartListDropsDuplicatesAndUnreadableCandidates(): void
    {
        $content = $this->content(
            searchHits: [811, 802],
            tagHits: ['a' => [802, 812], 'b' => [813]],
            mostVisited: [802, 811, 803],
        );

        $this->assertSame([802, 801, 803], $this->ids($content->startList([], ['a', 'b'], 'password')));
    }

    public function testTheStartListOfACategoryListsItsFaqsFirst(): void
    {
        $faqs = $this->content(mostVisited: [803])->startList([self::PUBLIC_CATEGORY], [], '');

        $this->assertContains(802, $this->ids($faqs));
        $this->assertNotContains(811, $this->ids($faqs));
        $this->assertNotContains(812, $this->ids($faqs));
        $this->assertNotContains(813, $this->ids($faqs));
    }

    public function testTheStartListOfARestrictedCategoryRevealsNothingOfIt(): void
    {
        $faqs = $this->content()->startList([self::RESTRICTED_CATEGORY], [], '');

        $this->assertNotContains(811, $this->ids($faqs));
    }

    public function testFaqReturnsAReadableFaqWithPreparedAnswerExcerptAndUrl(): void
    {
        $faq = $this->content()->faq(802);

        $this->assertInstanceOf(WidgetFaq::class, $faq);
        $this->assertSame(802, $faq->id);
        $this->assertSame('en', $faq->language);
        $this->assertSame('How do I reset my password?', $faq->question);
        $this->assertStringContainsString(
            'href="' . $this->configuration->getDefaultUrl() . 'index.php"',
            $faq->answer,
        );
        $this->assertStringNotContainsString('<', $faq->excerpt);
        $this->assertStringContainsString('/content/1/802/en/', $faq->url);
    }

    public function testAMarkdownAnswerIsRenderedLikeOnTheFaqPage(): void
    {
        $this->configuration->set('main.enableMarkdownEditor', true);
        $this->seedFaq(841, 'Markdown question', 'Press **x** to continue.');
        $this->placeFaqInPublicCategory($this->configuration->getDb(), 841, 'en', self::PUBLIC_CATEGORY);

        $faq = $this->content()->faq(841);

        $this->assertInstanceOf(WidgetFaq::class, $faq);
        $this->assertStringContainsString('<strong>x</strong>', $faq->answer);
        $this->assertStringNotContainsString('**', $faq->excerpt);
        $this->assertSame('Press x to continue.', $faq->excerpt);
    }

    public function testAnAnswerStaysUnconvertedWithoutTheMarkdownEditor(): void
    {
        $this->configuration->set('main.enableMarkdownEditor', false);
        $this->seedFaq(842, 'Plain question', '<p>Press **x** to continue.</p>');
        $this->placeFaqInPublicCategory($this->configuration->getDb(), 842, 'en', self::PUBLIC_CATEGORY);

        $faq = $this->content()->faq(842);

        $this->assertInstanceOf(WidgetFaq::class, $faq);
        $this->assertStringNotContainsString('<strong>', $faq->answer);
        $this->assertSame('Press **x** to continue.', $faq->excerpt);
    }

    public function testFaqIsNullForEveryFaqAGuestMayNotRead(): void
    {
        $content = $this->content();

        $this->assertNull($content->faq(811), 'restricted category');
        $this->assertNull($content->faq(812), 'inactive');
        $this->assertNull($content->faq(813), 'restricted to a user');
        $this->assertNull($content->faq(999999), 'missing');
    }

    public function testAFaqInAPublicAndARestrictedCategoryIsListedOnceThroughThePublicOne(): void
    {
        $faqs = $this->content(searchHits: [804])->search('shared', []);

        $this->assertSame([804], $this->ids($faqs));
        $this->assertSame([self::PUBLIC_CATEGORY], $faqs[0]->categoryIds);
        $this->assertStringContainsString('/content/1/804/en/', $faqs[0]->url);
    }

    public function testTheQuestionIsPlainTextForTheClient(): void
    {
        $this->seedFaq(840, 'Tom & Jerry <b>bold</b>', '<p>x</p>');
        $this->placeFaqInPublicCategory($this->configuration->getDb(), 840, 'en', self::PUBLIC_CATEGORY);

        $this->assertSame('Tom & Jerry bold', $this->content()->faq(840)?->question);
    }

    public function testGroupPermissionsKeepRestrictedFaqsFromAGuestWithGroupSupport(): void
    {
        $this->configuration->set('security.permLevel', 'medium');
        $db = $this->configuration->getDb();
        $prefix = Database::getTablePrefix();

        // 851: record restricted to group 5. 852: only category is open to group 5 only. 853: open to everyone.
        $this->seedFaq(851, 'Group record question', '<p>Group record</p>', groupId: 5);
        $this->placeFaqInPublicCategory($db, 851, 'en', self::PUBLIC_CATEGORY);
        $this->seedFaq(852, 'Group category question', '<p>Group category</p>');
        $db->query(sprintf(
            "INSERT INTO %sfaqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (%d, 'en', 852, 'en')",
            $prefix,
            self::GROUP_CATEGORY,
        ));
        $this->grantCategoryAccess($db, self::GROUP_CATEGORY, -1, 5);
        $this->seedFaq(853, 'Open question', '<p>Open</p>');
        $this->placeFaqInPublicCategory($db, 853, 'en', self::PUBLIC_CATEGORY);

        $content = $this->content(
            searchHits: [851, 852, 853],
            tagHits: ['t' => [851, 852, 853]],
            mostVisited: [851, 852],
        );

        $this->assertNull($content->faq(851), 'record restricted to a group');
        $this->assertNull($content->faq(852), 'category restricted to a group');
        $this->assertInstanceOf(WidgetFaq::class, $content->faq(853));
        $this->assertSame([853], $this->ids($content->search('question', [])));
        $this->assertSame(
            [853],
            array_values(array_intersect(
                [851, 852, 853],
                $this->ids($content->startList([self::GROUP_CATEGORY], ['t'], 'question')),
            )),
        );
    }

    private function placeFaqInRestrictedCategory(int $faqId): void
    {
        $db = $this->configuration->getDb();
        $prefix = Database::getTablePrefix();

        $db->query(sprintf(
            "INSERT INTO %sfaqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (%d, 'en', %d, 'en')",
            $prefix,
            self::RESTRICTED_CATEGORY,
            $faqId,
        ));
        // Only user 5 and group 5 may enter the category.
        $this->grantCategoryAccess($db, self::RESTRICTED_CATEGORY, 5, 5);
    }

    private function seedFaq(
        int $faqId,
        string $question,
        string $answer,
        bool $active = true,
        bool $sticky = false,
        int $userId = -1,
        int $groupId = -1,
    ): void {
        $db = $this->configuration->getDb();
        $prefix = Database::getTablePrefix();

        $db->query(sprintf(
            'INSERT INTO %sfaqdata (id, lang, solution_id, revision_id, status, sticky, thema, content, author, email,'
            . " updated, date_start, date_end) VALUES (%d, 'en', %d, 0, '%s', %d, '%s', '%s',"
            . " 'Author', 'author@example.org', '20260101120000', '00000000000000', '99991231235959')",
            $prefix,
            $faqId,
            1000 + $faqId,
            $active ? 'published' : 'draft',
            $sticky ? 1 : 0,
            $db->escape($question),
            $db->escape($answer),
        ));
        $db->query(sprintf(
            'INSERT INTO %sfaqdata_user (record_id, user_id) VALUES (%d, %d)',
            $prefix,
            $faqId,
            $userId,
        ));
        $db->query(sprintf(
            'INSERT INTO %sfaqdata_group (record_id, group_id) VALUES (%d, %d)',
            $prefix,
            $faqId,
            $groupId,
        ));
    }

    /**
     * Opens a category to the given user and group; -1 stands for everyone.
     */
    private function grantCategoryAccess(
        DatabaseDriver $database,
        int $categoryId,
        int $userId = -1,
        int $groupId = -1,
    ): void {
        $prefix = Database::getTablePrefix();

        foreach (['user' => $userId, 'group' => $groupId] as $dimension => $id) {
            $database->query(sprintf(
                'DELETE FROM %sfaqcategory_%s WHERE category_id = %d AND %s_id = %d',
                $prefix,
                $dimension,
                $categoryId,
                $dimension,
                $id,
            ));
            $database->query(sprintf(
                'INSERT INTO %sfaqcategory_%s (category_id, %s_id) VALUES (%d, %d)',
                $prefix,
                $dimension,
                $dimension,
                $categoryId,
                $id,
            ));
        }
    }

    /**
     * Puts a FAQ into a category everyone may enter.
     */
    private function placeFaqInPublicCategory(
        DatabaseDriver $database,
        int $faqId,
        string $language = 'en',
        int $categoryId = 1,
    ): void {
        $prefix = Database::getTablePrefix();
        $escapedLanguage = $database->escape($language);

        $database->query(sprintf(
            "DELETE FROM %sfaqcategoryrelations WHERE category_id = %d AND record_id = %d AND record_lang = '%s'",
            $prefix,
            $categoryId,
            $faqId,
            $escapedLanguage,
        ));
        $database->query(sprintf(
            "INSERT INTO %sfaqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (%d, '%s', %d, '%s')",
            $prefix,
            $categoryId,
            $escapedLanguage,
            $faqId,
            $escapedLanguage,
        ));

        $this->grantCategoryAccess($database, $categoryId);
    }
}
