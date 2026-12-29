<?php

namespace phpMyFAQ\Service\McpServer;

use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Faq;
use phpMyFAQ\Language;
use phpMyFAQ\Search;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AllowMockObjectsWithoutExpectations]
class PhpMyFaqMcpServerTest extends TestCase
{
    private PhpMyFaqMcpServer $server;
    private McpServerRuntimeInterface $runtimeMock;

    protected function setUp(): void
    {
        $configMock = $this->createMock(Configuration::class);
        $this->runtimeMock = $this->createMock(McpServerRuntimeInterface::class);
        $configMock->method('getLogger')->willReturn($this->createStub(Logger::class));
        $configMock->method('setLanguage');

        $configMock
            ->method('get')
            ->willReturnMap([
                ['main.languageDetection', true],
                ['main.language',          'en'],
            ]);

        $this->server = new PhpMyFaqMcpServer(
            $configMock,
            $this->createStub(Language::class),
            $this->createStub(Search::class),
            $this->createStub(Faq::class),
            $this->runtimeMock,
        );
    }

    public function testServerImplementsRuntimeInterface(): void
    {
        $this->assertInstanceOf(McpServerRuntimeInterface::class, $this->server);
    }

    public function testGetServerInfoReturnsExpectedArray(): void
    {
        $this->runtimeMock
            ->expects($this->once())
            ->method('getServerInfo')
            ->willReturn([
                'name' => 'phpMyFAQ MCP Server',
                'version' => '0.1.0-dev',
                'description' => 'Model Context Protocol server for phpMyFAQ installations',
                'capabilities' => ['tools' => true],
                'tools' => [['name' => 'faq_search', 'description' => 'Search through phpMyFAQ installations']],
            ]);

        $info = $this->server->getServerInfo();
        $this->assertIsArray($info);
        $this->assertSame('phpMyFAQ MCP Server', $info['name']);
        $this->assertSame('0.1.0-dev', $info['version']);
        $this->assertArrayHasKey('capabilities', $info);
        $this->assertTrue($info['capabilities']['tools']);
        $this->assertArrayHasKey('tools', $info);
        $this->assertSame('faq_search', $info['tools'][0]['name']);
    }

    public function testRunConsoleDelegatesToRuntime(): void
    {
        $input = $this->createMock(InputInterface::class);
        $output = $this->createMock(OutputInterface::class);

        $this->runtimeMock->expects($this->once())->method('runConsole')->with($input, $output);

        $this->server->runConsole($input, $output);
    }

    public function testConstructorWithLanguageDetectionDisabled(): void
    {
        $configMock = $this->createMock(Configuration::class);
        $languageMock = $this->createMock(Language::class);

        $configMock->method('getLogger')->willReturn($this->createStub(Logger::class));
        $configMock->method('setLanguage');
        $configMock
            ->expects($this->atLeast(2))
            ->method('get')
            ->willReturnMap([
                ['main.languageDetection', false],
                ['main.language',          'de'],
            ]);

        $languageMock->expects($this->once())->method('setLanguageFromConfiguration')->with('de');
        $languageMock->expects($this->never())->method('setLanguageWithDetection');

        $server = new PhpMyFaqMcpServer(
            $configMock,
            $languageMock,
            $this->createStub(Search::class),
            $this->createStub(Faq::class),
            $this->createStub(McpServerRuntimeInterface::class),
        );

        $this->assertInstanceOf(McpServerRuntimeInterface::class, $server);
    }

    public function testConstructorWithLanguageDetectionEnabled(): void
    {
        $configMock = $this->createMock(Configuration::class);
        $languageMock = $this->createMock(Language::class);

        $configMock->method('getLogger')->willReturn($this->createStub(Logger::class));
        $configMock->method('setLanguage');
        $configMock
            ->expects($this->atLeast(2))
            ->method('get')
            ->willReturnMap([
                ['main.languageDetection', true],
                ['main.language',          'en'],
            ]);

        $languageMock->expects($this->once())->method('setLanguageWithDetection')->with('en');
        $languageMock->expects($this->never())->method('setLanguageFromConfiguration');

        $server = new PhpMyFaqMcpServer(
            $configMock,
            $languageMock,
            $this->createStub(Search::class),
            $this->createStub(Faq::class),
            $this->createStub(McpServerRuntimeInterface::class),
        );

        $this->assertInstanceOf(McpServerRuntimeInterface::class, $server);
    }

    public function testConstructorBuildsDefaultRuntimeWithServerInfo(): void
    {
        $configMock = $this->createMock(Configuration::class);
        $configMock->method('getLogger')->willReturn($this->createStub(Logger::class));
        $configMock
            ->expects($this->atLeast(2))
            ->method('get')
            ->willReturnMap([
                ['main.languageDetection', false],
                ['main.language',          'en'],
            ]);

        $server = new PhpMyFaqMcpServer(
            $configMock,
            $this->createStub(Language::class),
            $this->createStub(Search::class),
            $this->createStub(Faq::class),
        );

        $runtime = new \ReflectionProperty(PhpMyFaqMcpServer::class, 'runtime')->getValue($server);
        $this->assertInstanceOf(McpSdkRuntime::class, $runtime);

        $serverInfo = new \ReflectionMethod(PhpMyFaqMcpServer::class, 'createServerInfo')->invoke($server);
        $this->assertSame('phpMyFAQ MCP Server', $serverInfo['name']);
        $this->assertNotEmpty($serverInfo['version']);
        $this->assertTrue($serverInfo['capabilities']['tools']);
        $this->assertSame('faq_search', $serverInfo['tools'][0]['name']);
    }
}
