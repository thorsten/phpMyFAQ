<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use DateTimeImmutable;
use phpMyFAQ\Administration\RemoteApiClient;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\System;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use phpMyFAQ\Visits\DailyVisits;
use phpMyFAQ\Visits\DailyVisitsRepositoryInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use phpMyFAQ\Security\AccessControlTestTrait;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(DashboardController::class)]
#[UsesNamespace('phpMyFAQ')]
final class DashboardControllerTest extends TestCase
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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-dashboard-controller-');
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

        $this->session = new Session(new MockArraySessionStorage());
        Token::resetInstanceForTests();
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

        unset($_COOKIE['pmf-csrf-token-' . substr(md5('dashboard'), 0, 10)]);
        Token::resetInstanceForTests();

        parent::tearDown();
    }

    private CacheItemPoolInterface $cache;

    private Session $session;

    private function createController(?HttpClientInterface $httpClient = null): DashboardController
    {
        return $this->createControllerWithDailyVisits(
            new DailyVisits($this->createStub(DailyVisitsRepositoryInterface::class)),
            $httpClient,
        );
    }

    private function createControllerWithDailyVisits(
        DailyVisits $dailyVisits,
        ?HttpClientInterface $httpClient = null,
        ?HttpClientInterface $newsHttpClient = null,
    ): DashboardController {
        $this->cache = new ArrayAdapter();

        return new DashboardController(
            $dailyVisits,
            $this->cache,
            $this->createRemoteApiClient($httpClient),
            $newsHttpClient ?? $this->createHttpClientThatMustNotBeCalled(),
        );
    }

    private function createNewsController(HttpClientInterface $newsHttpClient): DashboardController
    {
        $controller = $this->createControllerWithDailyVisits(
            new DailyVisits($this->createStub(DailyVisitsRepositoryInterface::class)),
            null,
            $newsHttpClient,
        );
        $controller->setContainer($this->createAuthenticatedContainer());
        $this->configuration->set('main.enableRecentNews', 'true');

        return $controller;
    }

    private function createVersionsApi(string $installed, string $stable): HttpClientInterface
    {
        $this->configuration->set('main.currentVersion', $installed);
        $this->configuration->set('upgrade.releaseEnvironment', 'stable');

        return new MockHttpClient(new MockResponse(
            json_encode(['stable' => $stable, 'development' => $stable, 'nightly' => $stable], JSON_THROW_ON_ERROR),
            ['response_headers' => ['content-type' => 'application/json']],
        ));
    }

    /**
     * Issues a CSRF token for the dashboard page in the container's session and
     * stores its cookie counterpart, the way the browser would send it back.
     */
    private function createValidCsrfToken(): string
    {
        Token::resetInstanceForTests();
        $token = Token::getInstance($this->session)->getTokenString('dashboard');
        $_COOKIE['pmf-csrf-token-' . substr(md5('dashboard'), 0, 10)] = $token;

        return $token;
    }

    /**
     * Builds a remote API client that never reaches the network. By default every request fails
     * like an unreachable API, so tests do not depend on api.phpmyfaq.de.
     */
    private function createRemoteApiClient(?HttpClientInterface $httpClient): RemoteApiClient
    {
        $remoteApiClient = new RemoteApiClient($this->configuration, new System());
        $remoteApiClient->setHttpClient(
            $httpClient ?? new MockHttpClient(
                static fn(): never => throw new TransportException('phpMyFAQ API is unreachable.'),
            ),
        );

        return $remoteApiClient;
    }

    private function createHttpClientThatMustNotBeCalled(): HttpClientInterface
    {
        return new MockHttpClient(static fn(): never => self::fail('A remote lookup must not happen.'));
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
                        PermissionType::STATISTICS_VIEWLOGS,
                        PermissionType::STATISTICS_VIEWLOGS->value,
                        PermissionType::CONFIGURATION_EDIT,
                        PermissionType::CONFIGURATION_EDIT->value,
                    ],
                    true,
                ),
            );

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

        $session = $this->session;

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
    public function testVerifyRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], '{}');
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'verify', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testVersionsRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'versions', $this->createGuestContainer(), new Request());
        $controller->versions();
    }

    /**
     * @throws \Exception
     */
    public function testVisitsRequiresAuthentication(): void
    {
        $request = new Request();
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'visits', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \Exception
     */
    public function testTopTenRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'topTen', $this->createGuestContainer(), new Request());
        $controller->topTen();
    }

    /**
     * A logged-in user who holds every permission except $withheld. Calling an
     * endpoint that requires $withheld must therefore fail, which pins the exact
     * permission each endpoint is gated on and catches drift to a wrong one.
     */
    private function createAuthenticatedContainerMissing(PermissionType $withheld): ContainerInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(static fn(int $userId, mixed $right): bool => !in_array(
                $right,
                [$withheld, $withheld->value],
                true,
            ));

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

        $session = $this->session;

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
    public function testVerifyRequiresConfigurationEditPermission(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainerMissing(PermissionType::CONFIGURATION_EDIT);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->callWithAccessControl($controller, 'verify', $container, new Request([], [], [], [], [], [], '{}'));
    }

    /**
     * @throws \Exception
     */
    public function testVersionsRequiresConfigurationEditPermission(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainerMissing(PermissionType::CONFIGURATION_EDIT);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->enforceAccessControl($controller, 'versions', $container, new Request());
        $controller->versions();
    }

    /**
     * @throws \Exception
     */
    public function testVisitsRequiresStatisticsViewLogsPermission(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainerMissing(PermissionType::STATISTICS_VIEWLOGS);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->callWithAccessControl($controller, 'visits', $container, new Request(server: ['REQUEST_TIME' => 1234567890]));
    }

    /**
     * @throws \Exception
     */
    public function testTopTenRequiresStatisticsViewLogsPermission(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainerMissing(PermissionType::STATISTICS_VIEWLOGS);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->enforceAccessControl($controller, 'topTen', $container, new Request());
        $controller->topTen();
    }

    /**
     * @throws \Exception
     */
    public function testVisitsReturnsTheVisitsOfTheLast30Days(): void
    {
        $lastDay = date('Y-m-d', 1234567890);
        $firstDay = date('Y-m-d', strtotime($lastDay . ' -29 days'));

        $repository = $this->createMock(DailyVisitsRepositoryInterface::class);
        $repository
            ->expects($this->once())
            ->method('getVisitsBetween')
            ->with(
                self::callback(static fn(DateTimeImmutable $day): bool => $day->format('Y-m-d') === $firstDay),
                self::callback(static fn(DateTimeImmutable $day): bool => $day->format('Y-m-d') === $lastDay),
            )
            ->willReturn([$lastDay => 5]);

        $controller = $this->createControllerWithDailyVisits(new DailyVisits($repository));
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->visits(new Request(server: ['REQUEST_TIME' => 1234567890]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertCount(30, $payload);
        self::assertSame(['date' => $firstDay, 'number' => 0], $payload[0]);
        self::assertSame(['date' => $lastDay, 'number' => 5], $payload[29]);
    }

    /**
     * @throws \Exception
     */
    public function testVisitsClampsAndForwardsTheRequestedRange(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        // requested 9999 days is clamped to the 365-day maximum
        $response = $controller->visits(new Request(query: ['days' => '9999'], server: ['REQUEST_TIME' => 1234567890]));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertCount(365, $payload);
        self::assertSame(date('Y-m-d', 1234567890), $payload[364]['date']);

        // requested 1 day is raised to the 7-day minimum
        $response = $controller->visits(new Request(query: ['days' => '1'], server: ['REQUEST_TIME' => 1234567890]));

        self::assertCount(7, json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * @throws \Exception
     */
    public function testSearchesRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'searches', $this->createGuestContainer(), new Request());
        $controller->searches();
    }

    /**
     * @throws \Exception
     */
    public function testSearchesRequiresStatisticsViewLogsPermission(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainerMissing(PermissionType::STATISTICS_VIEWLOGS);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->enforceAccessControl($controller, 'searches', $container, new Request());
        $controller->searches();
    }

    /**
     * @throws \Exception
     */
    public function testSearchesReturnsArrayForAuthenticatedUser(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->searches();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertIsArray($payload);
    }

    /**
     * @throws \Exception
     */
    public function testContentHealthRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'contentHealth', $this->createGuestContainer(), new Request());
        $controller->contentHealth();
    }

    /**
     * @throws \Exception
     */
    public function testContentHealthRequiresStatisticsViewLogsPermission(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainerMissing(PermissionType::STATISTICS_VIEWLOGS);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->enforceAccessControl($controller, 'contentHealth', $container, new Request());
        $controller->contentHealth();
    }

    /**
     * @throws \Exception
     */
    public function testContentHealthReturnsCounters(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->contentHealth();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('orphaned', $payload);
        self::assertArrayHasKey('stale', $payload);
        self::assertIsInt($payload['orphaned']);
        self::assertIsInt($payload['stale']);
    }

    /**
     * @throws \Exception
     */
    public function testTopTenReturnsData(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->topTen();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertIsArray($payload);
    }

    /**
     * @throws \Exception
     */
    public function testVersionsReturnsBadRequestWhenVersionLookupFails(): void
    {
        $this->configuration->set('upgrade.releaseEnvironment', 'non-existent-release-channel');
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->versions();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
        self::assertIsString($payload['error']);
        self::assertNotSame('', trim($payload['error']));
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function testVersionsReturnsFreshCachedPayloadWithoutRemoteLookup(): void
    {
        $this->configuration->set('upgrade.releaseEnvironment', 'stable');
        $controller = $this->createController($this->createHttpClientThatMustNotBeCalled());
        $controller->setContainer($this->createAuthenticatedContainer());

        $cachedPayload = ['success' => 'phpMyFAQ 4.2.0'];
        $item = $this->cache->getItem('dashboard.versions.stable');
        $item->set(['fetchedAt' => time(), 'payload' => $cachedPayload]);
        $this->cache->save($item);

        $response = $controller->versions();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame($cachedPayload, $payload);
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function testVersionsServesStaleCacheWhenLookupFails(): void
    {
        $this->configuration->set('upgrade.releaseEnvironment', 'non-existent-release-channel');
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $stalePayload = ['success' => 'phpMyFAQ 4.1.0'];
        $item = $this->cache->getItem('dashboard.versions.non-existent-release-channel');
        // fetchedAt far in the past → stale, but still retained for fallback
        $item->set(['fetchedAt' => time() - 100_000, 'payload' => $stalePayload]);
        $this->cache->save($item);

        $response = $controller->versions();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame($stalePayload, $payload);
    }

    /**
     * A cache entry without the expected envelope must be ignored, not served.
     *
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function testVersionsIgnoresCachedEntryWithoutEnvelope(): void
    {
        $this->configuration->set('upgrade.releaseEnvironment', 'stable');
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $item = $this->cache->getItem('dashboard.versions.stable');
        $item->set('not an envelope');
        $this->cache->save($item);

        $response = $controller->versions();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function testVersionsIgnoresCachedEntryWhosePayloadIsNotAnArray(): void
    {
        $this->configuration->set('upgrade.releaseEnvironment', 'stable');
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $item = $this->cache->getItem('dashboard.versions.stable');
        $item->set(['fetchedAt' => time(), 'payload' => 'phpMyFAQ 4.2.0']);
        $this->cache->save($item);

        $response = $controller->versions();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
    }

    /**
     * The remote API answers, but knows nothing about the configured release channel.
     *
     * @throws \Exception
     */
    public function testVersionsReturnsBadRequestWhenReleaseEnvironmentIsUnknownToTheApi(): void
    {
        $httpClient = $this->createVersionsApi('4.2.0', '4.2.0');
        $this->configuration->set('upgrade.releaseEnvironment', 'non-existent-release-channel');
        $controller = $this->createController($httpClient);
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->versions();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertStringContainsString('non-existent-release-channel', $payload['error']);
    }

    /**
     * @throws \Exception
     * @throws \JsonException
     */
    public function testVerifyReturnsJsonForAuthenticatedUser(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->verify(new Request([], [], [], [], [], [], '{}'));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertIsArray($payload);
    }

    /**
     * @throws \Exception
     */
    public function testGetLayoutRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'getLayout', $this->createGuestContainer(), new Request());
        $controller->getLayout();
    }

    /**
     * @throws \Exception
     */
    public function testGetLayoutReturnsConfigKey(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->getLayout();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('config', $payload);
        self::assertIsArray($payload['config']);
    }

    /**
     * @throws \Exception
     */
    public function testSaveLayoutRejectsMissingCsrfToken(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $request = new Request([], [], [], [], [], [], json_encode(['config' => []], JSON_THROW_ON_ERROR));
        $response = $controller->saveLayout($request);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testSaveLayoutRejectsInvalidBody(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->saveLayout(new Request([], [], [], [], [], [], 'not-json'));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testResetLayoutRejectsMissingCsrfToken(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->resetLayout(new Request([], [], [], [], [], [], '{}'));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testNewsRequiresAuthentication(): void
    {
        $controller = $this->createController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->enforceAccessControl($controller, 'news', $this->createGuestContainer(), new Request());
        $controller->news();
    }

    /**
     * @throws \Exception
     */
    public function testNewsReturnsForbiddenWhenDisabled(): void
    {
        $this->configuration->set('main.enableRecentNews', 'false');
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->news();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Recent news is disabled.', $payload['error']);
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function testVersionsWarnsAboutAnAvailableUpdateAndCachesIt(): void
    {
        $controller = $this->createController($this->createVersionsApi('4.0.0', '9.9.9'));
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->versions();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('warning', $payload);
        self::assertArrayNotHasKey('success', $payload);

        $cached = $this->cache->getItem('dashboard.versions.stable')->get();
        self::assertIsArray($cached);
        self::assertSame($payload, $cached['payload']);
        self::assertEqualsWithDelta(time(), $cached['fetchedAt'], 5);
    }

    /**
     * @throws \Exception
     */
    public function testVersionsConfirmsAnUpToDateInstallation(): void
    {
        $controller = $this->createController($this->createVersionsApi('9.9.9', '9.9.9'));
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->versions();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
        self::assertStringEndsWith('phpMyFAQ 9.9.9', $payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testSaveLayoutStoresTheSanitizedWidgetList(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());
        $csrfToken = $this->createValidCsrfToken();

        $body = json_encode([
            'csrfToken' => $csrfToken,
            'config' => [
                ['key' => 'sponsor', 'visible' => false],
                ['key' => 'content-health'],
                ['key' => 'sponsor', 'visible' => true],
                ['key' => 'not-a-widget'],
                ['visible' => true],
                'not an object',
                ['key' => 'support', 'visible' => 1],
            ],
        ], JSON_THROW_ON_ERROR);

        $response = $controller->saveLayout(new Request([], [], [], [], [], [], $body));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);
        self::assertSame(
            [
                ['key' => 'sponsor', 'position' => 0, 'visible' => false],
                ['key' => 'content-health', 'position' => 1, 'visible' => true],
                ['key' => 'support', 'position' => 2, 'visible' => true],
            ],
            $payload['config'],
        );

        $stored = json_decode((string) $controller->getLayout()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($payload['config'], $stored['config']);
    }

    /**
     * @throws \Exception
     */
    public function testSaveLayoutStoresAnEmptyListWhenTheConfigIsNotAList(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());
        $csrfToken = $this->createValidCsrfToken();

        $body = json_encode(['csrfToken' => $csrfToken, 'config' => 'broken'], JSON_THROW_ON_ERROR);
        $response = $controller->saveLayout(new Request([], [], [], [], [], [], $body));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([], $payload['config']);
    }

    /**
     * @throws \Exception
     */
    public function testResetLayoutRemovesTheStoredLayout(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());
        $csrfToken = $this->createValidCsrfToken();

        $saveBody = json_encode([
            'csrfToken' => $csrfToken,
            'config' => [['key' => 'sponsor', 'visible' => false]],
        ], JSON_THROW_ON_ERROR);
        $controller->saveLayout(new Request([], [], [], [], [], [], $saveBody));

        $resetBody = json_encode(['csrfToken' => $csrfToken], JSON_THROW_ON_ERROR);
        $response = $controller->resetLayout(new Request([], [], [], [], [], [], $resetBody));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($payload['success']);

        $layout = json_decode((string) $controller->getLayout()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotSame([['key' => 'sponsor', 'position' => 0, 'visible' => false]], $layout['config']);
    }

    /**
     * @throws \Exception
     */
    public function testSaveLayoutReportsServerErrorWhenLayoutCannotBeStored(): void
    {
        self::assertNotFalse($this->dbHandle->query('DROP TABLE faqadmindashboard'));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());
        $csrfToken = $this->createValidCsrfToken();

        $body = json_encode([
            'csrfToken' => $csrfToken,
            'config' => [['key' => 'sponsor', 'visible' => false]],
        ], JSON_THROW_ON_ERROR);
        $response = $controller->saveLayout(new Request([], [], [], [], [], [], $body));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame('Could not save layout.', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testResetLayoutReportsServerErrorWhenLayoutCannotBeRemoved(): void
    {
        self::assertNotFalse($this->dbHandle->query('DROP TABLE faqadmindashboard'));

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());
        $csrfToken = $this->createValidCsrfToken();

        $resetBody = json_encode(['csrfToken' => $csrfToken], JSON_THROW_ON_ERROR);
        $response = $controller->resetLayout(new Request([], [], [], [], [], [], $resetBody));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame('Could not reset layout.', $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testResetLayoutRejectsInvalidBody(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->resetLayout(new Request([], [], [], [], [], [], 'not-json'));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function testNewsReturnsAtMostFiveEntriesAndCachesThem(): void
    {
        $news = [];
        for ($i = 1; $i <= 7; $i++) {
            $news[] = ['title' => 'News ' . $i];
        }

        $controller = $this->createNewsController(new MockHttpClient(new MockResponse(
            json_encode(['news' => $news, 'source' => 'phpmyfaq.de'], JSON_THROW_ON_ERROR),
            ['response_headers' => ['content-type' => 'application/json']],
        )));

        $response = $controller->news();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertCount(5, $payload['news']);
        self::assertSame('News 5', $payload['news'][4]['title']);
        self::assertSame('phpmyfaq.de', $payload['source']);

        $cached = $this->cache->getItem('dashboard.news')->get();
        self::assertIsArray($cached);
        self::assertSame($payload, $cached['payload']);
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function testNewsReturnsFreshCachedPayloadWithoutRemoteLookup(): void
    {
        $controller = $this->createNewsController($this->createHttpClientThatMustNotBeCalled());

        $cachedPayload = ['news' => [['title' => 'Cached']]];
        $item = $this->cache->getItem('dashboard.news');
        $item->set(['fetchedAt' => time(), 'payload' => $cachedPayload]);
        $this->cache->save($item);

        $response = $controller->news();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame($cachedPayload, $payload);
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function testNewsServesStaleCacheWhenTheServerFails(): void
    {
        $controller = $this->createNewsController(new MockHttpClient(new MockResponse('', ['http_code' => 503])));

        $stalePayload = ['news' => [['title' => 'Stale']]];
        $item = $this->cache->getItem('dashboard.news');
        $item->set(['fetchedAt' => time() - 100_000, 'payload' => $stalePayload]);
        $this->cache->save($item);

        $response = $controller->news();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame($stalePayload, $payload);
    }

    /**
     * @throws \Exception
     */
    public function testNewsReportsAFailingServerWithoutCache(): void
    {
        $controller = $this->createNewsController(new MockHttpClient(new MockResponse('', ['http_code' => 503])));

        $response = $controller->news();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertSame('Failed to fetch news.', $payload['error']);
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function testNewsServesStaleCacheWhenTheServerIsUnreachable(): void
    {
        $controller = $this->createNewsController(
            new MockHttpClient(static fn(): never => throw new TransportException('www.phpmyfaq.de is unreachable.')),
        );

        $stalePayload = ['news' => [['title' => 'Stale']]];
        $item = $this->cache->getItem('dashboard.news');
        $item->set(['fetchedAt' => time() - 100_000, 'payload' => $stalePayload]);
        $this->cache->save($item);

        $response = $controller->news();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame($stalePayload, $payload);
    }

    /**
     * @throws \Exception
     */
    public function testNewsReportsAnUnreachableServerWithoutCache(): void
    {
        $controller = $this->createNewsController(
            new MockHttpClient(static fn(): never => throw new TransportException('www.phpmyfaq.de is unreachable.')),
        );

        $response = $controller->news();
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertSame('www.phpmyfaq.de is unreachable.', $payload['error']);
    }
}
