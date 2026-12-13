<?php

namespace phpMyFAQ\Service\McpServer;

use Exception;
use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Faq;
use phpMyFAQ\Faq\Permission;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Search;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\AI\McpSdk\Capability\Tool\ToolCall;
use Symfony\AI\McpSdk\Capability\Tool\ToolCallResult;
use Symfony\Component\HttpFoundation\Session\Session;

#[AllowMockObjectsWithoutExpectations]
class FaqSearchToolExecutorTest extends TestCase
{
    private FaqSearchToolExecutor $executor;
    private Search $searchMock;
    private Faq $faqMock;
    private Permission $faqPermissionMock;
    private string $permLevel = 'basic';
    private Logger $logger;

    protected function setUp(): void
    {
        $configMock = $this->createStub(Configuration::class);
        $configMock->method('get')->willReturnCallback(fn(string $item): mixed => match ($item) {
            'security.permLevel' => $this->permLevel,
            default => null,
        });

        $mediumPermission = $this->createStub(MediumPermission::class);
        $mediumPermission->method('getUserGroups')->willReturn([-1]);

        $anonymousUser = $this->createStub(CurrentUser::class);
        $anonymousUser->method('getUserId')->willReturn(-1);
        $anonymousUser->perm = $mediumPermission;

        $this->faqPermissionMock = $this->createStub(Permission::class);
        $this->searchMock = $this->createStub(Search::class);
        $this->faqMock = $this->createStub(Faq::class);

        $configMock->method('getDefaultUrl')->willReturn('https://example.com/');

        $this->logger = $this->createMock(Logger::class);
        $configMock->method('getLogger')->willReturn($this->logger);

        $this->executor = new FaqSearchToolExecutor(
            $configMock,
            $this->searchMock,
            $this->faqMock,
            $anonymousUser,
            $this->faqPermissionMock,
        );
    }

    /**
     * @param array<int, array{user: int[], group: int[]}> $permissions keyed by FAQ ID
     */
    private function setFaqPermissions(array $permissions): void
    {
        $this->faqPermissionMock
            ->method('get')
            ->willReturnCallback(static fn(string $mode, int $faqId): array => $permissions[$faqId][$mode] ?? []);
    }

    private static function createSearchResult(int $id, string $question, string $answer): \stdClass
    {
        return (object) [
            'id' => $id,
            'lang' => 'en',
            'question' => $question,
            'answer' => $answer,
            'category_id' => 1,
            'score' => 0.95,
        ];
    }

    /**
     * @throws Exception
     */
    public function testCallHidesFaqsRestrictedToSpecificUsers(): void
    {
        $this->setFaqPermissions([
            1 => [Permission::USER => [1], Permission::GROUP => [-1]],
            2 => [Permission::USER => [-1], Permission::GROUP => [-1]],
        ]);
        $this->searchMock
            ->method('search')
            ->willReturn([
                self::createSearchResult(1, 'Restricted question', 'RESTRICTED-ANSWER'),
                self::createSearchResult(2, 'Public question', 'Public answer'),
            ]);

        $result = $this->executor->call(new ToolCall('test-id', 'faq_search', ['query' => 'question']));

        $this->assertStringNotContainsString('RESTRICTED-ANSWER', $result->result);
        $this->assertStringNotContainsString('Restricted question', $result->result);
        $jsonData = json_decode($result->result, true);
        $this->assertSame(1, $jsonData['total_found']);
        $this->assertSame(2, $jsonData['results'][0]['id']);
    }

    /**
     * @throws Exception
     */
    public function testCallHidesFaqsRestrictedToSpecificGroups(): void
    {
        $this->permLevel = 'medium';
        $this->setFaqPermissions([
            1 => [Permission::USER => [-1], Permission::GROUP => [5]],
            2 => [Permission::USER => [-1], Permission::GROUP => [-1]],
        ]);
        $this->searchMock
            ->method('search')
            ->willReturn([
                self::createSearchResult(1, 'Restricted question', 'RESTRICTED-ANSWER'),
                self::createSearchResult(2, 'Public question', 'Public answer'),
            ]);

        $result = $this->executor->call(new ToolCall('test-id', 'faq_search', ['query' => 'question']));

        $this->assertStringNotContainsString('RESTRICTED-ANSWER', $result->result);
        $jsonData = json_decode($result->result, true);
        $this->assertSame(1, $jsonData['total_found']);
        $this->assertSame(2, $jsonData['results'][0]['id']);
    }

    /**
     * @throws Exception
     */
    public function testCallDoesNotLeakResultsOfPreviousCalls(): void
    {
        $this->setFaqPermissions([
            2 => [Permission::USER => [-1], Permission::GROUP => [-1]],
            3 => [Permission::USER => [-1], Permission::GROUP => [-1]],
        ]);
        $this->searchMock
            ->method('search')
            ->willReturnOnConsecutiveCalls(
                [self::createSearchResult(2, 'First question', 'First answer')],
                [self::createSearchResult(3, 'Second question', 'Second answer')],
            );

        $this->executor->call(new ToolCall('test-id', 'faq_search', ['query' => 'first']));
        $result = $this->executor->call(new ToolCall('test-id', 'faq_search', ['query' => 'second']));

        $jsonData = json_decode($result->result, true);
        $this->assertSame(1, $jsonData['total_found']);
        $this->assertSame(3, $jsonData['results'][0]['id']);
    }

