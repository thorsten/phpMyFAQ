<?php

declare(strict_types=1);

namespace phpMyFAQ\Setup\Migration\Operations;

use DateTime;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(NewsToPagesOperation::class)]
#[UsesNamespace('phpMyFAQ')]
final class NewsToPagesOperationTest extends TestCase
{
    private const string NEWS = 'CREATE TABLE faqnews (id INTEGER NOT NULL, lang VARCHAR(5) NOT NULL, header VARCHAR(255) NOT NULL, artikel TEXT NOT NULL, datum VARCHAR(14) NOT NULL, author_name VARCHAR(255) NULL, author_email VARCHAR(255) NULL, active CHAR(1) NULL, comment CHAR(1) NULL, link VARCHAR(255) NULL, linktitel VARCHAR(255) NULL, target VARCHAR(255) NOT NULL, PRIMARY KEY (id))';

    private const string PAGES = "CREATE TABLE faqcustompages (id INTEGER NOT NULL, lang VARCHAR(5) NOT NULL, page_title VARCHAR(255) NOT NULL, slug VARCHAR(255) NOT NULL, content TEXT NOT NULL, author_name VARCHAR(255) NOT NULL, author_email VARCHAR(255) NOT NULL, active CHAR(1) NOT NULL DEFAULT 'n', created TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated TIMESTAMP NULL, seo_title VARCHAR(60) NULL, seo_description VARCHAR(160) NULL, seo_robots VARCHAR(50) NOT NULL DEFAULT 'index,follow', page_type VARCHAR(10) NOT NULL DEFAULT 'page', published TIMESTAMP NULL, expires TIMESTAMP NULL, link VARCHAR(255) NULL, link_title VARCHAR(255) NULL, link_target VARCHAR(255) NULL, allow_comments INTEGER NOT NULL DEFAULT 0, legacy_news_id INTEGER NULL, PRIMARY KEY (id, lang))";

    private const string COMMENTS = 'CREATE TABLE faqcomments (id_comment INTEGER NOT NULL, id INTEGER NOT NULL, type VARCHAR(10) NOT NULL, usr VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, comment TEXT NOT NULL, datum VARCHAR(64) NOT NULL, helped TEXT NULL, PRIMARY KEY (id_comment))';

    private Configuration $configuration;

    private string $databaseFile;

    protected function setUp(): void
    {
        parent::setUp();

        Database::factory('pdo_sqlite');
        Database::setTablePrefix('');

        $this->databaseFile = tempnam(sys_get_temp_dir(), 'pmf-news-to-pages-');
        self::assertNotFalse($this->databaseFile);

        $dbHandle = new Sqlite3();
        $dbHandle->connect($this->databaseFile, '', '');
        $dbHandle->query('CREATE TABLE faqconfig (config_name VARCHAR(255) PRIMARY KEY, config_value TEXT)');
        $dbHandle->query(self::NEWS);
        $dbHandle->query(self::PAGES);
        $dbHandle->query(self::COMMENTS);

        $this->configuration = new Configuration($dbHandle);
    }

    protected function tearDown(): void
    {
        $this->configuration->getDb()->close();

        parent::tearDown();

        @unlink($this->databaseFile);
    }

    public function testTheTypeIsNewsToPages(): void
    {
        $operation = new NewsToPagesOperation($this->configuration);

        $this->assertSame('news_to_pages', $operation->getType());
        $this->assertNotSame('', $operation->getDescription());
        $this->assertSame(
            ['type' => 'news_to_pages', 'description' => $operation->getDescription()],
            $operation->toArray(),
        );
    }

