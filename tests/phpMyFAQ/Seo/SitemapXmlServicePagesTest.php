<?php

declare(strict_types=1);

namespace phpMyFAQ\Seo;

use DateTime;
use phpMyFAQ\Configuration;
use phpMyFAQ\CustomPage;
use phpMyFAQ\CustomPage\CustomPageRepository;
use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\Enums\PageType;
use phpMyFAQ\Faq\Statistics as FaqStatistics;
use phpMyFAQ\Language;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * The sitemap lists the pages of a real database, so the visibility rule decides what it contains.
 */
class SitemapXmlServicePagesTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;
    private CustomPageRepository $repository;
    private SitemapXmlService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Language::$language = 'en';
        $this->configuration = $this->createTestConfiguration();
        $this->configuration->setLanguage(new Language(
            $this->configuration,
            $this->createStub(SessionInterface::class),
        ));
        $this->configuration->getDb()->query('DELETE FROM faqcustompages');
        $this->repository = new CustomPageRepository($this->configuration);

        $faqStatistics = $this->createStub(FaqStatistics::class);
        $faqStatistics->method('getTopTenData')->willReturn([]);

        $this->service = new SitemapXmlService(
            $this->configuration,
            $faqStatistics,
            new CustomPage($this->configuration, $this->repository),
        );
    }

    private function insertPage(string $slug, PageType $type, bool $active, ?DateTime $expires): void
    {
        $this->repository->insert(
            new CustomPageEntity()
                ->setLanguage('en')
                ->setPageTitle('Title ' . $slug)
                ->setSlug($slug)
                ->setContent('<p>' . $slug . '</p>')
                ->setAuthorName('Author')
                ->setAuthorEmail('author@example.com')
                ->setActive($active)
                ->setPageType($type)
                ->setExpires($expires)
                ->setCreated(new DateTime('2026-01-01 10:00:00')),
        );
    }

    /**
     * @return list<string>
     */
    private function locations(): array
    {
        return array_map(static fn(array $url): string => $url['loc'], $this->service->collectUrls());
    }

    public function testAnExpiredPageIsNotInTheSitemap(): void
    {
        $this->insertPage('expired-news', PageType::News, true, new DateTime('-1 day'));
        $this->insertPage('inactive-page', PageType::Page, false, null);
        $this->insertPage('plain-page', PageType::Page, true, null);

        $locations = $this->locations();

        $this->assertCount(1, $locations);
        $this->assertStringEndsWith('page/plain-page.html', $locations[0]);
    }

    public function testAVisibleNewsPageIsInTheSitemap(): void
    {
        $this->insertPage('visible-news', PageType::News, true, new DateTime('+1 day'));

        $locations = $this->locations();

        $this->assertCount(1, $locations);
        $this->assertStringEndsWith('page/visible-news.html', $locations[0]);
    }
}
