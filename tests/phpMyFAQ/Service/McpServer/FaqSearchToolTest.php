<?php

namespace phpMyFAQ\Service\McpServer;

use Exception;
use phpMyFAQ\CategoryAccessTestTrait;
use phpMyFAQ\Configuration;
use phpMyFAQ\Faq;
use phpMyFAQ\Faq\Permission;
use phpMyFAQ\Language;
use phpMyFAQ\Search;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\HttpFoundation\Session\Session;

#[AllowMockObjectsWithoutExpectations]
class FaqSearchToolTest extends TestCase
{
    use CategoryAccessTestTrait;
    use TestDatabaseTrait;

    private Configuration $configuration;
    private Search $searchMock;
    private Faq $faqMock;
    private FaqSearchTool $tool;

    protected function setUp(): void
    {
        $this->configuration = $this->createTestConfiguration();
        $this->configuration->setLanguage(new Language($this->configuration, $this->createStub(Session::class)));
        Language::$language = 'en';

        $this->searchMock = $this->createMock(Search::class);
        $this->faqMock = $this->createMock(Faq::class);

        $this->tool = new FaqSearchTool($this->configuration, $this->searchMock, $this->faqMock);
    }

    public function testImplementsMcpToolExecutorInterface(): void
    {
        $this->assertInstanceOf(McpToolExecutorInterface::class, $this->tool);
    }

    public function testGetDefinitionReturnsCorrectToolDefinition(): void
    {
        $definition = $this->tool->getDefinition();

        $this->assertInstanceOf(McpToolDefinition::class, $definition);
        $this->assertSame('faq_search', $definition->name);
        $this->assertSame('FAQ Search', $definition->title);
        $this->assertStringContainsString('Search through the phpMyFAQ knowledge base', $definition->description);
    }

    public function testGetDefinitionInputSchemaHasRequiredQueryProperty(): void
    {
        $definition = $this->tool->getDefinition();

        $this->assertSame('object', $definition->inputSchema['type']);
        $this->assertArrayHasKey('query', $definition->inputSchema['properties']);
        $this->assertSame(['query'], $definition->inputSchema['required']);
    }

    public function testGetDefinitionInputSchemaHasOptionalProperties(): void
    {
        $definition = $this->tool->getDefinition();
        $properties = $definition->inputSchema['properties'];

        $this->assertArrayHasKey('category_id', $properties);
        $this->assertSame('integer', $properties['category_id']['type']);

        $this->assertArrayHasKey('limit', $properties);
        $this->assertSame(10, $properties['limit']['default']);
        $this->assertSame(1, $properties['limit']['minimum']);
        $this->assertSame(50, $properties['limit']['maximum']);

        $this->assertArrayHasKey('all_languages', $properties);
        $this->assertSame('boolean', $properties['all_languages']['type']);
        $this->assertFalse($properties['all_languages']['default']);
    }

    public function testGetDefinitionHasOutputSchema(): void
    {
        $definition = $this->tool->getDefinition();

        $this->assertNotNull($definition->outputSchema);
        $this->assertArrayHasKey('results', $definition->outputSchema['properties']);
        $this->assertArrayHasKey('total_found', $definition->outputSchema['properties']);
    }

    public function testExecuteWithEmptyQueryReturnsError(): void
    {
        $result = $this->tool->execute(['query' => '']);

        $this->assertSame('Error: Search query cannot be empty.', $result['content']);
        $this->assertSame('text', $result['type']);
        $this->assertSame('application/json', $result['mimeType']);
    }

    public function testExecuteWithWhitespaceOnlyQueryReturnsError(): void
    {
        $result = $this->tool->execute(['query' => '   ']);

        $this->assertSame('Error: Search query cannot be empty.', $result['content']);
    }

    public function testExecuteWithMissingQueryReturnsError(): void
    {
        $result = $this->tool->execute([]);

        $this->assertSame('Error: Search query cannot be empty.', $result['content']);
    }

    public function testExecuteWithNoResultsReturnsEmptyJson(): void
    {
        $this->searchMock->method('search')->willReturn([]);

        $result = $this->tool->execute(['query' => 'nonexistent']);

        $decoded = json_decode($result['content'], true);
        $this->assertSame([], $decoded['results']);
        $this->assertSame(0, $decoded['total_found']);
    }

