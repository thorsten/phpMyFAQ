<?php

namespace phpMyFAQ\Controller\Api;

use phpMyFAQ\Entity\QuestionEntity;
use phpMyFAQ\Question;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Response;

#[AllowMockObjectsWithoutExpectations]
class OpenQuestionControllerTest extends TestCase
{
    private function buildController(Question $question): OpenQuestionController
    {
        $controller = (new ReflectionClass(OpenQuestionController::class))->newInstanceWithoutConstructor();

        $container = $this->createMock(ContainerBuilder::class);
        $container
            ->method('get')
            ->willReturnCallback(static fn(string $id) => $id === 'phpmyfaq.question' ? $question : null);

        $parent = (new ReflectionClass(OpenQuestionController::class))->getParentClass();
        $parent->getProperty('container')->setValue($controller, $container);

        return $controller;
    }

    private function createQuestionEntity(): QuestionEntity
    {
        $questionEntity = new QuestionEntity();
        $questionEntity
            ->setId(8001)
            ->setLanguage('en')
            ->setUsername('Questioner One')
            ->setEmail('questioner-sentinel@lab.local')
            ->setCategoryId(1)
            ->setQuestion('An open question?')
            ->setCreated('2026-12-12 19:00')
            ->setAnswerId(0)
            ->setIsVisible(true);

        return $questionEntity;
    }

    /**
     * Security regression: the public endpoint must never disclose the e-mail
     * address of the person who submitted an open question.
     */
    public function testListDoesNotDiscloseQuestionerEmailAddresses(): void
    {
        $question = $this->createMock(Question::class);
        $question->method('getAll')->willReturn([$this->createQuestionEntity()]);

        $response = $this->buildController($question)->list();
        $payload = json_decode($response->getContent(), true);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertCount(1, $payload);
        $this->assertArrayNotHasKey('email', $payload[0]);
        $this->assertStringNotContainsString('questioner-sentinel@lab.local', $response->getContent());
    }

    public function testListReturnsVisibleOpenQuestionsOnly(): void
    {
        $question = $this->createMock(Question::class);
        $question
            ->expects($this->once())
            ->method('getAll')
            ->with(false)
            ->willReturn([$this->createQuestionEntity()]);

        $response = $this->buildController($question)->list();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(
            [
                [
                    'id' => 8001,
                    'language' => 'en',
                    'username' => 'Questioner One',
                    'categoryId' => 1,
                    'question' => 'An open question?',
                    'created' => '2026-12-12 19:00',
                    'answerId' => 0,
                    'isVisible' => true,
                ],
            ],
            json_decode($response->getContent(), true),
        );
    }

    public function testListReturnsNotFoundWhenNoOpenQuestionsExist(): void
    {
        $question = $this->createMock(Question::class);
        $question->method('getAll')->willReturn([]);

        $response = $this->buildController($question)->list();

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertSame([], json_decode($response->getContent(), true));
    }
}
