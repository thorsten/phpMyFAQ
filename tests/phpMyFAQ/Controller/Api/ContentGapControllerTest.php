<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use phpMyFAQ\CategoryAccessTestTrait;
use phpMyFAQ\Configuration;
use phpMyFAQ\ContentGap\ContentGapRepository;
use phpMyFAQ\ContentGap\ContentGapService;
use phpMyFAQ\EventListener\AccessControlListener;
use phpMyFAQ\Language;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Strings;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(ContentGapController::class)]
#[UsesClass(AccessControlListener::class)]
#[UsesNamespace('phpMyFAQ')]
final class ContentGapControllerTest extends TestCase
{
    use AccessControlTestTrait;
    use CategoryAccessTestTrait;
    use TestDatabaseTrait;

    private Configuration $configuration;

    protected function setUp(): void
    {
        parent::setUp();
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
        $this->forceConfigurationValue('api.enableAccess', true);
        $this->forceConfigurationValue('api.apiClientToken', 'test-token');
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_X_PMF_TOKEN']);

        parent::tearDown();
    }

    private function forceConfigurationValue(string $key, mixed $value): void
    {
        $reflection = new \ReflectionClass(Configuration::class);
        $property = $reflection->getProperty('config');
        $config = $property->getValue($this->configuration);
        $config[$key] = $value;
        $property->setValue($this->configuration, $config);
    }

    private function controller(): ContentGapController
    {
        return new ContentGapController(new ContentGapService(new ContentGapRepository($this->configuration)));
    }

    /**
     * The token is read from the request globals, like in production.
     *
     * @param array<string, string> $query
     */
    private function authenticatedRequest(array $query = []): Request
    {
        $_SERVER['HTTP_X_PMF_TOKEN'] = 'test-token';

        return new Request($query);
    }

    private function seed(): void
    {
        $db = $this->configuration->getDb();
        $db->query('DELETE FROM faqsearches');
        $db->query("INSERT INTO faqsearches (id, lang, searchterm, searchdate, results) VALUES (1, 'en', 'sso', '2026-12-01 10:00:00', 0)");
        $db->query("INSERT INTO faqsearches (id, lang, searchterm, searchdate, results) VALUES (2, 'de', 'anmeldung', '2026-12-02 10:00:00', 0)");
    }

    public function testSearchesRequireACredential(): void
    {
        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($this->controller(), 'searches', $this->createGuestContainer(), new Request());
    }

    public function testRatingsRequireACredential(): void
    {
        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($this->controller(), 'ratings', $this->createGuestContainer(), new Request());
    }

    public function testSearchesReturnZeroResultSearchesPerLanguage(): void
    {
        $this->seed();

        $response = $this->controller()->searches($this->authenticatedRequest(['language' => 'de']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            [['searchTerm' => 'anmeldung', 'language' => 'de', 'count' => 1, 'lastSearched' => '2026-12-02 10:00:00']],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testRatingsReturnAListWithReasonCounts(): void
    {
        $db = $this->configuration->getDb();
        $db->query(
            "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, email, comment, updated, date_start, date_end, created, notes, sticky_order)
             VALUES (1, 'en', 1000, 0, 'published', 0, '', 'Question', 'Answer', 'Author', 'author@example.com', 'y', '20260301010101', '00000000000000', '99991231235959', '2026-03-01 01:01:01', '', 0)",
        );
        $db->query('DELETE FROM faqvoting');
        $db->query("INSERT INTO faqvoting (id, artikel, vote, usr, datum, ip) VALUES (1, 1, 1, 1, '0', '')");
        $db->query('DELETE FROM faqdata_user');
        $db->query('DELETE FROM faqdata_group');
        $db->query('INSERT INTO faqdata_user (record_id, user_id) VALUES (1, -1)');
        $db->query('INSERT INTO faqdata_group (record_id, group_id) VALUES (1, -1)');
        $this->placeFaqInPublicCategory($db, 1);

        $response = $this->controller()->ratings($this->authenticatedRequest(['language' => 'en']));
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($data);
        self::assertCount(1, $data);
        self::assertSame(1, $data[0]['faqId']);
        self::assertEquals(1.0, $data[0]['averageRating']);
        self::assertSame(
            ['outdated', 'incomplete', 'hard_to_understand', 'did_not_answer'],
            array_keys($data[0]['reasons']),
        );
    }

    public function testAnInvalidFilterIsABadRequest(): void
    {
        $response = $this->controller()->searches($this->authenticatedRequest(['from' => 'yesterday']));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('from', (string) $response->getContent());
    }

    public function testAWrongClientTokenIsRejected(): void
    {
        $_SERVER['HTTP_X_PMF_TOKEN'] = 'wrong-token';
        $request = new Request();
        $request->headers->set('x-pmf-token', 'wrong-token');

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($this->controller(), 'searches', $this->createGuestContainer(), $request);
    }

    private function storeApiKey(string $apiKey, string $scope): void
    {
        $db = $this->configuration->getDb();
        $db->query('DELETE FROM faqapi_keys');
        $db->query(sprintf(
            'INSERT INTO faqapi_keys (id, user_id, api_key, name, scopes, last_used_at, expires_at, created)'
            . " VALUES (1, 1, '%s', 'test key', '%s', NULL, NULL, %s)",
            hash('sha256', $apiKey),
            $db->escape((string) json_encode([$scope])),
            $db->now(),
        ));
    }

    private function bearerRequest(string $apiKey): Request
    {
        return Request::create('https://faq.example.org/api/v4.0/content-gaps/searches', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $apiKey,
        ]);
    }

    public function testABearerKeyWithoutTheStatisticsReadScopeIsRejected(): void
    {
        $apiKey = 'pmf_0123456789abcdef0123456789abcdef01234567';
        $this->storeApiKey($apiKey, 'faq.read');

        $this->expectException(UnauthorizedHttpException::class);
        $this->expectExceptionMessage('lacks the "statistics.read" scope');
        $this->callWithAccessControl(
            $this->controller(),
            'searches',
            $this->createGuestContainer(),
            $this->bearerRequest($apiKey),
        );
    }

    public function testABearerKeyWithTheStatisticsReadScopeIsAcceptedForRatings(): void
    {
        $apiKey = 'pmf_0123456789abcdef0123456789abcdef01234567';
        $this->storeApiKey($apiKey, 'statistics.read');

        $response = $this->callWithAccessControl(
            $this->controller(),
            'ratings',
            $this->createGuestContainer(),
            $this->bearerRequest($apiKey),
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testABearerKeyWithoutTheStatisticsReadScopeIsRejectedForRatings(): void
    {
        $apiKey = 'pmf_0123456789abcdef0123456789abcdef01234567';
        $this->storeApiKey($apiKey, 'faq.read');

        $this->expectException(UnauthorizedHttpException::class);
        $this->expectExceptionMessage('lacks the "statistics.read" scope');
        $this->callWithAccessControl(
            $this->controller(),
            'ratings',
            $this->createGuestContainer(),
            $this->bearerRequest($apiKey),
        );
    }

    public function testABearerKeyWithTheStatisticsReadScopeIsAccepted(): void
    {
        $apiKey = 'pmf_0123456789abcdef0123456789abcdef01234567';
        $this->storeApiKey($apiKey, 'statistics.read');

        $response = $this->callWithAccessControl(
            $this->controller(),
            'searches',
            $this->createGuestContainer(),
            $this->bearerRequest($apiKey),
        );

        self::assertSame(200, $response->getStatusCode());
    }
}