    public function testExecuteWithResultsReturnsFormattedJson(): void
    {
        $searchResult = new stdClass();
        $searchResult->id = 42;
        $searchResult->lang = 'en';
        $searchResult->question = 'How to install?';
        $searchResult->answer = 'Run the installer.';
        $searchResult->category_id = 5;
        $searchResult->score = 0.95;

        $this->allowAnonymousAccess($searchResult->id, categoryId: 5);
        $this->searchMock->method('search')->willReturn([$searchResult]);

        $result = $this->tool->execute(['query' => 'install']);

        $decoded = json_decode($result['content'], true);
        $this->assertSame(1, $decoded['total_found']);
        $this->assertCount(1, $decoded['results']);

        $faq = $decoded['results'][0];
        $this->assertSame(42, $faq['id']);
        $this->assertSame('en', $faq['language']);
        $this->assertSame('How to install?', $faq['question']);
        $this->assertSame('Run the installer.', $faq['answer']);
        $this->assertSame(5, $faq['category_id']);
        $this->assertSame(0.95, $faq['relevance_score']);
        $this->assertSame($this->configuration->getDefaultUrl() . 'content/42/en', $faq['url']);
    }

    public function testExecuteReportsNoAccessibleEntriesWhenTheLimitLeavesNoResults(): void
    {
        $searchResult = new stdClass();
        $searchResult->id = 42;
        $searchResult->lang = 'en';

        $this->allowAnonymousAccess($searchResult->id);
        $this->searchMock->method('search')->willReturn([$searchResult]);

        $result = $this->tool->execute(['query' => 'install', 'limit' => 0]);

        $this->assertSame('No accessible FAQ entries found for the given query.', $result['content']);
    }

    public function testExecuteWithCategoryIdSetsCategoryOnSearch(): void
    {
        $this->searchMock->expects($this->once())->method('setCategoryId')->with(7);
        $this->searchMock->method('search')->willReturn([]);

        $this->tool->execute(['query' => 'test', 'category_id' => 7]);
    }

    public function testExecuteWithoutCategoryIdResetsCategoryId(): void
    {
        $this->searchMock->expects($this->once())->method('setCategoryId')->with(null);
        $this->searchMock->method('search')->willReturn([]);

        $this->tool->execute(['query' => 'test']);
    }

    public function testExecuteRespectsLimitParameter(): void
    {
        $results = [];
        for ($i = 1; $i <= 5; $i++) {
            $obj = new stdClass();
            $obj->id = $i;
            $obj->lang = 'en';
            $obj->question = 'Question ' . $i;
            $obj->answer = 'Answer ' . $i;
            $obj->category_id = 1;
            $obj->score = 1.0 - ($i * 0.1);
            $results[] = $obj;
            $this->allowAnonymousAccess($i);
        }

        $this->searchMock->method('search')->willReturn($results);

        $result = $this->tool->execute(['query' => 'test', 'limit' => 2]);

        $decoded = json_decode($result['content'], true);
        $this->assertSame(2, $decoded['total_found']);
        $this->assertCount(2, $decoded['results']);
        $this->assertSame(1, $decoded['results'][0]['id']);
        $this->assertSame(2, $decoded['results'][1]['id']);
    }

    public function testExecutePassesAllLanguagesFlag(): void
    {
        $this->searchMock->expects($this->once())->method('search')->with('test', true)->willReturn([]);

        $this->tool->execute(['query' => 'test', 'all_languages' => true]);
    }

    public function testExecuteHandlesExceptionGracefully(): void
    {
        $this->searchMock->method('search')->willThrowException(new Exception('Database connection failed'));

        $result = $this->tool->execute(['query' => 'test']);

        $this->assertSame('Error searching FAQ database: Database connection failed', $result['content']);
        $this->assertSame('text', $result['type']);
        $this->assertSame('application/json', $result['mimeType']);
    }

    public function testExecuteHandlesResultsWithNullFields(): void
    {
        $searchResult = new stdClass();
        $searchResult->id = 1;
        $searchResult->lang = 'de';
        $searchResult->question = null;
        $searchResult->answer = null;
        $searchResult->category_id = null;
        $searchResult->score = null;

        $this->allowAnonymousAccess($searchResult->id, 'de');
        $this->searchMock->method('search')->willReturn([$searchResult]);

        $result = $this->tool->execute(['query' => 'test']);

        $decoded = json_decode($result['content'], true);
        $this->assertSame(1, $decoded['total_found']);
        $faq = $decoded['results'][0];
        $this->assertSame('', $faq['question']);
        $this->assertSame('', $faq['answer']);
        $this->assertNull($faq['category_id']);
        $this->assertSame(0, $faq['relevance_score']);
    }

