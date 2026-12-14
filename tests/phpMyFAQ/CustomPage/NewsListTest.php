<?php

declare(strict_types=1);

namespace phpMyFAQ\CustomPage\Test;

use DateTime;
use phpMyFAQ\Configuration;
use phpMyFAQ\CustomPage;
use phpMyFAQ\CustomPage\CustomPageRepository;
use phpMyFAQ\CustomPage\ExternalLink;
use phpMyFAQ\CustomPage\NewsList;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Date;
use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\Enums\PageType;
use phpMyFAQ\Language;
use phpMyFAQ\Strings;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;

#[CoversClass(NewsList::class)]
#[UsesClass(CustomPage::class)]
#[UsesClass(CustomPageRepository::class)]
#[UsesClass(Date::class)]
#[UsesNamespace('phpMyFAQ')]
final class NewsListTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;
    private NewsList $newsList;

    protected function setUp(): void
    {
        parent::setUp();

        Strings::init();
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();
        Language::$language = 'en';

        $this->configuration = $this->createTestConfiguration();
        $this->configuration->set('records.numberOfShownNewsEntries', '2');
        $language = new Language($this->configuration, $this->createStub(Session::class));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);
        $this->configuration->getDb()->query('DELETE FROM faqcustompages');

        $customPage = new CustomPage($this->configuration);
        $this->insert($customPage, 'first', PageType::News, '2026-01-01 10:00:00');
        $this->insert($customPage, 'second', PageType::News, '2026-02-01 10:00:00');
        $this->insert($customPage, 'third', PageType::News, '2026-03-01 10:00:00');
        $this->insert($customPage, 'old', PageType::News, '2026-04-01 10:00:00', new DateTime('2020-01-01 00:00:00'));
        $this->insert($customPage, 'plain', PageType::Page, '2026-05-01 10:00:00');

        $this->newsList = new NewsList($this->configuration, $customPage);
    }

    protected function tearDown(): void
    {
        Language::$language = '';

        parent::tearDown();
    }

    private function insert(
        CustomPage $customPage,
        string $slug,
        PageType $type,
        string $published,
        ?DateTime $expires = null,
    ): void {
        $customPage->create(
            new CustomPageEntity()
                ->setLanguage('en')
                ->setPageTitle(ucfirst($slug))
                ->setSlug($slug)
                ->setContent('<p>Body of the ' . $slug . '</p>')
                ->setAuthorName('Author')
                ->setAuthorEmail('author@example.org')
                ->setActive(true)
                ->setCreated(new DateTime('2026-01-01 00:00:00'))
                ->setPageType($type)
                ->setPublished(new DateTime($published))
                ->setExpires($expires)
                ->setExternalLink(null),
        );
    }

    public function testLatestHoldsTheConfiguredNumberOfVisibleNewsNewestFirst(): void
    {
        $items = $this->newsList->latest();

        $this->assertCount(2, $items);
        $this->assertSame('Third', $items[0]->header);
        $this->assertStringEndsWith('page/third.html', $items[0]->url);
        $this->assertSame('Body of the third', $items[0]->content);
        $this->assertNotSame('', $items[0]->date);
        $this->assertSame('Second', $items[1]->header);
    }

    public function testLatestIsEmptyWhenTheConfiguredNumberIsZero(): void
    {
        $this->configuration->set('records.numberOfShownNewsEntries', '0');

        $this->assertSame([], $this->newsList->latest());
    }

    public function testTotalCountsOnlyVisibleNews(): void
    {
        $this->assertSame(3, $this->newsList->total());
    }

    public function testPageSkipsTheOffset(): void
    {
        $items = $this->newsList->page(10, 2);

        $this->assertCount(1, $items);
        $this->assertSame('First', $items[0]->header);
    }

    public function testTheHeaderIsTheTextOfTheStoredTitle(): void
    {
        $this->configuration->getDb()->query(
            "UPDATE faqcustompages SET page_title = 'It&apos;s &quot;new&quot; & more' WHERE slug = 'third'",
        );

        $this->assertSame('It\'s "new" & more', $this->newsList->latest()[0]->header);
    }

    public function testTheExcerptIsTheTextOfTheContent(): void
    {
        $this->configuration->getDb()->query(
            "UPDATE faqcustompages SET content = '<p>Tom &amp; Jerry&apos;s &lt;b&gt;</p>' WHERE slug = 'third'",
        );

        $this->assertSame("Tom & Jerry's <b>", $this->newsList->latest()[0]->content);
    }

    public function testMarkupIsStrippedFromTheContent(): void
    {
        $this->assertStringNotContainsString('<', $this->newsList->page(10, 0)[0]->content);
    }
}
