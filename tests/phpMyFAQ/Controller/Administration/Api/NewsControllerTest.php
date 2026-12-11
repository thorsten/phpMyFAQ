<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(NewsController::class)]
#[UsesNamespace('phpMyFAQ')]
final class NewsControllerTest extends TestCase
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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-news-controller-');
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

    /**
     * @throws \Exception
     */
    public function testCreateRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['csrfToken' => 'test-token'], JSON_THROW_ON_ERROR));
        $controller = new NewsController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'create', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['csrfToken' => 'test-token'], JSON_THROW_ON_ERROR));
        $controller = new NewsController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'delete', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['csrfToken' => 'test-token'], JSON_THROW_ON_ERROR));
        $controller = new NewsController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'update', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testActivateRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['csrfToken' => 'test-token'], JSON_THROW_ON_ERROR));
        $controller = new NewsController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'activate', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = new NewsController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->create(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'invalid-token',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = new NewsController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'invalid-token',
            'id' => 1,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = new NewsController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->update(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'invalid-token',
            'id' => 1,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testActivateReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = new NewsController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->activate(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'invalid-token',
            'id' => 1,
            'status' => true,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    private function createGuestContainer(): ContainerInterface
    {
        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(false);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(static fn(string $id): ?CurrentUser => $id === 'phpmyfaq.user.current_user'
                ? $currentUser
                : null);

        return $container;
    }

    private function createValidCsrfToken(Session $session, string $page): string
    {
        $token = \phpMyFAQ\Session\Token::getInstance($session)->getTokenString($page);
        $_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)] = $token;

        return $token;
    }

    /**
     * @throws \Exception
     */
    public function testCreateSanitizesNewsContentBeforeStoring(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-news');

        $controller = new NewsController();
        $controller->setContainer($container);

        $response = $controller->create(
            new Request(
                [],
                [],
                [],
                [],
                [],
                [],
                json_encode(
                    [
                        'csrfToken' => $token,
                        'newsHeader' => 'Sanitized News',
                        // The editor sends raw HTML; only the HtmlSanitizer may decide what survives.
                        // Entity-encoded markup must stay inert text instead of being decoded into tags.
                        'news' =>
                            '<p>Safe</p><script>alert(1)</script><img src=x onerror=alert(2)>'
                                . '<a href="javascript:alert(3)">x</a>'
                                . '<p><img src="https://localhost/content/user/images/1_a.png" width="300"></p>'
                                . '&lt;script&gt;alert(4)&lt;/script&gt;'
                                . '<p><iframe width="400" height="345" src="https://www.youtube.com/embed/abc" frameborder="0" allowfullscreen></iframe></p><iframe src="https://evil.example.com/x"></iframe>',
                        'authorName' => 'Tester',
                        'authorEmail' => 'tester@example.com',
                        'active' => '1',
                        'comment' => '1',
                        'link' => '',
                        'linkTitle' => '',
                        'langTo' => 'en',
                        'target' => '',
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            ),
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $result = $this->dbHandle->query(sprintf(
            'SELECT artikel FROM faqnews WHERE id = %d',
            $this->getLatestNewsId(),
        ));
        $stored = (string) $this->dbHandle->fetchObject($result)->artikel;

        self::assertStringContainsString('<p>Safe</p>', $stored);
        self::assertStringContainsString(
            '<img src="https://localhost/content/user/images/1_a.png" width="300" />',
            $stored,
        );
        self::assertStringContainsString('&lt;script&gt;alert(4)&lt;/script&gt;', $stored);
        self::assertStringContainsString('<iframe width="400" height="345" src="https://www.youtube.com/embed/abc" allowfullscreen></iframe>', $stored);
        self::assertStringNotContainsString('evil.example.com', $stored);
        self::assertStringNotContainsString('<script', $stored);
        self::assertStringNotContainsString('onerror', $stored);
        self::assertStringNotContainsString('javascript:', $stored);
    }

    private function getLatestNewsId(): int
    {
        $result = $this->dbHandle->query('SELECT MAX(id) AS latest_id FROM faqnews');
        $row = $this->dbHandle->fetchObject($result);

        return (int) $row->latest_id;
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsSuccessWithValidCsrf(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-news');

        $controller = new NewsController();
        $controller->setContainer($container);

        $response = $controller->create(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'newsHeader' => 'Unit Test News',
            'news' => 'Unit Test Content',
            'authorName' => 'Tester',
            'authorEmail' => 'tester@example.com',
            'active' => '1',
            'comment' => '1',
            'link' => 'https://example.com',
            'linkTitle' => 'Example',
            'langTo' => 'en',
            'target' => '_blank',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_news_updatesuc'), $payload['success']);
        self::assertGreaterThan(0, $this->getLatestNewsId());
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsSuccessWithValidCsrf(): void
    {
        $this->dbHandle->query(
            "INSERT INTO faqnews (id, lang, active, author_name, author_email, comment, datum, header, artikel, link, linktitel, target)
             VALUES (101, 'en', 'y', 'Tester', 'tester@example.com', 'y', '20260308120000', 'Old Header', 'Old Content', '', '', '')",
        );

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-news');

        $controller = new NewsController();
        $controller->setContainer($container);

        $response = $controller->update(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => 101,
            'newsHeader' => 'Updated Header',
            'news' => 'Updated Content',
            'authorName' => 'Tester',
            'authorEmail' => 'tester@example.com',
            'active' => '1',
            'comment' => '1',
            'link' => 'https://example.com/updated',
            'linkTitle' => 'Updated',
            'langTo' => 'en',
            'target' => '_self',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_news_updatesuc'), $payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testActivateReturnsSuccessWithValidCsrfForBothStates(): void
    {
        $this->dbHandle->query(
            "INSERT INTO faqnews (id, lang, active, author_name, author_email, comment, datum, header, artikel, link, linktitel, target)
             VALUES (102, 'en', 'n', 'Tester', 'tester@example.com', 'y', '20260308120000', 'Header', 'Content', '', '', '')",
        );

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'activate-news');

        $controller = new NewsController();
        $controller->setContainer($container);

        $activateResponse = $controller->activate(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => 102,
            'status' => true,
        ], JSON_THROW_ON_ERROR)));
        $activatePayload = json_decode((string) $activateResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $activateResponse->getStatusCode());
        self::assertSame(Translation::get('ad_news_updatesuc'), $activatePayload['success']);

        $deactivateResponse = $controller->activate(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => 102,
            'status' => false,
        ], JSON_THROW_ON_ERROR)));
        $deactivatePayload = json_decode((string) $deactivateResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $deactivateResponse->getStatusCode());
        self::assertSame(Translation::get('ad_news_updatesuc'), $deactivatePayload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsSuccessWithValidCsrf(): void
    {
        $this->dbHandle->query(
            "INSERT INTO faqnews (id, lang, active, author_name, author_email, comment, datum, header, artikel, link, linktitel, target)
             VALUES (103, 'en', 'y', 'Tester', 'tester@example.com', 'y', '20260308120000', 'Delete Header', 'Delete Content', '', '', '')",
        );

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-news');

        $controller = new NewsController();
        $controller->setContainer($container);

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => 103,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_news_delsuc'), $payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsBadGatewayWhenNewsCannotBeStored(): void
    {
        // Dropping the table would already break the id lookup; a trigger makes only the insert fail.
        self::assertNotFalse($this->dbHandle->query(
            "CREATE TRIGGER faqnews_reject_insert BEFORE INSERT ON faqnews BEGIN SELECT RAISE(ABORT, 'rejected'); END",
        ));

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-news');

        $controller = new NewsController();
        $controller->setContainer($container);

        $response = $controller->create(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'newsHeader' => 'Unit Test News',
            'news' => 'Unit Test Content',
            'authorName' => 'Tester',
            'authorEmail' => 'tester@example.com',
            'active' => '1',
            'langTo' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertSame(Translation::get('ad_news_insertfail'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsBadGatewayWhenNewsCannotBeDeleted(): void
    {
        self::assertNotFalse($this->dbHandle->query('DROP TABLE faqnews'));

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-news');

        $controller = new NewsController();
        $controller->setContainer($container);

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => 103,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertSame(Translation::get('ad_news_updatefail'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsBadRequestForNonNumericNewsId(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-news');

        $controller = new NewsController();
        $controller->setContainer($container);

        $response = $controller->update(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => 'not-a-number',
            'newsHeader' => 'Header',
            'news' => 'Body',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_news_updatefail'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsBadGatewayWhenNewsCannotBeStored(): void
    {
        self::assertNotFalse($this->dbHandle->query('DROP TABLE faqnews'));

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-news');

        $controller = new NewsController();
        $controller->setContainer($container);

        $response = $controller->update($this->updateRequest($token));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertSame(Translation::get('ad_news_updatefail'), $payload['error']);
    }

    /**
     * Regression: (bool) 'false' is true in PHP, so a client sending the status as a string
     * could never deactivate a news entry.
     *
     * @throws \Exception
     */
    public function testActivateTreatsStringFalseAsDeactivation(): void
    {
        $this->dbHandle->query(
            "INSERT INTO faqnews (id, lang, active, author_name, author_email, comment, datum, header, artikel, link, linktitel, target)
             VALUES (103, 'en', 'y', 'Tester', 'tester@example.com', 'y', '20260308120000', 'Header', 'Content', '', '', '')",
        );

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'activate-news');

        $controller = new NewsController();
        $controller->setContainer($container);

        $response = $controller->activate(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => 103,
            'status' => 'false',
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $row = $this->dbHandle->fetchObject($this->dbHandle->query('SELECT active FROM faqnews WHERE id = 103'));
        self::assertSame('n', $row->active);
    }

    /**
     * @throws \Exception
     */
    public function testActivateReturnsBadRequestForNonNumericNewsId(): void
    {
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'activate-news');

        $controller = new NewsController();
        $controller->setContainer($container);

        $response = $controller->activate(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => 'not-a-number',
            'status' => 'true',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_news_updatefail'), $payload['error']);
    }

    /**
     * Regression: a delegated admin holding NEWS_ADD and NEWS_DELETE but not NEWS_EDIT
     * must not be able to rewrite an existing news entry.
     *
     * @throws \Exception
     */
    public function testUpdateRequiresNewsEditEvenWhenUserHoldsAddAndDelete(): void
    {
        $controller = new NewsController();
        $container = $this->createAuthenticatedContainer([
            PermissionType::NEWS_ADD,
            PermissionType::NEWS_DELETE,
        ]);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "NEWS_EDIT" permission.');

        $this->callWithAccessControl($controller, 'update', $container, $this->updateRequest('irrelevant'));
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRequiresNewsEditWhenUserHoldsOnlyDelete(): void
    {
        $controller = new NewsController();
        $container = $this->createAuthenticatedContainer([PermissionType::NEWS_DELETE]);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "NEWS_EDIT" permission.');

        $this->callWithAccessControl($controller, 'update', $container, $this->updateRequest('irrelevant'));
    }

    /**
     * A user holding only NEWS_EDIT passes the permission guard and reaches the CSRF check.
     *
     * @throws \Exception
     */
    public function testUpdatePassesPermissionGateWithNewsEditOnly(): void
    {
        $controller = new NewsController();
        $controller->setContainer($this->createAuthenticatedContainer([PermissionType::NEWS_EDIT]));

        $response = $controller->update($this->updateRequest('not-the-session-token'));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteStillRequiresNewsDelete(): void
    {
        $controller = new NewsController();
        $container = $this->createAuthenticatedContainer([
            PermissionType::NEWS_ADD,
            PermissionType::NEWS_EDIT,
        ]);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "NEWS_DELETE" permission.');

        $this->callWithAccessControl($controller, 'delete', $container, new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'irrelevant',
            'id' => 1,
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * @throws \Exception
     */
    public function testActivateStillRequiresNewsEdit(): void
    {
        $controller = new NewsController();
        $container = $this->createAuthenticatedContainer([
            PermissionType::NEWS_ADD,
            PermissionType::NEWS_DELETE,
        ]);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "NEWS_EDIT" permission.');

        $this->callWithAccessControl($controller, 'activate', $container, new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'irrelevant',
            'id' => 1,
            'status' => 'y',
        ], JSON_THROW_ON_ERROR)));
    }

    private function updateRequest(string $csrfToken): Request
    {
        return new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $csrfToken,
            'id' => 1,
            'newsHeader' => 'Rewritten header',
            'news' => 'Rewritten body',
            'authorName' => 'attacker',
            'authorEmail' => 'attacker@example.test',
            'active' => 'y',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<PermissionType>|null $grantedPermissions null grants every news right
     */
    private function createAuthenticatedContainer(?array $grantedPermissions = null): ContainerInterface
    {
        $grantedRights = array_map(
            static fn(PermissionType $type): string => $type->value,
            $grantedPermissions ?? [PermissionType::NEWS_ADD, PermissionType::NEWS_DELETE, PermissionType::NEWS_EDIT],
        );

        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => $userId === 42 && in_array($right, $grantedRights, true),
            );

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

        $session = new Session(new MockArraySessionStorage());
        $adminLog = $this->createStub(AdminLog::class);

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
}