    /**
     * Uses the real anonymous user and FAQ permissions the MCP server falls back to.
     *
     * @throws Exception
     */
    public function testCallHidesRestrictedFaqsWithDefaultDependencies(): void
    {
        $dbHandle = new Sqlite3();
        $dbHandle->connect(PMF_TEST_DIR . '/test.db', '', '');
        $configuration = new Configuration($dbHandle);
        $language = new Language($configuration, $this->createStub(Session::class));
        $language->setLanguageFromConfiguration('en');
        $configuration->setLanguage($language);
        $faqPermission = new Permission($configuration);
        $restrictedFaqId = 990001;
        $publicFaqId = 990002;

        foreach ([$restrictedFaqId, $publicFaqId] as $faqId) {
            $faqPermission->delete(Permission::USER, $faqId);
            $faqPermission->delete(Permission::GROUP, $faqId);
            $faqPermission->add(Permission::GROUP, $faqId, [-1]);
        }
        $faqPermission->add(Permission::USER, $restrictedFaqId, [1]);
        $faqPermission->add(Permission::USER, $publicFaqId, [-1]);

        $this->searchMock
            ->method('search')
            ->willReturn([
                self::createSearchResult($restrictedFaqId, 'Restricted question', 'RESTRICTED-ANSWER'),
                self::createSearchResult($publicFaqId, 'Public question', 'Public answer'),
            ]);

        try {
            $executor = new FaqSearchToolExecutor($configuration, $this->searchMock, $this->faqMock);
            $result = $executor->call(new ToolCall('test-id', 'faq_search', ['query' => 'question']));
        } finally {
            foreach ([$restrictedFaqId, $publicFaqId] as $faqId) {
                $faqPermission->delete(Permission::USER, $faqId);
                $faqPermission->delete(Permission::GROUP, $faqId);
            }
        }

        $this->assertStringNotContainsString('RESTRICTED-ANSWER', $result->result);
        $jsonData = json_decode($result->result, true);
        $this->assertSame(1, $jsonData['total_found']);
        $this->assertSame($publicFaqId, $jsonData['results'][0]['id']);
    }

    /**
     * @throws Exception
     */
    public function testCallDoesNotLogSearchResults(): void
    {
        $this->setFaqPermissions([2 => [Permission::USER => [-1], Permission::GROUP => [-1]]]);
        $this->searchMock->method('search')->willReturn([self::createSearchResult(2, 'Question', 'Answer')]);
        $this->logger->expects($this->never())->method('info');

        $this->executor->call(new ToolCall('test-id', 'faq_search', ['query' => 'question']));
    }

    public function testGetName(): void
    {
        $this->assertSame('faq_search', $this->executor->getName());
    }

    /**
     * @throws Exception
     */
    public function testCallWithEmptyQueryReturnsError(): void
    {
        $toolCall = new ToolCall('test-id', 'faq_search', ['query' => '']);
        $result = $this->executor->call($toolCall);

        $this->assertInstanceOf(ToolCallResult::class, $result);
        $this->assertStringContainsString('Search query cannot be empty', $result->result);
    }

    /**
     * @throws Exception
     */
    public function testCallWithNoResults(): void
    {
        $toolCall = new ToolCall('test-id', 'faq_search', ['query' => 'test']);
        $this->searchMock->method('search')->willReturn([]);

        $result = $this->executor->call($toolCall);

        $jsonData = json_decode($result->result, true);
        $this->assertIsArray($jsonData);
        $this->assertArrayHasKey('results', $jsonData);
        $this->assertArrayHasKey('total_found', $jsonData);
        $this->assertEmpty($jsonData['results']);
        $this->assertSame(0, $jsonData['total_found']);
    }

    /**
     * @throws Exception
     */
    public function testCallWithResults(): void
    {
        $toolCall = new ToolCall('test-id', 'faq_search', ['query' => 'test', 'limit' => 1]);
        $searchResult = (object) [
            'id' => 42,
            'lang' => 'en',
            'question' => 'What is phpMyFAQ?',
            'answer' => 'phpMyFAQ is an open source FAQ system.',
            'category_id' => 1,
            'score' => 0.95,
        ];
        $this->searchMock->method('search')->willReturn([$searchResult]);
        $this->setFaqPermissions([42 => [Permission::USER => [-1], Permission::GROUP => [-1]]]);

        $result = $this->executor->call($toolCall);

        $jsonData = json_decode($result->result, true);
        $this->assertIsArray($jsonData);
        $this->assertArrayHasKey('results', $jsonData);
        $this->assertArrayHasKey('total_found', $jsonData);
        $this->assertSame(1, $jsonData['total_found']);
        $this->assertCount(1, $jsonData['results']);
        $this->assertSame(42, $jsonData['results'][0]['id']);
        $this->assertSame('What is phpMyFAQ?', $jsonData['results'][0]['question']);
        $this->assertStringContainsString(
            'https://example.com/index.php?action=faq&cat=0&id=42&artlang=en',
            $jsonData['results'][0]['url'],
        );
    }

    public function testCallWithException(): void
    {
        $toolCall = new ToolCall('test-id', 'faq_search', ['query' => 'test']);
        $this->searchMock->method('search')->willThrowException(new Exception('DB error'));

        $result = $this->executor->call($toolCall);

        $this->assertStringContainsString('Error searching FAQ database', $result->result);
    }
}
