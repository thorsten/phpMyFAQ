<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Instance\Search\Elasticsearch;
use phpMyFAQ\Instance\Search\OpenSearch;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(PageController::class)]
#[UsesNamespace('phpMyFAQ')]
final class PageControllerTest extends TestCase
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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-page-controller-');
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
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('save-page'), 0, 10)]);
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('delete-page'), 0, 10)]);
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('update-page'), 0, 10)]);
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('activate-page'), 0, 10)]);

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

    private function createController(): PageController
    {
        return new PageController($this->createStub(Elasticsearch::class), $this->createStub(OpenSearch::class));
    }

    private function createControllerWithSearchDependencies(
        Elasticsearch $elasticsearch,
        OpenSearch $openSearch,
    ): PageController {
        return new PageController($elasticsearch, $openSearch);
    }

    /**
     * @throws \Exception
     */
    public function testCreateRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['csrfToken' => 'test-token'], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'create', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['csrfToken' => 'test-token'], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'delete', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['csrfToken' => 'test-token'], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'update', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testActivateRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['csrfToken' => 'test-token'], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'activate', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testCheckSlugRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['csrfToken' => 'test-token'], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'checkSlug', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testListRequiresAuthentication(): void
    {
        $request = new Request();
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'list', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testCreateWithInvalidJsonStillRequiresAuthenticationFirst(): void
    {
        $request = new Request([], [], [], [], [], [], 'invalid json');
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'create', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsBadRequestForInvalidJsonWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->create(new Request([], [], [], [], [], [], 'invalid json'));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertStringContainsString('Invalid JSON', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsUnauthorizedForInvalidCsrfTokenWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'id' => 1,
            'lang' => 'en',
            'csrfToken' => 'invalid-token',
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
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->update(new Request([], [], [], [], [], [], json_encode([
            'id' => 1,
            'pageTitle' => 'Updated title',
            'slug' => 'updated-title',
            'authorName' => 'Author',
            'authorEmail' => 'author@example.com',
            'lang' => 'en',
            'csrfToken' => 'invalid-token',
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
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->activate(new Request([], [], [], [], [], [], json_encode([
            'id' => 1,
            'status' => true,
            'csrfToken' => 'invalid-token',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testCheckSlugReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->checkSlug(new Request([], [], [], [], [], [], json_encode([
            'slug' => 'test-page',
            'lang' => 'en',
            'csrfToken' => 'invalid-token',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testListReturnsPaginatedPayloadWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->list(new Request(['limit' => '5', 'offset' => '0']));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertIsArray($payload['data']);
        self::assertSame(5, $payload['limit']);
        self::assertSame(0, $payload['offset']);
        self::assertArrayHasKey('total', $payload);
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsBadRequestForMissingRequiredFieldWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-page');
        $controller->setContainer($container);

        $response = $controller->create(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'pageTitle' => 'Test page',
            'slug' => 'test-page',
            'authorName' => 'Author',
            'authorEmail' => '',
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Missing required field: authorEmail', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsConflictWhenSlugAlreadyExists(): void
    {
        $existingSlug = 'existing-page-' . bin2hex(random_bytes(4));
        $pageId = $this->createPageViaController($existingSlug);
        self::assertGreaterThan(0, $pageId);

        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-page');
        $controller->setContainer($container);

        $response = $controller->create(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'pageTitle' => 'Duplicate slug page',
            'slug' => $existingSlug,
            'content' => 'Some content',
            'authorName' => 'Author',
            'authorEmail' => 'author@example.com',
            'active' => true,
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame(Translation::get('ad_page_slug_exists'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsConflictWhenTranslationLanguageAlreadyExists(): void
    {
        $existingSlug = 'existing-translation-page-' . bin2hex(random_bytes(4));
        $pageId = $this->createPageViaController($existingSlug);
        self::assertGreaterThan(0, $pageId);

        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-page');
        $controller->setContainer($container);

        $response = $controller->create(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'pageId' => $pageId,
            'pageTitle' => 'Duplicate translation',
            'slug' => 'duplicate-translation-' . bin2hex(random_bytes(3)),
            'content' => 'Translated content',
            'authorName' => 'Author',
            'authorEmail' => 'author@example.com',
            'active' => true,
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame('Translation for this language already exists', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsBadRequestForMissingRequiredFieldsWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-page');
        $controller->setContainer($container);

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => 1,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Missing required fields: id, lang', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsBadRequestForMissingRequiredFieldWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-page');
        $controller->setContainer($container);

        $response = $controller->update(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => 1,
            'pageTitle' => 'Updated title',
            'slug' => 'updated-title',
            'authorName' => 'Author',
            'authorEmail' => '',
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Missing required field: authorEmail', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testActivateReturnsBadRequestForMissingRequiredFieldsWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'activate-page');
        $controller->setContainer($container);

        $response = $controller->activate(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => 1,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Missing required fields: id, status', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testCheckSlugReturnsBadRequestForMissingFieldsWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-page');
        $controller->setContainer($container);

        $response = $controller->checkSlug(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'slug' => 'test-page',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Missing required fields: slug, lang', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testCheckSlugReturnsAvailabilityWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-page');
        $controller->setContainer($container);

        $response = $controller->checkSlug(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'slug' => 'fresh-page-slug',
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['available']);
        self::assertSame('fresh-page-slug', $payload['slug']);
    }

    /**
     * @throws \Exception
     */
    public function testCheckSlugReturnsUnavailableForExistingSlug(): void
    {
        $existingSlug = 'existing-check-slug-' . bin2hex(random_bytes(4));
        $pageId = $this->createPageViaController($existingSlug);
        self::assertGreaterThan(0, $pageId);

        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-page');
        $controller->setContainer($container);

        $response = $controller->checkSlug(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'slug' => $existingSlug,
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertFalse($payload['available']);
        self::assertSame($existingSlug, $payload['slug']);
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
    public function testCreateReturnsSuccessAndIndexesWhenSearchIsEnabled(): void
    {
        $this->configuration->set('search.enableElasticsearch', true);
        $this->configuration->set('search.enableOpenSearch', true);

        $elasticsearch = $this->createMock(Elasticsearch::class);
        $elasticsearch->expects($this->once())->method('indexCustomPage');

        $openSearch = $this->createMock(OpenSearch::class);
        $openSearch->expects($this->once())->method('indexCustomPage');

        $controller = $this->createControllerWithSearchDependencies($elasticsearch, $openSearch);
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-page');
        $controller->setContainer($container);

        $slug = 'unit-test-create-' . bin2hex(random_bytes(4));
        $response = $controller->create(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'pageTitle' => 'Unit Test Page',
            'slug' => $slug,
            'content' => 'Some content',
            'authorName' => 'Test Author',
            'authorEmail' => 'test@example.com',
            'active' => true,
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('id', $payload);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsSuccessAndUpdatesIndexesWhenSearchIsEnabled(): void
    {
        $this->configuration->set('search.enableElasticsearch', true);
        $this->configuration->set('search.enableOpenSearch', true);

        $pageId = $this->createPageViaController('unit-test-update-' . bin2hex(random_bytes(4)));

        $elasticsearch = $this->createMock(Elasticsearch::class);
        $elasticsearch->expects($this->once())->method('updateCustomPage');

        $openSearch = $this->createMock(OpenSearch::class);
        $openSearch->expects($this->once())->method('updateCustomPage');

        $controller = $this->createControllerWithSearchDependencies($elasticsearch, $openSearch);
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-page');
        $controller->setContainer($container);

        $response = $controller->update(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => $pageId,
            'pageTitle' => 'Updated Unit Test Page',
            'slug' => 'updated-unit-test-' . $pageId,
            'content' => 'Updated content',
            'authorName' => 'Test Author',
            'authorEmail' => 'test@example.com',
            'active' => true,
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
    }

    /**
     * @throws \Exception
     */
    public function testActivateReturnsSuccessAndUpdatesIndexesWhenSearchIsEnabled(): void
    {
        $this->configuration->set('search.enableElasticsearch', true);
        $this->configuration->set('search.enableOpenSearch', true);

        $pageId = $this->createPageViaController('unit-test-activate-' . bin2hex(random_bytes(4)));

        // The page is deactivated: it is removed from the indexes, not written to them
        $elasticsearch = $this->createMock(Elasticsearch::class);
        $elasticsearch->expects($this->never())->method('updateCustomPage');
        $elasticsearch->expects($this->once())->method('deleteCustomPage')->with($pageId, 'en');

        $openSearch = $this->createMock(OpenSearch::class);
        $openSearch->expects($this->never())->method('updateCustomPage');
        $openSearch->expects($this->once())->method('deleteCustomPage')->with($pageId, 'en');

        $controller = $this->createControllerWithSearchDependencies($elasticsearch, $openSearch);
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'activate-page');
        $controller->setContainer($container);

        $response = $controller->activate(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => $pageId,
            'status' => false,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsSuccessAndDeletesFromIndexesWhenSearchIsEnabled(): void
    {
        $this->configuration->set('search.enableElasticsearch', true);
        $this->configuration->set('search.enableOpenSearch', true);

        $pageId = $this->createPageViaController('unit-test-delete-' . bin2hex(random_bytes(4)));

        $elasticsearch = $this->createMock(Elasticsearch::class);
        $elasticsearch->expects($this->once())->method('deleteCustomPage')->with($pageId, 'en');

        $openSearch = $this->createMock(OpenSearch::class);
        $openSearch->expects($this->once())->method('deleteCustomPage')->with($pageId, 'en');

        $controller = $this->createControllerWithSearchDependencies($elasticsearch, $openSearch);
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-page');
        $controller->setContainer($container);

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => $pageId,
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
    }

    /**
     * @throws \Exception
     */
    public function testCreateStillSucceedsWhenSearchIndexingThrows(): void
    {
        $this->configuration->set('search.enableElasticsearch', true);
        $this->configuration->set('search.enableOpenSearch', true);

        $elasticsearch = $this->createMock(Elasticsearch::class);
        $elasticsearch
            ->expects($this->once())
            ->method('indexCustomPage')
            ->willThrowException(new \Exception('ES down'));

        $openSearch = $this->createMock(OpenSearch::class);
        $openSearch
            ->expects($this->once())
            ->method('indexCustomPage')
            ->willThrowException(new \Exception('OS down'));

        $controller = $this->createControllerWithSearchDependencies($elasticsearch, $openSearch);
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-page');
        $controller->setContainer($container);

        $slug = 'unit-test-create-error-' . bin2hex(random_bytes(4));
        $response = $controller->create(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'pageTitle' => 'Unit Test Page With Search Errors',
            'slug' => $slug,
            'content' => 'Some content',
            'authorName' => 'Test Author',
            'authorEmail' => 'test@example.com',
            'active' => true,
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('id', $payload);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateStillSucceedsWhenSearchUpdatesThrow(): void
    {
        $this->configuration->set('search.enableElasticsearch', true);
        $this->configuration->set('search.enableOpenSearch', true);

        $pageId = $this->createPageViaController('unit-test-update-error-' . bin2hex(random_bytes(4)));

        $elasticsearch = $this->createMock(Elasticsearch::class);
        $elasticsearch
            ->expects($this->once())
            ->method('updateCustomPage')
            ->willThrowException(new \Exception('ES down'));

        $openSearch = $this->createMock(OpenSearch::class);
        $openSearch
            ->expects($this->once())
            ->method('updateCustomPage')
            ->willThrowException(new \Exception('OS down'));

        $controller = $this->createControllerWithSearchDependencies($elasticsearch, $openSearch);
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-page');
        $controller->setContainer($container);

        $response = $controller->update(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => $pageId,
            'pageTitle' => 'Updated Unit Test Page With Search Errors',
            'slug' => 'updated-unit-test-error-' . $pageId,
            'content' => 'Updated content',
            'authorName' => 'Test Author',
            'authorEmail' => 'test@example.com',
            'active' => true,
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteStillSucceedsWhenSearchDeletesThrow(): void
    {
        $this->configuration->set('search.enableElasticsearch', true);
        $this->configuration->set('search.enableOpenSearch', true);

        $pageId = $this->createPageViaController('unit-test-delete-error-' . bin2hex(random_bytes(4)));

        $elasticsearch = $this->createMock(Elasticsearch::class);
        $elasticsearch
            ->expects($this->once())
            ->method('deleteCustomPage')
            ->with($pageId, 'en')
            ->willThrowException(new \Exception('ES down'));

        $openSearch = $this->createMock(OpenSearch::class);
        $openSearch
            ->expects($this->once())
            ->method('deleteCustomPage')
            ->with($pageId, 'en')
            ->willThrowException(new \Exception('OS down'));

        $controller = $this->createControllerWithSearchDependencies($elasticsearch, $openSearch);
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-page');
        $controller->setContainer($container);

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => $pageId,
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
    }

    /**
     * @throws \Exception
     */
    private function createPageViaController(string $slug): int
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-page');
        $controller->setContainer($container);

        $response = $controller->create(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'pageTitle' => 'Seed page',
            'slug' => $slug,
            'content' => 'Seed content',
            'authorName' => 'Seeder',
            'authorEmail' => 'seed@example.com',
            'active' => true,
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        return (int) $payload['id'];
    }

    private function createAuthenticatedContainer(): ContainerInterface
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(static function (int $userId, mixed $right): bool {
                return $userId === 42
                && in_array(
                    $right,
                    [
                        PermissionType::PAGE_ADD->value,
                        PermissionType::PAGE_EDIT->value,
                        PermissionType::PAGE_DELETE->value,
                    ],
                    true,
                );
            });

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

    /**
     * @throws \Exception
     */
    public function testCreateReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->create(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => 'invalid-token',
            'pageTitle' => 'Page',
            'slug' => 'page',
            'authorName' => 'Author',
            'authorEmail' => 'author@example.com',
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testCreateRejectsAnAuthorEmailThatIsNotAnEmailAddress(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-page');
        $controller->setContainer($container);

        $response = $controller->create(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'pageTitle' => 'Page',
            'slug' => 'page-' . bin2hex(random_bytes(3)),
            'authorName' => 'Author',
            'authorEmail' => 'not an address',
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Missing required field: authorEmail', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testCreateStoresATranslationOfAnExistingPage(): void
    {
        $pageId = $this->createPageViaController('translated-page-' . bin2hex(random_bytes(4)));
        self::assertGreaterThan(0, $pageId);

        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-page');
        $controller->setContainer($container);

        $response = $controller->create(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'pageId' => $pageId,
            'pageTitle' => 'Übersetzte Seite',
            'slug' => 'uebersetzte-seite-' . bin2hex(random_bytes(3)),
            'content' => 'Übersetzter Inhalt',
            'authorName' => 'Autor',
            'authorEmail' => 'autor@example.com',
            'active' => true,
            'lang' => 'de',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame($pageId, (int) $payload['id']);
    }

    /**
     * @throws \Exception
     */
    public function testCreateKeepsTheHtmlOfTheContent(): void
    {
        $controller = $this->createControllerWithSearchDependencies(
            $this->createStub(Elasticsearch::class),
            $this->createStub(OpenSearch::class),
        );
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-page');
        $controller->setContainer($container);

        $slug = 'unit-test-html-' . bin2hex(random_bytes(4));
        $response = $controller->create(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'pageTitle' => 'HTML Page',
            'slug' => $slug,
            'content' =>
                '<h2 id="toc-intro">Intro</h2><p><img src="https://localhost/content/user/images/1_a.png" width="300"></p>'
                    . '<p><iframe width="400" height="345" src="https://www.youtube.com/embed/abc" frameborder="0" allowfullscreen></iframe></p><iframe src="https://evil.example.com/x"></iframe>',
            'authorName' => 'Test Author',
            'authorEmail' => 'test@example.com',
            'active' => true,
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(
            '<h2 id="toc-intro">Intro</h2><p><img src="https://localhost/content/user/images/1_a.png" width="300" /></p>'
            . '<p><iframe width="400" height="345" src="https://www.youtube.com/embed/abc" allowfullscreen></iframe></p><iframe></iframe>',
            $this->getStoredPageContent($slug),
        );
    }

    /**
     * @throws \Exception
     */
    public function testUpdateKeepsTheHtmlOfTheContent(): void
    {
        $pageId = $this->createPageViaController('unit-test-html-update-' . bin2hex(random_bytes(4)));

        $controller = $this->createControllerWithSearchDependencies(
            $this->createStub(Elasticsearch::class),
            $this->createStub(OpenSearch::class),
        );
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-page');
        $controller->setContainer($container);

        $slug = 'updated-html-' . $pageId;
        $response = $controller->update(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => $pageId,
            'pageTitle' => 'Updated HTML Page',
            'slug' => $slug,
            'content' => '<p>Updated <strong>content</strong></p>',
            'authorName' => 'Test Author',
            'authorEmail' => 'test@example.com',
            'active' => true,
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('<p>Updated <strong>content</strong></p>', $this->getStoredPageContent($slug));
    }

    private function getStoredPageContent(string $slug): string
    {
        $result = $this->dbHandle->query(sprintf("SELECT content FROM faqcustompages WHERE slug = '%s'", $slug));

        return (string) $this->dbHandle->fetchObject($result)->content;
    }

    /**
     * Blocks the given statement on the pages table, so the repository reports a failure.
     */
    private function blockPageStatement(string $statement): void
    {
        $this->dbHandle->query(sprintf(
            "CREATE TRIGGER block_page_%s BEFORE %s ON faqcustompages BEGIN SELECT RAISE(ABORT, 'blocked'); END",
            strtolower($statement),
            $statement,
        ));
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsBadRequestForATranslationWithAMalformedPageId(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-page');
        $controller->setContainer($container);

        $response = $controller->create(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'pageId' => '7abc',
            'pageTitle' => 'Translated page',
            'slug' => 'translated-page',
            'content' => 'Inhalt',
            'authorName' => 'Test Author',
            'authorEmail' => 'test@example.com',
            'active' => true,
            'lang' => 'de',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_page_insertfail'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsBadGatewayWhenTheTranslationCannotBeStored(): void
    {
        $pageId = $this->createPageViaController('unit-test-blocked-translation-' . bin2hex(random_bytes(4)));
        $this->blockPageStatement('INSERT');

        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-page');
        $controller->setContainer($container);

        $response = $controller->create(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'pageId' => $pageId,
            'pageTitle' => 'Blockierte Seite',
            'slug' => 'blockierte-seite-' . $pageId,
            'content' => 'Inhalt',
            'authorName' => 'Test Author',
            'authorEmail' => 'test@example.com',
            'active' => true,
            'lang' => 'de',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertSame(Translation::get('ad_page_insertfail'), $payload['error']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function jsonActions(): array
    {
        return [
            'delete' => ['delete'],
            'update' => ['update'],
            'activate' => ['activate'],
            'checkSlug' => ['checkSlug'],
        ];
    }

    /**
     * @throws \Exception
     */
    #[DataProvider('jsonActions')]
    public function testActionReturnsBadRequestForInvalidJson(string $action): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->{$action}(new Request([], [], [], [], [], [], 'invalid json'));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertStringContainsString('Invalid JSON', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsBadGatewayWhenThePageCannotBeDeleted(): void
    {
        $pageId = $this->createPageViaController('unit-test-blocked-delete-' . bin2hex(random_bytes(4)));
        $this->blockPageStatement('DELETE');

        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-page');
        $controller->setContainer($container);

        $response = $controller->delete(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => $pageId,
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertSame(Translation::get('ad_page_updatefail'), $payload['error']);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function updatePayload(string $token, int $pageId, array $overrides = []): array
    {
        return array_replace([
            'csrfToken' => $token,
            'id' => $pageId,
            'pageTitle' => 'Updated page',
            'slug' => 'updated-page-' . $pageId,
            'content' => 'Updated content',
            'authorName' => 'Test Author',
            'authorEmail' => 'test@example.com',
            'active' => true,
            'lang' => 'en',
        ], $overrides);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsBadRequestForANonNumericPageId(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-page');
        $controller->setContainer($container);

        $response = $controller->update(new Request([], [], [], [], [], [], json_encode($this->updatePayload(
            $token,
            1,
            ['id' => 'abc'],
        ), JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_page_updatefail'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRejectsAnAuthorEmailThatIsNotAnEmailAddress(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-page');
        $controller->setContainer($container);

        $response = $controller->update(new Request([], [], [], [], [], [], json_encode($this->updatePayload(
            $token,
            1,
            ['authorEmail' => 'not-an-email'],
        ), JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Missing required field: authorEmail', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsConflictWhenTheSlugBelongsToAnotherPage(): void
    {
        $existingSlug = 'unit-test-taken-' . bin2hex(random_bytes(4));
        $this->createPageViaController($existingSlug);
        $pageId = $this->createPageViaController('unit-test-renamed-' . bin2hex(random_bytes(4)));

        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-page');
        $controller->setContainer($container);

        $response = $controller->update(new Request([], [], [], [], [], [], json_encode($this->updatePayload(
            $token,
            $pageId,
            ['slug' => $existingSlug],
        ), JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame(Translation::get('ad_page_slug_exists'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsBadGatewayWhenThePageCannotBeStored(): void
    {
        $pageId = $this->createPageViaController('unit-test-blocked-update-' . bin2hex(random_bytes(4)));
        $this->blockPageStatement('UPDATE');

        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-page');
        $controller->setContainer($container);

        $response = $controller->update(
            new Request(
                [],
                [],
                [],
                [],
                [],
                [],
                json_encode($this->updatePayload($token, $pageId), JSON_THROW_ON_ERROR),
            ),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertSame(Translation::get('ad_page_updatefail'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testActivateReturnsBadRequestForANonNumericPageId(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'activate-page');
        $controller->setContainer($container);

        $response = $controller->activate(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => 'abc',
            'status' => true,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_page_updatefail'), $payload['error']);
    }

    /**
     * The status used to be cast to bool after sanitising, so the string "false" activated the
     * page.
     *
     * @throws \Exception
     */
    public function testActivateDeactivatesThePageForTheStringFalse(): void
    {
        $pageId = $this->createPageViaController('unit-test-string-false-' . bin2hex(random_bytes(4)));

        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $controller->setContainer($container);

        foreach (['true' => 'y', 'false' => 'n'] as $status => $expected) {
            $response = $controller->activate(new Request([], [], [], [], [], [], json_encode([
                'csrfToken' => $this->createValidCsrfToken($session, 'activate-page'),
                'id' => $pageId,
                'status' => $status,
            ], JSON_THROW_ON_ERROR)));

            self::assertSame(Response::HTTP_OK, $response->getStatusCode());

            $result = $this->configuration
                ->getDb()
                ->query(sprintf('SELECT active FROM faqcustompages WHERE id = %d', $pageId));
            self::assertSame($expected, $this->configuration->getDb()->fetchArray($result)['active']);
        }
    }

    /**
     * @throws \Exception
     */
    public function testActivateReturnsBadGatewayWhenTheStatusCannotBeStored(): void
    {
        $pageId = $this->createPageViaController('unit-test-blocked-activate-' . bin2hex(random_bytes(4)));
        $this->blockPageStatement('UPDATE');

        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'activate-page');
        $controller->setContainer($container);

        $response = $controller->activate(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => $pageId,
            'status' => false,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertSame(Translation::get('ad_page_updatefail'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testCheckSlugIgnoresThePageBeingEdited(): void
    {
        $slug = 'unit-test-own-slug-' . bin2hex(random_bytes(4));
        $pageId = $this->createPageViaController($slug);

        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-page');
        $controller->setContainer($container);

        $response = $controller->checkSlug(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'slug' => $slug,
            'lang' => 'en',
            'excludeId' => $pageId,
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['available']);
    }

    /**
     * @param array<string, mixed> $overrides
     * @throws \Exception
     */
    private function sendCreate(array $overrides = [], ?PageController $controller = null): Response
    {
        $controller ??= $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'save-page');
        $controller->setContainer($container);

        return $controller->create(new Request([], [], [], [], [], [], json_encode(array_replace([
            'csrfToken' => $token,
            'pageTitle' => 'News page',
            'slug' => 'news-' . bin2hex(random_bytes(4)),
            'content' => 'Content',
            'authorName' => 'Author',
            'authorEmail' => 'author@example.com',
            'active' => true,
            'lang' => 'en',
        ], $overrides), JSON_THROW_ON_ERROR)));
    }

    /**
     * @param array<string, mixed> $overrides
     * @throws \Exception
     */
    private function sendUpdate(int $pageId, array $overrides = [], ?PageController $controller = null): Response
    {
        $controller ??= $this->createController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'update-page');
        $controller->setContainer($container);

        return $controller->update(new Request([], [], [], [], [], [], json_encode(
            $this->updatePayload($token, $pageId, $overrides),
            JSON_THROW_ON_ERROR,
        )));
    }

    private function countStoredPages(): int
    {
        $result = $this->dbHandle->query('SELECT COUNT(*) AS total FROM faqcustompages');

        return (int) $this->dbHandle->fetchObject($result)->total;
    }

    private function storedRow(int $pageId, string $language = 'en'): \stdClass
    {
        $result = $this->dbHandle->query(sprintf(
            "SELECT * FROM faqcustompages WHERE id = %d AND lang = '%s'",
            $pageId,
            $language,
        ));
        $row = $this->dbHandle->fetchObject($result);
        self::assertInstanceOf(\stdClass::class, $row);

        return $row;
    }

    /**
     * @param array<string, mixed> $overrides
     * @throws \Exception
     */
    private function assertCreateRefused(array $overrides, string $messageKey): void
    {
        $before = $this->countStoredPages();

        $response = $this->sendCreate($overrides);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get($messageKey), $payload['error']);
        self::assertSame($before, $this->countStoredPages());
    }

    /**
     * @throws \Exception
     */
    public function testCreateStoresANewsPageWithItsFields(): void
    {
        $response = $this->sendCreate([
            'pageType' => 'news',
            'published' => '2026-03-01T08:30',
            'expires' => '2026-04-01T09:00',
            'link' => 'https://example.com/more',
            'linkTitle' => 'Read more',
            'linkTarget' => 'blank',
            'allowComments' => true,
        ]);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $row = $this->storedRow((int) $payload['id']);
        self::assertSame('news', $row->page_type);
        self::assertSame('2026-03-01 08:30:00', $row->published);
        self::assertSame('2026-04-01 09:00:00', $row->expires);
        self::assertSame('https://example.com/more', $row->link);
        self::assertSame('Read more', $row->link_title);
        self::assertSame('blank', $row->link_target);
        self::assertSame(1, (int) $row->allow_comments);
    }

    /**
     * @throws \Exception
     */
    public function testCreateWithoutATypeStoresAPlainPage(): void
    {
        $response = $this->sendCreate();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('page', $this->storedRow((int) $payload['id'])->page_type);
    }

    /**
     * @throws \Exception
     */
    public function testCreateRefusesAnUnknownPageType(): void
    {
        $this->assertCreateRefused(['pageType' => 'blog'], 'ad_page_invalid_type');
    }

    /**
     * @throws \Exception
     */
    public function testCreateRefusesAnUnsafeExternalLink(): void
    {
        $this->assertCreateRefused(['pageType' => 'news', 'link' => 'javascript:alert(1)'], 'ad_page_invalid_link');
    }

    /**
     * @throws \Exception
     */
    public function testCreateRefusesAnUnparsableDate(): void
    {
        $this->assertCreateRefused(['pageType' => 'news', 'published' => '31.12.2026'], 'ad_page_invalid_date');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function expiryNotAfterPublicationProvider(): array
    {
        return [
            'before' => ['2026-03-01T08:00', '2026-02-01T08:00'],
            'equal' => ['2026-03-01T08:00', '2026-03-01T08:00'],
        ];
    }

    /**
     * @throws \Exception
     */
    #[DataProvider('expiryNotAfterPublicationProvider')]
    public function testCreateRefusesAnExpiryThatIsNotAfterThePublicationDate(string $published, string $expires): void
    {
        $this->assertCreateRefused([
            'pageType' => 'news',
            'published' => $published,
            'expires' => $expires,
        ], 'ad_page_expiry_before_publication');
    }

    /**
     * @throws \Exception
     */
    public function testCreateAcceptsAnExpiryWithoutAPublicationDate(): void
    {
        $response = $this->sendCreate(['pageType' => 'news', 'published' => '', 'expires' => '2999-01-01T00:00']);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $row = $this->storedRow((int) $payload['id']);
        self::assertNull($row->published);
        self::assertSame('2999-01-01 00:00:00', $row->expires);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateChangesTheNewsFields(): void
    {
        $pageId = $this->createPageViaController('news-update-' . bin2hex(random_bytes(4)));

        $response = $this->sendUpdate($pageId, [
            'pageType' => 'news',
            'published' => '2026-05-01T10:15',
            'expires' => '2026-06-01T10:15',
            'link' => 'http://example.com/a',
            'linkTitle' => 'Link',
            'linkTarget' => 'parent',
            'allowComments' => true,
        ]);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $row = $this->storedRow($pageId);
        self::assertSame('news', $row->page_type);
        self::assertSame('2026-05-01 10:15:00', $row->published);
        self::assertSame('2026-06-01 10:15:00', $row->expires);
        self::assertSame('http://example.com/a', $row->link);
        self::assertSame('parent', $row->link_target);
        self::assertSame(1, (int) $row->allow_comments);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateChangingTheTypeChangesEveryLanguage(): void
    {
        $pageId = $this->createPageViaController('news-type-' . bin2hex(random_bytes(4)));
        $translation = $this->sendCreate(['pageId' => $pageId, 'lang' => 'de']);
        self::assertSame(Response::HTTP_OK, $translation->getStatusCode(), (string) $translation->getContent());

        $response = $this->sendUpdate($pageId, ['pageType' => 'news']);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('news', $this->storedRow($pageId, 'en')->page_type);
        self::assertSame('news', $this->storedRow($pageId, 'de')->page_type);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateClearsTheExpiryWhenItIsSentEmpty(): void
    {
        $created = json_decode(
            (string) $this->sendCreate(['pageType' => 'news', 'expires' => '2999-01-01T00:00'])->getContent(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $pageId = (int) $created['id'];
        self::assertSame('2999-01-01 00:00:00', $this->storedRow($pageId)->expires);

        $response = $this->sendUpdate($pageId, ['pageType' => 'news', 'expires' => '']);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertNull($this->storedRow($pageId)->expires);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRefusesAnExpiryThatIsNotAfterTheCreationDateOfThePage(): void
    {
        $pageId = $this->createPageViaController('news-expiry-' . bin2hex(random_bytes(4)));

        $response = $this->sendUpdate($pageId, ['pageType' => 'news', 'expires' => '2000-01-01T00:00']);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_page_expiry_before_publication'), $payload['error']);
        self::assertSame('page', $this->storedRow($pageId)->page_type);
    }

    /**
     * @throws \Exception
     */
    public function testATranslationKeepsTheTypeOfThePage(): void
    {
        $created = json_decode(
            (string) $this->sendCreate(['pageType' => 'news', 'allowComments' => true])->getContent(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $pageId = (int) $created['id'];

        $response = $this->sendCreate([
            'pageId' => $pageId,
            'lang' => 'de',
            'pageType' => 'page',
            'allowComments' => false,
        ]);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $row = $this->storedRow($pageId, 'de');
        self::assertSame('news', $row->page_type);
        self::assertSame(1, (int) $row->allow_comments);
    }

    /**
     * The translate form carries no news fields: the translation starts with those of the page it translates.
     *
     * @throws \Exception
     */
    public function testATranslationOfANewsPageStartsWithItsNewsFields(): void
    {
        $created = json_decode(
            (string) $this->sendCreate([
                'pageType' => 'news',
                'published' => '2026-03-01T08:30',
                'expires' => '2999-04-01T09:00',
                'link' => 'https://example.com/more',
                'linkTitle' => 'Read more',
                'linkTarget' => 'blank',
                'allowComments' => true,
            ])->getContent(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $pageId = (int) $created['id'];

        $response = $this->sendCreate(['pageId' => $pageId, 'lang' => 'de']);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $row = $this->storedRow($pageId, 'de');
        self::assertSame('news', $row->page_type);
        self::assertSame('2026-03-01 08:30:00', $row->published);
        self::assertSame('2999-04-01 09:00:00', $row->expires);
        self::assertSame('https://example.com/more', $row->link);
        self::assertSame('Read more', $row->link_title);
        self::assertSame('blank', $row->link_target);
        self::assertSame(1, (int) $row->allow_comments);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateWithoutAPageTypeKeepsTheStoredType(): void
    {
        $created = json_decode(
            (string) $this->sendCreate(['pageType' => 'news'])->getContent(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $pageId = (int) $created['id'];

        $response = $this->sendUpdate($pageId, ['published' => '2026-05-01T10:15']);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $row = $this->storedRow($pageId);
        self::assertSame('news', $row->page_type);
        self::assertSame('2026-05-01 10:15:00', $row->published);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateWithThePageTypePageConvertsANewsPage(): void
    {
        $created = json_decode(
            (string) $this->sendCreate(['pageType' => 'news', 'allowComments' => true])->getContent(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $pageId = (int) $created['id'];

        $response = $this->sendUpdate($pageId, ['pageType' => 'page']);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $row = $this->storedRow($pageId);
        self::assertSame('page', $row->page_type);
        self::assertSame(0, (int) $row->allow_comments);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRefusesAnUnknownPageType(): void
    {
        $created = json_decode(
            (string) $this->sendCreate(['pageType' => 'news'])->getContent(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $pageId = (int) $created['id'];

        $response = $this->sendUpdate($pageId, ['pageType' => 'blog']);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_page_invalid_type'), $payload['error']);
        self::assertSame('news', $this->storedRow($pageId)->page_type);
    }

    /**
     * A news page that expired in 2001: valid input, but not visible now.
     *
     * @return array<string, mixed>
     */
    private function expiredNewsFields(): array
    {
        return ['pageType' => 'news', 'published' => '2000-01-01T00:00', 'expires' => '2001-01-01T00:00'];
    }

    /**
     * A controller whose search engines must never receive the page, only its removal.
     */
    private function controllerThatMayOnlyRemove(int $removals): PageController
    {
        $this->configuration->set('search.enableElasticsearch', true);
        $this->configuration->set('search.enableOpenSearch', true);

        $elasticsearch = $this->createMock(Elasticsearch::class);
        $elasticsearch->expects($this->never())->method('indexCustomPage');
        $elasticsearch->expects($this->never())->method('updateCustomPage');
        $elasticsearch->expects($this->exactly($removals))->method('deleteCustomPage');
        $openSearch = $this->createMock(OpenSearch::class);
        $openSearch->expects($this->never())->method('indexCustomPage');
        $openSearch->expects($this->never())->method('updateCustomPage');
        $openSearch->expects($this->exactly($removals))->method('deleteCustomPage');

        return $this->createControllerWithSearchDependencies($elasticsearch, $openSearch);
    }

    /**
     * @throws \Exception
     */
    public function testCreatingAnExpiredPageDoesNotWriteItToTheSearchIndex(): void
    {
        $response = $this->sendCreate($this->expiredNewsFields(), $this->controllerThatMayOnlyRemove(1));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testTranslatingAnExpiredNewsPageDoesNotWriteTheTranslationToTheSearchIndex(): void
    {
        $created = json_decode(
            (string) $this->sendCreate($this->expiredNewsFields())->getContent(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $response = $this->sendCreate(
            ['pageId' => (int) $created['id'], 'lang' => 'de'],
            $this->controllerThatMayOnlyRemove(1),
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testSavingAnIndexedPageWithAnExpiryInThePastRemovesItFromTheSearchIndex(): void
    {
        $pageId = $this->createPageViaController('indexed-' . bin2hex(random_bytes(4)));

        $response = $this->sendUpdate($pageId, $this->expiredNewsFields(), $this->controllerThatMayOnlyRemove(1));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testActivatingAnExpiredPageDoesNotWriteItToTheSearchIndex(): void
    {
        $created = json_decode(
            (string) $this->sendCreate(['active' => false, ...$this->expiredNewsFields()])->getContent(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $pageId = (int) $created['id'];

        $controller = $this->controllerThatMayOnlyRemove(1);
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'activate-page');
        $controller->setContainer($container);

        $response = $controller->activate(new Request([], [], [], [], [], [], json_encode([
            'csrfToken' => $token,
            'id' => $pageId,
            'status' => true,
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('y', $this->storedRow($pageId)->active);
    }

    /**
     * @throws \Exception
     */
    public function testListFiltersByType(): void
    {
        $this->sendCreate(['pageType' => 'news']);
        $this->sendCreate();

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());
        $response = $controller->list(new Request(['type' => 'news', 'limit' => '100']));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertNotSame([], $payload['data']);
        foreach ($payload['data'] as $page) {
            self::assertSame('news', $page['page_type']);
        }
        self::assertCount($payload['total'], $payload['data']);
    }

    /**
     * @throws \Exception
     */
    public function testListIgnoresAnUnknownTypeFilter(): void
    {
        $this->sendCreate(['pageType' => 'news']);
        $this->sendCreate();

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());
        $response = $controller->list(new Request(['type' => 'blog', 'limit' => '100']));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $types = array_unique(array_column($payload['data'], 'page_type'));
        sort($types);
        self::assertSame(['news', 'page'], $types);
    }

    /**
     * @throws \Exception
     */
    public function testTheNewsFieldsOfAPlainPageAreNotStored(): void
    {
        $response = $this->sendCreate([
            'pageType' => 'page',
            'published' => '2026-03-01T08:30',
            'link' => 'https://example.com/more',
            'allowComments' => true,
        ]);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $row = $this->storedRow((int) $payload['id']);
        self::assertNull($row->link);
        self::assertNull($row->published);
        self::assertSame(0, (int) $row->allow_comments);
    }
}
