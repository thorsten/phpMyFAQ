<?php

declare(strict_types=1);

namespace phpMyFAQ\Event\DispatchSites;

use DateTime;
use phpMyFAQ\Entity\NewsMessage;
use phpMyFAQ\Event\News\NewsCreated;
use phpMyFAQ\Event\News\NewsDeleted;
use phpMyFAQ\Event\News\NewsUpdated;
use phpMyFAQ\News;
use phpMyFAQ\News\NewsEvents;
use phpMyFAQ\News\NewsRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

#[CoversClass(News::class)]
#[CoversClass(NewsRepository::class)]
#[CoversClass(NewsEvents::class)]
#[UsesNamespace('phpMyFAQ')]
final class NewsEventsTest extends DispatchSiteTestCase
{
    private News $news;

    protected function setUp(): void
    {
        parent::setUp();

        $this->news = new News($this->configuration);
    }

    private function message(): NewsMessage
    {
        return new NewsMessage()
            ->setCreated(new DateTime())
            ->setLanguage('en')
            ->setHeader('Release')
            ->setMessage('phpMyFAQ 4.3 is out.')
            ->setAuthor('Editor')
            ->setEmail('editor@example.org')
            ->setActive(true)
            ->setComment(true);
    }

    public function testCreatingANewsEntryDispatchesNewsCreatedWithTheGeneratedId(): void
    {
        $message = $this->message();

        $this->assertTrue($this->news->create($message));

        $events = $this->events->of(NewsCreated::class);
        $this->assertCount(1, $events);
        $this->assertGreaterThan(0, $events[0]->newsId);
        $this->assertSame($message->getId(), $events[0]->newsId);
        $this->assertSame('en', $events[0]->language);
    }

    public function testAFailedInsertDispatchesNothing(): void
    {
        $this->breakColumn('faqnews', 'header');

        $this->assertFalse($this->news->create($this->message()));

        $this->assertSame([], $this->events->all());
    }

    public function testUpdatingANewsEntryDispatchesNewsUpdated(): void
    {
        $message = $this->message();
        $this->news->create($message);

        $this->assertTrue($this->news->update($message->setHeader('Release notes')));

        $events = $this->events->of(NewsUpdated::class);
        $this->assertCount(1, $events);
        $this->assertSame($message->getId(), $events[0]->newsId);
        $this->assertSame('en', $events[0]->language);
    }

    public function testAFailedUpdateDispatchesNothing(): void
    {
        $this->dropTable('faqnews');

        $this->assertFalse($this->news->update($this->message()->setId(1)));

        $this->assertSame([], $this->events->all());
    }

    public function testDeletingANewsEntryDispatchesNewsDeleted(): void
    {
        $message = $this->message();
        $this->news->create($message);

        $this->assertTrue($this->news->delete($message->getId()));

        $events = $this->events->of(NewsDeleted::class);
        $this->assertCount(1, $events);
        $this->assertSame($message->getId(), $events[0]->newsId);
        $this->assertSame('en', $events[0]->language);
    }

    public function testAFailedDeleteDispatchesNothing(): void
    {
        $this->dropTable('faqnews');

        $this->assertFalse($this->news->delete(1));

        $this->assertSame([], $this->events->all());
    }
}
