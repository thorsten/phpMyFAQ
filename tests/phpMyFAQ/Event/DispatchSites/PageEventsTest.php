<?php

declare(strict_types=1);

namespace phpMyFAQ\Event\DispatchSites;

use DateTime;
use phpMyFAQ\CustomPage;
use phpMyFAQ\CustomPage\CustomPageEvents;
use phpMyFAQ\CustomPage\CustomPageRepository;
use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\Event\Page\PageCreated;
use phpMyFAQ\Event\Page\PageDeleted;
use phpMyFAQ\Event\Page\PageUpdated;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

#[CoversClass(CustomPage::class)]
#[CoversClass(CustomPageRepository::class)]
#[CoversClass(CustomPageEvents::class)]
#[UsesNamespace('phpMyFAQ')]
final class PageEventsTest extends DispatchSiteTestCase
{
    private CustomPage $customPage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customPage = new CustomPage($this->configuration);
    }

    private function page(string $language = 'en', string $slug = 'imprint'): CustomPageEntity
    {
        return new CustomPageEntity()
            ->setLanguage($language)
            ->setPageTitle('Imprint')
            ->setSlug($slug)
            ->setContent('<p>Who we are.</p>')
            ->setAuthorName('Editor')
            ->setAuthorEmail('editor@example.org')
            ->setActive(true)
            ->setCreated(new DateTime());
    }

    public function testCreatingAPageDispatchesPageCreated(): void
    {
        $pageId = $this->customPage->create($this->page());

        $this->assertGreaterThan(0, $pageId);
        $events = $this->events->of(PageCreated::class);
        $this->assertCount(1, $events);
        $this->assertSame($pageId, $events[0]->pageId);
        $this->assertSame('en', $events[0]->language);
        $this->assertSame('imprint', $events[0]->slug);
    }

    public function testAFailedInsertReturnsZeroAndDispatchesNothing(): void
    {
        $this->breakColumn('faqcustompages', 'slug');

        $this->assertSame(0, $this->customPage->create($this->page()));

        $this->assertSame([], $this->events->all());
    }

    public function testCreatingATranslationDispatchesPageCreatedForThatLanguage(): void
    {
        $pageId = $this->customPage->create($this->page());

        $this->assertTrue($this->customPage->createTranslation($this->page('de', 'impressum'), $pageId));

        $events = $this->events->of(PageCreated::class);
        $this->assertCount(2, $events);
        $this->assertSame($pageId, $events[1]->pageId);
        $this->assertSame('de', $events[1]->language);
        $this->assertSame('impressum', $events[1]->slug);
    }

    public function testAFailedTranslationDispatchesNothing(): void
    {
        $this->dropTable('faqcustompages');

        $this->assertFalse($this->customPage->createTranslation($this->page('de', 'impressum'), 4));

        $this->assertSame([], $this->events->all());
    }

    public function testUpdatingAPageDispatchesPageUpdated(): void
    {
        $page = $this->page();
        $pageId = $this->customPage->create($page);

        $this->assertTrue($this->customPage->update($page->setSlug('legal-notice')));

        $events = $this->events->of(PageUpdated::class);
        $this->assertCount(1, $events);
        $this->assertSame($pageId, $events[0]->pageId);
        $this->assertSame('en', $events[0]->language);
        $this->assertSame('legal-notice', $events[0]->slug);
    }

    public function testAFailedUpdateDispatchesNothing(): void
    {
        $this->dropTable('faqcustompages');

        $this->assertFalse($this->customPage->update($this->page()->setId(4)));

        $this->assertSame([], $this->events->all());
    }

    public function testDeletingAPageDispatchesPageDeleted(): void
    {
        $pageId = $this->customPage->create($this->page());

        $this->assertTrue($this->customPage->delete($pageId, 'en'));

        $events = $this->events->of(PageDeleted::class);
        $this->assertCount(1, $events);
        $this->assertSame($pageId, $events[0]->pageId);
        $this->assertSame('en', $events[0]->language);
    }

    public function testAFailedDeleteDispatchesNothing(): void
    {
        $this->dropTable('faqcustompages');

        $this->assertFalse($this->customPage->delete(4, 'en'));

        $this->assertSame([], $this->events->all());
    }
}
