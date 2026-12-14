<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use DateTime;
use phpMyFAQ\Captcha\BuiltinCaptcha;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\CustomPage;
use phpMyFAQ\Database;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Date;
use phpMyFAQ\CustomPage\ExternalLink;
use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\Enums\PageType;
use phpMyFAQ\Helper\FaqHelper;
use phpMyFAQ\Language;
use phpMyFAQ\Mail;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Seo;
use phpMyFAQ\Service\Gravatar;
use phpMyFAQ\Strings;
use phpMyFAQ\System;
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
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(CustomPageController::class)]
#[UsesNamespace('phpMyFAQ')]
final class CustomPageControllerTest extends TestCase
{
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

        Strings::init('en');
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $configurationReflection = new \ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $this->previousConfiguration = $configurationProperty->getValue();
        $configurationProperty->setValue(null, null);

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-front-custom-page-controller-');
        self::assertNotFalse($databasePath);
        self::assertTrue(copy(PMF_TEST_DIR . '/test.db', $databasePath));
        $this->databasePath = $databasePath;

        $this->dbHandle = new Sqlite3();
        $this->dbHandle->connect($this->databasePath, '', '');
        $this->configuration = new Configuration($this->dbHandle);
        $configurationProperty->setValue(null, $this->configuration);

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

    /**
     * @throws \Exception
     */
    public function testShowReturnsNotFoundWhenSlugIsMissing(): void
    {
        $customPage = $this->createStub(CustomPage::class);
        $controller = $this->createController($customPage);
        $controller->setContainer($this->createControllerContainer(
            new Session(new MockArraySessionStorage()),
            $this->createLoggedOutCurrentUser(),
        ));

        $response = $controller->show(new Request([], [], ['slug' => '']));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertStringContainsString('404', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testShowUsesStoredSeoMetadataWhenAvailable(): void
    {
        $this->dbHandle->query(
            "DELETE FROM faqseo WHERE type = 'page' AND reference_id = 501 AND reference_language = 'en'",
        );
        $this->dbHandle->query(
            "INSERT INTO faqseo (id, type, reference_id, reference_language, title, description, slug, created)
             VALUES (501, 'page', 501, 'en', 'SEO Title', 'SEO Description', 'seo-page', '2026-03-15 10:00:00')",
        );

        $pageEntity = new CustomPageEntity()
            ->setId(501)
            ->setPageTitle('Rendered Page')
            ->setContent('<p>Page content</p>')
            ->setAuthorName('Test Author')
            ->setAuthorEmail('author@example.com')
            ->setActive(true)
            ->setCreated(new DateTime('2026-03-15 10:00:00'));

        $customPage = $this->createMock(CustomPage::class);
        $customPage->expects(self::once())->method('getBySlug')->with('seo-page', 'en')->willReturn($pageEntity);

        $controller = $this->createController($customPage);
        $controller->setContainer($this->createControllerContainer(
            new Session(new MockArraySessionStorage()),
            $this->createLoggedOutCurrentUser(),
        ));

        $response = $controller->show(new Request([], [], ['slug' => 'seo-page']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('SEO Description', (string) $response->getContent());
        self::assertStringContainsString('Rendered Page', (string) $response->getContent());

        // The default theme does not print metaTitle; a theme that does gets text Twig escapes once
        $metaTitleOf = new \ReflectionMethod(CustomPageController::class, 'metaTitleOf');
        self::assertSame('SEO Title', $metaTitleOf->invoke($controller, 'SEO Title', $pageEntity));
        self::assertSame(
            'It\'s "new" & more',
            $metaTitleOf->invoke($controller, 'It&apos;s &quot;new&quot; & more', $pageEntity),
        );
        self::assertSame('Rendered Page', $metaTitleOf->invoke($controller, '', $pageEntity));
    }

    /**
     * @throws \Exception
     */
    public function testShowFallsBackToPageDefaultsWhenSeoDataAreMissing(): void
    {
        $this->dbHandle->query(
            "DELETE FROM faqseo WHERE type = 'page' AND reference_id = 502 AND reference_language = 'en'",
        );

        $pageEntity = new CustomPageEntity()
            ->setId(502)
            ->setPageTitle('Fallback Page')
            ->setContent('<p>Fallback content</p>')
            ->setAuthorName('Fallback Author')
            ->setAuthorEmail('fallback@example.com')
            ->setActive(true)
            ->setCreated(new DateTime('2026-03-15 10:00:00'));

        $customPage = $this->createMock(CustomPage::class);
        $customPage->expects(self::once())->method('getBySlug')->with('fallback-page', 'en')->willReturn($pageEntity);

        $controller = $this->createController($customPage);
        $controller->setContainer($this->createControllerContainer(
            new Session(new MockArraySessionStorage()),
            $this->createLoggedOutCurrentUser(),
        ));

        $response = $controller->show(new Request([], [], ['slug' => 'fallback-page']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Fallback Page', (string) $response->getContent());
        self::assertStringNotContainsString('SEO Description', (string) $response->getContent());
    }

    /**
     * A failing SEO lookup must not break the page: the page title is used and the description stays empty.
     *
     * @throws \Exception
     */
    public function testShowFallsBackToPageDefaultsWhenTheSeoLookupFails(): void
    {
        $this->dbHandle->query(
            "INSERT INTO faqseo (id, type, reference_id, reference_language, title, description, slug, created)
             VALUES (504, 'page', 504, 'en', 'Stored SEO Title', 'Stored SEO Description', 'broken-seo', '2026-03-15 10:00:00')",
        );
        $this->useDatabaseDriver($this->createDatabaseDriverFailingOnSeoQueries());

        $pageEntity = new CustomPageEntity()
            ->setId(504)
            ->setPageTitle('Broken SEO Page')
            ->setContent('<p>Content without SEO</p>')
            ->setAuthorName('Test Author')
            ->setAuthorEmail('author@example.com')
            ->setActive(true)
            ->setCreated(new DateTime('2026-03-15 10:00:00'));

        $customPage = $this->createMock(CustomPage::class);
        $customPage->expects(self::once())->method('getBySlug')->with('broken-seo', 'en')->willReturn($pageEntity);

        $controller = $this->createController($customPage);
        $controller->setContainer($this->createControllerContainer(
            new Session(new MockArraySessionStorage()),
            $this->createLoggedOutCurrentUser(),
        ));

        $response = $controller->show(new Request([], [], ['slug' => 'broken-seo']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $content = (string) $response->getContent();
        self::assertStringContainsString('Broken SEO Page', $content);
        self::assertStringContainsString('<meta content="" name="description">', $content);
        self::assertStringNotContainsString('Stored SEO Title', $content);
        self::assertStringNotContainsString('Stored SEO Description', $content);
    }

    /**
     * Forwards every call to the real SQLite driver, except that queries against the SEO table fail.
     */
    private function createDatabaseDriverFailingOnSeoQueries(): DatabaseDriver
    {
        $realDriver = $this->dbHandle;
        $driver = $this->createStub(DatabaseDriver::class);

        foreach (new \ReflectionClass(DatabaseDriver::class)->getMethods() as $method) {
            $name = $method->getName();

            if ($name === 'query') {
                $driver
                    ->method('query')
                    ->willReturnCallback(static function (string $query, int $offset = 0, int $rowcount = 0) use (
                        $realDriver,
                    ): mixed {
                        if (str_contains($query, 'faqseo')) {
                            throw new Exception('SEO storage is unavailable');
                        }

                        return $realDriver->query($query, $offset, $rowcount);
                    });
                continue;
            }

            $driver
                ->method($name)
                ->willReturnCallback(static fn(mixed ...$arguments): mixed => [$realDriver, $name](...$arguments));
        }

        return $driver;
    }

    private function useDatabaseDriver(DatabaseDriver $databaseDriver): void
    {
        $configProperty = new \ReflectionProperty(Configuration::class, 'config');
        $config = $configProperty->getValue($this->configuration);
        self::assertIsArray($config);
        $config['core.database'] = $databaseDriver;
        $configProperty->setValue($this->configuration, $config);
    }

    /**
     * @throws \Exception
     */
    public function testShowRewritesFragmentLinksToTheCurrentPage(): void
    {
        $pageEntity = new CustomPageEntity()
            ->setId(503)
            ->setPageTitle('Page with contents')
            ->setContent(
                '<nav class="pmf-toc"><ul><li><a href="#toc-intro">Intro</a></li></ul></nav><h2 id="toc-intro">Intro</h2>',
            )
            ->setAuthorName('Test Author')
            ->setAuthorEmail('author@example.com')
            ->setActive(true)
            ->setCreated(new DateTime('2026-03-15 10:00:00'));

        $customPage = $this->createMock(CustomPage::class);
        $customPage->expects(self::once())->method('getBySlug')->with('toc-page', 'en')->willReturn($pageEntity);

        $controller = $this->createController($customPage);
        $controller->setContainer($this->createControllerContainer(
            new Session(new MockArraySessionStorage()),
            $this->createLoggedOutCurrentUser(),
        ));

        $request = Request::create('https://faq.example.org/page/toc-page.html');
        $request->attributes->set('slug', 'toc-page');

        $response = $controller->show($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString(
            'href="//faq.example.org/page/toc-page.html#toc-intro"',
            (string) $response->getContent(),
        );
        self::assertStringContainsString('<h2 id="toc-intro">Intro</h2>', (string) $response->getContent());
    }

    public function testAnExpiredPageIsNotFound(): void
    {
        $page = $this->newsPage(601)->setExpires(new DateTime('-1 day'));

        $response = $this->showPage($page, $this->createLoggedOutCurrentUser());

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertStringNotContainsString('Launch', (string) $response->getContent());
    }

    public function testAnExpiredPageIsShownToAUserWhoMayEditPages(): void
    {
        $page = $this->newsPage(602)->setExpires(new DateTime('-1 day'));

        $response = $this->showPage($page, $this->createEditorCurrentUser());

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Launch', (string) $response->getContent());
    }

    public function testAnInactivePageIsShownToAUserWhoMayEditPages(): void
    {
        $page = $this->newsPage(603)->setActive(false);

        $response = $this->showPage($page, $this->createEditorCurrentUser());

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Launch', (string) $response->getContent());
        self::assertStringContainsString('admin/page/edit/603', (string) $response->getContent());
    }

    public function testAnInactivePageIsNotFoundForAGuest(): void
    {
        $page = $this->newsPage(604)->setActive(false);

        $response = $this->showPage($page, $this->createLoggedOutCurrentUser());

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testAnExpiredPageIsNotFoundForAUserWhoIsNotLoggedInWhateverThePermissionSays(): void
    {
        $page = $this->newsPage(616)->setExpires(new DateTime('-1 day'));
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $currentUser = $this->createLoggedOutCurrentUser();
        $currentUser->perm = $permission;

        $response = $this->showPage($page, $currentUser);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testANewsPageShowsItsDateAuthorAndExternalLink(): void
    {
        $page = $this->newsPage(605)
            ->setPublished(new DateTime('2026-03-01 12:00:00'))
            ->setExternalLink(ExternalLink::fromStrings('https://example.org/more', 'Read more', 'self'));

        $content = (string) $this->showPage($page, $this->createLoggedOutCurrentUser())->getContent();

        self::assertStringContainsString('<time', $content);
        self::assertStringContainsString('2026', $content);
        self::assertStringContainsString('Jane Author', $content);
        self::assertStringContainsString('href="https://example.org/more"', $content);
        self::assertStringContainsString('Read more', $content);
    }

    public function testTheExternalLinkOpensInANewTabWithNoopener(): void
    {
        $page = $this->newsPage(606)->setExternalLink(
            ExternalLink::fromStrings('https://example.org/more', 'Read more', 'blank'),
        );

        $content = (string) $this->showPage($page, $this->createLoggedOutCurrentUser())->getContent();

        self::assertMatchesRegularExpression(
            '#<a href="https://example.org/more"\s+target="_blank" rel="noopener noreferrer">#',
            $content,
        );
    }

    public function testANewsPageThatAllowsCommentsShowsTheCommentForm(): void
    {
        $this->setConfigurationValue('records.allowCommentsForGuests', true);
        $page = $this->newsPage(607)->setAllowComments(true);

        $content = (string) $this->showPage($page, $this->createLoggedOutCurrentUser())->getContent();

        self::assertStringContainsString('id="pmf-add-comment-form"', $content);
        self::assertStringContainsString('name="id" id="id" value="607"', $content);
        self::assertStringContainsString('name="type" id="type" value="page"', $content);
    }

    public function testANewsPageWithCommentsOffShowsNoCommentForm(): void
    {
        $this->setConfigurationValue('records.allowCommentsForGuests', true);
        $page = $this->newsPage(608)->setAllowComments(false);

        $content = (string) $this->showPage($page, $this->createLoggedOutCurrentUser())->getContent();

        self::assertStringNotContainsString('pmf-add-comment-form', $content);
    }

    public function testAPlainPageShowsNeitherDateNorCommentForm(): void
    {
        $this->setConfigurationValue('records.allowCommentsForGuests', true);
        $page = $this->newsPage(609)
            ->setPageType(PageType::Page)
            ->setAllowComments(true)
            ->setExternalLink(ExternalLink::fromStrings('https://example.org/more', 'Read more', 'blank'));

        $content = (string) $this->showPage($page, $this->createLoggedOutCurrentUser())->getContent();

        self::assertStringNotContainsString('pmf-add-comment-form', $content);
        self::assertStringNotContainsString('pmf-page-published', $content);
        self::assertStringNotContainsString('https://example.org/more', $content);
    }

    public function testAGuestStillSeesTheExistingCommentsWhenGuestsMayNotComment(): void
    {
        $this->setConfigurationValue('records.allowCommentsForGuests', false);
        $this->storeComment(610);
        $page = $this->newsPage(610)->setAllowComments(true);

        $content = (string) $this->showPage($page, $this->createLoggedOutCurrentUser())->getContent();

        self::assertStringContainsString('card-header-comments', $content);
        self::assertStringContainsString('Stored remark', $content);
        self::assertStringNotContainsString('id="pmf-add-comment-form"', $content);
        self::assertStringNotContainsString('data-bs-target="#pmf-modal-add-comment"', $content);
        self::assertStringContainsString('You cannot comment on this entry', $content);
    }

    public function testANewsPageWithCommentsSwitchedOffStillShowsItsExistingComments(): void
    {
        $this->setConfigurationValue('records.allowCommentsForGuests', true);
        $this->storeComment(611);
        $page = $this->newsPage(611)->setAllowComments(false);

        $content = (string) $this->showPage($page, $this->createLoggedOutCurrentUser())->getContent();

        self::assertStringContainsString('card-header-comments', $content);
        self::assertStringContainsString('Stored remark', $content);
        self::assertStringNotContainsString('id="pmf-add-comment-form"', $content);
        self::assertStringContainsString('You cannot comment on this entry', $content);
    }

    public function testANewsPageThatAllowsCommentsShowsTheExistingCommentAndTheForm(): void
    {
        $this->setConfigurationValue('records.allowCommentsForGuests', true);
        $this->storeComment(612);
        $page = $this->newsPage(612)->setAllowComments(true);

        $content = (string) $this->showPage($page, $this->createLoggedOutCurrentUser())->getContent();

        self::assertStringContainsString('card-header-comments', $content);
        self::assertStringContainsString('Stored remark', $content);
        self::assertStringContainsString('id="pmf-add-comment-form"', $content);
        self::assertStringContainsString('data-bs-target="#pmf-modal-add-comment"', $content);
    }

    public function testAPlainPageWithAStrayCommentRowShowsNoComment(): void
    {
        $this->setConfigurationValue('records.allowCommentsForGuests', true);
        $this->storeComment(613);
        $page = $this->newsPage(613)->setPageType(PageType::Page)->setAllowComments(true);

        $content = (string) $this->showPage($page, $this->createLoggedOutCurrentUser())->getContent();

        self::assertStringNotContainsString('card-header-comments', $content);
        self::assertStringNotContainsString('Stored remark', $content);
        self::assertStringNotContainsString('id="pmf-add-comment-form"', $content);
    }

    /**
     * The input filter stores quotes as entities, ampersands and less-than signs as they are. Every value reaches
     * the HTML with exactly one layer of escaping, whatever the database holds.
     */
    public function testTitleAuthorAndLinkTextAreEscapedExactlyOnce(): void
    {
        $page = $this->newsPage(614)
            ->setPageTitle('It&apos;s &quot;new&quot; & <script>alert(1)</script>')
            ->setAuthorName('O&apos;Brien &quot;Jr&quot; & <script>alert(2)</script>')
            ->setExternalLink(ExternalLink::fromStrings(
                'https://example.org/more',
                'Say &apos;hi&apos; &quot;now&quot; & <script>alert(3)</script>',
                'self',
            ));

        $content = (string) $this->showPage($page, $this->createLoggedOutCurrentUser())->getContent();

        self::assertStringContainsString(
            '<h1 class="mb-4 border-bottom pb-3">It&#039;s &quot;new&quot; &amp; &lt;script&gt;alert(1)&lt;/script&gt;</h1>',
            $content,
        );
        self::assertSame(
            2,
            substr_count($content, 'O&#039;Brien &quot;Jr&quot; &amp; &lt;script&gt;alert(2)&lt;/script&gt;'),
        );
        self::assertStringContainsString(
            'Say &#039;hi&#039; &quot;now&quot; &amp; &lt;script&gt;alert(3)&lt;/script&gt;',
            $content,
        );
        self::assertStringNotContainsString('<script>alert', $content);
        foreach (['&amp;apos;', '&amp;quot;', '&amp;amp;', '&amp;lt;', '&amp;#039;'] as $doubleEscaped) {
            self::assertStringNotContainsString($doubleEscaped, $content);
        }
    }

    public function testATitleEnteredWithEntitiesForMarkupIsShownAsTextNeverAsMarkup(): void
    {
        $page = $this->newsPage(615)->setPageTitle('&lt;script&gt;alert(1)&lt;/script&gt;');

        $content = (string) $this->showPage($page, $this->createLoggedOutCurrentUser())->getContent();

        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;</h1>', $content);
        self::assertStringNotContainsString('<script>alert', $content);
    }

    private function storeComment(int $pageId): void
    {
        $this->dbHandle->query(sprintf(
            "INSERT INTO faqcomments (id_comment, id, type, usr, email, comment, datum, helped)
             VALUES (%d, %d, 'page', 'Reader', 'reader@example.com', 'Stored remark', '1767225600', '')",
            9000 + $pageId,
            $pageId,
        ));
    }

    private function newsPage(int $id): CustomPageEntity
    {
        return new CustomPageEntity()
            ->setId($id)
            ->setSlug('launch')
            ->setLanguage('en')
            ->setPageTitle('Launch')
            ->setContent('<p>We launched.</p>')
            ->setAuthorName('Jane Author')
            ->setAuthorEmail('jane@example.com')
            ->setActive(true)
            ->setPageType(PageType::News)
            ->setCreated(new DateTime('2026-03-15 10:00:00'));
    }

    private function showPage(CustomPageEntity $page, CurrentUser $currentUser): Response
    {
        $customPage = $this->createStub(CustomPage::class);
        $customPage->method('getBySlug')->willReturn($page);

        $controller = $this->createController($customPage);
        $controller->setContainer($this->createControllerContainer(
            new Session(new MockArraySessionStorage()),
            $currentUser,
        ));

        return $controller->show(new Request([], [], ['slug' => 'launch']));
    }

    private function createController(CustomPage $customPage): CustomPageController
    {
        return new CustomPageController(
            $customPage,
            new FaqHelper($this->configuration),
            new BuiltinCaptcha($this->configuration),
            new Date($this->configuration),
            new Mail($this->configuration),
            new Gravatar(),
        );
    }

    private function setConfigurationValue(string $key, mixed $value): void
    {
        $configProperty = new \ReflectionProperty(Configuration::class, 'config');
        $config = $configProperty->getValue($this->configuration);
        self::assertIsArray($config);
        $config[$key] = $value;
        $configProperty->setValue($this->configuration, $config);

        // Parts of the page render reload the settings from the database, so store the value there as well.
        $this->dbHandle->query(sprintf(
            "UPDATE faqconfig SET config_value = '%s' WHERE config_name = '%s'",
            is_bool($value) ? ($value ? 'true' : 'false') : (string) $value,
            $key,
        ));
    }

    private function createEditorCurrentUser(): CurrentUser
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('isSuperAdmin')->willReturn(false);
        $currentUser->method('getUserId')->willReturn(5);
        $currentUser->method('getLogin')->willReturn('editor');
        $currentUser->method('getUserData')->willReturn('');

        return $currentUser;
    }

    private function createControllerContainer(SessionInterface $session, CurrentUser $currentUser): ContainerInterface
    {
        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session): mixed {
                return match ($id) {
                    'phpmyfaq.configuration' => $this->configuration,
                    'phpmyfaq.user.current_user' => $currentUser,
                    'session' => $session,
                    'phpmyfaq.system' => new System(),
                    'phpmyfaq.seo' => new Seo($this->configuration),
                    default => null,
                };
            });

        return $container;
    }

    private function createLoggedOutCurrentUser(): CurrentUser
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(false);

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(false);
        $currentUser->method('isSuperAdmin')->willReturn(false);
        $currentUser->method('getUserId')->willReturn(-1);
        $currentUser->method('getLogin')->willReturn('');
        $currentUser->method('getUserData')->willReturn('');

        return $currentUser;
    }
}
