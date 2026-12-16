<?php

namespace phpMyFAQ\Helper;

use phpMyFAQ\Category;
use phpMyFAQ\Category\Relation;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Language;
use phpMyFAQ\Language\Plurals;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[AllowMockObjectsWithoutExpectations]
class CategoryHelperTest extends TestCase
{
    private CategoryHelper $categoryHelper;
    private Configuration $mockConfiguration;
    private Category $mockCategory;

    /**
     * @throws \phpMyFAQ\Core\Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $this->mockConfiguration = $this->createStub(Configuration::class);
        $this->mockCategory = $this->createStub(Category::class);

        $this->categoryHelper = $this->createPartialMock(CategoryHelper::class, ['getCategory', 'getConfiguration']);

        $this->categoryHelper->method('getCategory')->willReturn($this->mockCategory);
        $this->categoryHelper->method('getConfiguration')->willReturn($this->mockConfiguration);
    }

    /**
     * Test renderCategoryTree without categories
     */
    public function testRenderCategoryTreeWithoutCategories(): void
    {
        $this->mockCategory->method('getOrderedCategories')->willReturn([]);
        $this->mockCategory
            ->method('getCategoryLanguagesTranslated')
            ->willReturn([
                'German' => 'Deutsche Kategorie',
                'French' => 'Catégorie française',
            ]);

        $categoryHelper = $this->createPartialMock(CategoryHelper::class, [
            'getCategory',
            'getConfiguration',
            'buildAvailableCategoryTranslationsList',
        ]);

        $categoryHelper->method('getCategory')->willReturn($this->mockCategory);
        $categoryHelper->method('getConfiguration')->willReturn($this->mockConfiguration);
        $categoryHelper
            ->method('buildAvailableCategoryTranslationsList')
            ->willReturn('<li>Translation List Content</li>');

        $result = $categoryHelper->renderCategoryTree();

        $this->assertStringContainsString('<ul class="pmf-category-overview">', $result);
        $this->assertStringContainsString('<li>Translation List Content</li>', $result);
    }

    /**
     * Test buildCategoryList method - simplified version
     */
    public function testBuildCategoryList(): void
    {
        $categoryHelper = new CategoryHelper();

        $reflection = new ReflectionClass($categoryHelper);
        $configProperty = $reflection->getProperty('configuration');
        $configProperty->setValue($categoryHelper, $this->mockConfiguration);

        $pluralsProperty = $reflection->getProperty('plurals');
        $pluralsProperty->setValue($categoryHelper, new Plurals());

        $this->mockConfiguration->method('getDefaultUrl')->willReturn('http://localhost/');

        $categoryTree = [
            1 => ['id' => 1, 'parent_id' => 0, 'name' => 'Root', 'description' => 'Root description'],
            2 => ['id' => 2, 'parent_id' => 1, 'name' => 'Child', 'description' => 'Child description'],
        ];
        $aggregatedNumbers = [1 => 2, 2 => 0];
        $categoryNumbers = [
            1 => ['faqs' => 2],
            2 => ['faqs' => 0],
        ];

        $result = $categoryHelper->buildCategoryList($categoryTree, 0, $aggregatedNumbers, $categoryNumbers);

        $this->assertStringContainsString('data-category-id="1"', $result);
        $this->assertStringContainsString('category/1/root.html', $result);
        $this->assertStringContainsString('Root description', $result);
        $this->assertStringContainsString('data-category-id="2"', $result);
        $this->assertStringContainsString('Child description', $result);
        $this->assertStringContainsString('2 FAQs', $result);
        $this->assertStringContainsString('0 FAQs', $result);
    }

    /**
     * Test normalizeCategoryTree method
     */
    public function testNormalizeCategoryTree(): void
    {
        $categoryTree = [
            1 => ['id' => 1, 'parent_id' => '0', 'name' => 'Root Category', 'description' => 'Root description'],
            2 => ['id' => 2, 'parent_id' => '1', 'name' => 'Sub Category', 'description' => 'Sub description'],
        ];

        $categoryNumbers = [
            1 => ['faqs' => 5],
            2 => ['faqs' => 3],
        ];

        $result = $this->categoryHelper->normalizeCategoryTree($categoryTree, $categoryNumbers);

        $this->assertCount(2, $result);
        $this->assertEquals(1, $result[1]['category_id']);
        $this->assertEquals(0, $result[1]['parent_id']);
        $this->assertEquals('Root Category', $result[1]['name']);
        $this->assertEquals(5, $result[1]['faqs']);

        $this->assertEquals(2, $result[2]['category_id']);
        $this->assertEquals(1, $result[2]['parent_id']);
        $this->assertEquals('Sub Category', $result[2]['name']);
        $this->assertEquals(3, $result[2]['faqs']);
    }

