<?php

declare(strict_types=1);

namespace phpMyFAQ\Event\Workflow;

use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Event\Faq\FaqPublished;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(StatusChange::class)]
#[UsesNamespace('phpMyFAQ')]
final class StatusChangeTest extends TestCase
{
    public function testAnUnchangedStatusIsNoTransition(): void
    {
        $this->assertSame([], StatusChange::events(7, 'en', FaqStatus::Review, FaqStatus::Review, 42));
    }

    public function testAChangeBetweenUnpublishedStatusesIsATransitionOnly(): void
    {
        $events = StatusChange::events(7, 'en', FaqStatus::Draft, FaqStatus::Review, 42);

        $this->assertCount(1, $events);
        $this->assertInstanceOf(WorkflowTransitioned::class, $events[0]);
        $this->assertSame(7, $events[0]->faqId);
        $this->assertSame('en', $events[0]->language);
        $this->assertSame(FaqStatus::Draft, $events[0]->from);
        $this->assertSame(FaqStatus::Review, $events[0]->to);
        $this->assertSame(42, $events[0]->actorUserId);
    }

    public function testEnteringPublishedIsATransitionFollowedByThePublication(): void
    {
        $events = StatusChange::events(7, 'de', FaqStatus::Review, FaqStatus::Published, 42);

        $this->assertCount(2, $events);
        $this->assertInstanceOf(WorkflowTransitioned::class, $events[0]);
        $this->assertInstanceOf(FaqPublished::class, $events[1]);
        $this->assertSame(7, $events[1]->faqId);
        $this->assertSame('de', $events[1]->language);
    }

    public function testLeavingPublishedIsATransitionOnly(): void
    {
        $events = StatusChange::events(7, 'en', FaqStatus::Published, FaqStatus::Draft, 42);

        $this->assertCount(1, $events);
        $this->assertInstanceOf(WorkflowTransitioned::class, $events[0]);
    }
}