    public function testANewsEntryBecomesANewsPageWithUnchangedContent(): void
    {
        $this->news(
            id: 3,
            lang: 'de',
            header: 'Neue Version',
            artikel: '<p>Text</p>',
            datum: '20250823204300',
            author: 'Erika',
            email: 'erika@example.com',
            active: 'y',
            comment: 'y',
            link: 'https://example.org',
            linkTitle: 'Mehr',
            target: 'blank',
        );

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $page = $this->onlyPage();
        $this->assertSame('de', $page->lang);
        $this->assertSame('Neue Version', $page->page_title);
        $this->assertSame('neue-version', $page->slug);
        $this->assertSame('<p>Text</p>', $page->content);
        $this->assertSame('Erika', $page->author_name);
        $this->assertSame('erika@example.com', $page->author_email);
        $this->assertSame('y', $page->active);
        $this->assertSame('2025-08-23 20:43:00', $page->created);
        $this->assertSame('2025-08-23 20:43:00', $page->published);
        $this->assertNull($page->expires);
        $this->assertNull($page->updated);
        $this->assertSame('news', $page->page_type);
        $this->assertSame(1, (int) $page->allow_comments);
        $this->assertSame('https://example.org', $page->link);
        $this->assertSame('Mehr', $page->link_title);
        $this->assertSame('blank', $page->link_target);
        $this->assertSame(3, (int) $page->legacy_news_id);
        $this->assertSame('index,follow', $page->seo_robots);
    }

    public function testNewPageIdsStartAfterTheHighestExistingPageId(): void
    {
        $this->page(id: 5, slug: 'imprint');
        $this->news(id: 1, lang: 'en', header: 'First');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame(6, (int) $this->pageOfNews(1)->id);
    }

    public function testAnInactiveEntryWithCommentsOffStaysInactiveWithCommentsOff(): void
    {
        $this->news(id: 1, lang: 'en', header: 'Draft', active: 'n', comment: 'n');
        $this->news(id: 2, lang: 'en', header: 'Unset', active: null, comment: null);

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        foreach ([1, 2] as $newsId) {
            $page = $this->pageOfNews($newsId);
            $this->assertSame('n', $page->active);
            $this->assertSame(0, (int) $page->allow_comments);
        }
    }

    public function testEntriesWithTheSameHeaderGetDifferentSlugs(): void
    {
        $this->news(id: 1, lang: 'en', header: 'Update');
        $this->news(id: 2, lang: 'en', header: 'Update');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame('update', $this->pageOfNews(1)->slug);
        $this->assertSame('update-1', $this->pageOfNews(2)->slug);
    }

    public function testASlugTakenByAnExistingPageIsNotReused(): void
    {
        $this->page(id: 5, slug: 'imprint');
        $this->news(id: 1, lang: 'en', header: 'Imprint');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame('imprint-1', $this->pageOfNews(1)->slug);
    }

    public function testTheSameHeaderInAnotherLanguageMayShareTheSlug(): void
    {
        $this->news(id: 1, lang: 'en', header: 'Update');
        $this->news(id: 2, lang: 'de', header: 'Update');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame('update', $this->pageOfNews(1)->slug);
        $this->assertSame('update', $this->pageOfNews(2)->slug);
    }

    public function testAHeaderWithoutLettersGetsAFallbackSlug(): void
    {
        $this->news(id: 9, lang: 'en', header: '!!!');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame('news-9', $this->pageOfNews(9)->slug);
    }

    public function testASlugOnlyContainsCharactersTheRouteMatches(): void
    {
        $this->news(id: 1, lang: 'ru', header: 'Привет мир');
        $this->news(id: 2, lang: 'de', header: 'Größe & Qualität: 100% neu');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame('news-1', $this->pageOfNews(1)->slug);
        $this->assertMatchesRegularExpression('/^[a-z0-9\-_]+$/', $this->pageOfNews(2)->slug);
    }

    public function testASlugOfALongUmlautHeaderFitsTheColumn(): void
    {
        $this->news(id: 1, lang: 'de', header: str_repeat('ä', 255));

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $slug = $this->pageOfNews(1)->slug;
        $this->assertMatchesRegularExpression('/^[a-z0-9\-_]+$/', $slug);
        $this->assertLessThanOrEqual(255, strlen($slug));
    }

