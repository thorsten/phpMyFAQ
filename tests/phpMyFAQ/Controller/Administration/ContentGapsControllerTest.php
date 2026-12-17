<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Administration\AdminMenuBuilder;
use phpMyFAQ\CategoryAccessTestTrait;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Search;
use phpMyFAQ\Session\Token;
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

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(ContentGapsController::class)]
#[UsesNamespace('phpMyFAQ')]
final class ContentGapsControllerTest extends TestCase
{
    use CategoryAccessTestTrait;

    private Configuration $configuration;
    private Sqlite3 $dbHandle;
    private string $databasePath;
    private ?Configuration $previousConfiguration = null;

    /** The FAQ read scope of the admin; a test narrows it */
    private RightScope $faqReadScope;

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->faqReadScope = RightScope::unrestricted();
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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-content-gaps-controller-');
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

        parent::tearDown();
    }

    private function controller(): ContentGapsController
    {
        $controller = new ContentGapsController(
            new \phpMyFAQ\ContentGap\ContentGapService(
                new \phpMyFAQ\ContentGap\ContentGapRepository($this->configuration),
            ),
        );
        $controller->setContainer($this->createControllerContainer());

        return $controller;
    }

    private function seed(): void
    {
        $this->dbHandle->query('DELETE FROM faqsearches');
        $this->dbHandle->query('DELETE FROM faqquestions');
        $term = $this->dbHandle->escape(htmlspecialchars('c++ & more', ENT_QUOTES | ENT_HTML5));
        $this->dbHandle->query("INSERT INTO faqsearches (id, lang, searchterm, searchdate, results) VALUES (1, 'en', '{$term}', '2026-12-01 10:00:00', 0)");
        $this->dbHandle->query("INSERT INTO faqsearches (id, lang, searchterm, searchdate, results) VALUES (2, 'de', 'anmeldung', '2026-12-02 10:00:00', 0)");
        $this->dbHandle->query("INSERT INTO faqquestions (id, lang, username, email, category_id, question, created, is_visible, answer_id) "
            . "VALUES (1, 'en', 'Ann', 'ann@example.org', 1, 'How do I export?', '20261201100000', 'Y', 0)");
    }

    /**
     * @throws \Exception
     */
    public function testIndexShowsTheThreeLists(): void
    {
        $this->seed();

        $response = $this->controller()->index(Request::create('https://localhost/admin/statistics/content-gaps'));
        $content = (string) $response->getContent();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('pmf-table-zero-result-searches', $content);
        self::assertStringContainsString('pmf-table-unanswered-questions', $content);
        self::assertStringContainsString('anmeldung', $content);
        self::assertStringContainsString('How do I export?', $content);
        self::assertStringNotContainsString('ann@example.org', $content);
        self::assertStringContainsString('pmf-button-clear-content-gaps', $content);
    }

    /**
     * @throws \Exception
     */
    public function testShowsLowRatedFaqWithReasonCounts(): void
    {
        $this->seed();
        $this->dbHandle->query('DELETE FROM faqvoting');
        $this->dbHandle->query('DELETE FROM faqrating_feedback');
        $this->dbHandle->query('DELETE FROM faqdata');
        $this->dbHandle->query(
            "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, "
            . "email, comment, updated, date_start, date_end, notes, sticky_order) VALUES (7, 'en', 1007, 0, 'published', "
            . "0, '', 'Rated badly', 'Answer', 'Author', 'author@example.org', 'y', '20261201100000', "
            . "'00000000000000', '99991231235959', '', 0)",
        );
        $this->dbHandle->query("INSERT INTO faqvoting (id, artikel, vote, usr, datum, ip) VALUES (1, 7, 1, 1, '0', '')");
        $this->dbHandle->query('DELETE FROM faqdata_user');
        $this->dbHandle->query('DELETE FROM faqdata_group');
        $this->dbHandle->query('INSERT INTO faqdata_user (record_id, user_id) VALUES (7, -1)');
        $this->dbHandle->query('INSERT INTO faqdata_group (record_id, group_id) VALUES (7, -1)');
        $this->placeFaqInPublicCategory($this->dbHandle, 7);
        $this->dbHandle->query(
            "INSERT INTO faqrating_feedback (id, faq_id, lang, reason, comment, created) "
            . "VALUES (1, 7, 'en', 'outdated', NULL, '2026-12-01 10:00:00')",
        );

        $content = (string) $this->controller()
            ->index(Request::create('https://localhost/admin/statistics/content-gaps'))
            ->getContent();

        self::assertStringContainsString('pmf-table-low-rated-faqs', $content);
        self::assertStringContainsString('Rated badly', $content);
        self::assertStringContainsString('./faq/edit/7/en', $content);
    }

    /**
     * @throws \Exception
     */
    public function testShowsTheLatestFeedbackCommentsEscapedAndCapsThemAtFive(): void
    {
        $this->seedRatedFaq();
        for ($i = 1; $i <= 6; $i++) {
            $comment = $i === 6 ? '<script>alert(1)</script>' : sprintf('Comment number %d', $i);
            $this->dbHandle->query(sprintf(
                "INSERT INTO faqrating_feedback (id, faq_id, lang, reason, comment, created) "
                . "VALUES (%d, 7, 'en', 'outdated', '%s', '2026-12-0%d 10:00:00')",
                $i,
                $this->dbHandle->escape($comment),
                $i,
            ));
        }

        $content = (string) $this->controller()
            ->index(Request::create('https://localhost/admin/statistics/content-gaps'))
            ->getContent();

        self::assertStringContainsString('Comment number 5', $content);
        self::assertStringContainsString('Comment number 2', $content);
        self::assertStringNotContainsString('Comment number 1<', $content, 'Only the latest five are shown.');
        self::assertStringNotContainsString('<script>alert(1)</script>', $content);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $content);
    }

    private function seedRatedFaq(): void
    {
        $this->dbHandle->query('DELETE FROM faqvoting');
        $this->dbHandle->query('DELETE FROM faqrating_feedback');
        $this->dbHandle->query('DELETE FROM faqdata');
        $this->dbHandle->query(
            "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, "
            . "email, comment, updated, date_start, date_end, notes, sticky_order) VALUES (7, 'en', 1007, 0, 'published', "
            . "0, '', 'Rated badly', 'Answer', 'Author', 'author@example.org', 'y', '20261201100000', "
            . "'00000000000000', '99991231235959', '', 0)",
        );
        $this->dbHandle->query("INSERT INTO faqvoting (id, artikel, vote, usr, datum, ip) VALUES (1, 7, 1, 1, '0', '')");
        $this->dbHandle->query('DELETE FROM faqdata_user');
        $this->dbHandle->query('DELETE FROM faqdata_group');
        $this->dbHandle->query('INSERT INTO faqdata_user (record_id, user_id) VALUES (7, -1)');
        $this->dbHandle->query('INSERT INTO faqdata_group (record_id, group_id) VALUES (7, -1)');
        $this->placeFaqInPublicCategory($this->dbHandle, 7);
    }

    /**
     * @throws \Exception
     */
    public function testUnansweredQuestionsShowCategoryAndCreationDate(): void
    {
        $this->seed();
        $this->dbHandle->query('DELETE FROM faqcategories');
        $this->dbHandle->query(
            "INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active, image, show_home) "
            . "VALUES (1, 'en', 0, 'Billing questions', '', 1, -1, 1, '', 0)",
        );
        $this->dbHandle->query('DELETE FROM faqcategory_user');
        $this->dbHandle->query('DELETE FROM faqcategory_group');
        $this->dbHandle->query('INSERT INTO faqcategory_user (category_id, user_id) VALUES (1, -1)');
        $this->dbHandle->query('INSERT INTO faqcategory_group (category_id, group_id) VALUES (1, -1)');

        $content = (string) $this->controller()
            ->index(Request::create('https://localhost/admin/statistics/content-gaps'))
            ->getContent();

        $table = substr($content, (int) strpos($content, 'pmf-table-unanswered-questions'));
        self::assertStringContainsString('Billing questions', $table);
        self::assertStringContainsString('2026', $table);
        self::assertStringContainsString('Date', $table);
    }

    /**
     * @throws \Exception
     */
    public function testCreateFaqLinkCarriesTheEncodedTerm(): void
    {
        $this->seed();

        $content = (string) $this->controller()
            ->index(Request::create('https://localhost/admin/statistics/content-gaps'))
            ->getContent();

        // shown once-escaped, linked URL-encoded
        self::assertStringContainsString('c++ &amp; more', $content);
        self::assertStringNotContainsString('&amp;amp;', $content);
        self::assertStringContainsString('faq/add?question=c%2B%2B%20%26%20more&amp;lang=en', $content);
    }

    /**
     * @throws \Exception
     */
    public function testIndexAppliesTheLanguageFilterAndKeepsItInTheExportLink(): void
    {
        $this->seed();

        $content = (string) $this->controller()
            ->index(Request::create('https://localhost/admin/statistics/content-gaps?language=de'))
            ->getContent();

        self::assertStringContainsString('anmeldung', $content);
        self::assertStringNotContainsString('c++', $content);
        self::assertStringContainsString('api/content-gaps/export?language=de', $content);
    }

    /**
     * @throws \Exception
     */
    public function testTheExportLinkKeepsTheRowLimitOfThePage(): void
    {
        $this->seed();

        $content = (string) $this->controller()
            ->index(Request::create('https://localhost/admin/statistics/content-gaps?language=de&limit=5'))
            ->getContent();

        self::assertStringContainsString('api/content-gaps/export?language=de&amp;limit=5', $content);
    }

    /**
     * @throws \Exception
     */
    public function testALowRatedFaqOutsideTheReadScopeOfTheAdminIsHiddenWithItsComments(): void
    {
        $this->seedRatedFaq();
        $this->dbHandle->query(
            "INSERT INTO faqrating_feedback (id, faq_id, lang, reason, comment, created) "
            . "VALUES (1, 7, 'en', 'outdated', 'Out of scope comment', '2026-12-01 10:00:00')",
        );
        $this->faqReadScope = RightScope::ofGrants(new RightGrant(languages: ['de']));

        $content = (string) $this->controller()
            ->index(Request::create('https://localhost/admin/statistics/content-gaps'))
            ->getContent();

        self::assertStringNotContainsString('Rated badly', $content);
        self::assertStringNotContainsString('Out of scope comment', $content);
    }

    /**
     * @throws \Exception
     */
    public function testIndexFallsBackToTheUnfilteredViewOnAnInvalidFilter(): void
    {
        $this->seed();

        $response = $this->controller()
            ->index(Request::create('https://localhost/admin/statistics/content-gaps?from=yesterday'));
        $content = (string) $response->getContent();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('alert-warning', $content);
        self::assertStringContainsString('anmeldung', $content);
    }

    /**
     * @throws \Exception
     */
    public function testIndexShowsEmptyStates(): void
    {
        $this->dbHandle->query('DELETE FROM faqsearches');
        $this->dbHandle->query('DELETE FROM faqquestions');
        $this->dbHandle->query('DELETE FROM faqvoting');

        $content = (string) $this->controller()
            ->index(Request::create('https://localhost/admin/statistics/content-gaps'))
            ->getContent();

        self::assertSame(3, substr_count($content, 'pmf-content-gaps-empty'));
    }

    private function createControllerContainer(): ContainerInterface
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission->method('getScopeForRight')->willReturnCallback(fn(): RightScope => $this->faqReadScope);

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('isSuperAdmin')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(99);
        $currentUser
            ->method('getUserData')
            ->willReturnMap([
                ['display_name', 'Admin User'],
                ['email',        'admin@example.com'],
            ]);

        $session = new Session(new MockArraySessionStorage());
        $adminLog = $this->createStub(AdminLog::class);
        $adminHelper = $this->createStub(AdminMenuBuilder::class);
        $adminHelper->method('canAccessContent')->willReturn(true);
        $adminHelper->method('addMenuEntry')->willReturn('');
        $adminHelper->method('setUser')->willReturnSelf();

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session, $adminLog, $adminHelper) {
                return match ($id) {
                    'phpmyfaq.configuration' => $this->configuration,
                    'phpmyfaq.user.current_user' => $currentUser,
                    'session' => $session,
                    'phpmyfaq.admin.admin-log' => $adminLog,
                    'phpmyfaq.admin.helper' => $adminHelper,
                    default => null,
                };
            });

        return $container;
    }
}
