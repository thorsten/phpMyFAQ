<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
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
#[CoversClass(FormController::class)]
#[UsesNamespace('phpMyFAQ')]
class FormControllerTest extends TestCase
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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-form-controller-');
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
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('activate-input'), 0, 10)]);
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('require-input'), 0, 10)]);
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('edit-translation'), 0, 10)]);
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('delete-translation'), 0, 10)]);
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('add-translation'), 0, 10)]);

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

    private function createAuthenticatedContainer(?Configuration $configuration = null): ContainerInterface
    {
        $configuration ??= $this->configuration;

        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => (
                    $userId === 42
                    && $right === PermissionType::FORMS_EDIT->value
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
            ->willReturnCallback(static function (string $id) use ($configuration, $currentUser, $session) {
                return match ($id) {
                    'phpmyfaq.configuration' => $configuration,
                    'phpmyfaq.user.current_user' => $currentUser,
                    'session' => $session,
                    default => null,
                };
            });

        return $container;
    }

    /**
     * A configuration whose database driver fails every query, so the Forms layer throws.
     */
    private function createConfigurationWithFailingDatabase(): Configuration
    {
        $database = $this->createStub(DatabaseDriver::class);
        $database->method('escape')->willReturnArgument(0);
        $database->method('query')->willThrowException(new Exception('The forms table is unavailable.'));

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($database);
        $configuration->method('getTemplateSet')->willReturn('default');

        return $configuration;
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function failingFormActionProvider(): iterable
    {
        yield 'activateInput' => [
            'activateInput',
            'activate-input',
            ['formid' => 1, 'inputid' => 1, 'checked' => true],
        ];
        yield 'setInputAsRequired' => [
            'setInputAsRequired',
            'require-input',
            ['formid' => 1, 'inputid' => 1, 'checked' => true],
        ];
        yield 'editTranslation' => [
            'editTranslation',
            'edit-translation',
            ['formId' => 1, 'inputId' => 1, 'lang' => 'en', 'label' => 'Updated label'],
        ];
        yield 'deleteTranslation' => [
            'deleteTranslation',
            'delete-translation',
            ['formId' => 1, 'inputId' => 1, 'lang' => 'de'],
        ];
        yield 'addTranslation' => [
            'addTranslation',
            'add-translation',
            ['formId' => 1, 'inputId' => 1, 'lang' => 'Deutsch', 'translation' => 'Beispiel'],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @throws \Exception
     */
    #[DataProvider('failingFormActionProvider')]
    public function testActionReturnsBadRequestWhenTheFormsLayerThrows(
        string $method,
        string $csrfPage,
        array $payload,
    ): void {
        $container = $this->createAuthenticatedContainer($this->createConfigurationWithFailingDatabase());
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, $csrfPage);

        $controller = new FormController();
        $controller->setContainer($container);

        $request = new Request([], [], [], [], [], [], json_encode(['csrf' => $token] + $payload, JSON_THROW_ON_ERROR));

        $response = $controller->{$method}($request);
        self::assertInstanceOf(Response::class, $response);
        $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(['error' => 'The forms table is unavailable.'], $body);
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
    public function testActivateInputRequiresAuthentication(): void
    {
        $requestData = json_encode(['csrf' => 'test-token', 'formid' => 1, 'inputid' => 1, 'checked' => 1]);
        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new FormController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'activateInput', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testSetInputAsRequiredRequiresAuthentication(): void
    {
        $requestData = json_encode(['csrf' => 'test-token', 'formid' => 1, 'inputid' => 1, 'checked' => 1]);
        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new FormController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'setInputAsRequired', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testEditTranslationRequiresAuthentication(): void
    {
        $requestData = json_encode([
            'csrf' => 'test-token',
            'formId' => 1,
            'inputId' => 1,
            'lang' => 'en',
            'label' => 'Test',
        ]);
        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new FormController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'editTranslation', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteTranslationRequiresAuthentication(): void
    {
        $requestData = json_encode(['csrf' => 'test-token', 'formId' => 1, 'inputId' => 1, 'lang' => 'en']);
        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new FormController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'deleteTranslation', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testAddTranslationRequiresAuthentication(): void
    {
        $requestData = json_encode([
            'csrf' => 'test-token',
            'formId' => 1,
            'inputId' => 1,
            'lang' => 'en',
            'translation' => 'Test',
        ]);
        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new FormController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'addTranslation', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testActivateInputWithInvalidJsonThrowsException(): void
    {
        $request = new Request([], [], [], [], [], [], 'invalid json');
        $controller = new FormController();

        $this->expectException(\Exception::class);
        $controller->activateInput($request);
    }

    /**
     * @throws \Exception
     */
    public function testActivateInputWithMissingCsrfTokenThrowsException(): void
    {
        $requestData = json_encode(['formid' => 1, 'inputid' => 1, 'checked' => 1]);
        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new FormController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'activateInput', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testActivateInputReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
            'formid' => 1,
            'inputid' => 1,
            'checked' => 1,
        ], JSON_THROW_ON_ERROR));
        $controller = new FormController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->activateInput($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testSetInputAsRequiredReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
            'formid' => 1,
            'inputid' => 1,
            'checked' => 1,
        ], JSON_THROW_ON_ERROR));
        $controller = new FormController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->setInputAsRequired($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testEditTranslationReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
            'formId' => 1,
            'inputId' => 1,
            'lang' => 'en',
            'label' => 'Test',
        ], JSON_THROW_ON_ERROR));
        $controller = new FormController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->editTranslation($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteTranslationReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
            'formId' => 1,
            'inputId' => 1,
            'lang' => 'en',
        ], JSON_THROW_ON_ERROR));
        $controller = new FormController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->deleteTranslation($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testAddTranslationReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
            'formId' => 1,
            'inputId' => 1,
            'lang' => 'en',
            'translation' => 'Test',
        ], JSON_THROW_ON_ERROR));
        $controller = new FormController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->addTranslation($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testActivateInputReturnsSuccessForValidCsrfWhenAuthenticated(): void
    {
        $controller = new FormController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'activate-input');
        $controller->setContainer($container);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'formid' => 1,
            'inputid' => 1,
            'checked' => 1,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->activateInput($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('msgEditFormsSuccessful'), $payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testSetInputAsRequiredReturnsSuccessForValidCsrfWhenAuthenticated(): void
    {
        $controller = new FormController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'require-input');
        $controller->setContainer($container);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'formid' => 1,
            'inputid' => 1,
            'checked' => 1,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->setInputAsRequired($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('msgEditFormsSuccessful'), $payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testEditTranslationReturnsSuccessForValidCsrfWhenAuthenticated(): void
    {
        $controller = new FormController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'edit-translation');
        $controller->setContainer($container);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'formId' => 1,
            'inputId' => 1,
            'lang' => 'en',
            'label' => 'Updated label',
        ], JSON_THROW_ON_ERROR));

        $response = $controller->editTranslation($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('msgFormsEditTranslationSuccessful'), $payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteTranslationReturnsSuccessForValidCsrfWhenAuthenticated(): void
    {
        $controller = new FormController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'delete-translation');
        $controller->setContainer($container);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'formId' => 1,
            'inputId' => 1,
            'lang' => 'de',
        ], JSON_THROW_ON_ERROR));

        $response = $controller->deleteTranslation($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('msgFormsDeleteTranslationSuccessful'), $payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testAddTranslationReturnsSuccessForValidCsrfWhenAuthenticated(): void
    {
        $controller = new FormController();
        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'add-translation');
        $controller->setContainer($container);

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'formId' => 1,
            'inputId' => 1,
            'lang' => 'Deutsch',
            'translation' => 'Beispiel',
        ], JSON_THROW_ON_ERROR));

        $response = $controller->addTranslation($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('msgFormsAddTranslationSuccessful'), $payload['success']);
    }
}
