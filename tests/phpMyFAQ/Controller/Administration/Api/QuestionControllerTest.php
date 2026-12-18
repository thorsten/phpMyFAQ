<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Question;
use phpMyFAQ\Question\QuestionHistoryRepository;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use phpMyFAQ\Security\AccessControlTestTrait;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(QuestionController::class)]
#[UsesNamespace('phpMyFAQ')]
final class QuestionControllerTest extends TestCase
{
    use AccessControlTestTrait;

    private Configuration $configuration;
    private Sqlite3 $dbHandle;
    private string $databasePath;
    private ?Configuration $previousConfiguration = null;

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        Token::resetInstanceForTests();

        Strings::init();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $configurationReflection = new \ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $this->previousConfiguration = $configurationProperty->getValue();
        $configurationProperty->setValue(null, null);

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-question-controller-');
        self::assertNotFalse($databasePath);
        self::assertTrue(copy(PMF_TEST_DIR . '/test.db', $databasePath));
        $this->databasePath = $databasePath;

        $this->dbHandle = new Sqlite3();
        $this->dbHandle->connect($this->databasePath, '', '');
        $this->configuration = new Configuration($this->dbHandle);

        $databaseReflection = new \ReflectionClass(Database::class);
        $databaseDriverProperty = $databaseReflection->getProperty('databaseDriver');
        $databaseDriverProperty->setValue(null, $this->dbHandle);
        $dbTypeProperty = $databaseReflection->getProperty('dbType');
        $dbTypeProperty->setValue(null, 'sqlite3');
        Database::setTablePrefix('');

