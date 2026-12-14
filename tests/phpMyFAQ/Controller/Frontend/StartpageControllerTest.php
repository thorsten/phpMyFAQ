<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use phpMyFAQ\Configuration;
use phpMyFAQ\CustomPage\NewsList;
use phpMyFAQ\Faq;
use phpMyFAQ\Language\Plurals;
use phpMyFAQ\Tags;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(StartpageController::class)]
#[UsesNamespace('phpMyFAQ')]
final class StartpageControllerTest extends TestCase
{
    use FrontendTestScaffold;
    use TestDatabaseTrait;

    protected function setUp(): void
    {
        $this->prepareConfiguration();
    }

    public function testTheStartPageListsTheConfiguredNumberOfNewsPages(): void
    {
        $this->setConfigurationValue('records.numberOfShownNewsEntries', '2');

        $content = $this->startPage([
            $this->newsPage(3, 'Third entry'),
            $this->newsPage(2, 'Second entry'),
            $this->newsPage(1, 'First entry'),
        ]);

        self::assertSame(2, substr_count($content, 'pmf-news-item'));
        self::assertStringContainsString('Third entry', $content);
        self::assertStringNotContainsString('First entry', $content);
        self::assertStringContainsString('news.html', $content);
        self::assertStringContainsString('All news', $content);
    }

    public function testTheStartPageShowsNoNewsBlockWithoutNews(): void
    {
        $this->setConfigurationValue('records.numberOfShownNewsEntries', '5');

        $content = $this->startPage([]);

        self::assertStringNotContainsString('pmf-news-list', $content);
        self::assertStringNotContainsString('All news', $content);
    }

    private function setConfigurationValue(string $key, string $value): void
    {
        $configProperty = new \ReflectionProperty(Configuration::class, 'config');
        $config = $configProperty->getValue($this->configuration);
        self::assertIsArray($config);
        $config[$key] = $value;
        $configProperty->setValue($this->configuration, $config);
    }

    /**
     * @param list<\phpMyFAQ\Entity\CustomPageEntity> $news
     */
    private function startPage(array $news): string
    {
        $controller = new StartpageController(
            new Plurals(),
            new Faq($this->configuration),
            new Tags($this->configuration),
            new NewsList($this->configuration, $this->customPageServing($news)),
        );
        $this->wire($controller);

        $response = $controller->index(Request::create('/'));

        self::assertSame(200, $response->getStatusCode());

        return (string) $response->getContent();
    }
}
