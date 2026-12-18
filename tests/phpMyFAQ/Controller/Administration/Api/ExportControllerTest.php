<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\CategoryAccessTestTrait;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Export;
use phpMyFAQ\Export\Json;
use phpMyFAQ\Faq;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use phpMyFAQ\Security\AccessControlTestTrait;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Attribute\Route;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(ExportController::class)]
#[UsesClass(Export::class)]
#[UsesClass(Json::class)]
#[UsesNamespace('phpMyFAQ')]
final class ExportControllerTest extends TestCase
{
    use AccessControlTestTrait;
    use CategoryAccessTestTrait;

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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-export-controller-');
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

    private function createController(): ExportController
    {
        return new ExportController($this->createStub(Faq::class));
    }

    public function testExportFileRouteAcceptsPostRequests(): void
    {
        $reflectionMethod = new \ReflectionMethod(ExportController::class, 'exportFile');
        $routeAttributes = $reflectionMethod->getAttributes(Route::class);

        self::assertNotEmpty($routeAttributes, 'The exportFile() method must declare a #[Route] attribute.');

        $route = $routeAttributes[0]->newInstance();

        self::assertContains(
            'POST',
            $route->methods,
            'The export/file route must accept POST requests because the export form submits via POST.',
        );
    }

    /**
     * @throws \Exception
     */
    public function testExportFileRequiresAuthentication(): void
    {
        $request = new Request();
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'exportFile', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testExportReportRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => 'test-token',
            ],
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'exportReport', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testExportReportWithInvalidJsonStillRequiresAuthenticationFirst(): void
    {
        $request = new Request([], [], [], [], [], [], 'invalid json');
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'exportReport', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testExportReportReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => 'invalid-token',
            ],
        ], JSON_THROW_ON_ERROR));

        $response = $controller->exportReport($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @param list<string> $additionalRights rights held on top of export, reports and FAQ reading
     */
    private function createAuthenticatedContainer(
        ?Session $session = null,
        array $additionalRights = [],
    ): ContainerInterface {
        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(static function (int $userId, mixed $right) use ($additionalRights): bool {
                return $userId === 42
                && in_array(
                    $right,
                    [
                        PermissionType::EXPORT->value,
                        PermissionType::REPORTS->value,
                        PermissionType::FAQS_VIEW->value,
                        ...$additionalRights,
                    ],
                    true,
                );
            });
        $permission->method('getScopeForRight')->willReturn(RightScope::unrestricted());

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

        $session ??= new Session(new MockArraySessionStorage());
        $adminLog = $this->createStub(AdminLog::class);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $adminLog, $session) {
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
    public function testExportReportReturnsCsvForAuthenticatedUserWithValidCsrf(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $token = Token::getInstance($session)->getTokenString('create-report');
        $_COOKIE['pmf-csrf-token-' . substr(md5('create-report'), 0, 10)] = $token;

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $token,
                'category' => true,
                'title' => true,
                'id' => true,
            ],
        ], JSON_THROW_ON_ERROR));

        $response = $controller->exportReport($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('text/csv', $response->headers->get('Content-Type'));
        self::assertStringContainsString('ID', (string) $response->getContent());
    }

    /**
     * Regression test: an FAQ that has neither a category relation nor any
     * change history resolves to a NULL parent category and a NULL last
     * author. Passing those NULLs to Report::sanitize()/convertEncoding()
     * raised a TypeError that bubbled out of the controller as an HTML 500,
     * which the admin UI surfaced as the opaque "No response received" error.
     *
     * @throws \Exception
     */
    public function testExportReportHandlesFaqWithoutCategoryOrLastAuthor(): void
    {
        // Seed an FAQ with no faqcategoryrelations and no faqchanges rows, so
        // the report join yields NULL for both parent category and last author.
        $this->dbHandle->query(
            'INSERT INTO faqdata '
            . '(id, lang, solution_id, revision_id, status, sticky, thema, content, author, email, updated) '
            . "VALUES (4242, 'en', 9999, 0, 'published', 0, 'A question without a last author', "
            . "'body', 'Admin', 'admin@example.org', '20240101120000')",
        );
        $this->dbHandle->query('INSERT INTO faqdata_user (record_id, user_id) VALUES (4242, -1)');

        $session = new Session(new MockArraySessionStorage());
        $token = Token::getInstance($session)->getTokenString('create-report');
        $_COOKIE['pmf-csrf-token-' . substr(md5('create-report'), 0, 10)] = $token;

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $token,
                'category' => true,
                'sub_category' => true,
                'title' => true,
                'last_modified_person' => true,
            ],
        ], JSON_THROW_ON_ERROR));

        $response = $controller->exportReport($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('text/csv', $response->headers->get('Content-Type'));
        self::assertStringContainsString('A question without a last author', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testExportFileReturnsBadRequestForUnsupportedExportType(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $token = Token::getInstance($session)->getTokenString('export');
        $_COOKIE['pmf-csrf-token-' . substr(md5('export'), 0, 10)] = $token;

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request([], [
            'pmf-csrf-token' => $token,
            'categoryId' => 1,
            'downwards' => 'false',
            'disposition' => 'inline',
            'export-type' => 'unsupported-format',
        ]);

        $response = $controller->exportFile($request);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertStringContainsString('Export not implemented!', (string) $response->getContent());
    }

    public function testExportFileReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $request = new Request([], [
            'pmf-csrf-token' => 'invalid-token',
            'categoryId' => 1,
            'downwards' => 'false',
            'disposition' => 'inline',
            'export-type' => 'json',
        ]);

        $response = $controller->exportFile($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testExportReportIncludesUrlAndVisitsWhenRequested(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $token = Token::getInstance($session)->getTokenString('create-report');
        $_COOKIE['pmf-csrf-token-' . substr(md5('create-report'), 0, 10)] = $token;

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $token,
                'category' => true,
                'sub_category' => true,
                'translations' => true,
                'language' => true,
                'id' => true,
                'sticky' => true,
                'title' => true,
                'creation_date' => true,
                'owner' => true,
                'url' => true,
                'visits' => true,
            ],
        ], JSON_THROW_ON_ERROR));

        $response = $controller->exportReport($request);
        $content = (string) $response->getContent();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('text/csv', $response->headers->get('Content-Type'));
        self::assertStringContainsString('URL,Visits', $content);
    }

    /**
     * @throws \Exception
     */
    public function testExportReportIncludesSubCategoryColumnWhenRequested(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $token = Token::getInstance($session)->getTokenString('create-report');
        $_COOKIE['pmf-csrf-token-' . substr(md5('create-report'), 0, 10)] = $token;

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $token,
                'sub_category' => true,
                'title' => true,
            ],
        ], JSON_THROW_ON_ERROR));

        $response = $controller->exportReport($request);
        $content = (string) $response->getContent();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Subcategory,Question', $content);
    }

    /**
     * @throws \Exception
     */
    public function testExportReportIncludesLastModifiedPersonColumnWhenRequested(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $token = Token::getInstance($session)->getTokenString('create-report');
        $_COOKIE['pmf-csrf-token-' . substr(md5('create-report'), 0, 10)] = $token;

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $token,
                'id' => true,
                'last_modified_person' => true,
            ],
        ], JSON_THROW_ON_ERROR));

        $response = $controller->exportReport($request);
        $content = (string) $response->getContent();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('"FAQ ID","Last author"', $content);
    }

    /**
     * @throws \Exception
     */
    public function testExportReportRendersEveryColumnForAFaqInASubcategory(): void
    {
        $this->dbHandle->query(
            'INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active)'
            . " VALUES (500, 'en', 0, 'Hardware', '', 1, -1, 1)",
        );
        $this->dbHandle->query(
            'INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active)'
            . " VALUES (501, 'en', 500, 'Printers', '', 1, -1, 1)",
        );
        $this->dbHandle->query(
            'INSERT INTO faqdata '
            . '(id, lang, solution_id, revision_id, status, sticky, thema, content, author, email, updated) '
            . "VALUES (4243, 'en', 9998, 0, 'published', 1, 'Why does the printer jam?', "
            . "'body', 'Report Author', 'author@example.org', '20240102030405')",
        );
        $this->dbHandle->query('INSERT INTO faqdata_user (record_id, user_id) VALUES (4243, -1)');
        $this->dbHandle->query(
            'INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang)'
            . " VALUES (501, 'en', 4243, 'en')",
        );
        $this->grantCategoryAccess($this->dbHandle, 501);
        $this->dbHandle->query(
            "INSERT INTO faqvisits (id, lang, visits, last_visit) VALUES (4243, 'en', 77, 1704164645)",
        );
        $this->dbHandle->query(
            'INSERT INTO faqchanges (id, beitrag, lang, revision_id, usr, datum, what)'
            . " VALUES (4243, 4243, 'en', 0, 1, 1704164645, 'created')",
        );

        $session = new Session(new MockArraySessionStorage());
        $token = Token::getInstance($session)->getTokenString('create-report');
        $_COOKIE['pmf-csrf-token-' . substr(md5('create-report'), 0, 10)] = $token;

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $token,
                'category' => true,
                'sub_category' => true,
                'translations' => true,
                'language' => true,
                'id' => true,
                'sticky' => true,
                'title' => true,
                'creation_date' => true,
                'owner' => true,
                'last_modified_person' => true,
                'url' => true,
                'visits' => true,
            ],
        ], JSON_THROW_ON_ERROR));

        $response = $controller->exportReport($request);
        $content = (string) $response->getContent();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $lines = array_values(array_filter(explode("\n", $content)));
        self::assertCount(2, $lines, $content);
        $row = str_getcsv($lines[1], ',', '"', '\\');

        // Category name, its parent id, the "n/a" sub-category marker and the sub-category name.
        self::assertSame(['Printers', '500', 'n/a', 'Printers'], array_slice($row, 0, 4));
        self::assertContains('4243', $row);
        self::assertContains('1', $row, 'sticky flag');
        self::assertContains('Why does the printer jam?', $row);
        self::assertContains('Report Author', $row);
        self::assertContains('77', $row, 'visits');
        self::assertContains('2024-01-02 03:04', $row);
        $url = array_values(array_filter($row, static fn(string $value): bool => str_contains($value, '/content/')));
        self::assertCount(1, $url);
        self::assertStringEndsWith('/content/501/4243/en/why-does-the-printer-jam.html', $url[0]);
    }

    /**
     * @throws \Exception
     */
    public function testExportFileStreamsAJsonExport(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $token = Token::getInstance($session)->getTokenString('export');
        $_COOKIE['pmf-csrf-token-' . substr(md5('export'), 0, 10)] = $token;

        $faq = $this->createStub(Faq::class);
        $faq->method('get')->willReturn([]);
        $controller = new ExportController($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->exportFile(
            new Request([], [
                'pmf-csrf-token' => $token,
                'categoryId' => 0,
                'downwards' => 'true',
                'disposition' => 'inline',
                'export-type' => 'json',
            ]),
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        self::assertJson((string) $response->getContent());
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('export'), 0, 10)]);
    }

    /**
     * @throws \Exception
     */
    public function testExportFileDefaultsToAnAttachmentDisposition(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $token = Token::getInstance($session)->getTokenString('export');
        $_COOKIE['pmf-csrf-token-' . substr(md5('export'), 0, 10)] = $token;

        $faq = $this->createStub(Faq::class);
        $faq->method('get')->willReturn([]);
        $controller = new ExportController($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->exportFile(
            new Request([], [
                'pmf-csrf-token' => $token,
                'categoryId' => 0,
                'export-type' => 'json',
            ]),
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringStartsWith('attachment', (string) $response->headers->get('Content-Disposition'));
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('export'), 0, 10)]);
    }

    /**
     * @throws \Exception
     */
    public function testExportReportReturnsInternalServerErrorWhenTheReportCannotBeBuilt(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $token = Token::getInstance($session)->getTokenString('create-report');
        $_COOKIE['pmf-csrf-token-' . substr(md5('create-report'), 0, 10)] = $token;

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        // The report data is read lazily; a lost database connection surfaces while building it.
        self::assertTrue($this->dbHandle->close());

        $response = $controller->exportReport(new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $token,
                'title' => true,
            ],
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame('There is no open database connection.', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testExportReportReturnsBadRequestWithoutADataObject(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->exportReport(new Request([], [], [], [], [], [], json_encode([
            'data' => 'not-an-object',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('The request body must contain a data object.', $payload['error']);
    }

    private function seedReportFaq(int $faqId, string $question, int $userId = -1, string $status = 'published'): void
    {
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqdata '
            . '(id, lang, solution_id, revision_id, status, sticky, thema, content, author, email, updated) '
            . "VALUES (%d, 'en', %d, 0, '%s', 0, '%s', 'body', 'Admin', 'admin@example.org', '20240101120000')",
            $faqId,
            $faqId,
            $status,
            $question,
        ));
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqdata_user (record_id, user_id) VALUES (%d, %d)',
            $faqId,
            $userId,
        ));
        // The category is open to everyone, so the record ACL and the status decide.
        $this->placeFaqInPublicCategory($this->dbHandle, $faqId);
    }

    /**
     * @param list<string> $additionalRights
     * @throws \Exception
     */
    private function requestTitleReport(array $additionalRights = []): string
    {
        $session = new Session(new MockArraySessionStorage());
        $token = Token::getInstance($session)->getTokenString('create-report');
        $_COOKIE['pmf-csrf-token-' . substr(md5('create-report'), 0, 10)] = $token;

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session, $additionalRights));

        $response = $controller->exportReport(new Request([], [], [], [], [], [], json_encode([
            'data' => [
                'pmf-csrf-token' => $token,
                'title' => true,
            ],
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        return (string) $response->getContent();
    }

    /**
     * @throws \Exception
     */
    public function testExportReportOmitsFaqsRestrictedToAnotherUser(): void
    {
        $this->seedReportFaq(5001, 'Open to everyone');
        $this->seedReportFaq(5002, 'Restricted to somebody else', userId: 4);

        $content = $this->requestTitleReport();

        self::assertStringContainsString('Open to everyone', $content);
        self::assertStringNotContainsString('Restricted to somebody else', $content);
    }

    /**
     * @throws \Exception
     */
    public function testExportReportOmitsUnpublishedFaqsWithoutThePublishRight(): void
    {
        $this->seedReportFaq(5001, 'Already published');
        $this->seedReportFaq(5002, 'Still in review', status: 'review');

        $content = $this->requestTitleReport();

        self::assertStringContainsString('Already published', $content);
        self::assertStringNotContainsString('Still in review', $content);
    }

    /**
     * @throws \Exception
     */
    public function testExportReportIncludesUnpublishedFaqsWithThePublishRight(): void
    {
        $this->seedReportFaq(5002, 'Still in review', status: 'review');

        $content = $this->requestTitleReport([PermissionType::FAQ_PUBLISH->value]);

        self::assertStringContainsString('Still in review', $content);
    }

    /**
     * @throws \Exception
     */
    public function testExportFileBindsTheRequesterToTheExportedFaqs(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $token = Token::getInstance($session)->getTokenString('export');
        $_COOKIE['pmf-csrf-token-' . substr(md5('export'), 0, 10)] = $token;

        $faq = $this->createMock(Faq::class);
        $faq->expects($this->once())->method('setUser')->with(42)->willReturnSelf();
        $faq->expects($this->once())->method('setGroups')->with([-1])->willReturnSelf();
        $faq->method('get')->willReturn([]);
        $controller = new ExportController($faq);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->exportFile(
            new Request([], [
                'pmf-csrf-token' => $token,
                'categoryId' => 0,
                'export-type' => 'json',
            ]),
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('create-report'), 0, 10)]);
    }
}