        $language = new Language($this->configuration, new Session(new MockArraySessionStorage()));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);
    }

    protected function tearDown(): void
    {
        Token::resetInstanceForTests();
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('delete-questions'), 0, 10)]);
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('toggle-question-visibility'), 0, 10)]);
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('reopen-question'), 0, 10)]);

        $configurationReflection = new \ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $configurationProperty->setValue(null, $this->previousConfiguration);

        $this->dbHandle->close();
        $databaseReflection = new \ReflectionClass(Database::class);
        $databaseDriverProperty = $databaseReflection->getProperty('databaseDriver');
        $databaseDriverProperty->setValue(null, null);
        $dbTypeProperty = $databaseReflection->getProperty('dbType');
        $dbTypeProperty->setValue(null, '');
        @unlink($this->databasePath);

        parent::tearDown();
    }

    private function createController(
        ?Question $question = null,
        ?QuestionHistoryRepository $questionHistory = null,
    ): QuestionController {
        return new QuestionController(
            $question ?? $this->createStub(Question::class),
            $questionHistory ?? $this->createStub(QuestionHistoryRepository::class),
        );
    }

    private function seedOpenQuestion(int $id, string $visibility = 'N'): void
    {
        $query = sprintf(
            'INSERT INTO %sfaqquestions (id, username, email, category_id, question, created, lang, is_visible) '
            . "VALUES (%d, 'Unit Tester', 'unit@example.com', 1, 'How to test?', '2026-03-05 10:00:00', 'en', '%s')",
            Database::getTablePrefix(),
            $id,
            $this->dbHandle->escape($visibility),
        );
        $this->dbHandle->query($query);
    }

    private function seedAnsweredQuestion(int $id, int $answerId): void
    {
        $this->seedOpenQuestion($id, 'Y');
        $this->dbHandle->query(sprintf(
            'UPDATE %sfaqquestions SET answer_id = %d WHERE id = %d',
            Database::getTablePrefix(),
            $answerId,
            $id,
        ));
    }

    private function fetchAnswerId(int $id): int
    {
        $result = $this->dbHandle->query(sprintf(
            'SELECT answer_id FROM %sfaqquestions WHERE id = %d',
            Database::getTablePrefix(),
            $id,
        ));
        $row = $this->dbHandle->fetchObject($result);

        return $row instanceof \stdClass ? (int) $row->answer_id : -1;
    }

    private function questionExists(int $id): bool
    {
        $result = $this->dbHandle->query(sprintf(
            "SELECT id FROM %sfaqquestions WHERE id = %d AND lang = 'en'",
            Database::getTablePrefix(),
            $id,
        ));

        return $this->dbHandle->numRows($result) > 0;
    }

    private function createAuthenticatedContainer(): ContainerInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => $userId === 42
                && in_array(
                    $right,
                    [
                        PermissionType::QUESTION_ADD->value,
                        PermissionType::QUESTION_DELETE->value,
                    ],
                    true,
                ),
            );

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);
        $currentUser->method('getLogin')->willReturn('admin');

        $session = new Session(new MockArraySessionStorage());

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session) {
                return match ($id) {
                    'phpmyfaq.configuration' => $this->configuration,
                    'phpmyfaq.user.current_user' => $currentUser,
                    'session' => $session,
                    default => null,
                };
            });

        return $container;
    }

    /**
     * @throws \Exception
     */
    private function createValidCsrfToken(Session $session, string $page): string
    {
        Token::resetInstanceForTests();
        $token = Token::getInstance($session)->getTokenString($page);
        $_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)] = $token;

        return $token;
    }

    /**
     * @throws \Exception
     */
    public function testDeleteRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => 'test-token',
                'questions[]' => [1],
            ],
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'delete', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testToggleRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'test-token',
            'questionId' => 1,
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'toggle', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => 'invalid-token',
                'questions[]' => [1],
            ],
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testToggleReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'invalid-token',
            'questionId' => 1,
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->toggle($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsUnauthorizedWhenNoQuestionIdsAreProvided(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-questions');

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $token,
                'questions[]' => null,
            ],
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testToggleReturnsSuccessWhenAuthenticatedAndQuestionBecomesVisible(): void
    {
        $question = $this->createMock(Question::class);
        $question->expects($this->once())->method('getVisibility')->with(1)->willReturn('N');
        $question->expects($this->once())->method('setVisibility')->with(1, 'Y');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'toggle-question-visibility');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'questionId' => 1,
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController($question);
        $controller->setContainer($container);

        $response = $controller->toggle($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_gen_yes'), $payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsSuccessForValidCsrfAndSingleQuestionId(): void
    {
        $this->seedOpenQuestion(991, 'N');
        self::assertTrue($this->questionExists(991));

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-questions');

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $token,
                'questions[]' => 991,
            ],
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_open_question_deleted'), $payload['success']);
        self::assertFalse($this->questionExists(991));
    }

    /**
     * @throws \Exception
     */
    public function testToggleReturnsSuccessWhenAuthenticatedAndQuestionBecomesHidden(): void
    {
        $question = $this->createMock(Question::class);
        $question->expects($this->once())->method('getVisibility')->with(4)->willReturn('Y');
        $question->expects($this->once())->method('setVisibility')->with(4, 'N');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'toggle-question-visibility');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'questionId' => 4,
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController($question);
        $controller->setContainer($container);

        $response = $controller->toggle($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_gen_no'), $payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testReopenReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'invalid-token',
            'questionId' => 1,
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->reopen($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testReopenReturnsBadRequestWhenQuestionIdIsZero(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'reopen-question');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'questionId' => 0,
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->reopen($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgQuestionReopenError'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testReopenReturnsNotFoundForNonexistentQuestionAndWritesNoHistory(): void
    {
        $questionHistory = new QuestionHistoryRepository($this->configuration);

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'reopen-question');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'questionId' => 999999,
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController(new Question($this->configuration), $questionHistory);
        $controller->setContainer($container);

        $response = $controller->reopen($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame(Translation::get('msgQuestionReopenError'), $payload['error']);

        $events = $questionHistory->getByQuestion(999999, 'en');
        self::assertCount(0, $events);
    }

    /**
     * @throws \Exception
     */
    public function testReopenReturnsSuccessForValidCsrfAndClearsAnswerIdWithHistoryEntry(): void
    {
        $this->seedAnsweredQuestion(771, 55);

        $questionHistory = new QuestionHistoryRepository($this->configuration);

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'reopen-question');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'questionId' => 771,
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController(new Question($this->configuration), $questionHistory);
        $controller->setContainer($container);

        $response = $controller->reopen($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('msgQuestionReopened'), $payload['success']);
        self::assertSame(0, $this->fetchAnswerId(771));

        $events = $questionHistory->getByQuestion(771, 'en');
        self::assertCount(1, $events);
        self::assertSame('reopened', $events[0]['event_type']);
        self::assertSame(42, $events[0]['user_id']);
        self::assertSame('admin', $events[0]['username']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsUnauthorizedWithoutADataObject(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'data' => 'not-an-object',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteSkipsQuestionIdsThatAreNotIntegers(): void
    {
        $this->seedOpenQuestion(4711);

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-questions');

        $controller = $this->createController();
        $controller->setContainer($container);

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $token,
                'questions[]' => ['not-a-number', 4711],
            ],
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_open_question_deleted'), $payload['success']);
        self::assertFalse($this->questionExists(4711));
    }

    /**
     * @throws \Exception
     */
    public function testToggleReturnsBadRequestWithoutAQuestionId(): void
    {
        $question = $this->createMock(Question::class);
        $question->expects($this->never())->method('setVisibility');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'toggle-question-visibility');

        $controller = $this->createController($question);
        $controller->setContainer($container);

        $response = $controller->toggle(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('toggle not successful', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testReopenReturnsBadRequestWhenReopeningFails(): void
    {
        $question = $this->createMock(Question::class);
        $question->expects($this->once())->method('get')->with(7)->willReturn(['id' => 7, 'lang' => 'en']);
        $question->expects($this->once())->method('reopen')->with(7)->willReturn(false);

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'reopen-question');

        $controller = $this->createController($question);
        $controller->setContainer($container);

        $response = $controller->reopen(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'questionId' => 7,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgQuestionReopenError'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testReopenSucceedsAndLogsWhenTheHistoryEntryIsInvalid(): void
    {
        $question = $this->createMock(Question::class);
        $question->expects($this->once())->method('get')->with(7)->willReturn(['id' => 7, 'lang' => 'en']);
        $question->expects($this->once())->method('reopen')->with(7)->willReturn(true);

        $questionHistory = $this->createMock(QuestionHistoryRepository::class);
        $questionHistory->expects($this->never())->method('add');

        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);

        // A user without a login name makes the history entity reject its construction.
        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);
        $currentUser->method('getLogin')->willReturn('');

        $session = new Session(new MockArraySessionStorage());
        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(fn(string $id): mixed => match ($id) {
                'phpmyfaq.configuration' => $this->configuration,
                'phpmyfaq.user.current_user' => $currentUser,
                'session' => $session,
                default => null,
            });
        $token = $this->createValidCsrfToken($session, 'reopen-question');

        $controller = $this->createController($question, $questionHistory);
        $controller->setContainer($container);

        $response = $controller->reopen(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'questionId' => 7,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('msgQuestionReopened'), $payload['success']);
    }
}
