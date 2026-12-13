<?php

declare(strict_types=1);

namespace phpMyFAQ\Event\DispatchSites;

use phpMyFAQ\Comment\CommentEvents;
use phpMyFAQ\Comment\CommentsRepository;
use phpMyFAQ\Comments;
use phpMyFAQ\Entity\Comment;
use phpMyFAQ\Entity\CommentType;
use phpMyFAQ\Event\Comment\CommentCreated;
use phpMyFAQ\Event\Comment\CommentDeleted;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

#[CoversClass(Comments::class)]
#[CoversClass(CommentsRepository::class)]
#[CoversClass(CommentEvents::class)]
#[UsesNamespace('phpMyFAQ')]
final class CommentEventsTest extends DispatchSiteTestCase
{
    private Comments $comments;

    protected function setUp(): void
    {
        parent::setUp();

        $this->comments = new Comments($this->configuration);
    }

    private function comment(): Comment
    {
        return new Comment()
            ->setRecordId(7)
            ->setType(CommentType::FAQ)
            ->setUsername('visitor')
            ->setEmail('visitor@example.org')
            ->setComment('Thanks, that helped.')
            ->setDate((string) time())
            ->setHelped(true);
    }

    public function testCreatingACommentDispatchesCommentCreatedWithTheGeneratedId(): void
    {
        $comment = $this->comment();

        $this->assertTrue($this->comments->create($comment));

        $events = $this->events->of(CommentCreated::class);
        $this->assertCount(1, $events);
        $this->assertGreaterThan(0, $events[0]->commentId);
        $this->assertSame($comment->getId(), $events[0]->commentId);
        $this->assertSame(7, $events[0]->recordId);
        $this->assertSame(CommentType::FAQ, $events[0]->type);
    }

    public function testAFailedInsertDispatchesNothing(): void
    {
        $this->breakColumn('faqcomments', 'comment');

        $this->assertFalse($this->comments->create($this->comment()));

        $this->assertSame([], $this->events->all());
    }

    public function testDeletingACommentDispatchesCommentDeleted(): void
    {
        $comment = $this->comment();
        $this->comments->create($comment);

        $this->assertTrue($this->comments->delete(CommentType::FAQ, $comment->getId()));

        $events = $this->events->of(CommentDeleted::class);
        $this->assertCount(1, $events);
        $this->assertSame($comment->getId(), $events[0]->commentId);
        $this->assertSame(CommentType::FAQ, $events[0]->type);
    }

    public function testAFailedDeleteDispatchesNothing(): void
    {
        $this->dropTable('faqcomments');

        $this->assertFalse($this->comments->delete(CommentType::FAQ, 1));

        $this->assertSame([], $this->events->all());
    }
}