    public function testTwoLongIdenticalHeadersGetDifferentSlugsThatFitTheColumn(): void
    {
        $this->news(id: 1, lang: 'de', header: str_repeat('ä', 255));
        $this->news(id: 2, lang: 'de', header: str_repeat('ä', 255));

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $first = $this->pageOfNews(1)->slug;
        $second = $this->pageOfNews(2)->slug;
        $this->assertNotSame($first, $second);
        $this->assertLessThanOrEqual(255, strlen($first));
        $this->assertLessThanOrEqual(255, strlen($second));
    }

    public function testACutThatEndsOnADashLeavesNoTrailingDash(): void
    {
        // 254 letters, a dash, then more letters: the cut for the column falls right after the dash
        $this->news(id: 1, lang: 'en', header: str_repeat('a', 254) . ' b');
        $this->news(id: 2, lang: 'en', header: str_repeat('a', 254) . ' b');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        foreach ([1, 2] as $newsId) {
            $slug = $this->pageOfNews($newsId)->slug;
            $this->assertStringEndsNotWith('-', $slug);
            $this->assertLessThanOrEqual(255, strlen($slug));
        }
    }

    public function testAnUnsafeLinkIsDropped(): void
    {
        $this->news(
            id: 1,
            lang: 'en',
            header: 'Link',
            link: 'javascript:alert(1)',
            linkTitle: 'Click',
            target: 'blank',
        );

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $page = $this->onlyPage();
        $this->assertNull($page->link);
        $this->assertNull($page->link_title);
        $this->assertNull($page->link_target);
    }

    public function testAMailtoLinkIsMovedIntoTheText(): void
    {
        $this->news(id: 1, lang: 'en', header: 'Mail', artikel: '<p>Text</p>', link: 'mailto:info@example.org', linkTitle: 'Write to us', target: 'blank');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $page = $this->onlyPage();
        $this->assertSame('<p>Text</p><p><a href="mailto:info@example.org">Write to us</a></p>', $page->content);
        $this->assertNull($page->link);
        $this->assertNull($page->link_title);
        $this->assertNull($page->link_target);
    }

