<?php

declare(strict_types=1);

namespace phpMyFAQ\Event\DispatchSites;

use phpMyFAQ\Administration\Faq as FaqAdministration;
use phpMyFAQ\Entity\FaqEntity;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Event\Faq\FaqPublished;
use phpMyFAQ\Event\Faq\FaqUpdated;
use phpMyFAQ\Event\Workflow\WorkflowTransitioned;
use phpMyFAQ\Faq;
use phpMyFAQ\Faq\FaqEvents;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

#[CoversClass(Faq::class)]
#[CoversClass(FaqAdministration::class)]
#[CoversClass(FaqEvents::class)]
#[UsesNamespace('phpMyFAQ')]
final class WorkflowEventsTest extends DispatchSiteTestCase
{
    private const int ACTOR = 42;

    private Faq $faq;

    private FaqEntity $draft;

    protected function setUp(): void
    {
        parent::setUp();

        $this->faq = new Faq($this->configuration);
        $this->draft = $this->faq->create(
            new FaqEntity()
                ->setRevisionId(0)
                ->setLanguage('en')
                ->setStatus(FaqStatus::Draft)
                ->setSticky(false)
                ->setKeywords('events')
                ->setQuestion('Does it dispatch?')
                ->setAnswer('It does.')
                ->setAuthor('Author')
                ->setEmail('author@example.org')
                ->setComment(true)
                ->setNotes(''),
        );

        // Only what happens after the FAQ exists is under test.
        $this->events = new \phpMyFAQ\Event\EventRecorder();
        $this->events->attachTo($this->configuration);
    }

    public function testUpdatingAFaqWithoutAStatusChangeDispatchesFaqUpdatedOnly(): void
    {
        $this->faq->update($this->draft->setQuestion('Changed?')->setRevisionId(1), self::ACTOR);

        $updated = $this->events->of(FaqUpdated::class);
        $this->assertCount(1, $updated);
        $this->assertSame($this->draft->getId(), $updated[0]->faqId);
        $this->assertSame('en', $updated[0]->language);
        $this->assertSame(1, $updated[0]->revisionId);
        $this->assertSame(FaqStatus::Draft, $updated[0]->status);
        $this->assertCount(1, $this->events->all());
    }

    public function testUpdatingAFaqIntoReviewDispatchesTheTransitionWithTheActor(): void
    {
        $this->faq->update($this->draft->setStatus(FaqStatus::Review), self::ACTOR);

        $transitions = $this->events->of(WorkflowTransitioned::class);
        $this->assertCount(1, $transitions);
        $this->assertSame(FaqStatus::Draft, $transitions[0]->from);
        $this->assertSame(FaqStatus::Review, $transitions[0]->to);
        $this->assertSame(self::ACTOR, $transitions[0]->actorUserId);
        $this->assertSame([], $this->events->of(FaqPublished::class));
    }

    public function testUpdatingAFaqIntoPublishedDispatchesFaqPublished(): void
    {
        $this->faq->update($this->draft->setStatus(FaqStatus::Published), self::ACTOR);

        $this->assertCount(1, $this->events->of(FaqUpdated::class));
        $this->assertCount(1, $this->events->of(WorkflowTransitioned::class));
        $this->assertCount(1, $this->events->of(FaqPublished::class));
    }

    public function testAFailedUpdateDispatchesNothing(): void
    {
        $this->breakColumn('faqdata', 'notes');

        $this->faq->update($this->draft->setStatus(FaqStatus::Published), self::ACTOR);

        $this->assertSame([], $this->events->all());
    }

    public function testSettingTheStatusDispatchesTheTransitionAndThePublication(): void
    {
        $faqId = (int) $this->draft->getId();

        $result = new FaqAdministration($this->configuration)->updateRecordStatus(
            $faqId,
            'en',
            FaqStatus::Published,
            FaqStatus::Draft,
            self::ACTOR,
        );

        $this->assertTrue($result);
        $this->assertSame(FaqStatus::Published, $this->faq->getStatus($faqId, 'en'));
        $transitions = $this->events->of(WorkflowTransitioned::class);
        $this->assertCount(1, $transitions);
        $this->assertSame($faqId, $transitions[0]->faqId);
        $this->assertSame(self::ACTOR, $transitions[0]->actorUserId);
        $this->assertCount(1, $this->events->of(FaqPublished::class));
        $this->assertSame([], $this->events->of(FaqUpdated::class));
    }

    public function testSettingTheStatusItAlreadyHasDispatchesNothing(): void
    {
        $result = new FaqAdministration($this->configuration)->updateRecordStatus(
            (int) $this->draft->getId(),
            'en',
            FaqStatus::Draft,
            FaqStatus::Draft,
            self::ACTOR,
        );

        $this->assertTrue($result);
        $this->assertSame([], $this->events->all());
    }

    public function testAFailedStatusWriteDispatchesNothing(): void
    {
        $this->dropTable('faqdata');

        $result = new FaqAdministration($this->configuration)->updateRecordStatus(
            (int) $this->draft->getId(),
            'en',
            FaqStatus::Published,
            FaqStatus::Draft,
            self::ACTOR,
        );

        $this->assertFalse($result);
        $this->assertSame([], $this->events->all());
    }
}
