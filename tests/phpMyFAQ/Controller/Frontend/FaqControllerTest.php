<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use phpMyFAQ\Bookmark;
use phpMyFAQ\Captcha\CaptchaInterface;
use phpMyFAQ\Captcha\Helper\CaptchaHelperInterface;
use phpMyFAQ\Category;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Date;
use phpMyFAQ\Entity\Comment;
use phpMyFAQ\Faq;
use phpMyFAQ\Language;
use phpMyFAQ\Mail;
use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Service\Gravatar;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(FaqController::class)]
#[UsesNamespace('phpMyFAQ')]
final class FaqControllerTest extends TestCase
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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-faq-controller-');
        self::assertNotFalse($databasePath);
        self::assertTrue(copy(PMF_TEST_DIR . '/test.db', $databasePath));
        $this->databasePath = $databasePath;

        $this->dbHandle = new Sqlite3();
        $this->dbHandle->connect($this->databasePath, '', '');
        $this->configuration = new Configuration($this->dbHandle);
        $configurationProperty->setValue(null, $this->configuration);
        $this->initializeDatabaseStatics($this->dbHandle);

        $language = new Language($this->configuration, new Session(new MockArraySessionStorage()));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);
    }

    protected function tearDown(): void
    {
        $configurationReflection = new \ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $configurationProperty->setValue(null, $this->previousConfiguration);

        if (isset($this->dbHandle)) {
            $this->dbHandle->close();
            $databaseReflection = new \ReflectionClass(Database::class);
            $databaseDriverProperty = $databaseReflection->getProperty('databaseDriver');
            $databaseDriverProperty->setValue(null, null);
            $dbTypeProperty = $databaseReflection->getProperty('dbType');
            $dbTypeProperty->setValue(null, '');
        }

        if (isset($this->databasePath) && is_file($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();
    }

    /**
     * @throws \ReflectionException
     * @throws \Exception
     */
    public function testPrepareCommentsDataFormatsAndEscapesCommentData(): void
    {
        $date = $this->createMock(Date::class);
        $date->expects(self::once())->method('format')->with('20260301120000')->willReturn('2026-03-01');

        $mail = $this->createMock(Mail::class);
        $mail
            ->expects(self::once())
            ->method('safeEmail')
            ->with('john@example.com')
            ->willReturn('john [at] example.com');

        $gravatar = $this->createMock(Gravatar::class);
        $gravatar
            ->expects(self::once())
            ->method('getImage')
            ->with('john@example.com', ['class' => 'img-thumbnail'])
            ->willReturn('<img src="avatar.png">');

        $controller = $this->createController($date, $mail, $gravatar);

        $comment = new Comment()
            ->setId(7)
            ->setEmail('john@example.com')
            ->setUsername('<John>')
            ->setDate('20260301120000')
            ->setComment('Visit https://example.com');

        $result = $this->invokePrivateMethod($controller, 'prepareCommentsData', [[$comment]]);

        self::assertSame(7, $result['comments'][0]['id']);
        self::assertSame('&lt;John&gt;', $result['comments'][0]['username']);
        self::assertSame(
            'Visit <a href="https://example.com">https://example.com</a>',
            $result['comments'][0]['comment'],
        );
        self::assertSame('<img src="avatar.png">', $result['gravatarImages'][7]);
        self::assertSame('john [at] example.com', $result['safeEmails'][7]);
        self::assertSame('2026-03-01', $result['formattedDates'][7]);
    }

    /**
     * @throws \Exception
     */
    public function testShowReturnsNotFoundWhenFaqIsNotLinkedToCategory(): void
    {
        $this->seedFaqRow(faqId: 1);
        // Readable through category 1, but requested under category 999.
        $this->seedCategoryFor(faqId: 1);

        $faq = new Faq($this->configuration);
        $faq->getFaq(1);

        $category = $this
            ->getMockBuilder(Category::class)
            ->setConstructorArgs([$this->configuration, [-1]])
            ->onlyMethods(['categoryHasLinkToFaq'])
            ->getMock();
        $category->expects(self::once())->method('categoryHasLinkToFaq')->with(1, 999)->willReturn(false);

        $controller = $this->createController(
            $this->createMock(Date::class),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            $faq,
            $category,
        );

        $response = $controller->show(
            new \Symfony\Component\HttpFoundation\Request(
                [],
                [],
                ['categoryId' => '999', 'faqId' => '1', 'faqLang' => 'en', 'slug' => 'faq-title'],
            ),
        );

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    /**
     * The detail page used to render a deactivated FAQ with an "inactive article" notice,
     * which still disclosed its title, solution ID, author and update date. The check has
     * to run before the category link lookup and before the visit is tracked.
     *
     * @throws \Exception
     */
    public function testShowReturnsNotFoundForInactiveFaq(): void
    {
        $this->seedFaqRow(faqId: 2, status: 'draft');

        $faq = new Faq($this->configuration);

        $category = $this
            ->getMockBuilder(Category::class)
            ->setConstructorArgs([$this->configuration, [-1]])
            ->onlyMethods(['categoryHasLinkToFaq'])
            ->getMock();
        $category->expects(self::never())->method('categoryHasLinkToFaq');

        $controller = $this->createController(
            $this->createMock(Date::class),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            $faq,
            $category,
        );

        $response = $controller->show(
            new \Symfony\Component\HttpFoundation\Request(
                [],
                [],
                ['categoryId' => '1', 'faqId' => '2', 'faqLang' => 'en', 'slug' => 'faq-title'],
            ),
        );

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    /**
     * A record in review is just as unpublished as a draft — the detail page must not
     * disclose it either.
     *
     * @throws \Exception
     */
    public function testShowReturnsNotFoundForReviewFaq(): void
    {
        $this->seedFaqRow(faqId: 3, status: 'review');

        $faq = new Faq($this->configuration);

        $category = $this
            ->getMockBuilder(Category::class)
            ->setConstructorArgs([$this->configuration, [-1]])
            ->onlyMethods(['categoryHasLinkToFaq'])
            ->getMock();
        $category->expects(self::never())->method('categoryHasLinkToFaq');

        $controller = $this->createController(
            $this->createMock(Date::class),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            $faq,
            $category,
        );

        $response = $controller->show(
            new \Symfony\Component\HttpFoundation\Request(
                [],
                [],
                ['categoryId' => '1', 'faqId' => '3', 'faqLang' => 'en', 'slug' => 'faq-title'],
            ),
        );

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    /**
     * The route language is interpolated into SQL by several sinks and stored in the session,
     * so anything that is not a phpMyFAQ-supported language code must be rejected up front.
     *
     * @throws \Exception
     */
    public function testShowReturnsNotFoundForUnsupportedLanguage(): void
    {
        $this->seedFaqRow(faqId: 4);
        Language::$language = 'en';

        $faq = new Faq($this->configuration);

        $category = $this
            ->getMockBuilder(Category::class)
            ->setConstructorArgs([$this->configuration, [-1]])
            ->onlyMethods(['categoryHasLinkToFaq'])
            ->getMock();
        $category->expects(self::never())->method('categoryHasLinkToFaq');

        $controller = $this->createController(
            $this->createMock(Date::class),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            $faq,
            $category,
        );

        $response = $controller->show(
            new \Symfony\Component\HttpFoundation\Request(
                [],
                [],
                ['categoryId' => '1', 'faqId' => '4', 'faqLang' => "en' OR 1=1 --", 'slug' => 'faq-title'],
            ),
        );

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame('en', Language::$language);
    }

    public function testShowRouteRestrictsLanguageParameterToLanguageCodes(): void
    {
        $attributes = new \ReflectionMethod(FaqController::class, 'show')->getAttributes(
            \Symfony\Component\Routing\Attribute\Route::class,
        );

        self::assertCount(1, $attributes);
        $route = $attributes[0]->newInstance();
        $requirement = (string) ($route->requirements['faqLang'] ?? '');

        self::assertSame(1, preg_match('#^' . $requirement . '$#', 'en'));
        self::assertSame(1, preg_match('#^' . $requirement . '$#', 'pt_br'));
        self::assertSame(0, preg_match('#^' . $requirement . '$#', "en' OR 1=1"));
    }

    /**
     * Seeds a guest-readable FAQ. Defaults describe a visible record.
     */
    /**
     * Links the FAQ to a category every visitor may see.
     */
    private function seedCategoryFor(int $faqId, int $categoryId = 1): void
    {
        $this->dbHandle->query(sprintf('DELETE FROM faqcategories WHERE id = %d', $categoryId));
        $this->dbHandle->query(sprintf('DELETE FROM faqcategoryrelations WHERE category_id = %d', $categoryId));
        $this->dbHandle->query(sprintf('DELETE FROM faqcategory_user WHERE category_id = %d', $categoryId));
        $this->dbHandle->query(sprintf('DELETE FROM faqcategory_group WHERE category_id = %d', $categoryId));

        $this->dbHandle->query(sprintf(
            "INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active, show_home, image)
             VALUES (%d, 'en', 0, 'Rendered category', '', 1, -1, 1, 1, '')",
            $categoryId,
        ));
        $this->dbHandle->query(sprintf(
            "INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (%d, 'en', %d, 'en')",
            $categoryId,
            $faqId,
        ));
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqcategory_user (category_id, user_id) VALUES (%d, -1)',
            $categoryId,
        ));
        $this->dbHandle->query(sprintf(
            'INSERT INTO faqcategory_group (category_id, group_id) VALUES (%d, -1)',
            $categoryId,
        ));
    }

    private function showRequest(int $categoryId, int $faqId): \Symfony\Component\HttpFoundation\Request
    {
        $request = new \Symfony\Component\HttpFoundation\Request(
            [],
            [],
            [
                'categoryId' => (string) $categoryId,
                'faqId' => (string) $faqId,
                'faqLang' => 'en',
                'slug' => 'faq-title',
            ],
        );
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    /**
     * The permissions of a category override those of its FAQs: a FAQ that is public in one
     * category is not shown under a category restricted to another user.
     */
    public function testShowReturnsNotFoundUnderACategoryTheVisitorMayNotEnter(): void
    {
        $this->seedFaqRow(faqId: 1);
        $this->seedCategoryFor(faqId: 1);
        $this->seedCategoryFor(faqId: 1, categoryId: 2);
        $this->dbHandle->query('UPDATE faqcategory_user SET user_id = 5 WHERE category_id = 2');
        $this->configuration->getAll();

        $controller = $this->createController(
            new Date($this->configuration),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            currentUser: $this->createCurrentUserStub(-1, false),
        );

        self::assertSame(
            \Symfony\Component\HttpFoundation\Response::HTTP_OK,
            $controller->show($this->showRequest(1, 1))->getStatusCode(),
        );

        $response = $controller->show($this->showRequest(2, 1));

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame('', (string) $response->getContent());
    }

    public function testShowRendersAPublishedFaqForGuests(): void
    {
        $this->seedFaqRow(faqId: 1);
        $this->seedCategoryFor(faqId: 1);
        $this->configuration->getAll();

        $controller = $this->createController(
            new Date($this->configuration),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            currentUser: $this->createCurrentUserStub(-1, false),
        );

        $response = $controller->show($this->showRequest(1, 1));

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_OK, $response->getStatusCode());
        $content = (string) $response->getContent();
        self::assertStringContainsString('Unreleased product name', $content);
        self::assertStringContainsString('Answer body', $content);
        self::assertStringContainsString('solution_id_1001.html', $content);
        // Comments are disabled on the record, so the invitation to comment is replaced.
        self::assertStringContainsString((string) Translation::get(key: 'msgWriteNoComment'), $content);
        self::assertStringNotContainsString('internal notes', $content);
        // The negative-vote feedback form is rendered hidden, with the reasons as radios.
        self::assertStringContainsString('id="pmf-rating-feedback"', $content);
        self::assertStringContainsString('value="did_not_answer"', $content);
    }

    public function testShowRevealsNotesAndBookmarkStateToEditors(): void
    {
        $this->seedFaqRow(faqId: 1);
        $this->seedCategoryFor(faqId: 1);
        $this->configuration->getAll();

        $controller = $this->createController(
            new Date($this->configuration),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            currentUser: $this->createCurrentUserStub(1, true),
        );

        $response = $controller->show($this->showRequest(1, 1));

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_OK, $response->getStatusCode());
        $content = (string) $response->getContent();
        self::assertStringContainsString('internal notes', $content);
        self::assertStringContainsString('bi bi-bookmark', $content);
        self::assertStringContainsString('admin/faq/edit/1/en', $content);
    }

    /**
     * An editor whose edit_faq right is restricted to other categories or languages gets the
     * public page like everyone else: no private notes and no edit link, matching the 403 the
     * admin edit route returns for the same FAQ.
     */
    public function testShowHidesNotesFromEditorsWithoutScopeForTheFaq(): void
    {
        $this->seedFaqRow(faqId: 1);
        $this->seedCategoryFor(faqId: 1);
        $this->configuration->getAll();

        $controller = $this->createController(
            new Date($this->configuration),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            currentUser: $this->createCurrentUserStub(1, true, inEditScope: false),
        );

        $response = $controller->show($this->showRequest(1, 1));

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_OK, $response->getStatusCode());
        $content = (string) $response->getContent();
        self::assertStringContainsString('Answer body', $content);
        self::assertStringNotContainsString('internal notes', $content);
        self::assertStringNotContainsString('admin/faq/edit/1/en', $content);
    }

    /**
     * The edit link and the private notes follow the categories of the record in its own
     * language. The page is shown in German, the record exists in English only, and the German
     * category rows point to category 2 while the English record lives in category 1.
     */
    public function testShowRevealsNotesToEditorsCoveredForTheRecordInItsOwnLanguage(): void
    {
        $category = $this->seedRecordWhosePageLanguageCategoriesDiffer();

        $controller = $this->createController(
            new Date($this->configuration),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            category: $category,
            currentUser: $this->createCurrentUserStub(1, true, scope: RightScope::ofGrants(new RightGrant([1]))),
        );
        $category->setLanguage('de');

        $content = $this->showInGerman($controller);

        self::assertStringContainsString('internal notes', $content);
        self::assertStringContainsString('admin/faq/edit/1/en', $content);
    }

    public function testShowHidesNotesFromEditorsCoveredOnlyForThePageLanguageCategories(): void
    {
        $category = $this->seedRecordWhosePageLanguageCategoriesDiffer();

        $controller = $this->createController(
            new Date($this->configuration),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            category: $category,
            currentUser: $this->createCurrentUserStub(1, true, scope: RightScope::ofGrants(new RightGrant([2]))),
        );
        $category->setLanguage('de');

        $content = $this->showInGerman($controller);

        self::assertStringContainsString('Answer body', $content);
        self::assertStringNotContainsString('internal notes', $content);
        self::assertStringNotContainsString('admin/faq/edit/1/en', $content);
    }

    private function seedRecordWhosePageLanguageCategoriesDiffer(): Category
    {
        $this->seedFaqRow(faqId: 1);
        $this->seedCategoryFor(faqId: 1);
        $this->dbHandle->query('DELETE FROM faqcategories WHERE id = 2');
        $this->dbHandle->query('DELETE FROM faqcategoryrelations WHERE category_id = 2');
        $this->dbHandle->query(
            "INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active, show_home, image)
             VALUES (2, 'de', 0, 'Deutsche Kategorie', '', 1, -1, 1, 1, '')",
        );
        $this->dbHandle->query(
            "INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (2, 'de', 1, 'de')",
        );
        $this->configuration->getAll();

        return new Category($this->configuration, [-1]);
    }

    private function showInGerman(FaqController $controller): string
    {
        $request = $this->showRequest(1, 1);
        $request->attributes->set('faqLang', 'de');

        $originalLanguage = Language::$language;
        try {
            $response = $controller->show($request);
        } finally {
            Language::$language = $originalLanguage;
        }

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_OK, $response->getStatusCode());

        return (string) $response->getContent();
    }

    public function testSolutionRedirectsToTheFaqPage(): void
    {
        $this->seedFaqRow(faqId: 1);
        $this->seedCategoryFor(faqId: 1);

        $controller = $this->createController(
            $this->createMock(Date::class),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            currentUser: $this->createCurrentUserStub(-1, false),
        );

        $response = $controller->solution(
            new \Symfony\Component\HttpFoundation\Request([], [], ['solutionId' => '1001']),
        );

        self::assertSame(
            \Symfony\Component\HttpFoundation\Response::HTTP_MOVED_PERMANENTLY,
            $response->getStatusCode(),
        );
        self::assertSame(
            $this->configuration->getDefaultUrl() . 'content/1/1/en/unreleased-product-name.html',
            $response->headers->get('Location'),
        );
    }

    public function testContentRedirectResolvesTheCategoryAndSlug(): void
    {
        $this->seedFaqRow(faqId: 1);
        $this->seedCategoryFor(faqId: 1);

        $controller = $this->createController(
            $this->createMock(Date::class),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            currentUser: $this->createCurrentUserStub(-1, false),
        );

        $response = $controller->contentRedirect(
            new \Symfony\Component\HttpFoundation\Request([], [], ['faqId' => '1', 'faqLang' => 'en']),
        );

        self::assertSame(
            \Symfony\Component\HttpFoundation\Response::HTTP_MOVED_PERMANENTLY,
            $response->getStatusCode(),
        );
        self::assertSame(
            $this->configuration->getDefaultUrl() . 'content/1/1/en/unreleased-product-name.html',
            $response->headers->get('Location'),
        );
    }

    /**
     * The FAQ page refuses a category the requester may not enter: the short URL has to redirect
     * to a category of the translation that admits the requester, not to the first one.
     */
    public function testContentRedirectSkipsACategoryTheRequesterMayNotEnter(): void
    {
        $this->seedFaqRow(faqId: 1);
        $this->seedCategoryFor(faqId: 1, categoryId: 1);
        $this->seedCategoryFor(faqId: 1, categoryId: 2);
        $this->dbHandle->query('UPDATE faqcategory_user SET user_id = 7 WHERE category_id = 1');

        $controller = $this->createController(
            $this->createMock(Date::class),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            currentUser: $this->createCurrentUserStub(-1, false),
        );

        $response = $controller->contentRedirect(
            new \Symfony\Component\HttpFoundation\Request([], [], ['faqId' => '1', 'faqLang' => 'en']),
        );

        self::assertSame(
            $this->configuration->getDefaultUrl() . 'content/2/1/en/unreleased-product-name.html',
            $response->headers->get('Location'),
        );
    }

    public function testAddRendersTheFormForUsersAllowedToAddFaqs(): void
    {
        $this->seedFaqRow(faqId: 1);
        $this->seedCategoryFor(faqId: 1);
        $this->configuration->getAll();

        $controller = $this->createController(
            $this->createMock(Date::class),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            currentUser: $this->createCurrentUserStub(1, true),
        );

        $request = new \Symfony\Component\HttpFoundation\Request(['cat' => '1']);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $response = $controller->add($request);

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_OK, $response->getStatusCode());
        $content = (string) $response->getContent();
        self::assertStringContainsString((string) Translation::get(key: 'msgNewContentHeader'), $content);
        self::assertStringContainsString('Rendered category', $content);
    }

    /**
     * Form data rows that are not plain row objects carry no input definition and must not end up in the template.
     *
     * @throws \ReflectionException
     * @throws \Exception
     */
    public function testAddSkipsFormDataEntriesThatAreNoRowObjects(): void
    {
        $this->seedFaqRow(faqId: 1);
        $this->seedCategoryFor(faqId: 1);
        $this->configuration->getAll();
        $this->setDatabaseDriver($this->createDatabaseDriverWithForeignFormDataRow());

        $controller = $this->createController(
            $this->createMock(Date::class),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            currentUser: $this->createCurrentUserStub(1, true),
        );

        $request = new \Symfony\Component\HttpFoundation\Request(['cat' => '1']);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $response = $controller->add($request);

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_OK, $response->getStatusCode());
        $content = (string) $response->getContent();
        self::assertStringContainsString((string) Translation::get(key: 'msgNewContentHeader'), $content);
        self::assertStringNotContainsString('Foreign form row label', $content);
    }

    /**
     * Forwards every call to the real SQLite driver, but answers the form definition query with a
     * single row object that is not a stdClass.
     */
    private function createDatabaseDriverWithForeignFormDataRow(): DatabaseDriver
    {
        $realDriver = $this->dbHandle;
        $formsResult = null;
        $driver = $this->createStub(DatabaseDriver::class);

        foreach (new \ReflectionClass(DatabaseDriver::class)->getMethods() as $method) {
            $name = $method->getName();

            if ($name === 'query') {
                $driver
                    ->method('query')
                    ->willReturnCallback(static function (string $query, int $offset = 0, int $rowcount = 0) use (
                        $realDriver,
                        &$formsResult,
                    ): mixed {
                        $result = $realDriver->query($query, $offset, $rowcount);
                        if (str_contains($query, 'faqforms')) {
                            $formsResult = $result;
                        }

                        return $result;
                    });
                continue;
            }

            if ($name === 'fetchAll') {
                $driver
                    ->method('fetchAll')
                    ->willReturnCallback(static function (mixed $result) use ($realDriver, &$formsResult): ?array {
                        if ($formsResult !== null && $result === $formsResult) {
                            return [
                                new class {
                                    public string $input_lang = 'en';
                                    public int $input_id = 1;
                                    public string $input_label = 'Foreign form row label';
                                    public int $input_active = 1;
                                    public int $input_required = 1;
                                },
                            ];
                        }

                        return $realDriver->fetchAll($result);
                    });
                continue;
            }

            $driver
                ->method($name)
                ->willReturnCallback(static fn(mixed ...$arguments): mixed => [$realDriver, $name](...$arguments));
        }

        return $driver;
    }

    private function seedFaqRow(int $faqId, string $status = 'published'): void
    {
        $this->dbHandle->query(sprintf('DELETE FROM faqdata WHERE id = %d', $faqId));
        $this->dbHandle->query(sprintf('DELETE FROM faqdata_user WHERE record_id = %d', $faqId));
        $this->dbHandle->query(sprintf('DELETE FROM faqdata_group WHERE record_id = %d', $faqId));

        $this->dbHandle->query(sprintf(
            "INSERT INTO faqdata
                (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content,
                 author, email, comment, updated, date_start, date_end, notes)
             VALUES
                (%d, 'en', %d, 0, '%s', 0, 'keyword', 'Unreleased product name', 'Answer body',
                 'Draft Author', 'draft@example.org', 'n', '20260101120000',
                 '00000000000000', '99991231235959', 'internal notes')",
            $faqId,
            1000 + $faqId,
            $status,
        ));
        $this->dbHandle->query(sprintf('INSERT INTO faqdata_user (record_id, user_id) VALUES (%d, -1)', $faqId));
        $this->dbHandle->query(sprintf('INSERT INTO faqdata_group (record_id, group_id) VALUES (%d, -1)', $faqId));
    }

    /**
     * @throws \Exception
     */
    public function testAddRedirectsGuestsToLoginWhenGuestFaqsAreDisabled(): void
    {
        $this->configuration->getAll();
        $this->setConfigurationValue('records.allowNewFaqsForGuests', 'false');

        $guestUser = $this->createCurrentUserStub(-1, false);
        $controller = $this->createController(
            $this->createMock(Date::class),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            currentUser: $guestUser,
        );

        $response = $controller->add(new \Symfony\Component\HttpFoundation\Request());

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_FOUND, $response->getStatusCode());
        self::assertSame($this->configuration->getDefaultUrl() . 'login', $response->headers->get('Location'));
    }

    /**
     * @throws \Exception
     */
    public function testAddRedirectsLoggedInUsersHomeWhenFaqAddPermissionIsMissing(): void
    {
        $loggedInUser = $this->createCurrentUserStub(42, false);
        $controller = $this->createController(
            $this->createMock(Date::class),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            currentUser: $loggedInUser,
        );

        $response = $controller->add(new \Symfony\Component\HttpFoundation\Request());

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_FOUND, $response->getStatusCode());
        self::assertSame($this->configuration->getDefaultUrl(), $response->headers->get('Location'));
    }

    /**
     * @throws \Exception
     */
    public function testContentRedirectReturnsNotFoundWhenFaqRowCannotBeFetched(): void
    {
        $faq = $this->createMock(Faq::class);
        $faq->expects(self::once())->method('getFaqResult')->with(42, 'en')->willReturn('faq-result');

        $databaseDriver = $this->createMock(DatabaseDriver::class);
        $databaseDriver->expects(self::once())->method('numRows')->with('faq-result')->willReturn(1);
        $databaseDriver->expects(self::once())->method('fetchObject')->with('faq-result')->willReturn(false);

        $this->setDatabaseDriver($databaseDriver);

        $controller = $this->createController(
            $this->createMock(Date::class),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            faq: $faq,
        );

        $response = $controller->contentRedirect(
            new \Symfony\Component\HttpFoundation\Request([], [], ['faqId' => '42', 'faqLang' => 'en']),
        );

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testContentRedirectReturnsNotFoundWhenFaqHasNoLinkedCategory(): void
    {
        $faq = $this->createMock(Faq::class);
        $faq->expects(self::once())->method('getFaqResult')->with(42, 'en')->willReturn('faq-result');
        $faq->expects(self::once())->method('isFaqAccessibleForUser')->with(42, 'en')->willReturn(true);
        $faq->expects(self::once())->method('getReadableCategoryId')->with(42, 'en')->willReturn(null);

        $databaseDriver = $this->createMock(DatabaseDriver::class);
        $databaseDriver->expects(self::once())->method('numRows')->with('faq-result')->willReturn(1);
        $databaseDriver
            ->expects(self::once())
            ->method('fetchObject')
            ->with('faq-result')
            ->willReturn((object) ['thema' => 'Linked question']);

        $this->setDatabaseDriver($databaseDriver);

        $controller = $this->createController(
            $this->createMock(Date::class),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            faq: $faq,
        );

        $response = $controller->contentRedirect(
            new \Symfony\Component\HttpFoundation\Request([], [], ['faqId' => '42', 'faqLang' => 'en']),
        );

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    private function createController(
        Date $date,
        Mail $mail,
        Gravatar $gravatar,
        ?Faq $faq = null,
        ?Category $category = null,
        ?CurrentUser $currentUser = null,
        ?Bookmark $bookmark = null,
    ): FaqController {
        $currentUser ??= new CurrentUser($this->configuration);
        $faq ??= new Faq($this->configuration);
        $category ??= new Category($this->configuration, [-1]);
        $category->setLanguage('en');
        $bookmark ??= new Bookmark($this->configuration, $currentUser);

        $controller = new FaqController(
            $this->createMock(CaptchaInterface::class),
            $this->createMock(CaptchaHelperInterface::class),
            $faq,
            $category,
            $bookmark,
            $date,
            $mail,
            $gravatar,
        );

        $configurationProperty = new \ReflectionProperty($controller, 'configuration');
        $configurationProperty->setValue($controller, $this->configuration);

        $currentUserProperty = new \ReflectionProperty($controller, 'currentUser');
        $currentUserProperty->setValue($controller, $currentUser);

        return $controller;
    }

    /**
     * @throws \ReflectionException
     */
    private function invokePrivateMethod(object $object, string $methodName, array $arguments): mixed
    {
        $reflectionMethod = new \ReflectionMethod($object, $methodName);

        return $reflectionMethod->invokeArgs($object, $arguments);
    }

    private function initializeDatabaseStatics(Sqlite3 $dbHandle): void
    {
        $databaseReflection = new \ReflectionClass(Database::class);
        $databaseDriverProperty = $databaseReflection->getProperty('databaseDriver');
        $databaseDriverProperty->setValue(null, $dbHandle);
        $dbTypeProperty = $databaseReflection->getProperty('dbType');
        $dbTypeProperty->setValue(null, 'sqlite3');
        Database::setTablePrefix('');
    }

    private function setDatabaseDriver(\phpMyFAQ\Database\DatabaseDriver $databaseDriver): void
    {
        $reflection = new \ReflectionClass(Configuration::class);
        $configProperty = $reflection->getProperty('config');
        $config = $configProperty->getValue($this->configuration);
        self::assertIsArray($config);
        $config['core.database'] = $databaseDriver;
        $configProperty->setValue($this->configuration, $config);
    }

    private function setConfigurationValue(string $key, mixed $value): void
    {
        $reflection = new \ReflectionClass(Configuration::class);
        $configProperty = $reflection->getProperty('config');
        $config = $configProperty->getValue($this->configuration);
        self::assertIsArray($config);
        $config[$key] = $value;
        $configProperty->setValue($this->configuration, $config);
    }

    private function createCurrentUserStub(
        int $userId,
        bool $canAddFaq,
        bool $inEditScope = true,
        ?RightScope $scope = null,
    ): CurrentUser {
        $permission = $this->createMock(BasicPermission::class);
        $permission->method('hasPermission')->willReturn($canAddFaq);
        $permission
            ->method('getScopeForRight')
            ->willReturn($scope ?? ($inEditScope ? RightScope::unrestricted() : RightScope::none()));
        $permission->expects($this->atLeastOnce())->method('getUserGroups')->with($userId)->willReturn([-1]);

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('getUserId')->willReturn($userId);
        $currentUser->method('isLoggedIn')->willReturn($userId > 0);
        $currentUser->method('getUserData')->willReturn('');

        return $currentUser;
    }

    /**
     * @throws \ReflectionException
     * @throws \Exception
     */
    public function testPrepareCommentsDataSkipsEntriesThatAreNoComments(): void
    {
        $date = $this->createMock(Date::class);
        $date->expects(self::never())->method('format');
        $mail = $this->createMock(Mail::class);
        $mail->expects(self::never())->method('safeEmail');
        $gravatar = $this->createMock(Gravatar::class);
        $gravatar->expects(self::never())->method('getImage');

        $controller = $this->createController($date, $mail, $gravatar);

        $result = $this->invokePrivateMethod($controller, 'prepareCommentsData', [[['id' => 7], 'plain text']]);

        self::assertSame(
            ['comments' => [], 'gravatarImages' => [], 'safeEmails' => [], 'formattedDates' => []],
            $result,
        );
    }

    public function testShowFallsBackToTheConfiguredLanguageWithoutALanguageAttribute(): void
    {
        $this->seedFaqRow(faqId: 1);
        $this->seedCategoryFor(faqId: 1);
        $this->configuration->getAll();

        $controller = $this->createController(
            new Date($this->configuration),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            currentUser: $this->createCurrentUserStub(-1, false),
        );

        $request = new \Symfony\Component\HttpFoundation\Request(
            [],
            [],
            ['categoryId' => '1', 'faqId' => '1', 'slug' => 'faq-title'],
        );
        $request->setSession(new Session(new MockArraySessionStorage()));

        $response = $controller->show($request);

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Answer body', (string) $response->getContent());
    }

    public function testShowSwitchesTheSessionLanguageToTheRequestedOne(): void
    {
        $this->seedFaqRow(faqId: 1);
        $this->seedCategoryFor(faqId: 1);
        $this->configuration->getAll();

        $controller = $this->createController(
            new Date($this->configuration),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            currentUser: $this->createCurrentUserStub(-1, false),
        );

        $request = new \Symfony\Component\HttpFoundation\Request(
            [],
            [],
            ['categoryId' => '1', 'faqId' => '1', 'faqLang' => 'de', 'slug' => 'faq-title'],
        );
        $request->setSession(new Session(new MockArraySessionStorage()));

        $originalLanguage = Language::$language;
        try {
            $response = $controller->show($request);

            self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_OK, $response->getStatusCode());
            self::assertSame('de', Language::$language);
        } finally {
            Language::$language = $originalLanguage;
        }
    }

    public function testShowTogglesTheBookmarkAndRevealsTheAuthorForLoggedInUsers(): void
    {
        $this->seedFaqRow(faqId: 1);
        $this->seedCategoryFor(faqId: 1);
        $this->configuration->getAll();

        $createController = function (): FaqController {
            $permission = $this->createMock(BasicPermission::class);
            $permission->method('hasPermission')->willReturn(false);
            $permission->method('getUserGroups')->willReturn([-1]);

            $currentUser = $this->createMock(CurrentUser::class);
            $currentUser->perm = $permission;
            $currentUser->method('getUserId')->willReturn(1);
            $currentUser->method('isLoggedIn')->willReturn(true);
            $currentUser->method('getUserData')->willReturn('');
            $currentUser
                ->expects(self::once())
                ->method('getUserVisibilityByEmail')
                ->with('draft@example.org')
                ->willReturn(true);

            return $this->createController(
                new Date($this->configuration),
                $this->createMock(Mail::class),
                $this->createMock(Gravatar::class),
                currentUser: $currentUser,
            );
        };

        $addRequest = $this->showRequest(1, 1);
        $addRequest->query->set('bookmark_action', 'add');
        $addRequest->query->set('csrf', $this->createCsrfToken('add-bookmark'));
        $content = (string) $createController()->show($addRequest)->getContent();

        self::assertStringContainsString('bi bi-bookmark-fill', $content);
        self::assertStringContainsString((string) Translation::get(key: 'removeBookmark'), $content);
        self::assertStringContainsString('Draft Author', $content);

        // A controller renders only once per instance, so the removal gets a fresh one.
        $removeRequest = $this->showRequest(1, 1);
        $removeRequest->query->set('bookmark_action', 'remove');
        $removeRequest->query->set('csrf', $this->createCsrfToken('delete-bookmark'));
        $content = (string) $createController()->show($removeRequest)->getContent();

        self::assertStringNotContainsString('bi bi-bookmark-fill', $content);
        self::assertStringContainsString((string) Translation::get(key: 'msgAddBookmark'), $content);
    }

    /**
     * A cross-site link such as faq/1/1?bookmark_action=add must not alter the user's bookmarks:
     * the GET toggle needs the same CSRF token as the JSON bookmark API.
     */
    public function testShowIgnoresTheBookmarkToggleWithoutACsrfToken(): void
    {
        $this->seedFaqRow(faqId: 1);
        $this->seedCategoryFor(faqId: 1);
        $this->configuration->getAll();

        $bookmark = $this->createMock(Bookmark::class);
        $bookmark->expects(self::never())->method('add');
        $bookmark->expects(self::never())->method('remove');
        $bookmark->method('isFaqBookmark')->willReturn(false);

        $controller = $this->createController(
            new Date($this->configuration),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            currentUser: $this->createCurrentUserStub(userId: 1, canAddFaq: false),
            bookmark: $bookmark,
        );

        $request = $this->showRequest(1, 1);
        $request->query->set('bookmark_action', 'add');
        $request->query->set('csrf', 'not-the-session-token');

        self::assertSame(200, $controller->show($request)->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    private function createCsrfToken(string $page): string
    {
        $token = Token::getInstance(new Session(new MockArraySessionStorage()))->getTokenString($page);
        $_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)] = $token;

        return $token;
    }

    public function testShowOffersALanguageSwitchTagsAndCategoryPathsWhenAvailable(): void
    {
        $this->seedFaqRow(faqId: 1);
        $this->seedCategoryFor(faqId: 1);
        $this->seedCategoryFor(faqId: 1, categoryId: 2);
        $this->dbHandle->query("INSERT INTO faqdata
                (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content,
                 author, email, comment, updated, date_start, date_end, notes)
             VALUES
                (1, 'de', 2001, 0, 'published', 0, 'keyword', 'Deutscher Titel', 'Deutsche Antwort',
                 'Draft Author', 'draft@example.org', 'n', '20260101120000',
                 '00000000000000', '99991231235959', '')");
        $this->dbHandle->query("INSERT INTO faqtags (tagging_id, tagging_name) VALUES (1, 'release notes')");
        $this->dbHandle->query('INSERT INTO faqdata_tags (record_id, tagging_id) VALUES (1, 1)');
        $this->configuration->getAll();

        $controller = $this->createController(
            new Date($this->configuration),
            $this->createMock(Mail::class),
            $this->createMock(Gravatar::class),
            currentUser: $this->createCurrentUserStub(-1, false),
        );

        $response = $controller->show($this->showRequest(1, 1));

        self::assertSame(\Symfony\Component\HttpFoundation\Response::HTTP_OK, $response->getStatusCode());
        $content = (string) $response->getContent();
        self::assertStringContainsString((string) Translation::get(key: 'msgLanguageSubmit'), $content);
        self::assertStringContainsString('release notes', $content);
        self::assertStringContainsString((string) Translation::get(key: 'msg_tags'), $content);
        self::assertStringContainsString((string) Translation::get(key: 'msgArticleCategories'), $content);
    }
}