    public function testASiteRelativeLinkIsMovedIntoTheTextWithTheLinkAsTextWhenTheTitleIsEmpty(): void
    {
        $this->news(id: 1, lang: 'en', header: 'Relative', artikel: '<p>Text</p>', link: '/faq/1.html', linkTitle: '');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame('<p>Text</p><p><a href="/faq/1.html">/faq/1.html</a></p>', $this->onlyPage()->content);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function siteRelativeLinks(): iterable
    {
        yield 'dot slash' => ['./page/imprint.html'];
        yield 'fragment' => ['#contact'];
    }

    #[DataProvider('siteRelativeLinks')]
    public function testOtherSiteRelativeLinksAreMovedIntoTheText(string $link): void
    {
        $this->news(id: 1, lang: 'en', header: 'Relative', artikel: 'Text', link: $link, linkTitle: 'More');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame(sprintf('Text<p><a href="%s">More</a></p>', $link), $this->onlyPage()->content);
    }

    public function testAQuoteAndALessThanSignInTheTitleAreEncodedOnce(): void
    {
        // The input filter of 4.2 stored quotes as entities
        $this->news(id: 1, lang: 'en', header: 'Quote', artikel: 'Text', link: '/a?b=1&c=2', linkTitle: 'Say &quot;hi&quot; & <now');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame(
            'Text<p><a href="/a?b=1&amp;c=2">Say &quot;hi&quot; &amp; &lt;now</a></p>',
            $this->onlyPage()->content,
        );
    }

    public function testAProtocolRelativeLinkIsDroppedAndLogged(): void
    {
        $log = $this->recordLog();
        $this->news(id: 4, lang: 'en', header: 'Evil', artikel: 'Text', link: '//evil.example', linkTitle: 'Click');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $page = $this->onlyPage();
        $this->assertSame('Text', $page->content);
        $this->assertNull($page->link);
        $this->assertDroppedLinkLogged($log, 4, '//evil.example');
    }

    public function testAJavascriptLinkIsDroppedAndLogged(): void
    {
        $log = $this->recordLog();
        $this->news(id: 5, lang: 'en', header: 'Script', artikel: 'Text', link: 'javascript:alert(1)', linkTitle: 'Click');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $page = $this->onlyPage();
        $this->assertSame('Text', $page->content);
        $this->assertNull($page->link);
        $this->assertDroppedLinkLogged($log, 5, 'javascript:alert(1)');
    }

    public function testARelativeLinkWithAControlCharacterIsDroppedAndLogged(): void
    {
        $log = $this->recordLog();
        $this->news(id: 6, lang: 'en', header: 'Control', artikel: 'Text', link: "/a\tb", linkTitle: 'Click');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame('Text', $this->onlyPage()->content);
        $this->assertDroppedLinkLogged($log, 6, "/a\tb");
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function linksWithABackslash(): iterable
    {
        yield 'slash backslash' => ['/\evil.example'];
        yield 'backslash slash' => ['\/evil.example'];
    }

    #[DataProvider('linksWithABackslash')]
    public function testALinkWithABackslashIsDroppedAndLogged(string $link): void
    {
        $log = $this->recordLog();
        $this->news(id: 8, lang: 'en', header: 'Backslash', artikel: 'Text', link: $link, linkTitle: 'Click');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame('Text', $this->onlyPage()->content);
        $this->assertDroppedLinkLogged($log, 8, $link);
    }

    public function testAnInvalidByteSequenceInTheTitleIsReplacedNotEmptied(): void
    {
        $this->news(id: 9, lang: 'en', header: 'Bytes', artikel: 'Text', link: '/faq.html', linkTitle: "More \xC3\x28 here");

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame("Text<p><a href=\"/faq.html\">More \u{FFFD}( here</a></p>", $this->onlyPage()->content);
    }

    public function testALinkWithAnInvalidByteSequenceIsNeverAnEmptyHref(): void
    {
        $log = $this->recordLog();
        $this->news(id: 10, lang: 'en', header: 'Bytes', artikel: 'Text', link: "/faq\xC3\x28.html", linkTitle: 'More');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertStringNotContainsString('href=""', $this->onlyPage()->content);
        $this->assertSame("Text<p><a href=\"/faq\u{FFFD}(.html\">More</a></p>", $this->onlyPage()->content);
        $this->assertSame([], $log->getRecords());
    }

    public function testAnEmptyLinkIsNeitherMovedNorLogged(): void
    {
        $log = $this->recordLog();
        $this->news(id: 7, lang: 'en', header: 'Empty', artikel: 'Text', link: '', linkTitle: 'Click');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame('Text', $this->onlyPage()->content);
        $this->assertSame([], $log->getRecords());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function datesOutsideTheTimestampRange(): iterable
    {
        yield 'zero date' => ['00000000000000'];
        yield 'before 1970' => ['19650412080000'];
        yield 'first of January 1970' => ['19700101120000'];
        yield 'after 2037' => ['20380120000000'];
        yield 'invalid month' => ['20251399000000'];
    }

    #[DataProvider('datesOutsideTheTimestampRange')]
    public function testADateOutsideTheTimestampRangeFallsBackToTheMigrationTime(string $datum): void
    {
        $this->news(id: 1, lang: 'en', header: 'Old', datum: $datum);

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $page = $this->onlyPage();
        $created = DateTime::createFromFormat('Y-m-d H:i:s', $page->created);
        $this->assertNotFalse($created);
        $this->assertLessThan(60, abs(time() - $created->getTimestamp()));
        $this->assertSame($page->created, $page->published);
    }

    public function testADateAtTheEdgesOfTheRangeIsKept(): void
    {
        $this->news(id: 1, lang: 'en', header: 'Early', datum: '19700102000000');
        $this->news(id: 2, lang: 'en', header: 'Late', datum: '20371231235959');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame('1970-01-02 00:00:00', $this->pageOfNews(1)->published);
        $this->assertSame('2037-12-31 23:59:59', $this->pageOfNews(2)->published);
    }

    public function testAMissingAuthorBecomesAnEmptyString(): void
    {
        $this->news(id: 1, lang: 'en', header: 'Anonymous', author: null, email: null);

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $page = $this->onlyPage();
        $this->assertSame('', $page->author_name);
        $this->assertSame('', $page->author_email);
    }

    public function testAMalformedDateFallsBackToTheMigrationTime(): void
    {
        $this->news(id: 1, lang: 'en', header: 'Undated', datum: 'unknown');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $page = $this->onlyPage();
        $created = DateTime::createFromFormat('Y-m-d H:i:s', $page->created);
        $this->assertNotFalse($created);
        $this->assertLessThan(60, abs(time() - $created->getTimestamp()));
        $this->assertSame($page->created, $page->published);
    }

    public function testCommentsMoveToThePage(): void
    {
        $this->page(id: 5, slug: 'imprint');
        $this->news(id: 3, lang: 'en', header: 'Launch');
        $this->comment(idComment: 1, recordId: 3, type: 'news');
        $this->comment(idComment: 2, recordId: 3, type: 'faq');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame(['page', 6], $this->typeAndRecordOfComment(1));
        $this->assertSame(['faq', 3], $this->typeAndRecordOfComment(2));
    }

    public function testASecondRunCopiesNothingAndLeavesTheCommentsAlone(): void
    {
        // News 3 becomes page 6; news 6 becomes page 7. A naive second run would read the
        // comment of news 3 as a comment of news 6 or touch page comments again.
        $this->page(id: 5, slug: 'imprint');
        $this->news(id: 3, lang: 'en', header: 'Launch');
        $this->news(id: 6, lang: 'en', header: 'Second');
        $this->comment(idComment: 1, recordId: 3, type: 'news');
        $this->comment(idComment: 2, recordId: 6, type: 'news');

        $operation = new NewsToPagesOperation($this->configuration);
        $this->assertTrue($operation->execute());
        $this->assertTrue($operation->execute());

        $this->assertSame(3, $this->numberOfPages());
        $this->assertSame(['page', 6], $this->typeAndRecordOfComment(1));
        $this->assertSame(['page', 7], $this->typeAndRecordOfComment(2));
    }

    public function testARunAfterAnInterruptedOneCompletesTheComments(): void
    {
        // The earlier run copied news 3 to page 6 and stopped before it rewrote the comment
        $this->page(id: 6, slug: 'launch', type: 'news', legacyNewsId: 3);
        $this->news(id: 3, lang: 'en', header: 'Launch');
        $this->comment(idComment: 1, recordId: 3, type: 'news');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame(1, $this->numberOfPages());
        $this->assertSame(['page', 6], $this->typeAndRecordOfComment(1));
    }

    public function testFaqCommentsAreNotTouched(): void
    {
        $this->news(id: 3, lang: 'en', header: 'Launch');
        $this->comment(idComment: 1, recordId: 3, type: 'faq');

        $this->assertTrue(new NewsToPagesOperation($this->configuration)->execute());

        $this->assertSame(['faq', 3], $this->typeAndRecordOfComment(1));
    }

    public function testAFailedCopyReturnsFalseAndStopsBeforeTheNextEntry(): void
    {
        $this->news(id: 1, lang: 'en', header: 'First');
        $this->news(id: 2, lang: 'en', header: 'Second');
        $this->configuration->getDb()->query('DROP TABLE faqcustompages');
        $this->configuration
            ->getDb()
            ->query(
                'CREATE TABLE faqcustompages (id INTEGER NOT NULL, lang VARCHAR(5) NOT NULL, slug VARCHAR(255) NOT NULL, legacy_news_id INTEGER NULL, PRIMARY KEY (id, lang))',
            );

        $this->assertFalse(new NewsToPagesOperation($this->configuration)->execute());
        $this->assertSame(0, $this->numberOfPages());
    }

    private function recordLog(): TestHandler
    {
        $handler = new TestHandler();
        $this->configuration->getLogger()->pushHandler($handler);

        return $handler;
    }

    private function assertDroppedLinkLogged(TestHandler $log, int $newsId, string $link): void
    {
        $this->assertTrue($log->hasRecordThatPasses(
            static fn($record): bool => ($record->context['news_id'] ?? null) === $newsId
                && ($record->context['link'] ?? null) === $link,
            Level::Warning,
        ));
    }

    private function news(
        int $id,
        string $lang,
        string $header,
        string $artikel = 'Text',
        string $datum = '20250101000000',
        ?string $author = 'Author',
        ?string $email = 'author@example.com',
        ?string $active = 'y',
        ?string $comment = 'n',
        ?string $link = null,
        ?string $linkTitle = null,
        string $target = '',
    ): void {
        $db = $this->configuration->getDb();
        $nullable = static fn(?string $value): string => $value === null
            ? 'NULL'
            : sprintf("'%s'", $db->escape($value));

        $db->query(sprintf(
            "INSERT INTO faqnews (id, lang, header, artikel, datum, author_name, author_email, active, comment, link, linktitel, target) VALUES (%d, '%s', '%s', '%s', '%s', %s, %s, %s, %s, %s, %s, '%s')",
            $id,
            $db->escape($lang),
            $db->escape($header),
            $db->escape($artikel),
            $db->escape($datum),
            $nullable($author),
            $nullable($email),
            $nullable($active),
            $nullable($comment),
            $nullable($link),
            $nullable($linkTitle),
            $db->escape($target),
        ));
    }

    private function page(int $id, string $slug, string $type = 'page', ?int $legacyNewsId = null): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "INSERT INTO faqcustompages (id, lang, page_title, slug, content, author_name, author_email, active, page_type, legacy_news_id) VALUES (%d, 'en', 'Title', '%s', 'Content', '', '', 'y', '%s', %s)",
                $id,
                $slug,
                $type,
                $legacyNewsId === null ? 'NULL' : (string) $legacyNewsId,
            ));
    }

