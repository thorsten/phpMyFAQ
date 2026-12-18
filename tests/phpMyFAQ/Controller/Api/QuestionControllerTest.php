<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\EventListener\AccessControlListener;
use phpMyFAQ\Notification;
use phpMyFAQ\Question\QuestionHistoryRepository;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Strings;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(QuestionController::class)]
#[UsesClass(AccessControlListener::class)]
#[UsesNamespace('phpMyFAQ')]
class QuestionControllerTest extends TestCase
{
    use AccessControlTestTrait;
    use TestDatabaseTrait;

    private Configuration $configuration;

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        Strings::init();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $this->configuration = $this->createTestConfiguration();
    }

    public function testCreateReturnsJsonResponse(): void
    {
        $requestData = json_encode([
            'category-id' => 1,
            'question' => 'Is this a test question?',
            'author' => 'Test Author',
            'email' => 'test@example.com',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new QuestionController(
            $this->createStub(Notification::class),
            $this->createStub(QuestionHistoryRepository::class),
        );

        $this->expectException(\Exception::class);
        $controller->create($request);
    }

    public function testCreateRequiresValidToken(): void
    {
        $requestData = json_encode([
            'category-id' => 1,
            'question' => 'Is this a test question?',
            'author' => 'Test Author',
            'email' => 'test@example.com',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new QuestionController(
            $this->createStub(Notification::class),
            $this->createStub(QuestionHistoryRepository::class),
        );

        $this->expectExceptionObject(new UnauthorizedHttpException(challenge: '"x-pmf-token" is not valid.'));
        $this->callWithAccessControl($controller, 'create', $this->createGuestContainer(), $request);
    }

    public function testCreateRequiresAllRequiredFields(): void
    {
        $requestData = json_encode([
            'category-id' => 1,
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new QuestionController(
            $this->createStub(Notification::class),
            $this->createStub(QuestionHistoryRepository::class),
        );

        $this->expectException(\Exception::class);
        $controller->create($request);
    }

    public function testCreateWithInvalidJsonThrowsException(): void
    {
        $requestData = 'invalid json';

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new QuestionController(
            $this->createStub(Notification::class),
            $this->createStub(QuestionHistoryRepository::class),
        );

        $this->expectException(\Exception::class);
        $controller->create($request);
    }

    public function testCreateWithMissingCategoryIdIsRejectedWithoutTheApiClientToken(): void
    {
        $requestData = json_encode([
            'question' => 'Is this a test question?',
            'author' => 'Test Author',
            'email' => 'test@example.com',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new QuestionController(
            $this->createStub(Notification::class),
            $this->createStub(QuestionHistoryRepository::class),
        );

        $this->expectExceptionObject(new UnauthorizedHttpException(challenge: '"x-pmf-token" is not valid.'));
        $this->callWithAccessControl($controller, 'create', $this->createGuestContainer(), $request);
    }

    public function testCreateWithMissingQuestion(): void
    {
        $requestData = json_encode([
            'category-id' => 1,
            'author' => 'Test Author',
            'email' => 'test@example.com',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new QuestionController(
            $this->createStub(Notification::class),
            $this->createStub(QuestionHistoryRepository::class),
        );

        $this->expectException(\Exception::class);
        $controller->create($request);
    }

    public function testCreateWithMissingAuthor(): void
    {
        $requestData = json_encode([
            'category-id' => 1,
            'question' => 'Is this a test question?',
            'email' => 'test@example.com',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new QuestionController(
            $this->createStub(Notification::class),
            $this->createStub(QuestionHistoryRepository::class),
        );

        $this->expectException(\Exception::class);
        $controller->create($request);
    }

    public function testCreateWithMissingEmail(): void
    {
        $requestData = json_encode([
            'category-id' => 1,
            'question' => 'Is this a test question?',
            'author' => 'Test Author',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new QuestionController(
            $this->createStub(Notification::class),
            $this->createStub(QuestionHistoryRepository::class),
        );

        $this->expectException(\Exception::class);
        $controller->create($request);
    }

    public function testCreateWithInvalidCategoryIdIsRejectedWithoutTheApiClientToken(): void
    {
        $requestData = json_encode([
            'category-id' => 'invalid',
            'question' => 'Is this a test question?',
            'author' => 'Test Author',
            'email' => 'test@example.com',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new QuestionController(
            $this->createStub(Notification::class),
            $this->createStub(QuestionHistoryRepository::class),
        );

        $this->expectExceptionObject(new UnauthorizedHttpException(challenge: '"x-pmf-token" is not valid.'));
        $this->callWithAccessControl($controller, 'create', $this->createGuestContainer(), $request);
    }
}
