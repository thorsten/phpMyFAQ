<?php

namespace phpMyFAQ\Comment;

use phpMyFAQ\Category;
use phpMyFAQ\Category\Relation;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Entity\Comment as CommentEntity;
use phpMyFAQ\Entity\CommentType;
use phpMyFAQ\Language;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Session\Session;

#[AllowMockObjectsWithoutExpectations]
class CommentsRepositoryTest extends TestCase
{
    private Configuration $configuration;
    private CommentsRepository $repository;
    private string $databasePath;
    private Sqlite3 $dbHandle;
    private ?Configuration $previousConfiguration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $configurationReflection = new ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $this->previousConfiguration = $configurationProperty->getValue();

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-comments-repository-');
        self::assertNotFalse($databasePath);
        self::assertTrue(copy(PMF_TEST_DIR . '/test.db', $databasePath));
        $this->databasePath = $databasePath;

        $this->dbHandle = new Sqlite3();
        $this->dbHandle->connect($this->databasePath, '', '');
        $this->configuration = new Configuration($this->dbHandle);
        $this->initializeDatabaseStatics($this->dbHandle);
        $language = new Language($this->configuration, $this->createStub(Session::class));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);

        $this->repository = new CommentsRepository($this->configuration);
    }

    protected function tearDown(): void
    {
        $configurationReflection = new ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $configurationProperty->setValue(null, $this->previousConfiguration);

        if (isset($this->dbHandle)) {
            $this->dbHandle->close();
        }

        if (isset($this->databasePath) && is_file($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();
    }

    private function makeComment(): CommentEntity
    {
        $comment = new CommentEntity();
        $comment
            ->setRecordId(1)
            ->setType(CommentType::FAQ)
            ->setUsername('testUser')
            ->setEmail('test@example.org')
            ->setComment('This is a test comment via repository')
            ->setDate((string) time())
            ->setHelped(true);

        return $comment;
    }

    public function testInsertAndFetchByReferenceIdAndType(): void
    {
        $this->assertTrue($this->repository->insert($this->makeComment()));

        $rows = $this->repository->fetchByReferenceIdAndType(1, CommentType::FAQ);
        $this->assertNotEmpty($rows);
        $row = $rows[0];
        $this->assertSame(1, (int) $row->id);
        $this->assertSame('testUser', $row->usr);
    }

    public function testDeleteByTypeAndId(): void
    {
        $this->repository->insert($this->makeComment());
        $rows = $this->repository->fetchByReferenceIdAndType(1, CommentType::FAQ);
        $this->assertNotEmpty($rows);
        $commentId = (int) $rows[0]->id_comment;

        $this->assertTrue($this->repository->deleteByTypeAndId(CommentType::FAQ, $commentId));
        $this->assertCount(0, $this->repository->fetchByReferenceIdAndType(1, CommentType::FAQ));
    }

    public function testCountByTypeGroupedByRecordId(): void
    {
        $this->repository->insert($this->makeComment());

        $rows = $this->repository->countByTypeGroupedByRecordId(CommentType::FAQ);
        $this->assertNotEmpty($rows);
        $this->assertSame(1, (int) $rows[0]->anz);
        $this->assertSame(1, (int) $rows[0]->id);
    }

    public function testCountByCategoryForFaq(): void
    {
        $this->repository->insert($this->makeComment());

        $category = new Category($this->configuration);
        $category->setLanguage('en');
        $relation = new Relation($this->configuration, $category);
        $relation->add([1], 1, 'en');

        $rows = $this->repository->countByCategoryForFaq();
        $this->assertNotEmpty($rows);
        $this->assertSame(1, (int) $rows[0]->number);
        $this->assertSame(1, (int) $rows[0]->category_id);

        // cleanup relation
        $relation->delete(1, 'en');
    }

    public function testFetchAllWithCategories(): void
    {
        $this->repository->insert($this->makeComment());

        $category = new Category($this->configuration);
        $category->setLanguage('en');
        $relation = new Relation($this->configuration, $category);
        $relation->add([1], 1, 'en');

        $rows = $this->repository->fetchAllWithCategories();
        $this->assertNotEmpty($rows);
        $row = $rows[0];
        $this->assertSame(1, (int) $row->record_id);
        $this->assertSame('testUser', $row->username);
        $this->assertSame(1, (int) $row->category_id);

        // cleanup relation
        $relation->delete(1, 'en');
    }

    public function testFetchAllWithCategoriesForNewsComments(): void
    {
        $comment = new CommentEntity();
        $comment
            ->setRecordId(2)
            ->setType(CommentType::NEWS)
            ->setUsername('newsUser')
            ->setEmail('news@example.org')
            ->setComment('This is a news comment')
            ->setDate((string) time());

        $this->assertTrue($this->repository->insert($comment));

        $rows = $this->repository->fetchAllWithCategories(CommentType::NEWS);
        $this->assertNotEmpty($rows);
        $row = $rows[0];
        $this->assertSame(2, (int) $row->record_id);
        $this->assertSame('newsUser', $row->username);
        $this->assertObjectNotHasProperty('category_id', $row);
    }

    public function testIsCommentAllowed(): void
    {
        $prefix = Database::getTablePrefix();
        // Ensure a faqdata row for id=1, lang='en' exists
        $this->configuration
            ->getDb()
            ->query(
                "INSERT OR IGNORE INTO {$prefix}faqdata (id, lang, solution_id, revision_id, sticky, thema, author, email, comment, updated, date_start, date_end) VALUES (1, 'en', 1, 0, 0, 'Test', 'Admin', 'admin@example.org', 'n', '20200101000000', '00000000000000', '99991231235959')",
            );
        // Set comment flag to 'y'
        $this->configuration
            ->getDb()
            ->query(sprintf("UPDATE %sfaqdata SET comment = 'y' WHERE id = 1 AND lang = 'en'", $prefix));

        $this->assertTrue($this->repository->isCommentAllowed(1, 'en', CommentType::FAQ));
    }

    public function testIsCommentAllowedReturnsFalseForUnknownRecord(): void
    {
        $this->assertFalse($this->repository->isCommentAllowed(999999, 'en', CommentType::FAQ));
    }

    public function testCountByReferenceIdAndTypeReturnsZeroWhenQueryYieldsNoRow(): void
    {
        $databaseDriver = $this->createMock(DatabaseDriver::class);
        $databaseDriver->method('escape')->willReturnCallback(static fn(string $value): string => $value);
        $databaseDriver->method('query')->willReturn(false);
        $databaseDriver->method('fetchObject')->willReturn(false);

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($databaseDriver);

        $this->assertSame(0, new CommentsRepository($configuration)->countByReferenceIdAndType(1, CommentType::FAQ));
    }

    private function initializeDatabaseStatics(Sqlite3 $dbHandle): void
    {
        $databaseReflection = new ReflectionClass(Database::class);

        $databaseDriverProperty = $databaseReflection->getProperty('databaseDriver');
        $databaseDriverProperty->setValue(null, $dbHandle);

        $dbTypeProperty = $databaseReflection->getProperty('dbType');
        $dbTypeProperty->setValue(null, 'sqlite3');

        Database::setTablePrefix('');
    }

    /**
     * SQL Server knows no LIMIT clause: the page is passed to the driver, which renders it.
     */
    public function testFetchPaginatedPassesThePageToTheDriver(): void
    {
        $db = $this->createMock(DatabaseDriver::class);
        $db->method('escape')->willReturnArgument(0);
        $db
            ->expects($this->once())
            ->method('query')
            ->with(
                $this->logicalAnd(
                    $this->logicalNot($this->stringContains('LIMIT')),
                    $this->matchesRegularExpression('/ORDER BY\s+datum DESC\s*$/'),
                ),
                20,
                10,
            )
            ->willReturn(true);
        $db->method('fetchAll')->willReturn([]);

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($db);

        $repository = new CommentsRepository($configuration);

        $this->assertSame([], $repository->fetchPaginated(1, CommentType::FAQ, 10, 20, 'datum', 'DESC'));
    }

    public function testFetchPaginatedReturnsOnlyTheRequestedPage(): void
    {
        foreach ([9101, 9102, 9103] as $commentId) {
            $this->dbHandle->query(sprintf(
                "INSERT INTO %sfaqcomments (id_comment, id, type, usr, email, comment, datum)
                 VALUES (%d, 9100, 'faq', 'User', 'user@example.com', 'Comment', '1700000000')",
                Database::getTablePrefix(),
                $commentId,
            ));
        }

        $page = $this->repository->fetchPaginated(9100, CommentType::FAQ, 2, 1);

        $this->assertSame([9102, 9103], array_map(static fn(object $row): int => (int) $row->id_comment, $page));
        $this->assertSame([], $this->repository->fetchPaginated(9100, CommentType::FAQ, 0, 0));
    }

    public function testCommentsAreAllowedOnANewsPageThatAllowsThem(): void
    {
        $this->insertCustomPage(9201, 'news', 1);

        $this->assertTrue($this->repository->isCommentAllowed(9201, 'en', CommentType::PAGE));
    }

    public function testCommentsAreNotAllowedOnANewsPageWithCommentsOff(): void
    {
        $this->insertCustomPage(9202, 'news', 0);

        $this->assertFalse($this->repository->isCommentAllowed(9202, 'en', CommentType::PAGE));
    }

    public function testCommentsAreNotAllowedOnAPlainPageEvenWhenTheFlagIsSet(): void
    {
        $this->insertCustomPage(9203, 'page', 1);

        $this->assertFalse($this->repository->isCommentAllowed(9203, 'en', CommentType::PAGE));
    }

    public function testCommentsAreNotAllowedOnAPageThatDoesNotExistInTheLanguage(): void
    {
        $this->insertCustomPage(9204, 'news', 1);

        $this->assertFalse($this->repository->isCommentAllowed(9204, 'de', CommentType::PAGE));
        $this->assertFalse($this->repository->isCommentAllowed(9299, 'en', CommentType::PAGE));
    }

    private function insertCustomPage(int $id, string $pageType, int $allowComments): void
    {
        $this->dbHandle->query(sprintf(
            "INSERT INTO %sfaqcustompages (id, lang, page_title, slug, content, author_name, author_email, active,
                created, seo_robots, page_type, allow_comments)
             VALUES (%d, 'en', 'Title', 'slug-%d', 'Content', 'Author', 'author@example.com', 'y',
                '2026-01-01 00:00:00', 'index,follow', '%s', %d)",
            Database::getTablePrefix(),
            $id,
            $id,
            $pageType,
            $allowComments,
        ));
    }
}
