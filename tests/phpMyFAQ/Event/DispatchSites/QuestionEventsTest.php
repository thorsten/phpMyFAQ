<?php

declare(strict_types=1);

namespace phpMyFAQ\Event\DispatchSites;

use phpMyFAQ\Entity\QuestionEntity;
use phpMyFAQ\Event\Question\QuestionAnswered;
use phpMyFAQ\Event\Question\QuestionDeleted;
use phpMyFAQ\Event\Question\QuestionSubmitted;
use phpMyFAQ\Question;
use phpMyFAQ\Question\QuestionEvents;
use phpMyFAQ\Question\QuestionRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

#[CoversClass(Question::class)]
#[CoversClass(QuestionRepository::class)]
#[CoversClass(QuestionEvents::class)]
#[UsesNamespace('phpMyFAQ')]
final class QuestionEventsTest extends DispatchSiteTestCase
{
    private Question $question;

    protected function setUp(): void
    {
        parent::setUp();

        $this->question = new Question($this->configuration);
    }

    private function entity(): QuestionEntity
    {
        return new QuestionEntity()
            ->setUsername('visitor')
            ->setEmail('visitor@example.org')
            ->setCategoryId(3)
            ->setQuestion('How do I reset my password?')
            ->setLanguage('en')
            ->setIsVisible(true);
    }

    public function testSubmittingAQuestionDispatchesQuestionSubmitted(): void
    {
        $questionId = $this->question->add($this->entity());

        $this->assertGreaterThan(0, $questionId);
        $events = $this->events->of(QuestionSubmitted::class);
        $this->assertCount(1, $events);
        $this->assertSame($questionId, $events[0]->questionId);
        $this->assertSame('en', $events[0]->language);
        $this->assertSame(3, $events[0]->categoryId);
        $this->assertTrue($events[0]->visible);
    }

    public function testAFailedInsertDispatchesNothing(): void
    {
        $this->breakColumn('faqquestions', 'question');

        $this->assertSame(0, $this->question->add($this->entity()));

        $this->assertSame([], $this->events->all());
    }

    public function testAnsweringAQuestionDispatchesQuestionAnswered(): void
    {
        $questionId = $this->question->add($this->entity());

        $this->assertTrue($this->question->updateQuestionAnswer($questionId, 7, 4));

        $events = $this->events->of(QuestionAnswered::class);
        $this->assertCount(1, $events);
        $this->assertSame($questionId, $events[0]->questionId);
        $this->assertSame('en', $events[0]->language);
        $this->assertSame(7, $events[0]->faqId);
        $this->assertSame(4, $events[0]->categoryId);
    }

    public function testAFailedAnswerDispatchesNothing(): void
    {
        $this->dropTable('faqquestions');

        $this->assertFalse($this->question->updateQuestionAnswer(1, 7, 4));

        $this->assertSame([], $this->events->all());
    }

    public function testDeletingAQuestionDispatchesQuestionDeleted(): void
    {
        $questionId = $this->question->add($this->entity());

        $this->assertTrue($this->question->delete($questionId));

        $events = $this->events->of(QuestionDeleted::class);
        $this->assertCount(1, $events);
        $this->assertSame($questionId, $events[0]->questionId);
        $this->assertSame('en', $events[0]->language);
    }

    public function testAFailedDeleteDispatchesNothing(): void
    {
        $this->dropTable('faqquestions');

        $this->assertFalse($this->question->delete(1));

        $this->assertSame([], $this->events->all());
    }
}
