<?php

namespace phpMyFAQ\Scheduler\Task;

use Elastic\Elasticsearch\ClientBuilder;
use GuzzleHttp\Psr7\Response;
use Monolog\Logger;
use OpenSearch\Client as OpenSearchClient;
use OpenSearch\Namespaces\IndicesNamespace;
use phpMyFAQ\Administration\Backup;
use phpMyFAQ\Administration\Session;
use phpMyFAQ\Configuration;
use phpMyFAQ\Configuration\ElasticsearchConfiguration;
use phpMyFAQ\Configuration\OpenSearchConfiguration;
use phpMyFAQ\Faq\Statistics;
use phpMyFAQ\Scheduler\TaskResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

#[CoversClass(SearchOptimizationTask::class)]
#[UsesClass(TaskResult::class)]
class SearchOptimizationTaskTest extends TestCase
{
    public function testOptimizeSearchIndexHandlesElasticsearchFailure(): void
    {
        $configuration = $this->createConfigurationStub([
            'search.enableElasticsearch' => true,
            'search.enableOpenSearch' => false,
        ]);
        $configuration->method('getElasticsearch')->willThrowException(new RuntimeException('Missing client'));

        $logger = $this->createMock(Logger::class);
        $logger
            ->expects($this->once())
            ->method('error')
            ->with($this->stringContains('Elasticsearch optimization failed'), $this->arrayHasKey('message'));
        $configuration->method('getLogger')->willReturn($logger);

        $session = $this->createStub(Session::class);
        $backup = $this->createStub(Backup::class);
        $statistics = $this->createStub(Statistics::class);

        $task = new SearchOptimizationTask($configuration);
        $result = $task->run();

        $this->assertFalse($result->success);
        $this->assertFalse($result->details['skipped']);
        $this->assertFalse($result->details['elasticsearch']);
        $this->assertNull($result->details['opensearch']);
    }

    public function testOptimizeSearchIndexForceMergesElasticsearchIndex(): void
    {
        $httpClient = new class implements ClientInterface {
            /** @var list<RequestInterface> */
            public array $requests = [];

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;

                return new Response(
                    200,
                    ['X-Elastic-Product' => 'Elasticsearch', 'Content-Type' => 'application/json'],
                    '{"_shards":{"total":1,"successful":1,"failed":0}}',
                );
            }
        };
        $elasticsearch = ClientBuilder::create()
            ->setHosts(['http://localhost:9200'])
            ->setHttpClient($httpClient)
            ->build();

        $elasticsearchConfiguration = $this->createStub(ElasticsearchConfiguration::class);
        $elasticsearchConfiguration->method('getIndex')->willReturn('phpmyfaq-test');

        $configuration = $this->createConfigurationStub([
            'search.enableElasticsearch' => true,
            'search.enableOpenSearch' => false,
        ]);
        $configuration->method('getElasticsearch')->willReturn($elasticsearch);
        $configuration->method('getElasticsearchConfig')->willReturn($elasticsearchConfiguration);

        $task = new SearchOptimizationTask($configuration);
        $result = $task->run();

        $this->assertTrue($result->success);
        $this->assertTrue($result->details['elasticsearch']);
        $this->assertNull($result->details['opensearch']);
        $this->assertCount(1, $httpClient->requests);
        $this->assertSame('/phpmyfaq-test/_forcemerge', $httpClient->requests[0]->getUri()->getPath());
        $this->assertSame('max_num_segments=1', $httpClient->requests[0]->getUri()->getQuery());
    }

    public function testOptimizeSearchIndexForceMergesOpenSearchIndex(): void
    {
        $indices = $this->createMock(IndicesNamespace::class);
        $indices
            ->expects($this->once())
            ->method('forcemerge')
            ->with(['index' => 'phpmyfaq-test', 'max_num_segments' => 1])
            ->willReturn([]);

        $openSearch = $this->createStub(OpenSearchClient::class);
        $openSearch->method('indices')->willReturn($indices);

        $openSearchConfiguration = $this->createStub(OpenSearchConfiguration::class);
        $openSearchConfiguration->method('getIndex')->willReturn('phpmyfaq-test');

        $configuration = $this->createConfigurationStub([
            'search.enableElasticsearch' => false,
            'search.enableOpenSearch' => true,
        ]);
        $configuration->method('getOpenSearch')->willReturn($openSearch);
        $configuration->method('getOpenSearchConfig')->willReturn($openSearchConfiguration);

        $task = new SearchOptimizationTask($configuration);
        $result = $task->run();

        $this->assertTrue($result->success);
        $this->assertNull($result->details['elasticsearch']);
        $this->assertTrue($result->details['opensearch']);
    }

    public function testOptimizeSearchIndexHandlesOpenSearchFailure(): void
    {
        $configuration = $this->createConfigurationStub([
            'search.enableElasticsearch' => false,
            'search.enableOpenSearch' => true,
        ]);
        $configuration->method('getOpenSearch')->willThrowException(new RuntimeException('Missing client'));

        $logger = $this->createMock(Logger::class);
        $logger
            ->expects($this->once())
            ->method('error')
            ->with($this->stringContains('OpenSearch optimization failed'), $this->arrayHasKey('message'));
        $configuration->method('getLogger')->willReturn($logger);

        $task = new SearchOptimizationTask($configuration);
        $result = $task->run();

        $this->assertFalse($result->success);
        $this->assertNull($result->details['elasticsearch']);
        $this->assertFalse($result->details['opensearch']);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createConfigurationStub(array $values): Configuration
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturnCallback(static fn(string $item): mixed => $values[$item] ?? null);

        return $configuration;
    }
}
