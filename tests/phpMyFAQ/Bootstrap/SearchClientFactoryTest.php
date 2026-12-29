<?php

namespace phpMyFAQ\Bootstrap;

use Elastic\Elasticsearch\Exception\AuthenticationException;
use phpMyFAQ\Configuration;
use phpMyFAQ\Configuration\ConfigurationRepository;
use phpMyFAQ\Configuration\ElasticsearchConfiguration;
use phpMyFAQ\Configuration\LayoutSettings;
use phpMyFAQ\Configuration\LdapSettings;
use phpMyFAQ\Configuration\MailSettings;
use phpMyFAQ\Configuration\OpenSearchConfiguration;
use phpMyFAQ\Configuration\SearchSettings;
use phpMyFAQ\Configuration\SecuritySettings;
use phpMyFAQ\Configuration\Storage\ConfigurationStorageSettingsResolver;
use phpMyFAQ\Configuration\Storage\DatabaseConfigurationStore;
use phpMyFAQ\Configuration\Storage\FilesystemConfigurationCache;
use phpMyFAQ\Configuration\Storage\HybridConfigurationStore;
use phpMyFAQ\Configuration\UrlSettings;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Environment;
use phpMyFAQ\Plugin\PluginDiscovery;
use phpMyFAQ\Plugin\PluginManager;
use phpMyFAQ\System;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[CoversClass(SearchClientFactory::class)]
#[AllowMockObjectsWithoutExpectations]
#[UsesClass(Configuration::class)]
#[UsesClass(ConfigurationRepository::class)]
#[UsesClass(ElasticsearchConfiguration::class)]
#[UsesClass(LayoutSettings::class)]
#[UsesClass(LdapSettings::class)]
#[UsesClass(MailSettings::class)]
#[UsesClass(OpenSearchConfiguration::class)]
#[UsesClass(SearchSettings::class)]
#[UsesClass(SecuritySettings::class)]
#[UsesClass(Sqlite3::class)]
#[UsesClass(UrlSettings::class)]
#[UsesClass(Environment::class)]
#[UsesClass(System::class)]
#[UsesClass(Translation::class)]
#[UsesClass(PluginManager::class)]
#[UsesClass(\phpMyFAQ\Plugin\NonThrowingLogger::class)]
#[UsesClass(ConfigurationStorageSettingsResolver::class)]
#[UsesClass(DatabaseConfigurationStore::class)]
#[UsesClass(HybridConfigurationStore::class)]
#[UsesClass(FilesystemConfigurationCache::class)]
#[UsesClass(Database::class)]
#[UsesClass(PluginDiscovery::class)]
class SearchClientFactoryTest extends TestCase
{
    use TestDatabaseTrait;

    private array $envBackup = [];

    /** @var list<string> */
    private array $configDirectories = [];

    protected function setUp(): void
    {
        $this->envBackup = [
            'ELASTICSEARCH_BASE_URI' => $_ENV['ELASTICSEARCH_BASE_URI'] ?? null,
            'OPENSEARCH_BASE_URI' => $_ENV['OPENSEARCH_BASE_URI'] ?? null,
            'SEARCH_WAIT_TIMEOUT' => $_ENV['SEARCH_WAIT_TIMEOUT'] ?? null,
            'SEARCH_REQUEST_TIMEOUT' => $_ENV['SEARCH_REQUEST_TIMEOUT'] ?? null,
        ];
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
                continue;
            }

