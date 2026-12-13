<?php

declare(strict_types=1);

namespace phpMyFAQ\Event\DispatchSites;

use phpMyFAQ\Entity\FaqEntity;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Event\Faq\FaqCreated;
use phpMyFAQ\Event\Faq\FaqDeleted;
use phpMyFAQ\Event\Faq\FaqPublished;
use phpMyFAQ\Faq;
use phpMyFAQ\Faq\FaqEvents;
use phpMyFAQ\Faq\FaqRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

#[CoversClass(Faq::class)]
#[CoversClass(FaqRepository::class)]
#[CoversClass(FaqEvents::class)]
#[UsesNamespace('phpMyFAQ')]
final class FaqEventsTest extends DispatchSiteTestCase
{
    private Faq $faq;

    protected function setUp(): void
    {
        parent::setUp();

        $this->faq = new Faq($this->configuration);
    }

    private function entity(FaqStatus $status): FaqEntity
    {
        return new FaqEntity()
            ->setRevisionId(0)
            ->setLanguage('en')
            ->setStatus($status)
            ->setSticky(false)
            ->setKeywords('events')
            ->setQuestion('Does it dispatch?')
            ->setAnswer('It does.')
            ->setAuthor('Author')
            ->setEmail('author@example.org')
            ->setComment(true)
            ->setNotes('');
    }

    public function testCreatingAFaqDispatchesFaqCreated(): void
    {
        $created = $this->faq->create($this->entity(FaqStatus::Draft));

        $events = $this->events->of(FaqCreated::class);
        $this->assertCount(1, $events);
        $this->assertSame($created->getId(), $events[0]->faqId);
        $this->assertSame('en', $events[0]->language);
        $this->assertSame($created->getSolutionId(), $events[0]->solutionId);
        $this->assertSame(FaqStatus::Draft, $events[0]->status);
        $this->assertSame([], $this->events->of(FaqPublished::class));
    }

    public function testCreatingAPublishedFaqAlsoDispatchesFaqPublished(): void
    {
        $created = $this->faq->create($this->entity(FaqStatus::Published));

        $this->assertCount(1, $this->events->of(FaqCreated::class));
        $published = $this->events->of(FaqPublished::class);
        $this->assertCount(1, $published);
        $this->assertSame($created->getId(), $published[0]->faqId);
        $this->assertSame('en', $published[0]->language);
    }

    public function testAFailedInsertDispatchesNothing(): void
    {
        $this->breakColumn('faqdata', 'notes');

        $this->faq->create($this->entity(FaqStatus::Published));

        $this->assertSame([], $this->events->all());
    }

    public function testDeletingATranslationDispatchesFaqDeleted(): void
    {
        $created = $this->faq->create($this->entity(FaqStatus::Draft));

        $this->assertTrue($this->faq->delete((int) $created->getId(), 'en'));

        $events = $this->events->of(FaqDeleted::class);
        $this->assertCount(1, $events);
        $this->assertSame($created->getId(), $events[0]->faqId);
        $this->assertSame('en', $events[0]->language);
        $this->assertSame($created->getSolutionId(), $events[0]->solutionId);
    }

    public function testDeletingATranslationThatDoesNotExistDispatchesNothing(): void
    {
        $created = $this->faq->create($this->entity(FaqStatus::Draft));

        $this->assertFalse($this->faq->delete((int) $created->getId(), 'de'));

        $this->assertSame([], $this->events->of(FaqDeleted::class));
    }

    public function testADeleteThatFailsHalfwayDispatchesNothing(): void
    {
        $created = $this->faq->create($this->entity(FaqStatus::Draft));
        // The first DELETE of the repository runs against this table and fails; the others succeed.
        $this->dropTable('faqchanges');

        $this->faq->delete((int) $created->getId(), 'en');

        $this->assertSame([], $this->events->of(FaqDeleted::class));
    }
}