    private function comment(int $idComment, int $recordId, string $type): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "INSERT INTO faqcomments (id_comment, id, type, usr, email, comment, datum) VALUES (%d, %d, '%s', 'u', 'u@example.com', 'Hi', '1')",
                $idComment,
                $recordId,
                $type,
            ));
    }

    /**
     * @return array{string, int}
     */
    private function typeAndRecordOfComment(int $idComment): array
    {
        $db = $this->configuration->getDb();
        $row = $db->fetchObject($db->query(sprintf(
            'SELECT type, id FROM faqcomments WHERE id_comment = %d',
            $idComment,
        )));
        self::assertInstanceOf(\stdClass::class, $row);

        return [(string) $row->type, (int) $row->id];
    }

    private function numberOfPages(): int
    {
        $db = $this->configuration->getDb();
        $row = $db->fetchObject($db->query('SELECT COUNT(*) AS pages FROM faqcustompages'));
        self::assertInstanceOf(\stdClass::class, $row);

        return (int) $row->pages;
    }

    private function onlyPage(): \stdClass
    {
        $db = $this->configuration->getDb();
        $rows = $db->fetchAll($db->query('SELECT * FROM faqcustompages')) ?? [];
        self::assertCount(1, $rows);

        return $rows[0];
    }

    private function pageOfNews(int $newsId): \stdClass
    {
        $db = $this->configuration->getDb();
        $row = $db->fetchObject($db->query(sprintf('SELECT * FROM faqcustompages WHERE legacy_news_id = %d', $newsId)));
        self::assertInstanceOf(\stdClass::class, $row);

        return $row;
    }
}