    public function testExecuteDefaultLimitIsTen(): void
    {
        $results = [];
        for ($i = 1; $i <= 15; $i++) {
            $obj = new stdClass();
            $obj->id = $i;
            $obj->lang = 'en';
            $obj->question = 'Q' . $i;
            $obj->answer = 'A' . $i;
            $obj->category_id = 1;
            $obj->score = 0.5;
            $results[] = $obj;
            $this->allowAnonymousAccess($i);
        }

        $this->searchMock->method('search')->willReturn($results);

        $result = $this->tool->execute(['query' => 'test']);

        $decoded = json_decode($result['content'], true);
        $this->assertSame(10, $decoded['total_found']);
        $this->assertCount(10, $decoded['results']);
    }

    public function testGetSearchReturnsSearchInstance(): void
    {
        $this->assertSame($this->searchMock, $this->tool->getSearch());
    }

    public function testGetFaqReturnsFaqInstance(): void
    {
        $this->assertSame($this->faqMock, $this->tool->getFaq());
    }

    public function testExecuteResultStructure(): void
    {
        $this->searchMock->method('search')->willReturn([]);

        $result = $this->tool->execute(['query' => 'test']);

        $this->assertArrayHasKey('content', $result);
        $this->assertArrayHasKey('type', $result);
        $this->assertArrayHasKey('mimeType', $result);
        $this->assertSame('text', $result['type']);
        $this->assertSame('application/json', $result['mimeType']);
    }

    public function testExecuteHidesFaqsRestrictedToOtherUsers(): void
    {
        $public = new stdClass();
        $public->id = 1;
        $public->lang = 'en';
        $public->question = 'Public question';
        $public->answer = 'Public answer';
        $public->category_id = 1;

        $restricted = new stdClass();
        $restricted->id = 2;
        $restricted->lang = 'en';
        $restricted->question = 'Restricted question';
        $restricted->answer = 'RESTRICTED-ANSWER';
        $restricted->category_id = 1;

        $this->allowAnonymousAccess(1);
        new Permission($this->configuration)->add(Permission::USER, 2, [1]);
        $this->seedFaqInPublicCategory(2);
        $this->searchMock->method('search')->willReturn([$public, $restricted]);

        $result = $this->tool->execute(['query' => 'question']);

        $decoded = json_decode($result['content'], true);
        $this->assertSame(1, $decoded['total_found']);
        $this->assertSame(1, $decoded['results'][0]['id']);
        $this->assertStringNotContainsString('RESTRICTED-ANSWER', $result['content']);
    }

    public function testExecuteHidesFaqsWithoutAnyPermissionRecord(): void
    {
        $searchResult = new stdClass();
        $searchResult->id = 3;
        $searchResult->lang = 'en';
        $searchResult->question = 'Orphaned question';
        $searchResult->answer = 'Orphaned answer';

        $this->searchMock->method('search')->willReturn([$searchResult]);

        $result = $this->tool->execute(['query' => 'question']);

        $this->assertSame('No accessible FAQ entries found for the given query.', $result['content']);
    }

    private function allowAnonymousAccess(int $faqId, string $language = 'en', int $categoryId = 1): void
    {
        new Permission($this->configuration)->add(Permission::USER, $faqId, [-1]);
        $this->seedFaqInPublicCategory($faqId, $language, $categoryId);
    }

    /**
     * The search hands out a hit only when its FAQ is stored and sits in a category the
     * requester may enter.
     */
    private function seedFaqInPublicCategory(int $faqId, string $language = 'en', int $categoryId = 1): void
    {
        $database = $this->configuration->getDb();
        $database->query(sprintf(
            "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, email, comment, updated, date_start, date_end, created, notes, sticky_order)
             VALUES (%d, '%s', %d, 0, 'published', 0, '', 'Question', 'Answer', 'Author', 'author@example.com', 'y', '20260301010101', '00000000000000', '99991231235959', '2026-03-01 01:01:01', '', 0)",
            $faqId,
            $database->escape($language),
            $faqId + 1000,
        ));
        $this->placeFaqInPublicCategory($database, $faqId, $language, $categoryId);
    }
}