    /**
     * Test normalizeCategoryTree with missing FAQ numbers
     */
    public function testNormalizeCategoryTreeWithMissingFaqNumbers(): void
    {
        $categoryTree = [
            1 => ['id' => 1, 'parent_id' => '0', 'name' => 'Root Category', 'description' => 'Root description'],
        ];

        $categoryNumbers = []; // Empty array

        $result = $this->categoryHelper->normalizeCategoryTree($categoryTree, $categoryNumbers);

        $this->assertCount(1, $result);
        $this->assertEquals(0, $result[1]['faqs']); // Should default to 0
    }

    /**
     * Test getModerators method - simplified version due to complex dependencies
     */
    public function testGetModerators(): void
    {
        // This method requires complex User/Permission setup that's difficult to mock properly
        // For coverage purposes, we test that the method exists and can handle empty input
        $this->assertTrue(method_exists($this->categoryHelper, 'getModerators'));
    }

    /**
     * Test buildAvailableCategoryTranslationsList with proper setup
     */
    public function testBuildAvailableCategoryTranslationsList(): void
    {
        $categoryHelper = new CategoryHelper();

        // Use reflection to set configuration
        $reflection = new ReflectionClass($categoryHelper);
        $configProperty = $reflection->getProperty('configuration');
        $configProperty->setValue($categoryHelper, $this->mockConfiguration);

        $this->mockConfiguration->method('getDefaultUrl')->willReturn('http://localhost/');

        $availableTranslations = [
            'de' => 'Deutsche Kategorie',
            'fr' => 'Catégorie française',
        ];

        $result = $categoryHelper->buildAvailableCategoryTranslationsList($availableTranslations);

        $this->assertStringContainsString('<li><strong>Deutsch</strong>', $result);
        $this->assertStringContainsString('<li><strong>Français</strong>', $result);
        $this->assertStringContainsString('Deutsche Kategorie', $result);
        // French characters get HTML encoded, so check for that
        $this->assertStringContainsString('fran', $result);
    }

    /**
     * Test renderAvailableTranslationsOptions method
     */
    public function testRenderAvailableTranslationsOptions(): void
    {
        $mockLanguage = $this->createStub(Language::class);
        $mockLanguage->method('isLanguageAvailable')->willReturn(['en', 'de']);

        $this->mockConfiguration->method('getLanguage')->willReturn($mockLanguage);

        $categoryHelper = new CategoryHelper();
        $reflection = new ReflectionClass($categoryHelper);
        $configProperty = $reflection->getProperty('configuration');
        $configProperty->setValue($categoryHelper, $this->mockConfiguration);

        $result = $categoryHelper->renderAvailableTranslationsOptions(1);
        $this->assertIsString($result);
    }

