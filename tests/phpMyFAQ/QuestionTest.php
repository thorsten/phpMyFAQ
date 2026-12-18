<?php

namespace phpMyFAQ;

use phpMyFAQ\Database\Sqlite3;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;

#[AllowMockObjectsWithoutExpectations]
class QuestionTest extends TestCase
{
    use TestDatabaseTrait;

    private Sqlite3 $dbHandle;
    private Question $question;

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dbHandle = $this->connectToTestDatabaseCopy(new Sqlite3());
        $configuration = new Configuration($this->dbHandle);
        $language = new Language($configuration, $this->createStub(Session::class));
        $language->setLanguageFromConfiguration('en');
        $configuration->setLanguage($language);

        $this->question = new Question($configuration);
    }

    protected function tearDown(): void
    {
        $this->dbHandle->query('DELETE FROM faqquestions');
    }

    public function testAdd(): void
    {
        $questionData = new Entity\QuestionEntity();
        $questionData
            ->setUsername('testuser')
            ->setEmail('test@example.org')
            ->setCategoryId(1)
            ->setQuestion('Test question')
            ->setLanguage('en')
            ->setIsVisible(true);

        $result = $this->question->add($questionData);

        $this->assertGreaterThan(0, $result);
    }

    public function testDelete(): void
    {
        $questionData = new Entity\QuestionEntity();
        $questionData
            ->setUsername('testuser')
            ->setEmail('test@example.org')
            ->setCategoryId(1)
            ->setQuestion('Test question')
            ->setLanguage('en')
            ->setIsVisible(true);

        $this->question->add($questionData);
        $this->assertTrue($this->question->delete(1));
    }

    public function testGet(): void
    {
        $questionData = new Entity\QuestionEntity();
        $questionData
            ->setUsername('testuser')
            ->setEmail('test@example.org')
            ->setCategoryId(1)
            ->setQuestion('Test question')
            ->setLanguage('en')
            ->setIsVisible(true);

        $this->question->add($questionData);

        $question = $this->question->get(1);

        $this->assertCount(8, $question);
    }

    private function addQuestion(bool $isVisible): void
    {
        $questionData = new Entity\QuestionEntity();
        $questionData
            ->setUsername('testuser')
            ->setEmail('test@example.org')
            ->setCategoryId(1)
            ->setQuestion('Test question')
            ->setLanguage('en')
            ->setIsVisible($isVisible);

        $this->question->add($questionData);
    }

    public function testGetVisibleReturnsPubliclyVisibleQuestion(): void
    {
        $this->addQuestion(true);

        $question = $this->question->getVisible(1);

        $this->assertSame('Test question', $question['question']);
    }

    public function testGetVisibleHidesQuestionWaitingForModeration(): void
    {
        $this->addQuestion(false);

        $this->assertSame([], $this->question->getVisible(1));
    }

    public function testGetVisibleReturnsEmptyArrayForUnknownQuestion(): void
    {
        $this->assertSame([], $this->question->getVisible(4711));
    }

    public function testGetAll(): void
    {
        $questionData = new Entity\QuestionEntity();
        $questionData
            ->setUsername('testuser')
            ->setEmail('test@example.org')
            ->setCategoryId(1)
            ->setQuestion('Test question')
            ->setLanguage('en')
            ->setIsVisible(true);

        $this->question->add($questionData);

        $questionData = new Entity\QuestionEntity();
        $questionData
            ->setUsername('testuser')
            ->setEmail('test@example.org')
            ->setCategoryId(1)
            ->setQuestion('Test question')
            ->setLanguage('en')
            ->setIsVisible(true);

        $this->question->add($questionData);

        $questions = $this->question->getAll();

        $this->assertIsArray($questions);
        $this->assertCount(2, $questions);
    }

    public function testGetVisibility(): void
    {
        $questionData = new Entity\QuestionEntity();
        $questionData
            ->setUsername('testuser')
            ->setEmail('test@example.org')
            ->setCategoryId(1)
            ->setQuestion('Test question')
            ->setLanguage('en')
            ->setIsVisible(false);

        $this->question->add($questionData);

        $this->assertEquals('N', $this->question->getVisibility(1));
    }

    public function testSetVisibility(): void
    {
        $questionData = new Entity\QuestionEntity();
        $questionData
            ->setUsername('testuser')
            ->setEmail('test@example.org')
            ->setCategoryId(1)
            ->setQuestion('Test question')
            ->setLanguage('en')
            ->setIsVisible(true);

        $this->question->add($questionData);

        $this->assertEquals('Y', $this->question->getVisibility(1));

        $this->question->setVisibility(1, 'N');

        $this->assertEquals('N', $this->question->getVisibility(1));
    }

    public function testUpdateQuestionAnswerAndReopen(): void
    {
        $questionData = new Entity\QuestionEntity();
        $questionData
            ->setUsername('testuser')
            ->setEmail('test@example.org')
            ->setCategoryId(1)
            ->setQuestion('Test question')
            ->setLanguage('en')
            ->setIsVisible(true);

        $this->question->add($questionData);

        $this->assertTrue($this->question->updateQuestionAnswer(1, 42, 7));
        $this->assertSame(42, $this->fetchAnswerId(1));
        $this->assertSame(7, (int) $this->question->get(1)['category_id']);

        $this->assertTrue($this->question->reopen(1));
        $this->assertSame(0, $this->fetchAnswerId(1));
    }

    private function fetchAnswerId(int $questionId): int
    {
        $result = $this->dbHandle->query(sprintf('SELECT answer_id FROM faqquestions WHERE id = %d', $questionId));
        $row = $this->dbHandle->fetchArray($result);

        return (int) ($row['answer_id'] ?? -1);
    }
}
