<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\EventListener\AccessControlListener;
use phpMyFAQ\Helper\RegistrationHelper;
use phpMyFAQ\Language;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Strings;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(RegistrationController::class)]
#[UsesClass(AccessControlListener::class)]
#[UsesNamespace('phpMyFAQ')]
class RegistrationControllerTest extends TestCase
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

        $this->configuration = $this->createConfiguration();
        $language = new Language($this->configuration, $this->createStub(Session::class));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_X_PMF_TOKEN']);
        parent::tearDown();
    }

    private function createConfiguration(): Configuration
    {
        return $this->createTestConfiguration();
    }

    /**
     * A container whose installation has an API client token and whose current user is a guest.
     */
    private function createContainerWithApiClientToken(): ContainerInterface
    {
        $this->configuration->set('api.apiClientToken', bin2hex(random_bytes(16)));

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(false);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(fn(string $id): mixed => match ($id) {
                'phpmyfaq.configuration' => $this->configuration,
                'phpmyfaq.user.current_user' => $currentUser,
                default => null,
            });

        return $container;
    }

    /**
     * @throws Exception
     * @throws TransportExceptionInterface
     * @throws \JsonException
     */
    public function testCreateReturnsJsonResponse(): void
    {
        $requestData = json_encode([
            'username' => 'testuser',
            'fullname' => 'Test User',
            'email' => 'test@example.com',
            'is-visible' => 'false',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new RegistrationController();

        $this->expectException(\Exception::class);
        $controller->create($request);
    }

    /**
     * @throws Exception
     * @throws TransportExceptionInterface
     * @throws \JsonException
     */
    public function testCreateRequiresValidToken(): void
    {
        $requestData = json_encode([
            'username' => 'testuser',
            'fullname' => 'Test User',
            'email' => 'test@example.com',
            'is-visible' => 'false',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new RegistrationController();
        $container = $this->createContainerWithApiClientToken();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'create', $container, $request);
    }

    /**
     * @throws TransportExceptionInterface
     * @throws Exception
     * @throws \JsonException
     */
    public function testCreateWithOnlyAUsernameIsRejectedWithoutTheApiClientToken(): void
    {
        $requestData = json_encode([
            'username' => 'testuser',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new RegistrationController();
        $container = $this->createContainerWithApiClientToken();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'create', $container, $request);
    }

    /**
     * @throws TransportExceptionInterface
     * @throws Exception
     * @throws \JsonException
     */
    public function testCreateValidatesEmailFormat(): void
    {
        $requestData = json_encode([
            'username' => 'testuser',
            'fullname' => 'Test User',
            'email' => 'invalid-email',
            'is-visible' => 'false',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new RegistrationController();

        $this->expectException(\Exception::class);
        $controller->create($request);
    }

    /**
     * @throws TransportExceptionInterface
     * @throws Exception
     * @throws \JsonException
     */
    public function testCreateWithInvalidJsonThrowsException(): void
    {
        $requestData = 'invalid json';

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new RegistrationController();

        $this->expectException(\Exception::class);
        $controller->create($request);
    }

    /**
     * @throws Exception
     * @throws TransportExceptionInterface
     * @throws \JsonException
     */
    public function testCreateWithMissingUsernameIsRejectedWithoutTheApiClientToken(): void
    {
        $requestData = json_encode([
            'fullname' => 'Test User',
            'email' => 'test@example.com',
            'is-visible' => 'false',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new RegistrationController();
        $container = $this->createContainerWithApiClientToken();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'create', $container, $request);
    }

    /**
     * @throws TransportExceptionInterface
     * @throws Exception
     * @throws \JsonException
     */
    public function testCreateWithMissingFullnameIsRejectedWithoutTheApiClientToken(): void
    {
        $requestData = json_encode([
            'username' => 'testuser',
            'email' => 'test@example.com',
            'is-visible' => 'false',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new RegistrationController();
        $container = $this->createContainerWithApiClientToken();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'create', $container, $request);
    }

    /**
     * @throws Exception
     * @throws TransportExceptionInterface
     * @throws \JsonException
     */
    public function testCreateWithMissingEmailIsRejectedWithoutTheApiClientToken(): void
    {
        $requestData = json_encode([
            'username' => 'testuser',
            'fullname' => 'Test User',
            'is-visible' => 'false',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new RegistrationController();
        $container = $this->createContainerWithApiClientToken();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'create', $container, $request);
    }

    public function testCreateWithMissingIsVisible(): void
    {
        $requestData = json_encode([
            'username' => 'testuser',
            'fullname' => 'Test User',
            'email' => 'test@example.com',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new RegistrationController();

        $this->expectException(\Exception::class);
        $controller->create($request);
    }

    /**
     * @throws Exception
     * @throws TransportExceptionInterface
     * @throws \JsonException
     */
    public function testCreateWithEmptyUsernameIsRejectedWithoutTheApiClientToken(): void
    {
        $requestData = json_encode([
            'username' => '',
            'fullname' => 'Test User',
            'email' => 'test@example.com',
            'is-visible' => 'false',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new RegistrationController();
        $container = $this->createContainerWithApiClientToken();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'create', $container, $request);
    }

    /**
     * @throws Exception
     * @throws TransportExceptionInterface
     * @throws \JsonException
     */
    public function testCreateWithEmptyFullnameIsRejectedWithoutTheApiClientToken(): void
    {
        $requestData = json_encode([
            'username' => 'testuser',
            'fullname' => '',
            'email' => 'test@example.com',
            'is-visible' => 'false',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new RegistrationController();
        $container = $this->createContainerWithApiClientToken();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'create', $container, $request);
    }

    /**
     * @throws TransportExceptionInterface
     * @throws Exception
     * @throws \JsonException
     */
    public function testCreateWithEmptyEmailIsRejectedWithoutTheApiClientToken(): void
    {
        $requestData = json_encode([
            'username' => 'testuser',
            'fullname' => 'Test User',
            'email' => '',
            'is-visible' => 'false',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new RegistrationController();
        $container = $this->createContainerWithApiClientToken();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'create', $container, $request);
    }

    /**
     * @throws TransportExceptionInterface
     * @throws Exception
     * @throws \JsonException
     * @throws \PHPUnit\Framework\MockObject\Exception
     */
    public function testCreateReturnsCreatedWhenTokenAndPayloadAreValid(): void
    {
        $token = bin2hex(random_bytes(16));
        $this->configuration->set('api.apiClientToken', $token);
        $_SERVER['HTTP_X_PMF_TOKEN'] = $token;

        $helper = $this->createMock(RegistrationHelper::class);
        $helper->expects($this->once())->method('isDomainAllowed')->with('grace@example.org')->willReturn(true);
        $helper
            ->expects($this->once())
            ->method('createUser')
            ->with('grace', 'Grace Hopper', 'grace@example.org', false)
            ->willReturn(['registered' => true, 'success' => 'User created.']);

        $request = new Request([], [], [], [], [], [], json_encode([
            'username' => 'grace',
            'fullname' => 'Grace Hopper',
            'email' => 'grace@example.org',
            'is-visible' => false,
        ], JSON_THROW_ON_ERROR));

        $controller = new RegistrationController();
        $controller->setRegistrationHelperFactory(static fn() => $helper);

        $response = $controller->create($request);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertStringContainsString('"registered":true', (string) $response->getContent());
    }

    /**
     * @throws TransportExceptionInterface
     * @throws Exception
     * @throws \JsonException
     */
    public function testCreateRejectsJsonBodyThatIsNotAnObject(): void
    {
        $token = bin2hex(random_bytes(16));
        $this->configuration->set('api.apiClientToken', $token);
        $_SERVER['HTTP_X_PMF_TOKEN'] = $token;

        $request = new Request([], [], [], [], [], [], '["grace", "Grace Hopper"]');
        $controller = new RegistrationController();

        $response = $controller->create($request);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(
            ['registered' => false, 'error' => 'The request body must be a JSON object.'],
            json_decode((string) $response->getContent(), true),
        );
    }

    /**
     * @throws TransportExceptionInterface
     * @throws Exception
     * @throws \JsonException
     */
    public function testCreateReturnsForbiddenWhenRegistrationIsDisabled(): void
    {
        $token = bin2hex(random_bytes(16));
        $this->configuration->set('api.apiClientToken', $token);
        $_SERVER['HTTP_X_PMF_TOKEN'] = $token;

        $this->configuration->set('security.enableRegistration', 'false');

        $request = new Request([], [], [], [], [], [], json_encode([
            'username' => 'regbypass',
            'fullname' => 'Reg Bypass',
            'email' => 'regbypass@example.com',
            'is-visible' => false,
        ], JSON_THROW_ON_ERROR));

        $controller = new RegistrationController();

        try {
            $response = $controller->create($request);
        } finally {
            $this->configuration->set('security.enableRegistration', 'true');
        }

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('User registration is disabled', (string) $response->getContent());
    }
}
