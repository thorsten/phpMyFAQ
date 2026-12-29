<?php

namespace phpMyFAQ\Entity;

use PHPUnit\Framework\TestCase;

class QuestionEntityTest extends TestCase
{
    private QuestionEntity $question;

    protected function setUp(): void
    {
        $this->question = new QuestionEntity();
    }

    public function testQuestionEntityInstantiation(): void
    {
        $this->assertInstanceOf(QuestionEntity::class, $this->question);
    }

    public function testIdGetterAndSetter(): void
    {
        $id = 123;
        $result = $this->question->setId($id);

        $this->assertInstanceOf(QuestionEntity::class, $result); // Test fluent interface
        $this->assertSame($id, $this->question->getId());
    }

    public function testLanguageGetterAndSetter(): void
    {
        $language = 'en';
        $result = $this->question->setLanguage($language);

        $this->assertInstanceOf(QuestionEntity::class, $result); // Test fluent interface
        $this->assertSame($language, $this->question->getLanguage());
    }

    public function testUsernameGetterAndSetter(): void
    {
        $username = 'john.doe';
        $result = $this->question->setUsername($username);

        $this->assertInstanceOf(QuestionEntity::class, $result); // Test fluent interface
        $this->assertSame($username, $this->question->getUsername());
    }

    public function testEmailGetterAndSetter(): void
    {
        $email = 'john.doe@example.com';
        $result = $this->question->setEmail($email);

        $this->assertInstanceOf(QuestionEntity::class, $result); // Test fluent interface
        $this->assertSame($email, $this->question->getEmail());
    }

    public function testCategoryIdGetterAndSetter(): void
    {
        $categoryId = 7;
        $result = $this->question->setCategoryId($categoryId);

        $this->assertInstanceOf(QuestionEntity::class, $result); // Test fluent interface
        $this->assertSame($categoryId, $this->question->getCategoryId());
    }

    public function testQuestionGetterAndSetter(): void
    {
        $questionText = 'How do I reset my password?';
        $result = $this->question->setQuestion($questionText);

        $this->assertInstanceOf(QuestionEntity::class, $result); // Test fluent interface
        $this->assertSame($questionText, $this->question->getQuestion());
    }

    public function testCreatedGetterAndSetter(): void
    {
        $created = '2026-06-28 10:15:00';
        $result = $this->question->setCreated($created);

        $this->assertInstanceOf(QuestionEntity::class, $result); // Test fluent interface
        $this->assertSame($created, $this->question->getCreated());
    }

    public function testAnswerIdGetterAndSetter(): void
    {
        $answerId = 99;
        $result = $this->question->setAnswerId($answerId);

        $this->assertInstanceOf(QuestionEntity::class, $result); // Test fluent interface
        $this->assertSame($answerId, $this->question->getAnswerId());
    }

    public function testIsVisibleGetterAndSetter(): void
    {
        $result = $this->question->setIsVisible(true);

        $this->assertInstanceOf(QuestionEntity::class, $result); // Test fluent interface
        $this->assertTrue($this->question->isVisible());

        $this->question->setIsVisible(false);
        $this->assertFalse($this->question->isVisible());
    }

    /**
     * Test fluent interface with method chaining
     */
    public function testFluentInterface(): void
    {
        $result = $this->question
            ->setId(1)
            ->setLanguage('de')
            ->setUsername('jane')
            ->setEmail('jane@example.com')
            ->setCategoryId(3)
            ->setQuestion('What is phpMyFAQ?')
            ->setCreated('2026-01-01 00:00:00')
            ->setAnswerId(42)
            ->setIsVisible(true);

        $this->assertInstanceOf(QuestionEntity::class, $result);
        $this->assertSame(1, $this->question->getId());
        $this->assertSame('de', $this->question->getLanguage());
        $this->assertSame('jane', $this->question->getUsername());
        $this->assertSame('jane@example.com', $this->question->getEmail());
        $this->assertSame(3, $this->question->getCategoryId());
        $this->assertSame('What is phpMyFAQ?', $this->question->getQuestion());
        $this->assertSame('2026-01-01 00:00:00', $this->question->getCreated());
        $this->assertSame(42, $this->question->getAnswerId());
        $this->assertTrue($this->question->isVisible());
    }

    public function testZeroValues(): void
    {
        $this->question->setId(0)->setCategoryId(0)->setAnswerId(0);

        $this->assertSame(0, $this->question->getId());
        $this->assertSame(0, $this->question->getCategoryId());
        $this->assertSame(0, $this->question->getAnswerId());
    }

    public function testNegativeValues(): void
    {
        $this->question->setId(-1)->setCategoryId(-3)->setAnswerId(-99);

        $this->assertSame(-1, $this->question->getId());
        $this->assertSame(-3, $this->question->getCategoryId());
        $this->assertSame(-99, $this->question->getAnswerId());
    }

    public function testIntegerBoundaries(): void
    {
        $this->question->setId(PHP_INT_MAX);
        $this->assertSame(PHP_INT_MAX, $this->question->getId());

        $this->question->setId(PHP_INT_MIN);
        $this->assertSame(PHP_INT_MIN, $this->question->getId());
    }

    public function testEmptyStringValues(): void
    {
        $this->question
            ->setLanguage('')
            ->setUsername('')
            ->setEmail('')
            ->setQuestion('')
            ->setCreated('');

        $this->assertSame('', $this->question->getLanguage());
        $this->assertSame('', $this->question->getUsername());
        $this->assertSame('', $this->question->getEmail());
        $this->assertSame('', $this->question->getQuestion());
        $this->assertSame('', $this->question->getCreated());
    }

    /**
     * Test question with multiline and special characters
     */
    public function testQuestionWithSpecialCharacters(): void
    {
        $questionText = "How do I use äöü?\nAnd <html> & \"quotes\"?";
        $this->question->setQuestion($questionText);
        $this->assertSame($questionText, $this->question->getQuestion());
    }

    public function testVariousLanguageCodes(): void
    {
        $languages = ['en', 'de', 'fr', 'es', 'pt-br', 'zh'];

        foreach ($languages as $language) {
            $this->question->setLanguage($language);
            $this->assertSame($language, $this->question->getLanguage());
        }
    }

    public function testIsVisibleToggling(): void
    {
        $this->question->setIsVisible(false);
        $this->assertFalse($this->question->isVisible());

        $this->question->setIsVisible(true);
        $this->assertTrue($this->question->isVisible());
    }

    /**
     * Test object state independence between instances
     */
    public function testObjectStateIndependence(): void
    {
        $first = new QuestionEntity();
        $first->setId(1)->setUsername('first')->setCategoryId(10);

        $second = new QuestionEntity();
        $second->setId(2)->setUsername('second')->setCategoryId(20);

        $this->assertSame(1, $first->getId());
        $this->assertSame('first', $first->getUsername());
        $this->assertSame(10, $first->getCategoryId());

        $this->assertSame(2, $second->getId());
        $this->assertSame('second', $second->getUsername());
        $this->assertSame(20, $second->getCategoryId());
    }
}