            $_ENV[$key] = $value;
        }

        foreach ($this->configDirectories as $configDirectory) {
            foreach (glob($configDirectory . '/*') ?: [] as $file) {
                unlink($file);
            }

            rmdir($configDirectory);
        }

        $this->configDirectories = [];
    }

    public function testWaitForHealthyReturnsImmediatelyOnSuccess(): void
    {
        $response = new MockResponse('{"status":"green"}', ['http_code' => 200]);
        $httpClient = new MockHttpClient([$response]);

        // Should return without exception and within the timeout
        SearchClientFactory::waitForHealthy('http://localhost:9200', 2, $httpClient);

        $this->assertEquals(1, $httpClient->getRequestsCount());
    }

    public function testWaitForHealthyRetriesOnFailure(): void
    {
        $responses = [
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('{"status":"yellow"}', ['http_code' => 200]),
        ];
        $httpClient = new MockHttpClient($responses);

        SearchClientFactory::waitForHealthy('http://localhost:9200', 5, $httpClient);

        $this->assertEquals(2, $httpClient->getRequestsCount());
    }

    public function testWaitForHealthyDoesNotThrowOnTimeout(): void
    {
        // All requests will fail, but should not throw
        $httpClient = new MockHttpClient(function () {
            throw new \RuntimeException('Connection refused');
        });

        SearchClientFactory::waitForHealthy('http://localhost:9200', 1, $httpClient);

        $this->assertTrue(true);
    }

    public function testWaitForHealthyTrimsTrailingSlash(): void
    {
        $response = new MockResponse('{"status":"green"}', ['http_code' => 200]);
        $httpClient = new MockHttpClient([$response]);

        SearchClientFactory::waitForHealthy('http://localhost:9200/', 2, $httpClient);

        $this->assertEquals(1, $httpClient->getRequestsCount());
    }

    public function testWaitForHealthySwallowsClientFactoryExceptions(): void
    {
        SearchClientFactory::waitForHealthy(
            'http://localhost:9200',
            1,
            null,
            static fn(): never => throw new \RuntimeException('factory failed'),
        );

        $this->assertTrue(true);
    }

    public function testConfigureElasticsearchAttachesClientAndConfigUsingEnvironmentBaseUri(): void
    {
        $configDir = $this->createSearchConfigDirectory('elasticsearch');
        $_ENV['ELASTICSEARCH_BASE_URI'] = 'http://env-elastic:9200';
        $_ENV['SEARCH_WAIT_TIMEOUT'] = '1';

        $response = new MockResponse('{"status":"green"}', ['http_code' => 200]);
        $httpClient = new MockHttpClient([$response]);
        $configuration = $this->createConfiguration();

        SearchClientFactory::configureElasticsearch($configuration, $configDir, $httpClient, waitForCluster: true);

        $this->assertSame(['http://localhost:9200'], $configuration->getElasticsearchConfig()->getHosts());
        $this->assertSame('pmf', $configuration->getElasticsearchConfig()->getIndex());
        $this->assertInstanceOf(\Elastic\Elasticsearch\Client::class, $configuration->getElasticsearch());
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testConfigureElasticsearchSwallowsAuthenticationExceptions(): void
    {
        $configDir = $this->createSearchConfigDirectory('elasticsearch');
        $_ENV['ELASTICSEARCH_BASE_URI'] = 'http://env-elastic:9200';
        $_ENV['SEARCH_WAIT_TIMEOUT'] = '1';

        $response = new MockResponse('{"status":"green"}', ['http_code' => 200]);
        $httpClient = new MockHttpClient([$response]);
        $configuration = $this->createConfiguration();

        SearchClientFactory::configureElasticsearch(
            $configuration,
            $configDir,
            $httpClient,
            static fn(): never => throw new AuthenticationException('denied'),
            waitForCluster: true,
        );

        $reflection = new ReflectionClass($configuration);
        $configProperty = $reflection->getProperty('config');
        $config = $configProperty->getValue($configuration);

        $this->assertArrayNotHasKey('core.elasticsearch', $config);
        $this->assertArrayNotHasKey('core.elasticsearchConfig', $config);
    }

    public function testConfigureOpenSearchAttachesClientAndConfigUsingEnvironmentBaseUri(): void
    {
        $configDir = $this->createSearchConfigDirectory('opensearch');
        $_ENV['OPENSEARCH_BASE_URI'] = 'http://env-opensearch:9200';
        $_ENV['SEARCH_WAIT_TIMEOUT'] = '1';

        $response = new MockResponse('{"status":"green"}', ['http_code' => 200]);
        $httpClient = new MockHttpClient([$response]);
        $configuration = $this->createConfiguration();

        SearchClientFactory::configureOpenSearch($configuration, $configDir, $httpClient, waitForCluster: true);

        $this->assertSame(['http://localhost:9201'], $configuration->getOpenSearchConfig()->getHosts());
        $this->assertSame('pmf', $configuration->getOpenSearchConfig()->getIndex());
        $this->assertInstanceOf(\OpenSearch\Client::class, $configuration->getOpenSearch());
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testWebRequestsConfigureTheClientsWithoutContactingTheCluster(): void
    {
        $_ENV['SEARCH_WAIT_TIMEOUT'] = '15';
        $httpClient = new MockHttpClient(static function (): never {
            throw new \LogicException('A web request must not ask for the cluster health.');
        });
        $configuration = $this->createConfiguration();

        $start = microtime(true);
        SearchClientFactory::configureElasticsearch(
            $configuration,
            $this->createSearchConfigDirectory('elasticsearch'),
            $httpClient,
        );
        SearchClientFactory::configureOpenSearch(
            $configuration,
            $this->createSearchConfigDirectory('opensearch'),
            $httpClient,
        );

        $this->assertSame(0, $httpClient->getRequestsCount());
        $this->assertLessThan(1.0, microtime(true) - $start);
        $this->assertInstanceOf(\Elastic\Elasticsearch\Client::class, $configuration->getElasticsearch());
        $this->assertInstanceOf(\OpenSearch\Client::class, $configuration->getOpenSearch());
    }

    public function testWebHttpClientOptionsUseShortTimeouts(): void
    {
        unset($_ENV['SEARCH_REQUEST_TIMEOUT']);
        $this->assertSame(['max_connect_duration' => 2, 'timeout' => 5], SearchClientFactory::webHttpClientOptions());

        $_ENV['SEARCH_REQUEST_TIMEOUT'] = '30';
        $this->assertSame(['max_connect_duration' => 2, 'timeout' => 30], SearchClientFactory::webHttpClientOptions());

        $_ENV['SEARCH_REQUEST_TIMEOUT'] = '0';
        $this->assertSame(['max_connect_duration' => 2, 'timeout' => 5], SearchClientFactory::webHttpClientOptions());
    }

    public function testWebClientsGiveUpOnAClusterThatDoesNotAnswer(): void
    {
        // Accepts connections, but never answers: the worst case for a web request
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $baseUri = 'http://' . stream_socket_get_name($server, false);

        $_ENV['SEARCH_REQUEST_TIMEOUT'] = '1';
        $_ENV['ELASTICSEARCH_BASE_URI'] = $baseUri;
        $_ENV['OPENSEARCH_BASE_URI'] = $baseUri;
        $configuration = $this->createConfiguration();
        SearchClientFactory::configureElasticsearch(
            $configuration,
            $this->createSearchConfigDirectory('elasticsearch'),
        );
        SearchClientFactory::configureOpenSearch($configuration, $this->createSearchConfigDirectory('opensearch'));

        try {
            foreach ([
                'Elasticsearch' => static fn(): mixed => $configuration->getElasticsearch()->search(['index' => 'pmf']),
                'OpenSearch' => static fn(): mixed => $configuration->getOpenSearch()->search(['index' => 'pmf']),
            ] as $engine => $search) {
                $start = microtime(true);
                try {
                    $search();
                    $this->fail($engine . ' answered although the cluster is silent.');
                } catch (\Throwable $throwable) {
                    $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $throwable);
                }

                $this->assertLessThan(5.0, microtime(true) - $start, $engine . ' must give up after the timeout.');
            }
        } finally {
            fclose($server);
        }
    }

    public function testLongRunningHttpClientOptionsLimitOnlyTheConnection(): void
    {
        $_ENV['SEARCH_REQUEST_TIMEOUT'] = '1';

        $this->assertSame(['max_connect_duration' => 2], SearchClientFactory::longRunningHttpClientOptions());
    }

    public function testLongRunningClientsOutlastTheWebRequestTimeout(): void
    {
        // Accepts connections, but never answers: only PHP's own socket timeout ends the request
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $baseUri = 'http://' . stream_socket_get_name($server, false);

        $_ENV['SEARCH_REQUEST_TIMEOUT'] = '1';
        $_ENV['ELASTICSEARCH_BASE_URI'] = $baseUri;
        $_ENV['OPENSEARCH_BASE_URI'] = $baseUri;
        $socketTimeout = ini_set('default_socket_timeout', '2');

        try {
            $elasticsearch = SearchClientFactory::buildLongRunningElasticsearchClient(new ElasticsearchConfiguration(
                $this->createSearchConfigDirectory('elasticsearch') . '/elasticsearch.php',
            ));
            $openSearch = SearchClientFactory::buildLongRunningOpenSearchClient(new OpenSearchConfiguration(
                $this->createSearchConfigDirectory('opensearch') . '/opensearch.php',
            ));

            foreach ([
                'Elasticsearch' => static fn(): mixed => $elasticsearch->bulk(['body' => [['index' => []]]]),
                'OpenSearch' => static fn(): mixed => $openSearch->bulk(['body' => [['index' => []]]]),
            ] as $engine => $bulk) {
                $start = microtime(true);
                try {
                    $bulk();
                    $this->fail($engine . ' answered although the cluster is silent.');
                } catch (\Throwable $throwable) {
                    $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $throwable);
                }

                $this->assertGreaterThan(
                    1.5,
                    microtime(true) - $start,
                    $engine . ' must not give up after SEARCH_REQUEST_TIMEOUT.',
                );
            }
        } finally {
            ini_set('default_socket_timeout', (string) $socketTimeout);
            fclose($server);
        }
    }

    public function testWaitForHealthyDefaultClientVerifiesPeers(): void
    {
        $captured = null;
        $factory = static function () use (&$captured): HttpClientInterface {
            $captured = 'called';

            return new MockHttpClient([new MockResponse('{}', ['http_code' => 200])]);
        };

        SearchClientFactory::waitForHealthy('http://localhost:9200', 1, null, $factory, ['verify_peer' => false]);

        $this->assertSame('called', $captured);
    }

    public function testElasticsearchClientHonoursVerifyPeerFromConfigurationFile(): void
    {
        $configDir = $this->createSearchConfigDirectory(
            'elasticsearch',
            "'verify_peer' => false, 'cafile' => '/etc/ssl/es.pem'",
        );
        $esConfig = new ElasticsearchConfiguration($configDir . '/elasticsearch.php');

        $this->assertFalse($esConfig->isPeerVerificationEnabled());
        $this->assertSame('/etc/ssl/es.pem', $esConfig->getCaFile());
        $this->assertSame(
            ['verify_peer' => false, 'verify_host' => false, 'cafile' => '/etc/ssl/es.pem'],
            $esConfig->getTlsClientOptions(),
        );

        $client = SearchClientFactory::buildElasticsearchClient('https://localhost:9200', $esConfig);
        $this->assertInstanceOf(\Elastic\Elasticsearch\Client::class, $client);
    }

    public function testSearchConfigurationVerifiesPeersByDefault(): void
    {
        $esConfigDir = $this->createSearchConfigDirectory('elasticsearch');
        $osConfigDir = $this->createSearchConfigDirectory('opensearch');

        $esConfig = new ElasticsearchConfiguration($esConfigDir . '/elasticsearch.php');
        $osConfig = new OpenSearchConfiguration($osConfigDir . '/opensearch.php');

        $this->assertTrue($esConfig->isPeerVerificationEnabled());
        $this->assertTrue($osConfig->isPeerVerificationEnabled());
        $this->assertNull($osConfig->getCaFile());
        $this->assertNull($osConfig->getCaPath());
        $this->assertSame(['verify_peer' => true, 'verify_host' => true], $osConfig->getTlsClientOptions());
    }

    public function testOpenSearchConfigurationReadsCaPath(): void
    {
        $configDir = $this->createSearchConfigDirectory('opensearch', "'capath' => '/etc/ssl/certs'");
        $osConfig = new OpenSearchConfiguration($configDir . '/opensearch.php');

        $this->assertTrue($osConfig->isPeerVerificationEnabled());
        $this->assertSame('/etc/ssl/certs', $osConfig->getCaPath());
        $this->assertSame(
            ['verify_peer' => true, 'verify_host' => true, 'capath' => '/etc/ssl/certs'],
            $osConfig->getTlsClientOptions(),
        );
    }

    private function createConfiguration(): Configuration
    {
        $dbHandle = $this->connectToTestDatabaseCopy(new Sqlite3());

        return new Configuration($dbHandle);
    }

    private function createSearchConfigDirectory(string $type, string $extraOptions = ''): string
    {
        $configDir = sys_get_temp_dir() . '/pmf-search-config-' . $type . '-' . uniqid('', true);
        mkdir($configDir, 0777, true);
        $this->configDirectories[] = $configDir;
        $extraOptions = $extraOptions === '' ? '' : ', ' . $extraOptions;

        if ($type === 'elasticsearch') {
            file_put_contents($configDir . '/constants_elasticsearch.php', "<?php\n");
            file_put_contents(
                $configDir . '/elasticsearch.php',
                "<?php\n\$PMF_ES = ['hosts' => ['http://localhost:9200'], 'index' => 'pmf'{$extraOptions}];\n",
            );
        }

        if ($type === 'opensearch') {
            file_put_contents($configDir . '/constants_opensearch.php', "<?php\n");
            file_put_contents(
                $configDir . '/opensearch.php',
                "<?php\n\$PMF_OS = ['hosts' => ['http://localhost:9201'], 'index' => 'pmf'{$extraOptions}];\n",
            );
        }

        return $configDir;
    }
}
