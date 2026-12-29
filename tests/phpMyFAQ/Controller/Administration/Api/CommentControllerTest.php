<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Comments;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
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
#[CoversClass(CommentController::class)]
#[UsesNamespace('phpMyFAQ')]
class CommentControllerTest extends TestCase
{
    use AccessControlTestTrait;

    private Configuration $configuration;
    private Sqlite3 $dbHandle;
    private string $databasePath;
    private Comments $comments;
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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-comment-controller-');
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

        $this->comments = $this->createStub(Comments::class);
    }

    protected function tearDown(): void
    {
        Token::resetInstanceForTests();
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('delete-comment'), 0, 10)]);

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

    private function createAuthenticatedContainer(?RightScope $scope = null): ContainerInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('getScopeForRight')->willReturn($scope ?? RightScope::unrestricted());
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => (
                    $userId === 42
                    && $right === PermissionType::COMMENT_DELETE->value
                ),
            );

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

        $session = new Session(new MockArraySessionStorage());
        $adminLog = $this->createStub(\phpMyFAQ\Administration\AdminLog::class);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session, $adminLog) {
                return match ($id) {
                    'phpmyfaq.configuration' => $this->configuration,
                    'phpmyfaq.user.current_user' => $currentUser,
                    'session' => $session,
                    'phpmyfaq.admin.admin-log' => $adminLog,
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
        $requestData = json_encode([
            'data' => [
                'pmf-csrf-token' => 'test-token',
                'comments[]' => [1],
            ],
            'type' => 'faq',
        ]);
        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new CommentController($this->comments);

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'delete', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteWithInvalidJsonThrowsException(): void
    {
        $request = new Request([], [], [], [], [], [], 'invalid json');
        $controller = new CommentController($this->comments);

        $this->expectException(\Exception::class);
        $controller->delete($request);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteWithMissingCsrfTokenThrowsException(): void
    {
        $requestData = json_encode([
            'data' => [
                'comments[]' => [1],
            ],
            'type' => 'faq',
        ]);
        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new CommentController($this->comments);
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => 'invalid-token',
                'comments[]' => [1],
            ],
            'type' => 'faq',
        ], JSON_THROW_ON_ERROR));
        $controller = new CommentController($this->comments);
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsBadRequestWhenNoCommentIdsAreProvided(): void
    {
        $sessionContainer = $this->createAuthenticatedContainer();
        $session = $sessionContainer->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-comment');

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $token,
                'comments[]' => null,
            ],
            'type' => 'faq',
        ], JSON_THROW_ON_ERROR));
        $controller = new CommentController($this->comments);
        $controller->setContainer($sessionContainer);

        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertFalse($payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsSuccessWhenCommentDeletionSucceeds(): void
    {
        $comments = $this->createMock(Comments::class);
        $comments->expects($this->once())->method('delete')->with('faq', 1)->willReturn(true);

        $sessionContainer = $this->createAuthenticatedContainer();
        $session = $sessionContainer->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-comment');

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $token,
                'comments[]' => [1],
            ],
            'type' => 'faq',
        ], JSON_THROW_ON_ERROR));
        $controller = new CommentController($comments);
        $controller->setContainer($sessionContainer);

        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteAcceptsSingleCommentIdValue(): void
    {
        $comments = $this->createMock(Comments::class);
        $comments->expects($this->once())->method('delete')->with('faq', 5)->willReturn(true);

        $sessionContainer = $this->createAuthenticatedContainer();
        $session = $sessionContainer->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-comment');

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $token,
                'comments[]' => 5,
            ],
            'type' => 'faq',
        ], JSON_THROW_ON_ERROR));
        $controller = new CommentController($comments);
        $controller->setContainer($sessionContainer);

        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);
    }

    /**
     * Regression: comment IDs arrive as strings from the serialized admin form
     * data and must be deleted without a TypeError.
     *
     * @throws \Exception
     */
    public function testDeleteAcceptsStringCommentIdsFromSerializedFormData(): void
    {
        $comments = $this->createMock(Comments::class);
        $deletedIds = [];
        $comments
            ->expects($this->exactly(2))
            ->method('delete')
            ->willReturnCallback(static function (string $type, int $commentId) use (&$deletedIds): bool {
                $deletedIds[] = $commentId;
                return true;
            });

        $sessionContainer = $this->createAuthenticatedContainer();
        $session = $sessionContainer->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-comment');

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $token,
                'comments[]' => ['3', '5'],
            ],
            'type' => 'faq',
        ], JSON_THROW_ON_ERROR));
        $controller = new CommentController($comments);
        $controller->setContainer($sessionContainer);

        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);
        self::assertSame([3, 5], $deletedIds);
    }

    /**
     * Comment IDs that are not positive integers are skipped instead of being passed on for deletion.
     *
     * @throws \Exception
     */
    public function testDeleteSkipsInvalidCommentIds(): void
    {
        $comments = $this->createMock(Comments::class);
        $comments->expects($this->never())->method('delete');

        $sessionContainer = $this->createAuthenticatedContainer();
        $session = $sessionContainer->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-comment');

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $token,
                'comments[]' => ['not-a-number', 0],
            ],
            'type' => 'faq',
        ], JSON_THROW_ON_ERROR));
        $controller = new CommentController($comments);
        $controller->setContainer($sessionContainer);

        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertFalse($payload['success']);
    }

    /**
     * A moderator whose right is restricted to category 1 must not delete a comment on an FAQ
     * of category 2 by sending its ID.
     *
     * @throws \Exception
     */
    public function testDeleteRejectsCommentsOutsideTheCategoryScopeOfTheUser(): void
    {
        $this->insertFaqWithComment(faqId: 91001, categoryId: 1, commentId: 9101);
        $this->insertFaqWithComment(faqId: 91002, categoryId: 2, commentId: 9102);

        $controller = new CommentController(new Comments($this->configuration));
        $controller->setContainer($sessionContainer = $this->createAuthenticatedContainer(RightScope::ofGrants(
            new RightGrant([1]),
        )));

        try {
            $controller->delete($this->deleteRequest($sessionContainer, [9101, 9102]));
            self::fail('The out-of-scope comment was not rejected.');
        } catch (ForbiddenException $exception) {
            self::assertStringContainsString('9102', $exception->getMessage());
        }

        // Nothing is deleted, not even the comment the user may moderate.
        self::assertSame([9101, 9102], $this->storedCommentIds());
    }

    /**
     * @throws \Exception
     */
    public function testDeleteRemovesCommentsWithinTheCategoryScopeOfTheUser(): void
    {
        $this->insertFaqWithComment(faqId: 91001, categoryId: 1, commentId: 9101);
        $this->insertFaqWithComment(faqId: 91002, categoryId: 2, commentId: 9102);

        $controller = new CommentController(new Comments($this->configuration));
        $controller->setContainer($sessionContainer = $this->createAuthenticatedContainer(RightScope::ofGrants(
            new RightGrant([1]),
        )));

        $response = $controller->delete($this->deleteRequest($sessionContainer, [9101]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([9102], $this->storedCommentIds());
    }

    /**
     * The record ACL hides FAQ 91002 from the moderator, who holds no right to edit it: its
     * comment must not be deletable even though the category is within the moderator's scope.
     *
     * @throws \Exception
     */
    public function testDeleteRejectsCommentsOfFaqsTheRecordAclHidesFromTheUser(): void
    {
        $this->insertFaqWithComment(faqId: 91001, categoryId: 1, commentId: 9101);
        $this->insertFaqWithComment(faqId: 91002, categoryId: 1, commentId: 9102);
        $this->dbHandle->query('INSERT INTO faqdata_user (record_id, user_id) VALUES (91002, 77)');

        $controller = new CommentController(new Comments($this->configuration));
        $controller->setContainer($sessionContainer = $this->createAuthenticatedContainer());

        try {
            $controller->delete($this->deleteRequest($sessionContainer, [9102]));
            self::fail('The comment of the hidden FAQ was not rejected.');
        } catch (ForbiddenException $exception) {
            self::assertStringContainsString('9102', $exception->getMessage());
        }

        self::assertSame([9101, 9102], $this->storedCommentIds());
    }

    /**
     * @param list<int> $commentIds
     * @throws \Exception
     */
    private function deleteRequest(ContainerInterface $container, array $commentIds): Request
    {
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);

        return new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $this->createValidCsrfToken($session, 'delete-comment'),
                'comments[]' => $commentIds,
            ],
            'type' => 'faq',
        ], JSON_THROW_ON_ERROR));
    }

    private function insertFaqWithComment(int $faqId, int $categoryId, int $commentId): void
    {
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqdata (id, lang, solution_id, status, sticky, thema, content, author, email, updated)'
            . " VALUES (%d, 'en', %d, 'draft', 0, 'Question %d', 'Answer', 'Tester', 'tester@example.org', '%s')",
            $faqId,
            1000 + $faqId,
            $faqId,
            date('YmdHis'),
        ));
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang)'
            . " VALUES (%d, 'en', %d, 'en')",
            $categoryId,
            $faqId,
        ));
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqcomments (id_comment, id, type, usr, email, comment, datum)'
            . " VALUES (%d, %d, 'faq', 'Commenter', 'commenter@example.org', 'Comment %d', '%d')",
            $commentId,
            $faqId,
            $commentId,
            time(),
        ));
    }

    /**
     * @return list<int>
     */
    private function storedCommentIds(): array
    {
        $result = $this->dbHandle->query(
            'SELECT id_comment FROM faqcomments WHERE id_comment IN (9101, 9102) ORDER BY id_comment',
        );

        return array_map(
            static fn(\stdClass $row): int => (int) $row->id_comment,
            $this->dbHandle->fetchAll($result) ?? [],
        );
    }
}
