<?php

namespace phpMyFAQ;

use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Entity\Tag;
use phpMyFAQ\Plugin\PluginException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;

#[AllowMockObjectsWithoutExpectations]
class TagsTest extends TestCase
{
    private Tags $tags;

    private Sqlite3 $dbHandle;

    private Configuration $configuration;

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        $_SERVER['HTTP_HOST'] = 'example.com';

        $this->dbHandle = new Sqlite3();
        $this->dbHandle->connect(PMF_TEST_DIR . '/test.db', '', '');
        $this->configuration = new Configuration($this->dbHandle);
        $this->configuration->set('main.referenceURL', 'http://example.com');
        $this->configuration->set('security.permLevel', 'medium');

        $language = new Language($this->configuration, $this->createStub(Session::class));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);

        $this->tags = new Tags($this->configuration);
    }

    protected function tearDown(): void
    {
        $this->dbHandle->query('DELETE FROM faqdata_tags');
        $this->dbHandle->query('DELETE FROM faqtags');
        $this->dbHandle->query('DELETE FROM faqdata WHERE id >= 9200 AND id < 9300');
        $this->dbHandle->query('DELETE FROM faqdata_user WHERE record_id >= 9200 AND record_id < 9300');
        $this->dbHandle->query('DELETE FROM faqdata_group WHERE record_id >= 9200 AND record_id < 9300');
        $this->dbHandle->query('DELETE FROM faqcategoryrelations WHERE record_id >= 9200 AND record_id < 9300');
        $this->dbHandle->query('DELETE FROM faqcategory_user WHERE category_id = 9290');
        $this->dbHandle->query('DELETE FROM faqcategory_group WHERE category_id = 9290');
        $this->configuration->set('security.permLevel', 'basic');
        $_SERVER['HTTP_HOST'] = 'localhost';
    }

    public function testCreate(): void
    {
        $testData = ['Foo', 'Bar', 'Baz'];
        $result = $this->tags->create(1, $testData);

        $this->assertTrue($result);
    }

    public function testDeleteByRecordId(): void
    {
        $testData = ['Foo', 'Bar', 'Baz'];
        $this->tags->create(1, $testData);

        $this->assertTrue($this->tags->deleteByRecordId(1));
    }

    public function testUpdate(): void
    {
        $testData = ['Foo', 'Bar', 'Baz'];
        $this->tags->create(1, $testData);

        $tag = new Tag();
        $tag->setId(1);
        $tag->setName('Foooooooo');

        $this->assertTrue($this->tags->update($tag));
        $this->assertEquals('Foooooooo', $this->tags->getTagNameById(1));
    }

    public function testDelete(): void
    {
        $testData = ['Foo', 'Bar', 'Baz'];
        $this->tags->create(1, $testData);

        $this->assertTrue($this->tags->delete(1));
        $this->assertEmpty($this->tags->getTagNameById(1));
    }

    public function testGetAllLinkTagsById(): void
    {
        $testData = ['Foo'];
        $this->tags->create(1, $testData);

        $this->assertEquals(
            '<a class="btn btn-outline-primary" title="Foo" href="http://example.com/tags/1/foo.html">Foo</a>',
            $this->tags->getAllLinkTagsById(1),
        );
    }

    public function testGetAllTagsById(): void
    {
        $this->assertEmpty($this->tags->getAllTagsById(1));

        $testData = ['Foo', 'Bar', 'Baz'];
        $this->tags->create(1, $testData);

        $this->assertCount(3, $this->tags->getAllTagsById(1));
    }

    public function testGetFaqsByTagId(): void
    {
        $this->assertEmpty($this->tags->getFaqsByTagId(1));

        $this->insertFaq(9200);
        $this->insertTag(1, 'Foo', [9200]);

        $this->assertEquals([9200], $this->tags->getFaqsByTagId(1));
    }

    public function testGetFaqsByTagIdHidesUnpublishedFaqsFromGuests(): void
    {
        $this->insertFaq(9200);
        $this->insertFaq(9201, active: 'no');
        $this->insertFaq(9202, dateStart: '99990101000000');
        $this->insertFaq(9203, dateEnd: '20200101000000');
        $this->insertTag(1, 'Foo', [9200, 9201, 9202, 9203]);

        $this->assertEquals([9200], $this->tags->getFaqsByTagId(1));
    }

    public function testGetFaqsByTagIdHidesRestrictedFaqsFromGuests(): void
    {
        $this->insertFaq(9200);
        $this->insertFaq(9201, users: [42]);
        $this->insertFaq(9202, groups: [5]);
        $this->insertFaq(9203, categoryId: 9290);
        $this->restrictCategoryToUser(9290, 42);
        $this->insertTag(1, 'Foo', [9200, 9201, 9202, 9203]);

        $this->assertEquals([9200], $this->tags->getFaqsByTagId(1));
    }

    public function testGetFaqsByTagIdShowsRestrictedFaqsToPermittedUser(): void
    {
        $this->insertFaq(9200);
        $this->insertFaq(9201, users: [42]);
        $this->insertFaq(9202, groups: [-1, 5]);
        $this->insertFaq(9203, categoryId: 9290);
        $this->restrictCategoryToUser(9290, 42);
        $this->insertTag(1, 'Foo', [9200, 9201, 9202, 9203]);

        $this->tags->setUser(42)->setGroups([-1, 5]);

        $this->assertEquals([9200, 9201, 9202, 9203], $this->tags->getFaqsByTagId(1));
    }

    public function testGetFaqsByIntersectionTagsHidesUnpublishedFaqsFromGuests(): void
    {
        $this->insertFaq(9200);
        $this->insertFaq(9201, active: 'no');
        $this->insertFaq(9202, dateStart: '99990101000000');
        $this->insertFaq(9203, dateEnd: '20200101000000');
        $this->insertTag(1, 'Foo', [9200, 9201, 9202, 9203]);

        $this->assertEquals([9200], $this->tags->getFaqsByIntersectionTags([1 => 'Foo']));
    }

    public function testGetFaqsByIntersectionTagsHidesRestrictedFaqsFromGuests(): void
    {
        $this->insertFaq(9200);
        $this->insertFaq(9201, users: [42]);
        $this->insertFaq(9202, groups: [5]);
        $this->insertFaq(9203, categoryId: 9290);
        $this->restrictCategoryToUser(9290, 42);
        $this->insertTag(1, 'Foo', [9200, 9201, 9202, 9203]);

        $this->assertEquals([9200], $this->tags->getFaqsByIntersectionTags([1 => 'Foo']));
    }

    public function testGetFaqsByIntersectionTagsShowsRestrictedFaqsToPermittedUser(): void
    {
        $this->insertFaq(9200);
        $this->insertFaq(9201, users: [42]);
        $this->insertFaq(9203, categoryId: 9290);
        $this->restrictCategoryToUser(9290, 42);
        $this->insertTag(1, 'Foo', [9200, 9201, 9203]);

        $this->tags->setUser(42)->setGroups([-1]);

        $this->assertEquals([9200, 9201, 9203], $this->tags->getFaqsByIntersectionTags([1 => 'Foo']));
    }

    public function testGetFaqsByIntersectionTagsRequiresAllTagsWithMultiplePermissionRows(): void
    {
        // 9200 carries both tags, 9201 only one of them but matches two group permission rows
        $this->insertFaq(9200, groups: [-1, 5]);
        $this->insertFaq(9201, groups: [-1, 5]);
        $this->insertTag(1, 'Foo', [9200, 9201]);
        $this->insertTag(2, 'Bar', [9200]);

        $this->tags->setUser(42)->setGroups([-1, 5]);

        $this->assertEquals([9200], $this->tags->getFaqsByIntersectionTags([1 => 'Foo', 2 => 'Bar']));
    }

    public function testGetPopularTagsHidesCategoryRestrictedFaqsFromGuests(): void
    {
        $this->insertFaq(9200);
        $this->insertFaq(9203, categoryId: 9290);
        $this->restrictCategoryToUser(9290, 42);
        $this->insertTag(1, 'Foo', [9200]);
        $this->insertTag(2, 'Secret', [9203]);

        $this->assertEquals([1], array_keys($this->tags->getPopularTags()));
        $this->assertEquals([1 => 'Foo'], $this->tags->getAllTags());
    }

    /**
     * @param array<int> $users
     * @param array<int> $groups
     */
    private function insertFaq(
        int $id,
        string $active = 'yes',
        string $dateStart = '00000000000000',
        string $dateEnd = '99991231235959',
        array $users = [-1],
        array $groups = [-1],
        ?int $categoryId = null,
    ): void {
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqdata '
            . '(id, lang, solution_id, sticky, thema, content, keywords, active, author, email, updated, '
            . 'date_start, date_end) VALUES '
            . "(%d, 'en', %d, 0, 'question', 'answer', '', '%s', 'Author', 'test@example.org', 'date', '%s', '%s')",
            $id,
            $id,
            $active,
            $dateStart,
            $dateEnd,
        ));

        foreach ($users as $user) {
            $this->dbHandle->query(sprintf(
                'INSERT INTO faqdata_user (record_id, user_id) VALUES (%d, %d)',
                $id,
                $user,
            ));
        }

        foreach ($groups as $group) {
            $this->dbHandle->query(sprintf(
                'INSERT INTO faqdata_group (record_id, group_id) VALUES (%d, %d)',
                $id,
                $group,
            ));
        }

        if (null !== $categoryId) {
            $this->dbHandle->query(sprintf(
                'INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang) '
                . "VALUES (%d, 'en', %d, 'en')",
                $categoryId,
                $id,
            ));
        }
    }

    /**
     * @param array<int> $recordIds
     */
    private function insertTag(int $tagId, string $name, array $recordIds): void
    {
        $this->dbHandle->query(sprintf(
            "INSERT INTO faqtags (tagging_id, tagging_name) VALUES (%d, '%s')",
            $tagId,
            $name,
        ));

        foreach ($recordIds as $recordId) {
            $this->dbHandle->query(sprintf(
                'INSERT INTO faqdata_tags (record_id, tagging_id) VALUES (%d, %d)',
                $recordId,
                $tagId,
            ));
        }
    }

    private function restrictCategoryToUser(int $categoryId, int $userId): void
    {
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqcategory_user (category_id, user_id) VALUES (%d, %d)',
            $categoryId,
            $userId,
        ));
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqcategory_group (category_id, group_id) VALUES (%d, -1)',
            $categoryId,
        ));
    }

    public function testSetUserAndGroups(): void
    {
        $this->tags->setUser(42);
        $this->tags->setGroups([1, 2, 3]);

        // Test that methods can be called - actual permission filtering
        // requires database setup with faqdata_user and faqdata_group tables
        $this->assertIsArray($this->tags->getPopularTags());
        $this->assertIsArray($this->tags->getAllTags());
    }

    public function testGetPopularTagsWithPermissions(): void
    {
        // Set up tags for a record
        $testData = ['SecretTag'];
        $this->tags->create(1, $testData);

        // Set user and groups
        $this->tags->setUser(1);
        $this->tags->setGroups([1]);

        // Should return tags (with proper database setup)
        $popularTags = $this->tags->getPopularTags();
        $this->assertIsArray($popularTags);
    }

    public function testGetAllTagsWithPermissions(): void
    {
        // Set up tags for a record
        $testData = ['VisibleTag'];
        $this->tags->create(1, $testData);

        // Set user and groups
        $this->tags->setUser(-1);
        $this->tags->setGroups([-1]);

        // Should return tags (with proper database setup)
        $allTags = $this->tags->getAllTags();
        $this->assertIsArray($allTags);
    }

    public function testPermissionChecksNormalizeGroupIds(): void
    {
        $this->tags->setUser(-1);
        $this->tags->setGroups(['-1) OR 1=1 -- ', '2']);

        $this->assertIsArray($this->tags->getPopularTags());
        $this->assertStringContainsString('fdg.group_id IN (-1, 2) AND fdu.user_id = -1', $this->dbHandle->log());
        $this->assertStringNotContainsString('OR 1=1', $this->dbHandle->log());
    }

    public function testPermissionChecksRequireUserAndGroupDimension(): void
    {
        $this->tags->setUser(42);
        $this->tags->setGroups([-1]);

        $this->assertIsArray($this->tags->getPopularTags());
        $this->assertStringContainsString(
            'fdg.group_id IN (-1) AND ( fdu.user_id = -1 OR fdu.user_id = 42 )',
            $this->dbHandle->log(),
        );
    }
}