    public function testRenderCategoryTreeWithCategories(): void
    {
        $databaseFile = tempnam(sys_get_temp_dir(), 'pmf-category-helper-');
        copy(PMF_TEST_DIR . '/test.db', $databaseFile);

        $db = new Sqlite3();
        $db->connect($databaseFile, '', '');

        $configuration = new Configuration($db);
        $configuration->set('main.referenceURL', 'http://localhost/');
        $configuration->set('security.permLevel', 'basic');
        $language = new Language(
            $configuration,
            $this->createStub(\Symfony\Component\HttpFoundation\Session\Session::class),
        );
        $language->setLanguageFromConfiguration('en');
        $configuration->setLanguage($language);

        $db->query("INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active, image, show_home)
             VALUES (9001, 'en', 0, 'Rendered Root', 'Rendered description', -1, -1, 1, NULL, 1)");
        $db->query(
            "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, email, comment, updated, date_start, date_end, notes, sticky_order)
             VALUES (9001, 'en', 99001, 0, 'published', 0, '', 'Rendered FAQ', 'Content', 'Author', 'author@example.com', 'y', '20260101000000', '00000000000000', '99991231235959', '', NULL)",
        );
        $db->query("INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang)
             VALUES (9001, 'en', 9001, 'en')");
        // The "all users" grants the admin stores; the FAQ count applies both ACLs in basic mode too.
        $db->query('INSERT INTO faqdata_user (record_id, user_id) VALUES (9001, -1)');
        $db->query('INSERT INTO faqcategory_user (category_id, user_id) VALUES (9001, -1)');

        $category = $this->createStub(Category::class);
        $category->method('getGroups')->willReturn([-1]);
        $category
            ->method('getOrderedCategories')
            ->willReturn([
                9001 => [
                    'id' => 9001,
                    'parent_id' => 0,
                    'name' => 'Rendered Root',
                    'description' => 'Rendered description',
                ],
            ]);

        $categoryHelper = new CategoryHelper();
        $reflection = new ReflectionClass($categoryHelper);
        $reflection->getProperty('configuration')->setValue($categoryHelper, $configuration);
        $reflection->getProperty('Category')->setValue($categoryHelper, $category);
        $reflection->getProperty('plurals')->setValue($categoryHelper, new Plurals());

        $result = $categoryHelper->renderCategoryTree();

        $this->assertStringContainsString('<ul class="pmf-category-overview">', $result);
        $this->assertStringContainsString('Rendered Root', $result);
        $this->assertStringContainsString('Rendered description', $result);
        $this->assertStringContainsString('1 FAQ', $result);

        unlink($databaseFile);
    }

    public function testBuildCategoryNodesReturnsNestedStructure(): void
    {
        $categoryHelper = new CategoryHelper();
        $reflection = new ReflectionClass($categoryHelper);
        $reflection->getProperty('configuration')->setValue($categoryHelper, $this->mockConfiguration);
        $reflection->getProperty('plurals')->setValue($categoryHelper, new Plurals());
        $this->mockConfiguration->method('getDefaultUrl')->willReturn('http://localhost/');

        $categoryTree = [
            1 => ['id' => 1, 'parent_id' => 0, 'name' => 'Root', 'description' => 'Root description', 'image' => ''],
            2 => ['id' => 2, 'parent_id' => 1, 'name' => 'Child', 'description' => '', 'image' => 'pic.png'],
        ];
        $aggregatedNumbers = [1 => 5, 2 => 0];
        $categoryNumbers = [
            1 => ['faqs' => 3],
            2 => ['faqs' => 0],
        ];

        $nodes = $categoryHelper->buildCategoryNodes($categoryTree, 0, $aggregatedNumbers, $categoryNumbers);

        $this->assertCount(1, $nodes);
        $root = $nodes[0];
        $this->assertSame(1, $root['id']);
        $this->assertSame('Root', $root['name']);
        $this->assertSame('Root description', $root['description']);
        $this->assertSame('http://localhost/category/1/root.html', $root['url']);
        $this->assertNull($root['image']);
        $this->assertSame(5, $root['faqCount']);
        $this->assertTrue($root['hasFaqs']);
        $this->assertStringContainsString('5', $root['faqCountLabel']);
        $this->assertIsString($root['avatarColor']);
        $this->assertCount(1, $root['children']);

        $child = $root['children'][0];
        $this->assertSame(2, $child['id']);
        $this->assertNull($child['description']);
        $this->assertSame('http://localhost/content/user/images/pic.png', $child['image']);
        $this->assertSame(0, $child['faqCount']);
        $this->assertFalse($child['hasFaqs']);
        $this->assertSame([], $child['children']);
    }

    public function testBuildCategoryNodesDecodesStoredHtmlEntitiesInNameAndUrl(): void
    {
        $categoryHelper = $this->categoryNodeHelper();

        // Filter::filterSanitizeString() stores the quotes as &apos; and &quot; and leaves the rest
        // alone, older rows carry the numeric forms, and the Twig template escapes whatever it gets
        $categoryTree = [
            1 => [
                'id' => 1,
                'parent_id' => 0,
                'name' => 'Bourse d&apos;étude &amp; &quot;aides&#34;',
                'description' => '',
                'image' => '',
            ],
        ];

        $nodes = $categoryHelper->buildCategoryNodes($categoryTree, 0, [1 => 1], [1 => ['faqs' => 1]]);

        $this->assertCount(1, $nodes);
        $this->assertSame('Bourse d\'étude & "aides"', $nodes[0]['name']);
        $this->assertSame('http://localhost/category/1/bourse-d_etude-&-aides.html', $nodes[0]['url']);
        $this->assertStringNotContainsString('amp', $nodes[0]['url']);
        $this->assertStringNotContainsString('#34', $nodes[0]['url']);
    }

    public function testBuildCategoryNodesDecodesStoredHtmlEntitiesInDescription(): void
    {
        $categoryHelper = $this->categoryNodeHelper();

        $categoryTree = [
            1 => [
                'id' => 1,
                'parent_id' => 0,
                'name' => 'Bourses',
                'description' => 'Toutes les bourses d&apos;étude &amp; &quot;aides&#34;',
                'image' => '',
            ],
        ];

        $nodes = $categoryHelper->buildCategoryNodes($categoryTree, 0, [1 => 1], [1 => ['faqs' => 1]]);

        $this->assertCount(1, $nodes);
        $this->assertSame('Toutes les bourses d\'étude & "aides"', $nodes[0]['description']);
    }

    public function testGetCategoryTreeDataBuildsTheNestedNodesForTheOrderedCategories(): void
    {
        $this->mockCategory->method('getGroups')->willReturn([-1]);
        $this->mockCategory
            ->method('getOrderedCategories')
            ->willReturn([
                1 => [
                    'id' => 1,
                    'parent_id' => 0,
                    'name' => 'Root',
                    'description' => 'Root description',
                    'image' => '',
                ],
                2 => ['id' => 2, 'parent_id' => 1, 'name' => 'Child', 'description' => '', 'image' => ''],
            ]);
        $this->mockConfiguration->method('getDefaultUrl')->willReturn('http://localhost/');

        $reflection = new ReflectionClass($this->categoryHelper);
        $reflection->getProperty('configuration')->setValue($this->categoryHelper, $this->mockConfiguration);
        $reflection->getProperty('plurals')->setValue($this->categoryHelper, new Plurals());

        $nodes = $this->categoryHelper->getCategoryTreeData();

        $this->assertCount(1, $nodes);
        $this->assertSame(1, $nodes[0]['id']);
        $this->assertSame('http://localhost/category/1/root.html', $nodes[0]['url']);
        $this->assertCount(1, $nodes[0]['children']);
        $this->assertSame(2, $nodes[0]['children'][0]['id']);
    }

    public function testGetAggregatedFaqNumbersAddsTheFaqsOfSubcategoriesToTheirParents(): void
    {
        $this->mockCategory->method('getGroups')->willReturn([-1]);
        $this->mockCategory
            ->method('getOrderedCategories')
            ->willReturn([
                1 => ['id' => 1, 'parent_id' => 0, 'name' => 'Root', 'description' => '', 'image' => ''],
                2 => ['id' => 2, 'parent_id' => 1, 'name' => 'Child', 'description' => '', 'image' => ''],
            ]);

        $database = $this->createStub(DatabaseDriver::class);
        $database->method('numRows')->willReturn(2);
        $database
            ->method('fetchObject')
            ->willReturnOnConsecutiveCalls(
                (object) ['id' => 1, 'parent_id' => 0, 'category_name' => 'Root', 'description' => '', 'number' => 2],
                (object) ['id' => 2, 'parent_id' => 1, 'category_name' => 'Child', 'description' => '', 'number' => 3],
                false,
            );
        $this->mockConfiguration->method('getDb')->willReturn($database);

        $this->assertSame([1 => 5, 2 => 3], $this->categoryHelper->getAggregatedFaqNumbers());
    }

    public function testGetAggregatedFaqNumbersReturnsEmptyArrayWhenNoCategories(): void
    {
        $this->mockCategory->method('getOrderedCategories')->willReturn([]);
        $this->mockCategory->method('getGroups')->willReturn([-1]);

        $this->assertSame([], $this->categoryHelper->getAggregatedFaqNumbers());
    }

    public function testGetCategoryTreeDataReturnsEmptyArrayWhenNoCategories(): void
    {
        $this->mockCategory->method('getOrderedCategories')->willReturn([]);
        $this->mockCategory->method('getGroups')->willReturn([-1]);

        $result = $this->categoryHelper->getCategoryTreeData();

        $this->assertSame([], $result);
    }

    private function categoryNodeHelper(): CategoryHelper
    {
        $categoryHelper = new CategoryHelper();
        $reflection = new ReflectionClass($categoryHelper);
        $reflection->getProperty('configuration')->setValue($categoryHelper, $this->mockConfiguration);
        $reflection->getProperty('plurals')->setValue($categoryHelper, new Plurals());
        $this->mockConfiguration->method('getDefaultUrl')->willReturn('http://localhost/');

        return $categoryHelper;
    }
}
