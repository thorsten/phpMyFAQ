<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Http\UrlSafetyValidator;
use phpMyFAQ\Language;
use phpMyFAQ\Queue\QueueStatus;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\System;
use phpMyFAQ\Template\ThemeManager;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use phpMyFAQ\User;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(ConfigurationTabController::class)]
#[UsesNamespace('phpMyFAQ')]
final class ConfigurationTabControllerTest extends TestCase
{
    use AccessControlTestTrait;

    private Configuration $configuration;
    private Sqlite3 $dbHandle;
    private string $databasePath;

    /** @var list<string> */
    private array $temporaryFiles = [];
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

        if (!defined('PMF_LANGUAGE_DIR')) {
            define('PMF_LANGUAGE_DIR', PMF_TRANSLATION_DIR);
        }

        $configurationReflection = new \ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $this->previousConfiguration = $configurationProperty->getValue();
        $configurationProperty->setValue(null, null);

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-config-tab-controller-');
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

        foreach ($this->temporaryFiles as $temporaryFile) {
            if (is_file($temporaryFile)) {
                unlink($temporaryFile);
            }
        }

        $this->temporaryFiles = [];

        parent::tearDown();
    }

    private function createSystemStub(bool $isMasterInstance = true): System
    {
        $system = $this->createStub(System::class);
        $system->method('isMasterInstance')->willReturn($isMasterInstance);

        return $system;
    }

    private function createController(bool $isMasterInstance = true): ConfigurationTabController
    {
        return new ConfigurationTabController(
            $this->createStub(Language::class),
            $this->createSystemStub($isMasterInstance),
            $this->createStub(ThemeManager::class),
            $this->createStub(QueueStatus::class),
        );
    }

    private function createControllerWithUrlValidator(UrlSafetyValidator $validator): ConfigurationTabController
    {
        return new ConfigurationTabController(
            $this->createStub(Language::class),
            $this->createSystemStub(),
            $this->createStub(ThemeManager::class),
            $this->createStub(QueueStatus::class),
            $validator,
        );
    }

    private function createControllerWithThemeManager(ThemeManager $themeManager): ConfigurationTabController
    {
        return new ConfigurationTabController(
            $this->createStub(Language::class),
            $this->createSystemStub(),
            $themeManager,
            $this->createStub(QueueStatus::class),
        );
    }

    private function createControllerWithLanguage(?Language $language = null): ConfigurationTabController
    {
        return new ConfigurationTabController(
            $language ?? $this->createStub(Language::class),
            $this->createSystemStub(),
            $this->createStub(ThemeManager::class),
            $this->createStub(QueueStatus::class),
        );
    }

    /**
     * @throws \Exception
     */
    public function testListRequiresAuthentication(): void
    {
        $request = new Request([], [], ['mode' => 'security']);
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'list', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testUploadThemeRequiresAuthentication(): void
    {
        $request = new Request();
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'uploadTheme', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testSaveRequiresAuthentication(): void
    {
        $request = new Request([], ['pmf-csrf-token' => 'test-token']);
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'save', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testTranslationsRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'translations', $this->createGuestContainer(), new Request());
        $controller->translations();
    }

    /**
     * @throws \Exception
     */
    public function testTemplatesRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'templates', $this->createGuestContainer(), new Request());
        $controller->templates();
    }

    /**
     * @throws \Exception
     */
    public function testUploadThemeReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->uploadTheme(new Request());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testListReturnsRenderedConfigurationTabForAuthenticatedUser(): void
    {
        $language = $this->createStub(Language::class);
        $language->method('setLanguageByAcceptLanguage')->willReturn('en');

        $controller = $this->createControllerWithLanguage($language);
        $controller->setContainer($this->createAuthenticatedContainer());

        $request = new Request([], [], ['mode' => 'security']);
        $response = $controller->list($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('security.enableLoginOnly', (string) $response->getContent());
        self::assertStringContainsString('data-config-key="security.permLevel"', (string) $response->getContent());
    }

    /**
     * The generic list never shows a plugin setting, whatever tab is asked for.
     *
     * @throws \Exception
     */
    public function testListShowsNoPluginSetting(): void
    {
        $this->configuration->delete('plugin.demo.secret');
        $this->configuration->add('plugin.demo.secret', 'TOPSECRET-PLUGIN-VALUE');
        $language = $this->createStub(Language::class);
        $language->method('setLanguageByAcceptLanguage')->willReturn('en');

        $controller = $this->createControllerWithLanguage($language);
        $controller->setContainer($this->createAuthenticatedContainer());

        foreach (['plugin', 'main', 'security', 'records'] as $mode) {
            $content = (string) $controller->list(new Request([], [], ['mode' => $mode]))->getContent();

            self::assertStringNotContainsString('TOPSECRET-PLUGIN-VALUE', $content, $mode);
            self::assertStringNotContainsString('plugin.demo', $content, $mode);
        }

        $this->configuration->delete('plugin.demo.secret');
    }

    /**
     * @throws \Exception
     */
    public function testListReturnsRenderedKeycloakConfigurationTabForAuthenticatedUser(): void
    {
        $language = $this->createStub(Language::class);
        $language->method('setLanguageByAcceptLanguage')->willReturn('en');

        $controller = $this->createControllerWithLanguage($language);
        $controller->setContainer($this->createAuthenticatedContainer());

        $request = new Request([], [], ['mode' => 'keycloak']);
        $response = $controller->list($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('data-config-key="keycloak.enable"', (string) $response->getContent());
        self::assertStringContainsString('data-config-key="keycloak.clientId"', (string) $response->getContent());
        self::assertStringContainsString(
            'data-config-key="keycloak.groupSyncOnLogin"',
            (string) $response->getContent(),
        );
        self::assertStringContainsString('data-config-key="keycloak.groupMapping"', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testListReturnsRenderedOidcConfigurationTabForAuthenticatedUser(): void
    {
        $language = $this->createStub(Language::class);
        $language->method('setLanguageByAcceptLanguage')->willReturn('en');

        $controller = $this->createControllerWithLanguage($language);
        $controller->setContainer($this->createAuthenticatedContainer());

        $request = new Request([], [], ['mode' => 'oidc']);
        $response = $controller->list($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString(
            '<h4 class="h4 pt-2 pb-1 mb-4 border-bottom">OpenID Connect</h4>',
            (string) $response->getContent(),
        );
        self::assertStringNotContainsString('>oidc</h4>', (string) $response->getContent());
        self::assertStringContainsString('data-config-key="oidc.enable"', (string) $response->getContent());
        self::assertStringContainsString('data-config-key="oidc.discoveryUrl"', (string) $response->getContent());
        self::assertStringContainsString('data-config-key="oidc.groupsClaim"', (string) $response->getContent());
        self::assertStringNotContainsString('data-config-key="oauth2.', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testSaveReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->save(new Request([], ['pmf-csrf-token' => 'invalid-token']));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testTemplatesReturnsAvailableTemplatesForAuthenticatedUser(): void
    {
        $system = $this->createStub(System::class);
        $system
            ->method('getAvailableTemplates')
            ->willReturn([
                'default' => true,
                'plain' => false,
            ]);

        $controller = new ConfigurationTabController(
            $this->createStub(Language::class),
            $system,
            $this->createStub(ThemeManager::class),
            $this->createStub(QueueStatus::class),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->templates();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('<option selected>default</option>', (string) $response->getContent());
        self::assertStringContainsString('<option>plain</option>', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testTranslationsReturnsLanguageOptionsForAuthenticatedUser(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->translations();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('<option', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    #[DataProvider('helperEndpointProvider')]
    public function testHelperEndpointsReturnRenderedOptionMarkup(
        string $method,
        string $currentValue,
        string $expectedContent,
    ): void {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->$method(new Request([], [], ['current' => $currentValue]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString($expectedContent, (string) $response->getContent());
    }

    public static function helperEndpointProvider(): array
    {
        return [
            'faqs sorting key' => ['faqsSortingKey', 'visits', 'value="visits" selected'],
            'faqs sorting order' => ['faqsSortingOrder', 'DESC', 'value="DESC" selected'],
            'faqs sorting popular' => ['faqsSortingPopular', 'visits', 'value="visits"'],
            'permission level' => ['permLevel', 'medium', 'value="medium" selected'],
            'release environment' => ['releaseEnvironment', 'nightly', 'value="nightly" selected'],
            'search relevance' => [
                'searchRelevance',
                'thema,content,keywords',
                'value="thema,content,keywords"',
            ],
            'seo metatags' => ['seoMetaTags', 'index, follow', '<option selected>index, follow</option>'],
            'translation provider' => ['translationProvider', 'google', 'value="google"'],
            'mail provider' => ['mailProvider', 'smtp', 'value="smtp" selected'],
            'layout mode' => ['layoutMode', 'dark', 'value="dark" selected'],
            'force layout mode' => ['forceLayoutMode', 'light', 'value="light" selected'],
            'cache adapter' => ['cacheAdapter', 'redis', 'value="redis" selected'],
        ];
    }

    private function createAuthenticatedContainer(?Session $session = null): ContainerInterface
    {
        return $this->createAuthenticatedContainerWithAdminLog($this->createStub(AdminLog::class), $session);
    }

    private function createAuthenticatedContainerWithAdminLog(
        AdminLog $adminLog,
        ?Session $session = null,
    ): ContainerInterface {
        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => (
                    $userId === 42
                    && $right === PermissionType::CONFIGURATION_EDIT->value
                ),
            );

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

        $session ??= new Session(new MockArraySessionStorage());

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
    public function testUploadThemeReturnsBadRequestForMissingFileWithValidCsrf(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('theme-manager');
        $this->setCsrfCookie('theme-manager', $csrfToken);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request([], ['theme-csrf-token' => $csrfToken]);
        $response = $controller->uploadTheme($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('No valid ZIP file uploaded.', $payload['error']);
        $this->removeCsrfCookie('theme-manager');
    }

    /**
     * @throws \Exception
     */
    public function testUploadThemeReturnsSuccessForValidZipUpload(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('theme-manager');
        $this->setCsrfCookie('theme-manager', $csrfToken);

        $archive = tempnam(sys_get_temp_dir(), 'pmf-theme-');
        self::assertNotFalse($archive);
        $this->temporaryFiles[] = $archive;
        file_put_contents($archive, 'zip-placeholder');
        $uploadedFile = new UploadedFile($archive, 'my-theme.zip', 'application/zip', null, true);

        $themeManager = $this->createMock(ThemeManager::class);
        $themeManager
            ->expects($this->once())
            ->method('uploadTheme')
            ->with('custom-theme', $uploadedFile->getPathname())
            ->willReturn(5);

        $controller = $this->createControllerWithThemeManager($themeManager);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request(
            [],
            ['theme-csrf-token' => $csrfToken, 'themeName' => 'custom-theme'],
            [],
            [],
            ['themeArchive' => $uploadedFile],
        );
        $response = $controller->uploadTheme($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('Theme "custom-theme" uploaded (5 files).', $payload['success']);
        $this->removeCsrfCookie('theme-manager');
    }

    /**
     * @throws \Exception
     */
    public function testUploadThemeReturnsBadRequestWhenThemeManagerThrows(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('theme-manager');
        $this->setCsrfCookie('theme-manager', $csrfToken);

        $archive = tempnam(sys_get_temp_dir(), 'pmf-theme-');
        self::assertNotFalse($archive);
        $this->temporaryFiles[] = $archive;
        file_put_contents($archive, 'zip-placeholder');
        $uploadedFile = new UploadedFile($archive, 'broken-theme.zip', 'application/zip', null, true);

        $themeManager = $this->createMock(ThemeManager::class);
        $themeManager
            ->expects($this->once())
            ->method('uploadTheme')
            ->willThrowException(new \RuntimeException('Theme archive invalid.'));

        $controller = $this->createControllerWithThemeManager($themeManager);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request(
            [],
            ['theme-csrf-token' => $csrfToken, 'themeName' => 'broken-theme'],
            [],
            [],
            ['themeArchive' => $uploadedFile],
        );
        $response = $controller->uploadTheme($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Theme archive invalid.', $payload['error']);
        $this->removeCsrfCookie('theme-manager');
    }

    /**
     * @throws \Exception
     */
    public function testSaveReturnsSuccessWithValidCsrfAndMinimalPayload(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'availableFields' => json_encode([], JSON_THROW_ON_ERROR),
            'edit' => [],
        ]);

        $response = $controller->save($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
        $this->removeCsrfCookie('configuration');
    }

    /**
     * @return array<string, array{string, bool, bool}>
     */
    public static function mailQueueWarningCases(): array
    {
        return [
            'queue on, no runner' => ['true', false, true],
            'queue on, active runner' => ['true', true, false],
            'queue off, no runner' => ['false', false, false],
        ];
    }

    /**
     * @throws \Exception
     */
    #[DataProvider('mailQueueWarningCases')]
    public function testSaveWarnsOnlyWhenTheMailQueueHasNoRunner(
        string $useQueue,
        bool $hasActiveRunner,
        bool $expectWarning,
    ): void {
        // The stored value is the opposite of the submitted one: the warning must follow the saved value.
        $this->configuration->set('mail.useQueue', $useQueue === 'true' ? 'false' : 'true');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        $queueStatus = $this->createStub(QueueStatus::class);
        $queueStatus->method('hasActiveRunner')->willReturn($hasActiveRunner);

        $controller = new ConfigurationTabController(
            $this->createStub(Language::class),
            $this->createSystemStub(),
            $this->createStub(ThemeManager::class),
            $queueStatus,
        );
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->save(new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'availableFields' => json_encode(['mail.useQueue'], JSON_THROW_ON_ERROR),
            'edit' => ['mail.useQueue' => $useQueue],
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame($expectWarning ? Translation::get(key: 'msgQueueNoRunnerForMail') : null, $payload['warning']);
        $this->removeCsrfCookie('configuration');
    }

    /**
     * A tenant admin must not be able to repoint the shared Redis configuration storage:
     * every storage.* key is dropped from the payload on a non-master instance.
     *
     * @throws \Exception
     */
    public function testSaveIgnoresStorageKeysOnTenantInstance(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        $controller = $this->createController(isMasterInstance: false);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $originalPrefix = $this->configuration->get('storage.redisPrefix');
        $originalDsn = $this->configuration->get('storage.redisDsn');

        $values = [
            'storage.useRedisForConfiguration' => 'true',
            'storage.redisDsn' => 'tcp://redis:6379?database=1',
            'storage.redisPrefix' => 'pmf:config:',
            'main.titleFAQ' => 'Tenant title',
        ];

        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'availableFields' => json_encode(array_keys($values), JSON_THROW_ON_ERROR),
            'edit' => $values,
        ]);

        $response = $controller->save($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('Tenant title', $this->configuration->get('main.titleFAQ'));
        self::assertSame($originalPrefix, $this->configuration->get('storage.redisPrefix'));
        self::assertSame($originalDsn, $this->configuration->get('storage.redisDsn'));
        self::assertNotTrue($this->configuration->get('storage.useRedisForConfiguration'));
        $this->removeCsrfCookie('configuration');
    }

    /**
     * The "unchecked checkbox" fallback must not reset storage.* on a tenant either.
     *
     * @throws \Exception
     */
    public function testSaveKeepsStorageCheckboxOnTenantInstanceWhenListedAsAvailableField(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        // Enabling Redis storage makes every later configuration write try to connect. The seeded
        // DSN points at the "redis" host, which has no DNS entry on CI and makes ext-redis emit a
        // PHP warning per attempt; a closed local port fails fast and silently instead.
        $this->configuration->set('storage.redisDsn', 'tcp://127.0.0.1:1?database=1');
        $this->configuration->set('storage.redisConnectTimeout', '0.1');
        $this->configuration->set('storage.useRedisForConfiguration', 'true');

        $controller = $this->createController(isMasterInstance: false);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'availableFields' => json_encode(['storage.useRedisForConfiguration'], JSON_THROW_ON_ERROR),
            'edit' => [],
        ]);

        $response = $controller->save($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($this->configuration->get('storage.useRedisForConfiguration'));
        $this->removeCsrfCookie('configuration');
    }

    /**
     * @throws \Exception
     */
    public function testSaveStillAcceptsStorageKeysOnMasterInstance(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        $controller = $this->createController(isMasterInstance: true);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $values = ['storage.redisPrefix' => 'pmf:master:'];

        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'availableFields' => json_encode(array_keys($values), JSON_THROW_ON_ERROR),
            'edit' => $values,
        ]);

        $response = $controller->save($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('pmf:master:', $this->configuration->get('storage.redisPrefix'));
        $this->removeCsrfCookie('configuration');
    }

    /**
     * @throws \Exception
     */
    public function testSavePersistsCheckboxAndSecurityConfigurationChanges(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->exactly(5))
            ->method('log')
            ->with($this->anything(), $this->callback(static function (string $message): bool {
                static $expectedFragments = [
                    'config-change',
                    'system-maintenance-mode-enabled',
                    'config-security-changed',
                    'config-ldap-changed',
                    'config-sso-changed',
                ];

                $expectedFragment = array_shift($expectedFragments);
                return $expectedFragment !== null && str_contains($message, $expectedFragment);
            }));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerWithAdminLog($adminLog, $session));

        $originalReferenceUrl = (string) $this->configuration->get('main.referenceURL');

        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'availableFields' => json_encode([
                'security.enableRegistration',
                'main.enableMarkdownEditor',
                'main.enableWysiwygEditor',
                'main.referenceURL',
                'main.maintenanceMode',
                'security.enableLoginOnly',
                'ldap.ldapSupport',
                'security.ssoSupport',
            ], JSON_THROW_ON_ERROR),
            'edit' => [
                'main.enableMarkdownEditor' => '1',
                'main.enableWysiwygEditor' => 'true',
                'main.referenceURL' => 'not-a-valid-url',
                'main.maintenanceMode' => 'true',
                'security.enableLoginOnly' => 'true',
                'ldap.ldapSupport' => 'true',
                'security.ssoSupport' => 'true',
            ],
        ]);

        $response = $controller->save($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
        // Checkbox values are normalised to 'true'/'false', and enabling Markdown disables WYSIWYG
        self::assertTrue($this->configuration->get('main.enableMarkdownEditor'));
        self::assertFalse($this->configuration->get('main.enableWysiwygEditor'));
        self::assertSame($originalReferenceUrl, $this->configuration->get('main.referenceURL'));
        self::assertFalse((bool) $this->configuration->get('security.enableRegistration'));
        self::assertTrue((bool) $this->configuration->get('main.maintenanceMode'));
        self::assertTrue((bool) $this->configuration->get('security.enableLoginOnly'));
        self::assertTrue((bool) $this->configuration->get('ldap.ldapSupport'));
        self::assertTrue((bool) $this->configuration->get('security.ssoSupport'));
        $this->removeCsrfCookie('configuration');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidUrlConfigurationProvider(): iterable
    {
        yield 'libretranslate on link-local host' => ['translation.libreTranslateUrl', 'http://metadata.example.test/'];
        yield 'libretranslate on unspecified address' => ['translation.libreTranslateUrl', 'http://0.0.0.0:5000'];
        yield 'libretranslate with wrong scheme' => ['translation.libreTranslateUrl', 'ftp://public.example.test'];
        yield 'keycloak on metadata endpoint' => ['keycloak.baseUrl', 'http://169.254.169.254/'];
        yield 'keycloak redirect with javascript' => ['keycloak.redirectUri', 'javascript:alert(1)'];
        yield 'keycloak logout redirect protocol relative' => ['keycloak.logoutRedirectUrl', '//evil.example.test'];
        yield 'oidc discovery on metadata endpoint' => [
            'oidc.discoveryUrl',
            'http://169.254.169.254/.well-known/openid-configuration',
        ];
        yield 'oidc redirect with javascript' => ['oidc.redirectUri', 'javascript:alert(1)'];
        yield 'oidc logout redirect protocol relative' => ['oidc.logoutRedirectUrl', '//evil.example.test'];
        yield 'session redis with http' => ['session.redisDsn', 'http://redis:6379'];
        yield 'storage redis without host' => ['storage.redisDsn', 'redis://'];
        yield 'cache redis garbage' => ['storage.cacheRedisDsn', 'redis'];
        yield 'media hosts with scheme' => ['records.allowedMediaHosts', 'https://www.youtube.com'];
        yield 'media hosts with markup' => ['records.allowedMediaHosts', "youtube.com'><script>"];
    }

    /**
     * @throws \Exception
     */
    #[DataProvider('invalidUrlConfigurationProvider')]
    public function testSaveRejectsInvalidUrlValues(string $key, string $value): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        $validator = new UrlSafetyValidator(static fn(string $host): array => match ($host) {
            'public.example.test' => ['93.184.216.34'],
            'metadata.example.test' => ['169.254.169.254'],
            default => [],
        });
        $controller = $this->createControllerWithUrlValidator($validator);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $originalValue = $this->configuration->get($key);

        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'availableFields' => json_encode([$key], JSON_THROW_ON_ERROR),
            'edit' => [$key => $value],
        ]);

        $response = $controller->save($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(sprintf(Translation::get('msgInvalidConfigurationUrl'), $key), $payload['error']);
        self::assertSame($originalValue, $this->configuration->get($key));
        $this->removeCsrfCookie('configuration');
    }

    /**
     * Plugin settings belong to the plugin settings route (super admins only, checked by type):
     * a holder of CONFIGURATION_EDIT cannot overwrite one through the generic save, while the
     * core keys of the same request are saved.
     *
     * @throws \Exception
     */
    public function testSaveNeverWritesAPluginSetting(): void
    {
        $this->configuration->delete('plugin.demo.key');
        $this->configuration->add('plugin.demo.key', 'stored');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        $controller = $this->createControllerWithUrlValidator(new UrlSafetyValidator(static fn(string $host): array => [
            '93.184.216.34',
        ]));
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $values = ['plugin.demo.key' => 'overwritten', 'records.allowedMediaHosts' => 'media.example.test'];
        $response = $controller->save(new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'availableFields' => json_encode(array_keys($values), JSON_THROW_ON_ERROR),
            'edit' => $values,
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('stored', $this->configuration->get('plugin.demo.key'));
        self::assertSame('media.example.test', $this->configuration->get('records.allowedMediaHosts'));
        $this->configuration->delete('plugin.demo.key');
        $this->removeCsrfCookie('configuration');
    }

    /**
     * @throws \Exception
     */
    public function testSaveAcceptsValidUrlValues(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        $validator = new UrlSafetyValidator(static fn(string $host): array => match ($host) {
            'translate.example.test', 'sso.example.test' => ['93.184.216.34'],
            default => [],
        });
        $controller = $this->createControllerWithUrlValidator($validator);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $values = [
            'translation.libreTranslateUrl' => 'https://translate.example.test',
            'keycloak.baseUrl' => 'https://sso.example.test/realms/faq',
            'keycloak.redirectUri' => 'http://localhost/faq/keycloak/callback',
            'keycloak.logoutRedirectUrl' => '',
            'session.redisDsn' => 'tcp://redis:6379?database=0',
            'storage.redisDsn' => 'rediss://cache.example.test:6380',
            'storage.cacheRedisDsn' => 'unix:///var/run/redis.sock',
            'records.allowedMediaHosts' => 'www.youtube.com, player.vimeo.com',
        ];

        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'availableFields' => json_encode(array_keys($values), JSON_THROW_ON_ERROR),
            'edit' => $values,
        ]);

        $response = $controller->save($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
        self::assertSame('https://translate.example.test', $this->configuration->get('translation.libreTranslateUrl'));
        self::assertSame('www.youtube.com, player.vimeo.com', $this->configuration->get('records.allowedMediaHosts'));
        $this->removeCsrfCookie('configuration');
    }

    public function testSaveStripsStyleTerminatorsFromCustomCss(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'availableFields' => json_encode(['layout.customCss'], JSON_THROW_ON_ERROR),
            'edit' => ['layout.customCss' => '</style><script>alert(document.domain)</script><style>'],
        ]);

        $response = $controller->save($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        // The payload must not reach the database: the value is rendered into a <style> block
        // with Twig's |raw filter, so a stored "</style" would break out of the element.
        self::assertDoesNotMatchRegularExpression(
            '#</style(?=[\s/>])|</style$#i',
            (string) $this->configuration->get('layout.customCss'),
        );
        $this->removeCsrfCookie('configuration');
    }

    public function testSaveKeepsValidCustomCssVerbatim(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        // Angle brackets are legal CSS: the child combinator and the media query range syntax.
        $css = '@media (width <= 600px) { nav > ul { display: none; } }';

        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'availableFields' => json_encode(['layout.customCss'], JSON_THROW_ON_ERROR),
            'edit' => ['layout.customCss' => $css],
        ]);

        $response = $controller->save($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame($css, (string) $this->configuration->get('layout.customCss'));
        $this->removeCsrfCookie('configuration');
    }

    /**
     * @throws \Exception
     */
    public function testSaveIgnoresInvalidAvailableFieldsJsonAndStillSucceeds(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'availableFields' => '{invalid-json',
            'edit' => ['main.currentVersion' => '9.9.9'],
        ]);

        $response = $controller->save($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
        $this->removeCsrfCookie('configuration');
    }

    /**
     * @throws \Exception
     */
    public function testSaveRefusesAnInvalidWidgetOriginAndStoresNothing(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->save(new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'edit' => [
                'widget.enabled' => 'true',
                'widget.allowedOrigins' => "https://shop.example.com\nhttps://shop.example.com/path",
            ],
        ]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->removeCsrfCookie('configuration');

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(
            sprintf(Translation::get('msgWidgetInvalidOrigin'), 'https://shop.example.com/path'),
            $payload['error'],
        );
        self::assertNotTrue($this->configuration->get('widget.enabled'));
    }

    /**
     * @throws \Exception
     */
    public function testSaveStoresValidWidgetOrigins(): void
    {
        // tests/test.db predates the widget keys, and a save updates stored keys only
        $this->configuration->add('widget.enabled', 'false');
        $this->configuration->add('widget.allowedOrigins', '');

        $stored = $this->saveConfiguration([
            'widget.enabled' => 'true',
            'widget.allowedOrigins' => "https://shop.example.com\nhttp://localhost:8080",
        ]);

        self::assertSame("https://shop.example.com\nhttp://localhost:8080", (string) $stored['widget.allowedOrigins']);
    }

    /**
     * @throws \Exception
     */
    public function testTheWidgetTabShowsTheEmbedSnippetOfThisInstallation(): void
    {
        $language = $this->createStub(Language::class);
        $language->method('setLanguageByAcceptLanguage')->willReturn('en');

        $controller = $this->createControllerWithLanguage($language);
        $controller->setContainer($this->createAuthenticatedContainer());

        $content = (string) $controller->list(new Request([], [], ['mode' => 'widget']))->getContent();

        self::assertStringContainsString('data-config-key="widget.enabled"', $content);
        self::assertStringContainsString('data-config-key="widget.allowedOrigins"', $content);
        self::assertStringContainsString(
            'data-pmf-copy-failed-message="' . htmlspecialchars(Translation::get('msgWidgetSnippetCopyFailed'), ENT_QUOTES) . '"',
            $content,
        );
        self::assertStringContainsString(
            htmlspecialchars(
                '<script async src="' . $this->configuration->getDefaultUrl() . 'assets/public/widget.js"></script>',
                ENT_QUOTES,
            ),
            $content,
        );
    }

    /**
     * @throws \Exception
     */
    public function testOtherTabsDoNotShowTheEmbedSnippet(): void
    {
        $language = $this->createStub(Language::class);
        $language->method('setLanguageByAcceptLanguage')->willReturn('en');

        $controller = $this->createControllerWithLanguage($language);
        $controller->setContainer($this->createAuthenticatedContainer());

        $content = (string) $controller->list(new Request([], [], ['mode' => 'api']))->getContent();

        self::assertStringNotContainsString('pmf-widget-snippet', $content);
    }

    /**
     * @param array<string, string> $edit
     * @param list<string>|null $availableFields
     * @return array<string, mixed>
     * @throws \Exception
     */
    private function saveConfiguration(array $edit, ?array $availableFields = null): array
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $post = ['pmf-csrf-token' => $csrfToken, 'edit' => $edit];
        if ($availableFields !== null) {
            $post['availableFields'] = json_encode($availableFields, JSON_THROW_ON_ERROR);
        }

        $response = $controller->save(new Request([], $post));
        $this->removeCsrfCookie('configuration');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        return $this->configuration->getAll();
    }

    /**
     * When the configuration schema cannot be read, the checkbox detection falls back to the
     * stored value: a missing field that currently holds a truthy value was an unchecked box.
     *
     * @throws \Exception
     */
    public function testMissingCheckboxFallsBackToTheStoredValueWhenTheSchemaCannotBeRead(): void
    {
        $this->configuration->update(['main.enableNotifications' => 'true']);

        // A private translations directory: the "zz" language loads fine once, but the file is
        // then replaced by one that throws, so re-reading the configuration schema fails.
        $translationsDir = sys_get_temp_dir() . '/pmf-translations-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($translationsDir));
        self::assertTrue(copy(PMF_TRANSLATION_DIR . '/language_en.php', $translationsDir . '/language_en.php'));
        $brokenLanguageFile = $translationsDir . '/language_zz.php';
        self::assertNotFalse(file_put_contents($brokenLanguageFile, "<?php\n\nreturn ['metaLanguage' => 'zz'];\n"));

        try {
            Translation::create()
                ->setTranslationsDir($translationsDir)
                ->setDefaultLanguage('en')
                ->setCurrentLanguage('zz');
            self::assertNotFalse(file_put_contents(
                $brokenLanguageFile,
                "<?php\n\nthrow new \\RuntimeException('The translation file is broken.');\n",
            ));

            $stored = $this->saveConfiguration(['main.titleFAQ' => 'New title'], [
                'main.titleFAQ',
                'main.enableNotifications',
            ]);
        } finally {
            Translation::create()
                ->setTranslationsDir(PMF_TRANSLATION_DIR)
                ->setDefaultLanguage('en')
                ->setCurrentLanguage('en');
            unlink($brokenLanguageFile);
            unlink($translationsDir . '/language_en.php');
            rmdir($translationsDir);
        }

        self::assertSame('false', $stored['main.enableNotifications']);
        self::assertSame('New title', $stored['main.titleFAQ']);
    }

    /**
     * @throws \Exception
     */
    public function testUncheckedCheckboxIsPersistedAsFalseWithoutAvailableFields(): void
    {
        $this->configuration->update(['main.enableNotifications' => 'true', 'security.enableRegistration' => 'true']);

        // The form sends the hidden "false" value of an unchecked checkbox itself,
        // so persistence must not depend on the JavaScript-generated availableFields list.
        $stored = $this->saveConfiguration(['main.enableNotifications' => 'false']);

        self::assertSame('false', $stored['main.enableNotifications']);
        self::assertSame('true', $stored['security.enableRegistration'], 'Fields from other tabs are untouched');
    }

    /**
     * @throws \Exception
     */
    public function testCheckedCheckboxIsPersistedAsTrue(): void
    {
        $stored = $this->saveConfiguration([
            'main.enableMarkdownEditor' => 'true',
            'main.enableNotifications' => 'true',
        ]);

        self::assertSame('true', $stored['main.enableNotifications']);
        self::assertSame('true', $stored['main.enableMarkdownEditor']);
    }

    /**
     * @throws \Exception
     */
    public function testLegacyTruthyCheckboxValueIsNormalisedToTrue(): void
    {
        $stored = $this->saveConfiguration(['main.enableNotifications' => '1']);

        self::assertSame('true', $stored['main.enableNotifications']);
    }

    /**
     * @throws \Exception
     */
    public function testMissingCheckboxListedInAvailableFieldsIsPersistedAsFalse(): void
    {
        $this->configuration->update(['main.enableNotifications' => 'true']);

        $stored = $this->saveConfiguration(['main.titleFAQ' => 'New title'], [
            'main.titleFAQ',
            'main.enableNotifications',
        ]);

        self::assertSame('false', $stored['main.enableNotifications']);
        self::assertSame('New title', $stored['main.titleFAQ']);
    }

    /**
     * @throws \Exception
     */
    public function testMissingCheckboxWithLegacyStoredValueIsPersistedAsFalse(): void
    {
        $this->configuration->update(['main.enableNotifications' => '1']);

        $stored = $this->saveConfiguration(['main.titleFAQ' => 'New title'], [
            'main.titleFAQ',
            'main.enableNotifications',
        ]);

        self::assertSame('false', $stored['main.enableNotifications']);
    }

    /**
     * @throws \Exception
     */
    public function testMissingNonCheckboxFieldInAvailableFieldsKeepsStoredValue(): void
    {
        // A non-checkbox field with a "truthy looking" stored value must never be reset.
        $this->configuration->update(['records.numberOfRecordsPerPage' => '1']);

        $stored = $this->saveConfiguration(['main.titleFAQ' => 'New title'], [
            'main.titleFAQ',
            'records.numberOfRecordsPerPage',
        ]);

        self::assertSame('1', $stored['records.numberOfRecordsPerPage']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function upgradeDirectoryPathProvider(): array
    {
        return [
            'upgrade directory' => [PMF_CONTENT_DIR . '/upgrades'],
            'upgrade directory with traversal' => [PMF_CONTENT_DIR . '/user/../upgrades'],
            'directory inside upgrade directory' => [PMF_CONTENT_DIR . '/upgrades/attachments-test'],
        ];
    }

    /**
     * @throws \Exception
     */
    #[DataProvider('upgradeDirectoryPathProvider')]
    public function testAttachmentsPathInsideUpgradeDirectoryIsRejected(string $path): void
    {
        // Uploaded attachments must never be stored where the updater looks for packages.
        $upgradeDirectory = PMF_CONTENT_DIR . '/upgrades';
        $nestedDirectory = $upgradeDirectory . '/attachments-test';
        $createdUpgradeDirectory = !is_dir($upgradeDirectory) && mkdir($upgradeDirectory);
        self::assertTrue(mkdir($nestedDirectory));

        try {
            $before = (string) $this->configuration->get('records.attachmentsPath');

            $stored = $this->saveConfiguration(['records.attachmentsPath' => $path]);

            self::assertSame($before, $stored['records.attachmentsPath']);
        } finally {
            rmdir($nestedDirectory);
            if ($createdUpgradeDirectory) {
                rmdir($upgradeDirectory);
            }
        }
    }

    /**
     * @throws \Exception
     */
    public function testAttachmentsPathOutsideUpgradeDirectoryIsPersisted(): void
    {
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = dirname((string) realpath(PMF_CONTENT_DIR));

        try {
            $stored = $this->saveConfiguration(['records.attachmentsPath' => PMF_CONTENT_DIR . '/user']);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }

        self::assertSame('content' . DIRECTORY_SEPARATOR . 'user', $stored['records.attachmentsPath']);
    }

    /**
     * @throws \Exception
     */
    public function testEnablingMarkdownEditorDisablesWysiwygEditor(): void
    {
        $stored = $this->saveConfiguration([
            'main.enableMarkdownEditor' => 'true',
            'main.enableWysiwygEditor' => 'true',
        ]);

        self::assertSame('true', $stored['main.enableMarkdownEditor']);
        self::assertSame('false', $stored['main.enableWysiwygEditor']);
    }

    /**
     * @throws \Exception
     */
    public function testSubmittedFalseMarkdownEditorDoesNotDisableWysiwygEditor(): void
    {
        // Regression: the hidden "false" value must not be mistaken for "Markdown enabled".
        $stored = $this->saveConfiguration([
            'main.enableMarkdownEditor' => 'false',
            'main.enableWysiwygEditor' => 'true',
        ]);

        self::assertSame('false', $stored['main.enableMarkdownEditor']);
        self::assertSame('true', $stored['main.enableWysiwygEditor']);
    }

    public function testHttpsReferenceUrlIsPersisted(): void
    {
        $stored = $this->saveConfiguration(['main.referenceURL' => 'https://new.example.test/faq']);

        self::assertSame('https://new.example.test/faq', $stored['main.referenceURL']);
    }

    public function testUpperCaseHttpSchemeReferenceUrlIsPersisted(): void
    {
        $stored = $this->saveConfiguration(['main.referenceURL' => 'HTTP://new.example.test/']);

        self::assertSame('HTTP://new.example.test/', $stored['main.referenceURL']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonHttpReferenceUrlProvider(): iterable
    {
        // Authority-form javascript URL that passes FILTER_VALIDATE_URL (CVE-2023-5320 bypass)
        yield 'javascript authority form' => ["javascript://x/%0Avoid(document.body.dataset.pmfPoc='executed')//"];
        yield 'javascript mixed case' => ['JavaScript://x/%0Aalert(1)//'];
        yield 'javascript leading whitespace' => [' javascript://x/%0Aalert(1)//'];
        yield 'javascript tab in scheme' => ["java\tscript://x/%0Aalert(1)//"];
        yield 'bare javascript' => ['javascript:alert(1)'];
        yield 'data url' => ['data:text/html,<script>alert(1)</script>'];
        yield 'ftp url' => ['ftp://files.example.test/'];
        yield 'vbscript url' => ['vbscript://x/%0Amsgbox(1)'];
        yield 'scheme relative' => ['//evil.example.test/'];
        yield 'empty string' => [''];
    }

    /**
     * @throws \Exception
     */
    #[DataProvider('nonHttpReferenceUrlProvider')]
    public function testNonHttpReferenceUrlIsRejectedAndStoredValueKept(string $url): void
    {
        $originalReferenceUrl = (string) $this->configuration->get('main.referenceURL');

        $stored = $this->saveConfiguration(['main.referenceURL' => $url]);

        self::assertSame(
            $originalReferenceUrl,
            $stored['main.referenceURL'],
            'Only http(s) URLs may be stored as main.referenceURL',
        );
    }

    /**
     * @throws \Exception
     */
    public function testHttpsPrivacyUrlIsPersisted(): void
    {
        $stored = $this->saveConfiguration(['main.privacyURL' => 'https://new.example.test/privacy']);

        self::assertSame('https://new.example.test/privacy', $stored['main.privacyURL']);
    }

    /**
     * @throws \Exception
     */
    public function testCustomPageReferenceAsPrivacyUrlIsPersisted(): void
    {
        $stored = $this->saveConfiguration(['main.privacyURL' => 'page:privacy']);

        self::assertSame('page:privacy', $stored['main.privacyURL']);
    }

    /**
     * @throws \Exception
     */
    public function testEmptyPrivacyUrlIsPersisted(): void
    {
        // The privacy URL is optional: an administrator must be able to clear it.
        $this->configuration->update(['main.privacyURL' => 'https://faq.example.test/privacy.html']);

        $stored = $this->saveConfiguration(['main.privacyURL' => '']);

        self::assertSame('', $stored['main.privacyURL']);
    }

    /**
     * The privacy URL is optional, so unlike the reference URL an empty string is a valid value.
     *
     * @return iterable<string, array{string}>
     */
    public static function nonHttpPrivacyUrlProvider(): iterable
    {
        foreach (self::nonHttpReferenceUrlProvider() as $name => $data) {
            if ($data[0] !== '') {
                yield $name => $data;
            }
        }
    }

    /**
     * @throws \Exception
     */
    #[DataProvider('nonHttpPrivacyUrlProvider')]
    public function testNonHttpPrivacyUrlIsRejectedAndStoredValueKept(string $url): void
    {
        $this->configuration->update(['main.privacyURL' => 'https://faq.example.test/privacy.html']);

        $stored = $this->saveConfiguration(['main.privacyURL' => $url]);

        self::assertSame(
            'https://faq.example.test/privacy.html',
            $stored['main.privacyURL'],
            'Only http(s) URLs may be stored as main.privacyURL',
        );
    }

    private function setCsrfCookie(string $page, string $token): void
    {
        $_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)] = $token;
    }

    private function removeCsrfCookie(string $page): void
    {
        unset($_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)]);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function convertedValueProvider(): iterable
    {
        yield 'null' => [null, 'null'];
        yield 'boolean' => [true, '1'];
        yield 'integer' => [42, '42'];
        yield 'string' => ['value', 'value'];
        yield 'object' => [new \stdClass(), 'stdClass'];
        yield 'array' => [['a'], 'array'];
        yield 'resource' => [fopen('php://memory', 'r'), 'unknown'];
    }

    #[DataProvider('convertedValueProvider')]
    public function testConvertToStringRendersEveryValueTypeForTheLog(mixed $value, string $expected): void
    {
        $controller = $this->createController();

        self::assertSame($expected, new \ReflectionMethod(ConfigurationTabController::class, 'convertToString')->invoke(
            $controller,
            $value,
        ));
    }

    /**
     * @throws \Exception
     */
    public function testSaveDropsAnAttachmentsPathThatDoesNotExist(): void
    {
        $before = (string) $this->configuration->get('records.attachmentsPath');

        $stored = $this->saveConfiguration(['records.attachmentsPath' => '/no/such/directory/anywhere']);

        self::assertSame($before, $stored['records.attachmentsPath']);
    }

    /**
     * @throws \Exception
     */
    public function testSaveStoresAnExistingAttachmentsPathRelativeToTheDocumentRoot(): void
    {
        $documentRoot = (string) realpath(sys_get_temp_dir()) . '/pmf-docroot-' . bin2hex(random_bytes(4));
        mkdir($documentRoot . '/content/attachments', 0o755, true);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $documentRoot;

        try {
            // A path with a redundant segment, so realpath() has something to normalise.
            $stored = $this->saveConfiguration([
                'records.attachmentsPath' => $documentRoot . '/content/./attachments',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }

            rmdir($documentRoot . '/content/attachments');
            rmdir($documentRoot . '/content');
            rmdir($documentRoot);
        }

        self::assertSame('content/attachments', $stored['records.attachmentsPath']);
    }

    /**
     * @throws \Exception
     */
    public function testSaveDropsAReferenceUrlThatIsNotAUrl(): void
    {
        $before = (string) $this->configuration->get('main.referenceURL');

        $stored = $this->saveConfiguration(['main.referenceURL' => 'not a url']);

        self::assertSame($before, $stored['main.referenceURL']);
    }

    /**
     * @throws \Exception
     */
    public function testSaveRefusesToWriteTheValuesTheJobQueueManagesItself(): void
    {
        $this->configuration->set('queue.webCronToken', 'secret-token');
        $this->configuration->set('queue.lastRunAt', '1796000000');
        $this->configuration->set('queue.lastRunBy', 'worker');

        $stored = $this->saveConfiguration(
            [
                'queue.webCronToken' => 'attacker-token',
                'queue.lastRunAt' => '0',
                'queue.lastRunBy' => 'in-request',
                'main.titleFAQ' => 'Still saved',
            ],
            ['queue.webCronToken', 'queue.lastRunAt', 'queue.lastRunBy', 'main.titleFAQ'],
        );

        self::assertSame('secret-token', $stored['queue.webCronToken']);
        self::assertSame('1796000000', $stored['queue.lastRunAt']);
        self::assertSame('worker', $stored['queue.lastRunBy']);
        self::assertSame('Still saved', $stored['main.titleFAQ']);
    }

    /**
     * @throws \Exception
     */
    public function testSaveStoresAKnownQueueRunner(): void
    {
        $stored = $this->saveConfiguration(['queue.runner' => 'worker']);

        self::assertSame('worker', $stored['queue.runner']);
    }

    /**
     * @throws \Exception
     */
    public function testSaveRejectsAnUnknownQueueRunnerAndKeepsTheStoredOne(): void
    {
        $this->configuration->set('queue.runner', 'web-cron');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->save(new Request([], [
            'pmf-csrf-token' => $csrfToken,
            'edit' => ['queue.runner' => 'cron-of-doom'],
        ]));
        $this->removeCsrfCookie('configuration');

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertStringContainsString('queue.runner', (string) $response->getContent());
        self::assertSame('web-cron', $this->configuration->getAll()['queue.runner']);
    }

    /**
     * save() works from a snapshot taken at its start. A token rotation or queue run that lands
     * between the snapshot and the write must not be reverted by writing the snapshot back.
     *
     * @throws \Exception
     */
    public function testSaveDoesNotRevertQueueValuesThatChangedAfterTheSnapshot(): void
    {
        $this->configuration->set('queue.webCronToken', 'old-token');
        $this->configuration->set('queue.lastRunAt', '1');
        $this->configuration->set('queue.lastRunBy', 'in-request');
        $staleSnapshot = $this->configuration->getAll();

        // The real storage moves on after the controller has read its snapshot.
        $this->configuration->set('queue.webCronToken', 'rotated-token');
        $this->configuration->set('queue.lastRunAt', '2');
        $this->configuration->set('queue.lastRunBy', 'worker');

        $realConfiguration = $this->configuration;
        $racing = $this->getMockBuilder(Configuration::class)
            ->setConstructorArgs([$this->dbHandle])
            ->onlyMethods(['getAll'])
            ->getMock();
        $racing->method('getAll')->willReturn($staleSnapshot);
        $this->configuration = $racing;

        try {
            $session = new Session(new MockArraySessionStorage());
            $csrfToken = Token::getInstance($session)->getTokenString('configuration');
            $this->setCsrfCookie('configuration', $csrfToken);
            $controller = $this->createController();
            $controller->setContainer($this->createAuthenticatedContainer($session));

            $response = $controller->save(new Request([], [
                'pmf-csrf-token' => $csrfToken,
                'edit' => ['main.titleFAQ' => 'Saved during a run'],
            ]));
            $this->removeCsrfCookie('configuration');
        } finally {
            $this->configuration = $realConfiguration;
        }

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $stored = $this->configuration->getAll();
        self::assertSame('Saved during a run', $stored['main.titleFAQ']);
        self::assertSame('rotated-token', $stored['queue.webCronToken']);
        self::assertSame('2', $stored['queue.lastRunAt']);
        self::assertSame('worker', $stored['queue.lastRunBy']);
    }

    /**
     * @throws \Exception
     */
    public function testSaveStoresValidNumericQueueSettings(): void
    {
        $stored = $this->saveConfiguration(['queue.reservationTimeout' => '1200', 'queue.webCronMaxJobs' => '0']);

        self::assertSame('1200', $stored['queue.reservationTimeout']);
        self::assertSame('0', $stored['queue.webCronMaxJobs']);
    }

    /**
     * @throws \Exception
     */
    public function testSaveRejectsANumericQueueSettingThatIsNotAWholeNumber(): void
    {
        $this->configuration->set('queue.failedRetentionDays', '30');

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        foreach (['-1', 'abc', '1.5', ''] as $invalid) {
            $response = $controller->save(new Request([], [
                'pmf-csrf-token' => $csrfToken,
                'edit' => ['queue.failedRetentionDays' => $invalid],
            ]));

            self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), $invalid);
            self::assertStringContainsString('queue.failedRetentionDays', (string) $response->getContent());
        }
        $this->removeCsrfCookie('configuration');

        self::assertSame('30', $this->configuration->getAll()['queue.failedRetentionDays']);
    }

    /**
     * @throws \Exception
     */
    public function testQueueTabPreselectsInRequestWhenTheStoredRunnerIsUnknown(): void
    {
        $this->configuration->set('queue.runner', 'something-old');

        $language = $this->createStub(Language::class);
        $language->method('setLanguageByAcceptLanguage')->willReturn('en');
        $controller = $this->createControllerWithLanguage($language);
        $controller->setContainer($this->createAuthenticatedContainer());

        $content = (string) $controller->list(new Request([], [], ['mode' => 'queue']))->getContent();

        self::assertStringContainsString('<option value="in-request" selected>', $content);
        self::assertStringNotContainsString('<option value="web-cron" selected>', $content);
        self::assertStringContainsString('data-config-key="queue.reservationTimeout"', $content);
        self::assertStringContainsString('data-config-key="queue.scheduledBackupsToKeep"', $content);
    }

    /**
     * @throws \Exception
     */
    public function testQueueTabOffersTheRunnerAndHidesTheManagedValues(): void
    {
        $this->configuration->set('queue.runner', 'worker');
        $this->configuration->set('queue.webCronToken', 'secret-token');

        $language = $this->createStub(Language::class);
        $language->method('setLanguageByAcceptLanguage')->willReturn('en');
        $controller = $this->createControllerWithLanguage($language);
        $controller->setContainer($this->createAuthenticatedContainer());

        $content = (string) $controller->list(new Request([], [], ['mode' => 'queue']))->getContent();

        self::assertStringContainsString('data-config-key="queue.runner"', $content);
        self::assertStringContainsString('<option value="worker" selected>', $content);
        self::assertStringContainsString('data-config-key="queue.webCronMaxJobs"', $content);
        self::assertStringNotContainsString('webCronToken', $content);
        self::assertStringNotContainsString('secret-token', $content);
        self::assertStringNotContainsString('lastRunAt', $content);
        self::assertStringNotContainsString('lastRunBy', $content);
    }

    /**
     * @throws \Exception
     */
    public function testQueueTabRendersEveryNumericSettingAsNumberInput(): void
    {
        $language = $this->createStub(Language::class);
        $language->method('setLanguageByAcceptLanguage')->willReturn('en');
        $controller = $this->createControllerWithLanguage($language);
        $controller->setContainer($this->createAuthenticatedContainer());

        $content = (string) $controller->list(new Request([], [], ['mode' => 'queue']))->getContent();

        self::assertStringNotContainsString('type="text"', $content);
        self::assertSame(6, substr_count($content, 'type="number"'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function maintenanceModeProvider(): iterable
    {
        yield 'enabled' => ['false', 'true', 'system-maintenance-mode-enabled'];
        yield 'disabled' => ['true', 'false', 'system-maintenance-mode-disabled'];
    }

    /**
     * @throws \Exception
     */
    #[DataProvider('maintenanceModeProvider')]
    public function testSaveLogsMaintenanceModeChanges(string $before, string $after, string $expectedLogEntry): void
    {
        $this->configuration->update(['main.maintenanceMode' => $before]);

        $logged = [];
        $adminLog = $this->createStub(AdminLog::class);
        $adminLog
            ->method('log')
            ->willReturnCallback(static function (User $user, string $message) use (&$logged): bool {
                $logged[] = $message;

                return true;
            });

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerWithAdminLog($adminLog, $session));

        $response = $controller->save(
            new Request([], [
                'pmf-csrf-token' => $csrfToken,
                'edit' => ['main.maintenanceMode' => $after],
            ]),
        );
        $this->removeCsrfCookie('configuration');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame($after, $this->configuration->getAll()['main.maintenanceMode']);
        self::assertContains($expectedLogEntry, $logged);
        self::assertContains('config-change:main.maintenanceMode', $logged);
    }

    /**
     * @throws \Exception
     */
    public function testUploadThemeUsesTheArchiveNameWhenNoThemeNameIsGiven(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('theme-manager');
        $this->setCsrfCookie('theme-manager', $csrfToken);

        $archive = tempnam(sys_get_temp_dir(), 'pmf-theme-');
        self::assertNotFalse($archive);
        $this->temporaryFiles[] = $archive;
        file_put_contents($archive, 'zip-placeholder');
        $uploadedFile = new UploadedFile($archive, 'my-theme.zip', 'application/zip', null, true);

        $themeManager = $this->createMock(ThemeManager::class);
        $themeManager
            ->expects($this->once())
            ->method('uploadTheme')
            ->with('my-theme', $uploadedFile->getPathname())
            ->willReturn(2);

        $controller = $this->createControllerWithThemeManager($themeManager);
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $request = new Request([], ['theme-csrf-token' => $csrfToken], [], [], ['themeArchive' => $uploadedFile]);
        $response = $controller->uploadTheme($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('Theme "my-theme" uploaded (2 files).', $payload['success']);
        $this->removeCsrfCookie('theme-manager');
    }

    /**
     * @throws \Exception
     */
    public function testSaveReplacesAChangedMainReferenceUrl(): void
    {
        $this->configuration->update(['main.referenceURL' => 'https://old.example.org/faq']);
        $this->dbHandle->query(
            "INSERT INTO faqdata (id, lang, solution_id, sticky, thema, content, author, email, updated)
             VALUES (1, 'en', 1000, 0, 'Reference', 'See https://old.example.org/faq/index.php for details', 'a', 'a@b.c', '20240101000000')",
        );

        $stored = $this->saveConfiguration(['main.referenceURL' => 'https://new.example.org/faq']);

        self::assertSame('https://new.example.org/faq', $stored['main.referenceURL']);
        $row = $this->dbHandle->fetchArray($this->dbHandle->query('SELECT content FROM faqdata WHERE id = 1'));
        self::assertSame('See https://new.example.org/faq/index.php for details', $row['content']);
    }

    /**
     * @throws \Exception
     */
    public function testSaveLogsEncryptionTypeChanges(): void
    {
        $this->configuration->update(['security.encryptionType' => 'bcrypt']);

        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        $messages = [];
        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->method('log')
            ->willReturnCallback(static function (CurrentUser $user, string $message) use (&$messages): bool {
                $messages[] = $message;
                return true;
            });

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainerWithAdminLog($adminLog, $session));

        $response = $controller->save(
            new Request([], [
                'pmf-csrf-token' => $csrfToken,
                'edit' => ['security.encryptionType' => 'argon2id'],
            ]),
        );
        $this->removeCsrfCookie('configuration');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertContains('config-encryption-changed:security.encryptionType', $messages);
    }

    /**
     * @throws \Exception
     */
    public function testSaveRejectsANonScalarUrlValue(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrfToken = Token::getInstance($session)->getTokenString('configuration');
        $this->setCsrfCookie('configuration', $csrfToken);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer($session));

        $response = $controller->save(
            new Request([], [
                'pmf-csrf-token' => $csrfToken,
                'edit' => ['keycloak.baseUrl' => ['https://keycloak.example.org']],
            ]),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->removeCsrfCookie('configuration');

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(
            sprintf(Translation::get('msgInvalidConfigurationUrl'), 'keycloak.baseUrl'),
            $payload['error'],
        );
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function truthyValueProvider(): iterable
    {
        yield 'true' => [true, true];
        yield 'false' => [false, false];
        yield 'one' => [1, true];
        yield 'zero' => [0, false];
        yield 'array' => [['on'], false];
        yield 'yes' => ['YES', true];
    }

    #[DataProvider('truthyValueProvider')]
    public function testIsTruthyNormalisesBooleanAndIntegerValues(mixed $value, bool $expected): void
    {
        $controller = $this->createController();

        self::assertSame($expected, new \ReflectionMethod(ConfigurationTabController::class, 'isTruthy')->invoke(
            $controller,
            $value,
        ));
    }
}
