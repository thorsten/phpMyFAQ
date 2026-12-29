<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\CustomPage;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Faq;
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
#[CoversClass(OpenSearchController::class)]
#[UsesNamespace('phpMyFAQ')]
final class OpenSearchControllerTest extends TestCase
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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-opensearch-controller-');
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
        $_COOKIE = [];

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

    private function createController(): OpenSearchController
    {
        return new OpenSearchController(
            $this->createStub(OpenSearch::class),
            $this->createStub(Faq::class),
            $this->createStub(CustomPage::class),
        );
    }

    /**
     * The index operations run on the long-running instance: let it be the mock itself, so the
     * expectations of a test cover both.
     */
    private function createSearchInstanceMock(): OpenSearch&\PHPUnit\Framework\MockObject\MockObject
    {
        $searchInstance = $this->createMock(OpenSearch::class);
        $searchInstance->method('withLongRunningClient')->willReturnSelf();

        return $searchInstance;
    }

    private function createControllerWithOpenSearch(OpenSearch $openSearch): OpenSearchController
    {
        return new OpenSearchController(
            $openSearch,
            $this->createStub(Faq::class),
            $this->createStub(CustomPage::class),
        );
    }

    private function createControllerWithDependencies(
        OpenSearch $openSearch,
        Faq $faq,
        CustomPage $customPage,
    ): OpenSearchController {
        return new OpenSearchController($openSearch, $faq, $customPage);
    }

    private function createAuthenticatedContainer(?Session $session = null): ContainerInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => $userId === 42
                && in_array(
                    $right,
                    [PermissionType::CONFIGURATION_EDIT, PermissionType::CONFIGURATION_EDIT->value],
                    true,
                ),
            );

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

        $session ??= new Session(new MockArraySessionStorage());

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

    private function createAuthenticatedContainerWithoutPermission(): ContainerInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(false);

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(4711);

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
     * Primes a valid CSRF token for the given page in the supplied session.
     *
     * @throws \Exception
     */
    private function primeCsrf(Session $session, string $page): string
    {
        Token::resetInstanceForTests();
        $token = Token::getInstance($session)->getTokenString($page);
        $_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)] = $token;

        return $token;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @throws \JsonException
     */
    private function jsonRequest(array $payload): Request
    {
        return new Request([], [], [], [], [], [], json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function stateChangingActions(): array
    {
        return [
            'create' => ['create', 'createIndex'],
            'drop' => ['drop', 'dropIndex'],
            'import' => ['import', 'bulkIndex'],
        ];
    }

    /**
     * @throws \Exception
     */
    public function testStatisticsRequiresConfigurationEditPermission(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainerWithoutPermission();
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->enforceAccessControl($controller, 'statistics', $container, new Request());
        $controller->statistics();
    }

    /**
     * @throws \Exception
     */
    public function testHealthcheckRequiresConfigurationEditPermission(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainerWithoutPermission();
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->enforceAccessControl($controller, 'healthcheck', $container, new Request());
        $controller->healthcheck();
    }

    /**
     * @throws \Exception
     */
    public function testCreateRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'create', $this->createGuestContainer(), new Request());
    }

    /**
     * @throws \Exception
     */
    public function testDropRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'drop', $this->createGuestContainer(), new Request());
    }

    /**
     * @throws \Exception
     */
    public function testImportRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'import', $this->createGuestContainer(), new Request());
    }

    /**
     * @throws \Exception
     */
    public function testStatisticsRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'statistics', $this->createGuestContainer(), new Request());
        $controller->statistics();
    }

    /**
     * @throws \Exception
     */
    public function testHealthcheckRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'healthcheck', $this->createGuestContainer(), new Request());
        $controller->healthcheck();
    }

    /**
     * @throws \Exception
     */
    public function testHealthcheckReturnsUnavailableWhenOpenSearchIsDown(): void
    {
        $openSearch = $this->createSearchInstanceMock();
        $openSearch->expects($this->once())->method('isAvailable')->willReturn(false);

        $controller = $this->createControllerWithOpenSearch($openSearch);
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->healthcheck();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertFalse($payload['available']);
        self::assertSame('unavailable', $payload['status']);
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsSuccessForAuthenticatedUser(): void
    {
        $openSearch = $this->createSearchInstanceMock();
        $openSearch->expects($this->once())->method('createIndex');

        $controller = $this->createControllerWithDependencies(
            $openSearch,
            $this->createStub(Faq::class),
            $this->createStub(CustomPage::class),
        );
        $session = new Session(new MockArraySessionStorage());
        $csrf = $this->primeCsrf($session, 'opensearch');
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($this->jsonRequest(['csrf' => $csrf]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testCreateReturnsConflictWhenIndexCreationFails(): void
    {
        $openSearch = $this->createSearchInstanceMock();
        $openSearch->expects($this->once())->method('createIndex')->willThrowException(new Exception('boom'));

        $controller = $this->createControllerWithDependencies(
            $openSearch,
            $this->createStub(Faq::class),
            $this->createStub(CustomPage::class),
        );
        $session = new Session(new MockArraySessionStorage());
        $csrf = $this->primeCsrf($session, 'opensearch');
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->create($this->jsonRequest(['csrf' => $csrf]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame('boom', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDropReturnsSuccessForAuthenticatedUser(): void
    {
        $openSearch = $this->createSearchInstanceMock();
        $openSearch->expects($this->once())->method('dropIndex');

        $controller = $this->createControllerWithDependencies(
            $openSearch,
            $this->createStub(Faq::class),
            $this->createStub(CustomPage::class),
        );
        $session = new Session(new MockArraySessionStorage());
        $csrf = $this->primeCsrf($session, 'opensearch');
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->drop($this->jsonRequest(['csrf' => $csrf]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testDropReturnsConflictWhenIndexDeletionFails(): void
    {
        $openSearch = $this->createSearchInstanceMock();
        $openSearch->expects($this->once())->method('dropIndex')->willThrowException(new Exception('boom'));

        $controller = $this->createControllerWithDependencies(
            $openSearch,
            $this->createStub(Faq::class),
            $this->createStub(CustomPage::class),
        );
        $session = new Session(new MockArraySessionStorage());
        $csrf = $this->primeCsrf($session, 'opensearch');
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->drop($this->jsonRequest(['csrf' => $csrf]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame('boom', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testHealthcheckReturnsOkWhenOpenSearchIsAvailable(): void
    {
        $openSearch = $this->createSearchInstanceMock();
        $openSearch->expects($this->once())->method('isAvailable')->willReturn(true);

        $controller = $this->createControllerWithOpenSearch($openSearch);
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->healthcheck();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['available']);
        self::assertSame('healthy', $payload['status']);
    }

    /**
     * @throws \Exception
     */
    public function testImportReturnsBadRequestWhenFaqBulkIndexFails(): void
    {
        $openSearch = $this->createSearchInstanceMock();
        $openSearch->expects($this->once())->method('bulkIndex')->with([])->willReturn(['failure' => 'boom']);

        $faq = $this->createMock(Faq::class);
        $faq->faqRecords = [];
        $faq->expects($this->once())->method('getAllFaqs');

        $controller = $this->createControllerWithDependencies($openSearch, $faq, $this->createStub(CustomPage::class));
        $session = new Session(new MockArraySessionStorage());
        $csrf = $this->primeCsrf($session, 'opensearch');
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->import($this->jsonRequest(['csrf' => $csrf]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(['failure' => 'boom'], $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testImportReturnsBadRequestWhenCustomPageBulkIndexFails(): void
    {
        $openSearch = $this->createSearchInstanceMock();
        $openSearch->expects($this->once())->method('bulkIndex')->with([])->willReturn(['success' => true]);
        $openSearch
            ->expects($this->once())
            ->method('bulkIndexCustomPages')
            ->with([['id' => 7, 'title' => 'Page']])
            ->willReturn(['failure' => 'pages']);

        $faq = $this->createMock(Faq::class);
        $faq->faqRecords = [];
        $faq->expects($this->once())->method('getAllFaqs');

        $customPage = $this->createMock(CustomPage::class);
        $customPage
            ->expects($this->once())
            ->method('getAllPages')
            ->willReturn([['id' => 7, 'title' => 'Page']]);

        $controller = $this->createControllerWithDependencies($openSearch, $faq, $customPage);
        $session = new Session(new MockArraySessionStorage());
        $csrf = $this->primeCsrf($session, 'opensearch');
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->import($this->jsonRequest(['csrf' => $csrf]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertStringContainsString('FAQs indexed but custom pages failed', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testImportHandsOnlyVisiblePagesToTheIndexer(): void
    {
        $this->storePage(71, 'visible', 'y', null);
        $this->storePage(72, 'expired', 'y', '2001-01-01 00:00:00');
        $this->storePage(73, 'inactive', 'n', null);
        $this->storePage(74, 'expires-later', 'y', '2999-01-01 00:00:00');

        $searchInstance = $this->createSearchInstanceMock();
        $searchInstance->method('bulkIndex')->willReturn(['success' => true]);
        $searchInstance
            ->expects($this->once())
            ->method('bulkIndexCustomPages')
            ->with($this->callback(static function (array $pages): bool {
                $ids = array_map(static fn(array $page): int => (int) $page['id'], $pages);
                sort($ids);
                self::assertSame([71, 74], $ids);
                return true;
            }))
            ->willReturn(['success' => true]);

        $faq = $this->createStub(Faq::class);
        $faq->faqRecords = [];

        $controller = $this->createControllerWithDependencies(
            $searchInstance,
            $faq,
            new CustomPage($this->configuration),
        );
        $session = new Session(new MockArraySessionStorage());
        $csrf = $this->primeCsrf($session, 'opensearch');
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->import($this->jsonRequest(['csrf' => $csrf]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    private function storePage(int $id, string $slug, string $active, ?string $expires): void
    {
        $this->dbHandle->query(sprintf(
            "INSERT INTO faqcustompages (id, lang, page_title, slug, content, author_name, author_email, active, created, page_type, expires) VALUES (%d, 'en', 'Title', '%s', 'Content', 'A', 'a@example.org', '%s', '2026-01-01 00:00:00', 'news', %s)",
            $id,
            $slug,
            $active,
            $expires === null ? 'NULL' : "'" . $expires . "'",
        ));
    }

    /**
     * @throws \Exception
     */
    public function testImportReturnsSuccessWhenFaqsAndCustomPagesAreIndexed(): void
    {
        $openSearch = $this->createSearchInstanceMock();
        $openSearch->expects($this->once())->method('bulkIndex')->with([])->willReturn(['success' => true]);
        $openSearch
            ->expects($this->once())
            ->method('bulkIndexCustomPages')
            ->with([['id' => 7, 'title' => 'Page']])
            ->willReturn(['success' => true]);

        $faq = $this->createMock(Faq::class);
        $faq->faqRecords = [];
        $faq->expects($this->once())->method('getAllFaqs');

        $customPage = $this->createMock(CustomPage::class);
        $customPage
            ->expects($this->once())
            ->method('getAllPages')
            ->willReturn([['id' => 7, 'title' => 'Page']]);

        $controller = $this->createControllerWithDependencies($openSearch, $faq, $customPage);
        $session = new Session(new MockArraySessionStorage());
        $csrf = $this->primeCsrf($session, 'opensearch');
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->import($this->jsonRequest(['csrf' => $csrf]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_os_create_import_success'), $payload['success']);
    }

    /**
     * @throws \Exception
     */
    #[DataProvider('stateChangingActions')]
    public function testStateChangingActionRequiresConfigurationEdit(string $action, string $serviceMethod): void
    {
        $searchInstance = $this->createSearchInstanceMock();
        $searchInstance->expects($this->never())->method($serviceMethod);

        $controller = $this->createControllerWithOpenSearch($searchInstance);
        $container = $this->createAuthenticatedContainerWithoutPermission();
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->callWithAccessControl($controller, $action, $container, $this->jsonRequest([]));
    }

    /**
     * @throws \Exception
     */
    #[DataProvider('stateChangingActions')]
    public function testStateChangingActionRejectsRequestWithoutCsrfToken(string $action, string $serviceMethod): void
    {
        $searchInstance = $this->createSearchInstanceMock();
        $searchInstance->expects($this->never())->method($serviceMethod);

        $faq = $this->createMock(Faq::class);
        $faq->expects($this->never())->method('getAllFaqs');

        $controller = $this->createControllerWithDependencies($searchInstance, $faq, $this->createStub(CustomPage::class));
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->{$action}($this->jsonRequest([]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(['error' => Translation::get('msgNoPermission')], $payload);
    }

    /**
     * @throws \Exception
     */
    #[DataProvider('stateChangingActions')]
    public function testStateChangingActionRejectsRequestWithWrongCsrfToken(string $action, string $serviceMethod): void
    {
        $session = new Session(new MockArraySessionStorage());
        $this->primeCsrf($session, 'opensearch');

        $searchInstance = $this->createSearchInstanceMock();
        $searchInstance->expects($this->never())->method($serviceMethod);

        $faq = $this->createMock(Faq::class);
        $faq->expects($this->never())->method('getAllFaqs');

        $controller = $this->createControllerWithDependencies($searchInstance, $faq, $this->createStub(CustomPage::class));
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->{$action}($this->jsonRequest(['csrf' => 'wrong-token']));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    #[DataProvider('stateChangingActions')]
    public function testStateChangingActionRejectsTokenScopedToAnotherPage(string $action, string $serviceMethod): void
    {
        $session = new Session(new MockArraySessionStorage());
        $otherPageToken = $this->primeCsrf($session, 'update-package');

        $searchInstance = $this->createSearchInstanceMock();
        $searchInstance->expects($this->never())->method($serviceMethod);

        $controller = $this->createControllerWithOpenSearch($searchInstance);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->{$action}($this->jsonRequest(['csrf' => $otherPageToken]));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testStatisticsReturnsTheIndexStatistics(): void
    {
        $stats = ['indices' => ['phpmyfaq-test' => ['total' => ['docs' => ['count' => 3]]]]];
        $indices = $this->createMock(\OpenSearch\Namespaces\IndicesNamespace::class);
        $indices->expects($this->once())->method('stats')->with(['index' => 'phpmyfaq-test'])->willReturn($stats);
        $client = $this->createStub(\OpenSearch\Client::class);
        $client->method('indices')->willReturn($indices);

        $openSearchConfiguration = $this->createStub(\phpMyFAQ\Configuration\OpenSearchConfiguration::class);
        $openSearchConfiguration->method('getIndex')->willReturn('phpmyfaq-test');
        $this->configuration->setOpenSearch($client);
        $this->configuration->setOpenSearchConfig($openSearchConfiguration);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->statistics();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['index' => 'phpmyfaq-test', 'stats' => $stats], $payload);
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function unavailableOpenSearchProvider(): iterable
    {
        yield 'index is missing' => [new \OpenSearch\Exception\NotFoundHttpException('no such index [phpmyfaq-test]')];
        yield 'cluster is down' => [
            new \GuzzleHttp\Exception\ConnectException(
                'Connection refused',
                new \GuzzleHttp\Psr7\Request('GET', 'http://localhost:9200/phpmyfaq-test/_stats'),
            ),
        ];
    }

    /**
     * @throws \Exception
     */
    #[DataProvider('unavailableOpenSearchProvider')]
    public function testStatisticsReturnsBadRequestWhenOpenSearchFails(\Throwable $failure): void
    {
        $indices = $this->createMock(\OpenSearch\Namespaces\IndicesNamespace::class);
        $indices->expects($this->once())->method('stats')->willThrowException($failure);
        $client = $this->createStub(\OpenSearch\Client::class);
        $client->method('indices')->willReturn($indices);

        $openSearchConfiguration = $this->createStub(\phpMyFAQ\Configuration\OpenSearchConfiguration::class);
        $openSearchConfiguration->method('getIndex')->willReturn('phpmyfaq-test');
        $this->configuration->setOpenSearch($client);
        $this->configuration->setOpenSearchConfig($openSearchConfiguration);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->statistics();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame($failure->getMessage(), $payload['error']);
    }

    /**
     * A large bulk import takes longer than the web timeout of the search client allows.
     *
     * @throws \Exception
     */
    #[DataProvider('stateChangingActions')]
    public function testStateChangingActionRunsOnTheLongRunningClient(string $action, string $serviceMethod): void
    {
        $longRunningInstance = $this->createMock(OpenSearch::class);
        $longRunningInstance->expects($this->once())->method($serviceMethod);
        $longRunningInstance->expects($this->never())->method('withLongRunningClient');

        $webInstance = $this->createMock(OpenSearch::class);
        $webInstance
            ->expects($this->once())
            ->method('withLongRunningClient')
            ->willReturn($longRunningInstance);
        $webInstance->expects($this->never())->method($serviceMethod);

        $controller = $this->createControllerWithOpenSearch($webInstance);
        $session = new Session(new MockArraySessionStorage());
        $csrf = $this->primeCsrf($session, 'opensearch');
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $controller->{$action}($this->jsonRequest(['csrf' => $csrf]));
    }

    /**
     * @throws \Exception
     */
    public function testImportIndexesTheCustomPagesOnTheLongRunningClient(): void
    {
        $longRunningInstance = $this->createMock(OpenSearch::class);
        $longRunningInstance->method('bulkIndex')->willReturn(['success' => true]);
        $longRunningInstance
            ->expects($this->once())
            ->method('bulkIndexCustomPages')
            ->willReturn(['success' => true]);

        $webInstance = $this->createMock(OpenSearch::class);
        $webInstance
            ->expects($this->once())
            ->method('withLongRunningClient')
            ->willReturn($longRunningInstance);
        $webInstance->expects($this->never())->method('bulkIndexCustomPages');

        $controller = $this->createControllerWithOpenSearch($webInstance);
        $session = new Session(new MockArraySessionStorage());
        $csrf = $this->primeCsrf($session, 'opensearch');
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->import($this->jsonRequest(['csrf' => $csrf]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testStatisticsKeepsTheWebClient(): void
    {
        $indices = $this->createMock(\OpenSearch\Namespaces\IndicesNamespace::class);
        $indices->expects($this->once())->method('stats')->willReturn(['indices' => []]);
        $client = $this->createStub(\OpenSearch\Client::class);
        $client->method('indices')->willReturn($indices);
        $openSearchConfiguration = $this->createStub(\phpMyFAQ\Configuration\OpenSearchConfiguration::class);
        $openSearchConfiguration->method('getIndex')->willReturn('phpmyfaq-test');
        $this->configuration->setOpenSearch($client);
        $this->configuration->setOpenSearchConfig($openSearchConfiguration);

        $searchInstance = $this->createMock(OpenSearch::class);
        $searchInstance->expects($this->never())->method('withLongRunningClient');

        $controller = $this->createControllerWithOpenSearch($searchInstance);
        $controller->setContainer($this->createAuthenticatedContainer());

        self::assertSame(Response::HTTP_OK, $controller->statistics()->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testHealthcheckKeepsTheWebClient(): void
    {
        $searchInstance = $this->createMock(OpenSearch::class);
        $searchInstance->expects($this->never())->method('withLongRunningClient');
        $searchInstance->expects($this->once())->method('isAvailable')->willReturn(true);

        $controller = $this->createControllerWithOpenSearch($searchInstance);
        $controller->setContainer($this->createAuthenticatedContainer());

        self::assertSame(Response::HTTP_OK, $controller->healthcheck()->getStatusCode());
    }
}
