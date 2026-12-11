<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Configuration;
use phpMyFAQ\ContentGap\ContentGapRepository;
use phpMyFAQ\ContentGap\ContentGapService;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use phpMyFAQ\Security\AccessControlTestTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(ContentGapController::class)]
#[UsesNamespace('phpMyFAQ')]
final class ContentGapControllerTest extends TestCase
{
    use AccessControlTestTrait;

    use TestDatabaseTrait;

    private Configuration $configuration;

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

        $this->configuration = $this->createTestConfiguration();
        $language = new Language($this->configuration, new Session(new MockArraySessionStorage()));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);
    }

    protected function tearDown(): void
    {
        Token::resetInstanceForTests();
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('clear-content-gaps'), 0, 10)]);

        parent::tearDown();
    }

    private function controller(ContainerInterface $container): ContentGapController
    {
        $controller = new ContentGapController(new ContentGapService(new ContentGapRepository($this->configuration)));
        $controller->setContainer($container);

        return $controller;
    }

    private function createContainer(bool $allowed): ContainerInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => $allowed
                && $userId === 42
                && in_array(
                    $right,
                    [PermissionType::STATISTICS_VIEWLOGS, PermissionType::STATISTICS_VIEWLOGS->value],
                    true,
                ),
            );

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

        $session = new Session(new MockArraySessionStorage());

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(fn(string $id) => match ($id) {
                'phpmyfaq.configuration' => $this->configuration,
                'phpmyfaq.user.current_user' => $currentUser,
                'session' => $session,
                default => null,
            });

        return $container;
    }

    private function createAuthenticatedContainer(): ContainerInterface
    {
        return $this->createContainer(true);
    }

    private function createForbiddenContainer(): ContainerInterface
    {
        return $this->createContainer(false);
    }

    /**
     * @throws \Exception
     */
    private function createCsrfRequest(ContentGapController $controller, ContainerInterface $container): Request
    {
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);

        Token::resetInstanceForTests();
        $token = Token::getInstance($session)->getTokenString('clear-content-gaps');
        $_COOKIE['pmf-csrf-token-' . substr(md5('clear-content-gaps'), 0, 10)] = $token;

        return Request::create(
            '/admin/api/content-gaps',
            'DELETE',
            content: json_encode(['csrfToken' => $token], JSON_THROW_ON_ERROR),
        );
    }

    private function seed(): void
    {
        $db = $this->configuration->getDb();
        $db->query('DELETE FROM faqsearches');
        $db->query('DELETE FROM faqrating_feedback');
        $db->query("INSERT INTO faqsearches (id, lang, searchterm, searchdate, results) VALUES (1, 'en', 'sso', '2026-12-01 10:00:00', 0)");
        $db->query("INSERT INTO faqsearches (id, lang, searchterm, searchdate, results) VALUES (2, 'de', 'anmeldung', '2026-12-01 10:00:00', 0)");
        $db->query("INSERT INTO faqsearches (id, lang, searchterm, searchdate, results) VALUES (3, 'en', 'login', '2026-12-01 10:00:00', 4)");
    }

    private function searchCount(): int
    {
        $db = $this->configuration->getDb();
        $row = $db->fetchObject($db->query('SELECT COUNT(*) AS number FROM faqsearches'));
        self::assertIsObject($row);

        return (int) $row->number;
    }

    public function testSearchesReturnsZeroResultSearchesAsJson(): void
    {
        $this->seed();

        $response = $this->controller($this->createAuthenticatedContainer())
            ->searches(Request::create('/admin/api/content-gaps/searches?language=en'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(
            [['searchTerm' => 'sso', 'language' => 'en', 'count' => 1, 'lastSearched' => '2026-12-01 10:00:00']],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testAnInvalidFilterIsABadRequestNamingTheParameter(): void
    {
        $response = $this->controller($this->createAuthenticatedContainer())
            ->searches(Request::create('/admin/api/content-gaps/searches?limit=9999'));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertStringContainsString('limit', (string) $response->getContent());
    }

    public function testRatingsAndQuestionsReturnLists(): void
    {
        $controller = $this->controller($this->createAuthenticatedContainer());

        foreach (['ratings', 'questions'] as $action) {
            $response = $controller->{$action}(Request::create('/admin/api/content-gaps/' . $action));
            self::assertSame(Response::HTTP_OK, $response->getStatusCode());
            self::assertIsList(json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR));
        }
    }

    public function testExportDownloadsCsvForTheFilter(): void
    {
        $this->seed();

        $response = $this->controller($this->createAuthenticatedContainer())
            ->export(Request::create('/admin/api/content-gaps/export?language=de'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertMatchesRegularExpression(
            '/^attachment; filename="content-gaps-\d{4}-\d{2}-\d{2}-\d{6}\.csv"$/',
            (string) $response->headers->get('Content-Disposition'),
        );
        self::assertStringContainsString('anmeldung', (string) $response->getContent());
        self::assertStringNotContainsString('sso', (string) $response->getContent());
    }

    public function testExportRejectsAnInvalidFilter(): void
    {
        $response = $this->controller($this->createAuthenticatedContainer())
            ->export(Request::create('/admin/api/content-gaps/export?limit=9999'));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testClearDeletesGapDataWithAValidToken(): void
    {
        $this->seed();
        $container = $this->createAuthenticatedContainer();
        $controller = $this->controller($container);

        $response = $controller->clear($this->createCsrfRequest($controller, $container));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(
            ['success' => Translation::get(key: 'msgContentGapsCleared')],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
        self::assertSame(1, $this->searchCount(), 'Only the search with results remains.');
    }

    public function testClearReportsAFailedDeleteAsJsonError(): void
    {
        $this->seed();
        $container = $this->createAuthenticatedContainer();
        $controller = $this->controller($container);
        $request = $this->createCsrfRequest($controller, $container);
        $this->configuration->getDb()->query('DROP TABLE faqrating_feedback');

        $response = $controller->clear($request);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame(
            ['error' => Translation::get(key: 'msgContentGapsClearFailed')],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testClearRejectsAForgedToken(): void
    {
        $this->seed();

        $response = $this->controller($this->createAuthenticatedContainer())
            ->clear(Request::create('/admin/api/content-gaps', 'DELETE', content: '{"csrfToken":"forged"}'));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(3, $this->searchCount());
    }

    #[DataProvider('actions')]
    public function testEveryActionRequiresTheStatisticsPermission(string $action, string $method): void
    {
        $container = $this->createForbiddenContainer();
        $controller = $this->controller($container);

        $this->expectException(ForbiddenException::class);
        $this->callWithAccessControl(
            $controller,
            $action,
            $container,
            Request::create('/admin/api/content-gaps', $method, content: '{}'),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function actions(): array
    {
        return [
            'searches' => ['searches', 'GET'],
            'ratings' => ['ratings', 'GET'],
            'questions' => ['questions', 'GET'],
            'export' => ['export', 'GET'],
            'clear' => ['clear', 'DELETE'],
        ];
    }
}
