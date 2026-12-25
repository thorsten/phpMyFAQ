<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Administration\AdminMenuBuilder;
use phpMyFAQ\Administration\Changelog;
use phpMyFAQ\Comments;
use phpMyFAQ\Category;
use phpMyFAQ\Category\Permission as CategoryPermission;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Entity\CategoryEntity;
use phpMyFAQ\Entity\SeoEntity;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Faq;
use phpMyFAQ\Faq\Permission as FaqPermission;
use phpMyFAQ\FaqTemplate\FaqTemplateRepository;
use phpMyFAQ\Helper\CategoryHelper;
use phpMyFAQ\Helper\UserHelper;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Question;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Seo;
use phpMyFAQ\Strings;
use phpMyFAQ\Tags;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(FaqController::class)]
#[UsesNamespace('phpMyFAQ')]
final class FaqControllerTest extends TestCase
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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-faq-page-controller-');
        self::assertNotFalse($databasePath);
        self::assertTrue(copy(PMF_TEST_DIR . '/test.db', $databasePath));
        $this->databasePath = $databasePath;

        $this->dbHandle = new Sqlite3();
        $this->dbHandle->connect($this->databasePath, '', '');
        $this->configuration = new Configuration($this->dbHandle);
        $this->configuration->set('security.permLevel', 'basic');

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

    private function createController(): FaqController
    {
        return new FaqController(
            $this->createStub(Comments::class),
            $this->createStub(Faq::class),
            $this->createStub(Tags::class),
            $this->createStub(Seo::class),
            $this->createStub(CategoryHelper::class),
            $this->createStub(UserHelper::class),
            new FaqPermission($this->configuration),
            $this->createStub(Changelog::class),
            $this->createStub(Question::class),
            new FaqTemplateRepository($this->configuration),
        );
    }

    private function createControllerWithPreparedFaqRecord(): FaqController
    {
        $faq = $this->createMock(Faq::class);
        $faq->faqRecord = [
            'id' => 1,
            'lang' => 'en',
            'title' => 'Prepared FAQ',
            'revision_id' => 0,
            'status' => 'published',
            'author' => 'Test Author',
            'email' => 'test@example.com',
        ];
        $faq->method('getNextSolutionId')->willReturn(1001);

        return new FaqController(
            $this->createStub(Comments::class),
            $faq,
            $this->createStub(Tags::class),
            $this->createStub(Seo::class),
            $this->createStub(CategoryHelper::class),
            $this->createStub(UserHelper::class),
            new FaqPermission($this->configuration),
            $this->createStub(Changelog::class),
            $this->createStub(Question::class),
            new FaqTemplateRepository($this->configuration),
        );
    }

    /**
     * @throws \Exception
     */
    public function testIndexRendersInCurrentAnonymousAdminContext(): void
    {
        $request = new Request();
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->index($request);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * The FAQ overview only lists FAQs: its menu entry, its data endpoint (admin.api.faqs) and the
     * dashboard shortcut are gated on FAQ_EDIT, while adding, publishing and deleting are enforced
     * per action by the API. Requiring more rights just to open the list made the menu entry lead
     * to a 403 for users holding FAQ_EDIT only (GitHub issue #4691).
     *
     * @throws \Exception
     */
    public function testIndexRendersWithFaqEditRightOnly(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer(grantedRights: [PermissionType::FAQ_EDIT]));

        $response = $controller->index(new Request());

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testIndexRequiresFaqEditRight(): void
    {
        $controller = $this->createController();
        $container = $this->createAuthenticatedContainer(grantedRights: [
            PermissionType::FAQ_ADD,
            PermissionType::FAQ_PUBLISH,
            PermissionType::FAQ_DELETE,
        ]);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->callWithAccessControl($controller, 'index', $container, new Request());
    }

    /**
     * @throws \Exception
     */
    public function testTheEditorOffersTheFaqTemplates(): void
    {
        $this->dbHandle->query('DELETE FROM faqtemplates');
        $this->dbHandle->query(
            "INSERT INTO faqtemplates (id, name, content) VALUES (1, 'Recipe & more', '<h2 class=\"x\">Ingredients</h2>')",
        );
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $content = (string) $controller->add(new Request())->getContent();

        self::assertStringContainsString('<select class="form-select" id="pmf-faq-template">', $content);
        // The content travels in an attribute, so its markup must arrive escaped.
        self::assertStringContainsString(
            'data-pmf-faq-template-content="&lt;h2 class=&quot;x&quot;&gt;Ingredients&lt;/h2&gt;"',
            $content,
        );
        self::assertStringContainsString('>Recipe &amp; more</option>', $content);
    }

    public function testTheEditorHidesThePickerWithoutFaqTemplates(): void
    {
        $this->dbHandle->query('DELETE FROM faqtemplates');
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $content = (string) $controller->add(new Request())->getContent();

        self::assertStringNotContainsString('pmf-faq-template', $content);
    }

    public function testAddRendersInCurrentAnonymousAdminContext(): void
    {
        $request = new Request();
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->add($request);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        // The translation endpoint verifies the "translate" token, which the page has to carry.
        self::assertMatchesRegularExpression(
            '/id="pmf-csrf-token-translate"\s+value="[^"]+"/',
            (string) $response->getContent(),
        );
    }

    /**
     * @throws \Exception
     */
    public function testAddPrefillsTheQuestionFromAContentGap(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->add(
            Request::create('https://localhost/admin/faq/add?question=' . rawurlencode('c++ & "more"') . '&lang=en'),
        );
        $content = (string) $response->getContent();

        self::assertStringContainsString('value="c++ &amp; &quot;more&quot;"', $content);
    }

    /**
     * @throws \Exception
     */
    public function testAddSelectsAPrefilledLanguageWrittenInUpperCase(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $content = (string) $controller
            ->add(Request::create('https://localhost/admin/faq/add?question=sso&lang=DE'))
            ->getContent();

        self::assertMatchesRegularExpression('/<option value="de"[^>]*selected/', $content);
    }

    /**
     * @throws \Exception
     */
    public function testAddIgnoresAnOverlongOrNonStringQuestion(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->add(Request::create('https://localhost/admin/faq/add?question[]=x'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testAddInCategoryRendersInCurrentAnonymousAdminContext(): void
    {
        $request = new Request();
        $request->attributes->set('categoryId', '1');
        $request->attributes->set('categoryLanguage', 'en');

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());
        $response = $controller->addInCategory($request);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString(
            '<option value="en" selected>English</option>',
            (string) $response->getContent(),
        );
    }

    /**
     * @throws \Exception
     */
    public function testAddInCategoryReturnsForbiddenForRestrictedCategory(): void
    {
        $request = new Request();
        $request->attributes->set('categoryId', '666');
        $request->attributes->set('categoryLanguage', 'en');

        $controller = $this->createController();
        // The add right is limited to category 1, the request targets category 666.
        $scope = RightScope::ofGrants(new RightGrant([1]));
        $controller->setContainer($this->createAuthenticatedContainer(scope: $scope));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_ADD" permission for category 666.');

        $controller->addInCategory($request);
    }

    /**
     * @throws \Exception
     */
    public function testCopyRendersWithPreparedFaqRecord(): void
    {
        $request = new Request();
        $request->attributes->set('faqId', '1');
        $request->attributes->set('faqLanguage', 'en');

        $controller = $this->createControllerWithPreparedFaqRecord();
        $controller->setContainer($this->createAuthenticatedContainer());
        $response = $controller->copy($request);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Copy of Prepared FAQ', (string) $response->getContent());

        // Regression guard: copy() posts to create(), which defaults an omitted/absent
        // status to Draft — pre-selecting the source FAQ's status (here 'published') would
        // make an untouched save of the copy go live immediately. The editor must always
        // default a copy to "draft", regardless of the source record's status.
        $content = (string) $response->getContent();
        self::assertMatchesRegularExpression(
            '/id="status-draft" name="status" value="draft" class="form-check-input"\s+checked/',
            $content,
        );
        self::assertDoesNotMatchRegularExpression(
            '/id="status-published" name="status" value="published" class="form-check-input"\s+checked/',
            $content,
        );
    }

    /**
     * @throws \Exception
     */
    public function testTranslateRendersWithPreparedFaqRecord(): void
    {
        $request = new Request();
        $request->attributes->set('faqId', '1');
        $request->attributes->set('faqLanguage', 'en');

        $controller = $this->createControllerWithPreparedFaqRecord();
        $controller->setContainer($this->createAuthenticatedContainer());
        $response = $controller->translate($request);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Translation of Prepared FAQ', (string) $response->getContent());

        // Regression guard: translate() posts to create(), which defaults an omitted/absent
        // status to Draft — pre-selecting the source FAQ's status (here 'published') would
        // make an untouched save of the translation go live immediately. The editor must
        // always default a translation to "draft", regardless of the source record's status.
        $content = (string) $response->getContent();
        self::assertMatchesRegularExpression(
            '/id="status-draft" name="status" value="draft" class="form-check-input"\s+checked/',
            $content,
        );
        self::assertDoesNotMatchRegularExpression(
            '/id="status-published" name="status" value="published" class="form-check-input"\s+checked/',
            $content,
        );
    }

    /**
     * @throws \Exception
     */
    public function testTranslateRequiresTranslatePermission(): void
    {
        $request = new Request([], [], ['faqId' => '1', 'faqLanguage' => 'en']);

        $controller = $this->createControllerWithPreparedFaqRecord();
        $controller->setContainer($this->createAuthenticatedContainer(deniedRight: PermissionType::FAQ_TRANSLATE));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_TRANSLATE" permission.');

        $controller->translate($request);
    }

    /**
     * Regression guard: copy() pre-fills the editor with the unmasked source record (drafts,
     * private notes, author e-mail). Holding FAQ_ADD is not enough to read it; the caller needs
     * FAQ_EDIT on the source like edit() demands.
     *
     * @throws \Exception
     */
    public function testCopyRequiresEditPermissionOnSourceRecord(): void
    {
        $request = new Request([], [], ['faqId' => '1', 'faqLanguage' => 'en']);

        $controller = $this->createControllerWithPreparedFaqRecord();
        $controller->setContainer($this->createAuthenticatedContainer(deniedRight: PermissionType::FAQ_EDIT));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission.');

        $controller->copy($request);
    }

    /**
     * @throws \Exception
     */
    public function testCopyReturnsForbiddenForSourceInRestrictedCategory(): void
    {
        $this->relateFaqToCategory(777, 'en', 666);
        $request = new Request([], [], ['faqId' => '777', 'faqLanguage' => 'en']);

        $controller = $this->createControllerWithPreparedFaqRecord();
        // The edit right is limited to category 1, the source lies in category 666.
        $scope = RightScope::ofGrants(new RightGrant([1]));
        $controller->setContainer($this->createAuthenticatedContainer(scope: $scope));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for category 666 in language "en".');

        $controller->copy($request);
    }

    /**
     * @throws \Exception
     */
    public function testCopyReturnsForbiddenForSourceInRestrictedLanguage(): void
    {
        $request = new Request([], [], ['faqId' => '1', 'faqLanguage' => 'fr']);

        $controller = $this->createControllerWithPreparedFaqRecord();
        // The edit right is limited to English and German, the source is French.
        $scope = RightScope::ofGrants(new RightGrant(languages: ['en', 'de']));
        $controller->setContainer($this->createAuthenticatedContainer(scope: $scope));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for language "fr".');

        $controller->copy($request);
    }

    /**
     * @throws \Exception
     */
    public function testCopyLoadsSourceRecordInRouteLanguage(): void
    {
        $faq = $this->createMock(Faq::class);
        $faq->faqRecord = $this->editableFaqRecord(['lang' => 'de']);
        $faq->method('getNextSolutionId')->willReturn(1001);
        $faq->expects($this->once())->method('getFaq')->with(1, null, true, 'de');

        $controller = new FaqController(
            $this->createStub(Comments::class),
            $faq,
            $this->createStub(Tags::class),
            $this->createStub(Seo::class),
            $this->createStub(CategoryHelper::class),
            $this->createStub(UserHelper::class),
            new FaqPermission($this->configuration),
            $this->createStub(Changelog::class),
            $this->createStub(Question::class),
            new FaqTemplateRepository($this->configuration),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->copy(new Request([], [], ['faqId' => '1', 'faqLanguage' => 'de']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testTranslateReturnsForbiddenForSourceInRestrictedCategory(): void
    {
        $this->relateFaqToCategory(777, 'en', 666);
        $request = new Request([], [], ['faqId' => '777', 'faqLanguage' => 'en']);

        $controller = $this->createControllerWithPreparedFaqRecord();
        // The translate right is limited to category 1, the source lies in category 666.
        $scope = RightScope::ofGrants(new RightGrant([1]));
        $controller->setContainer($this->createAuthenticatedContainer(scope: $scope));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_TRANSLATE" permission for category 666.');

        $controller->translate($request);
    }

    /**
     * The translate right is scoped to the target language chosen in the editor, so a source
     * record in a language the translator may not write is still readable.
     *
     * @throws \Exception
     */
    public function testTranslateDoesNotCheckSourceLanguage(): void
    {
        $faq = $this->createMock(Faq::class);
        $faq->faqRecord = $this->editableFaqRecord(['lang' => 'fr']);
        $faq->method('getNextSolutionId')->willReturn(1001);
        $faq->expects($this->once())->method('getFaq')->with(1, null, true, 'fr');

        $controller = new FaqController(
            $this->createStub(Comments::class),
            $faq,
            $this->createStub(Tags::class),
            $this->createStub(Seo::class),
            $this->createStub(CategoryHelper::class),
            $this->createStub(UserHelper::class),
            new FaqPermission($this->configuration),
            $this->createStub(Changelog::class),
            $this->createStub(Question::class),
            new FaqTemplateRepository($this->configuration),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->translate(new Request([], [], ['faqId' => '1', 'faqLanguage' => 'fr']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testAnswerRendersInCurrentAnonymousAdminContext(): void
    {
        $request = new Request();
        $request->attributes->set('questionId', '1');
        $request->attributes->set('faqLanguage', 'en');

        $controller = $this->createControllerForAnswer($this->openQuestionRow('Y'));
        $controller->setContainer($this->createAuthenticatedContainer());
        $response = $controller->answer($request);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * An id no question is stored under used to render an empty editor that still carried the id.
     *
     * @throws \Exception
     */
    public function testAnswerReturnsNotFoundForAQuestionThatDoesNotExist(): void
    {
        $controller = $this->createControllerForAnswer([]);
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->answer(new Request([], [], ['questionId' => '4711', 'faqLanguage' => 'en']));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame('', (string) $response->getContent());
    }

    /**
     * A question still waiting for moderation (is_visible = 'N') is shown to nobody but the users
     * of the open questions queue, which requires QUESTION_DELETE. FAQ_ADD alone must not read it
     * by guessing its id, and the answer must not tell a hidden question from a missing one.
     *
     * @throws \Exception
     */
    public function testAnswerHidesAQuestionWaitingForModerationFromUsersWithoutQuestionRight(): void
    {
        $controller = $this->createControllerForAnswer($this->openQuestionRow('N'));
        $controller->setContainer($this->createAuthenticatedContainer(grantedRights: [PermissionType::FAQ_ADD]));

        $response = $controller->answer(new Request([], [], ['questionId' => '7', 'faqLanguage' => 'en']));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame('', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testAnswerShowsAQuestionWaitingForModerationToUsersOfTheOpenQuestionsQueue(): void
    {
        $controller = $this->createControllerForAnswer($this->openQuestionRow('N'));
        $controller->setContainer($this->createAuthenticatedContainer(grantedRights: [
            PermissionType::FAQ_ADD,
            PermissionType::QUESTION_DELETE,
        ]));

        $response = $controller->answer(new Request([], [], ['questionId' => '7', 'faqLanguage' => 'en']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('How do I reset my password?', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testAnswerShowsAPubliclyVisibleQuestionWithFaqAddRightOnly(): void
    {
        $controller = $this->createControllerForAnswer($this->openQuestionRow('Y'));
        $controller->setContainer($this->createAuthenticatedContainer(grantedRights: [PermissionType::FAQ_ADD]));

        $response = $controller->answer(new Request([], [], ['questionId' => '7', 'faqLanguage' => 'en']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('How do I reset my password?', (string) $response->getContent());
    }

    /**
     * @return array<string, int|string>
     */
    private function openQuestionRow(string $isVisible): array
    {
        return [
            'id' => 7,
            'lang' => 'en',
            'username' => 'Jane Doe',
            'email' => 'jane@example.com',
            'category_id' => 1,
            'question' => 'How do I reset my password?',
            'created' => '20260101120000',
            'is_visible' => $isVisible,
        ];
    }

    /**
     * @param array<string, int|string> $openQuestion the stored open question, [] for none
     */
    private function createControllerForAnswer(array $openQuestion): FaqController
    {
        $faq = $this->createStub(Faq::class);
        $faq->method('getNextSolutionId')->willReturn(1001);

        $question = $this->createStub(Question::class);
        $question->method('get')->willReturn($openQuestion);

        return new FaqController(
            $this->createStub(Comments::class),
            $faq,
            $this->createStub(Tags::class),
            $this->createStub(Seo::class),
            $this->createStub(CategoryHelper::class),
            $this->createStub(UserHelper::class),
            new FaqPermission($this->configuration),
            $this->createStub(Changelog::class),
            $question,
            new FaqTemplateRepository($this->configuration),
        );
    }

    /**
     * @throws \Exception
     */
    public function testEditRendersTagsAndSeoData(): void
    {
        $faq = $this->createMock(Faq::class);
        $faq->faqRecord = [
            'id' => 1,
            'lang' => 'en',
            'title' => 'Prepared FAQ',
            'revision_id' => 0,
            'status' => 'published',
            'author' => 'Test Author',
            'email' => 'test@example.com',
        ];
        $faq->method('getNextSolutionId')->willReturn(1001);

        $tags = $this->createMock(Tags::class);
        $tags->expects($this->once())->method('getAllTagsById')->with(1)->willReturn(['tag-one', 'tag-two']);

        $seoData = new SeoEntity();
        $seoData->setTitle('SEO title')->setDescription('SEO description');

        $seo = $this->createMock(Seo::class);
        $seo->method('get')->willReturn($seoData);

        $faqPermission = $this->createMock(FaqPermission::class);
        $faqPermission->method('get')->willReturn([]);

        $controller = new FaqController(
            $this->createStub(Comments::class),
            $faq,
            $tags,
            $seo,
            $this->createStub(CategoryHelper::class),
            $this->createStub(UserHelper::class),
            $faqPermission,
            $this->createStub(Changelog::class),
            $this->createStub(Question::class),
            new FaqTemplateRepository($this->configuration),
        );

        $request = new Request([], [], ['faqId' => '1', 'faqLanguage' => 'en']);
        $controller->setContainer($this->createAuthenticatedContainer());
        $response = $controller->edit($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('tag-one, tag-two', (string) $response->getContent());
        self::assertStringContainsString('SEO title', (string) $response->getContent());
        self::assertStringContainsString('SEO description', (string) $response->getContent());

        // Regression guard: the editor keys off faqRecord['status'], the field
        // Faq::getFaq() hydrates instead of the removed 'active' flag. A published
        // FAQ must pre-select the "published" status radio, not draft or review.
        $content = (string) $response->getContent();
        self::assertMatchesRegularExpression(
            '/id="status-published" name="status" value="published" class="form-check-input"\s+checked/',
            $content,
        );
        self::assertDoesNotMatchRegularExpression(
            '/id="status-draft" name="status" value="draft" class="form-check-input"\s+checked/',
            $content,
        );
        self::assertDoesNotMatchRegularExpression(
            '/id="status-review" name="status" value="review" class="form-check-input"\s+checked/',
            $content,
        );
    }

    /**
     * @throws \Exception
     */
    public function testEditReturnsForbiddenForRestrictedLanguage(): void
    {
        $faq = $this->createMock(Faq::class);
        $faq->faqRecord = [
            'id' => 1,
            'lang' => 'fr',
            'title' => 'Prepared FAQ',
            'revision_id' => 0,
            'status' => 'published',
            'author' => 'Test Author',
            'email' => 'test@example.com',
        ];

        $faqPermission = $this->createMock(FaqPermission::class);
        $faqPermission->method('get')->willReturn([]);

        $controller = new FaqController(
            $this->createStub(Comments::class),
            $faq,
            $this->createStub(Tags::class),
            $this->createStub(Seo::class),
            $this->createStub(CategoryHelper::class),
            $this->createStub(UserHelper::class),
            $faqPermission,
            $this->createStub(Changelog::class),
            $this->createStub(Question::class),
            new FaqTemplateRepository($this->configuration),
        );

        $request = new Request([], [], ['faqId' => '1', 'faqLanguage' => 'fr']);
        // The edit right is limited to English and German, the record is French.
        $scope = RightScope::ofGrants(new RightGrant(languages: ['en', 'de']));
        $controller->setContainer($this->createAuthenticatedContainer(scope: $scope));

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission for language "fr".');

        $controller->edit($request);
    }

    /**
     * Regression guard: the scope checks run against the route language, but tags and
     * attachments are fetched by id alone. When the FAQ has no row in the route language,
     * Faq::getFaq() leaves the solution_id 42 placeholder behind; the editor must then answer
     * 404 instead of rendering the placeholder together with data of other translations.
     *
     * @throws \Exception
     */
    public function testEditReturnsNotFoundWhenFaqHasNoRowInRouteLanguage(): void
    {
        $faq = $this->createMock(Faq::class);
        $faq
            ->expects($this->once())
            ->method('getFaq')
            ->with(1, null, true, 'de')
            ->willReturnCallback(static function () use ($faq): void {
                $faq->faqRecord = [
                    'id' => 1,
                    'lang' => 'de',
                    'solution_id' => 42,
                    'revision_id' => null,
                    'status' => 'draft',
                    'title' => '',
                    'content' => 'Access denied',
                    'author' => '',
                    'email' => '',
                ];
            });

        $tags = $this->createMock(Tags::class);
        $tags->expects($this->never())->method('getAllTagsById');

        $faqPermission = $this->createMock(FaqPermission::class);
        $faqPermission->expects($this->never())->method('get');

        $controller = new FaqController(
            $this->createStub(Comments::class),
            $faq,
            $tags,
            $this->createStub(Seo::class),
            $this->createStub(CategoryHelper::class),
            $this->createStub(UserHelper::class),
            $faqPermission,
            $this->createStub(Changelog::class),
            $this->createStub(Question::class),
            new FaqTemplateRepository($this->configuration),
        );

        $request = new Request([], [], ['faqId' => '1', 'faqLanguage' => 'de']);
        $controller->setContainer($this->createAuthenticatedContainer());
        $response = $controller->edit($request);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame('', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testAnswerPrefillsTheQuestionAndCarriesOnlyItsId(): void
    {
        $faq = $this->createMock(Faq::class);
        $faq->method('getNextSolutionId')->willReturn(1001);

        $question = $this->createMock(Question::class);
        $question
            ->expects($this->once())
            ->method('get')
            ->with(7)
            ->willReturn([
                'question' => 'How do I reset my password?',
                'username' => 'Jane Doe',
                'email' => 'jane@example.com',
                'category_id' => 1,
            ]);

        $controller = new FaqController(
            $this->createStub(Comments::class),
            $faq,
            $this->createStub(Tags::class),
            $this->createStub(Seo::class),
            $this->createStub(CategoryHelper::class),
            $this->createStub(UserHelper::class),
            new FaqPermission($this->configuration),
            $this->createStub(Changelog::class),
            $question,
            new FaqTemplateRepository($this->configuration),
        );

        $request = new Request([], [], ['questionId' => '7', 'faqLanguage' => 'en']);
        $controller->setContainer($this->createAuthenticatedContainer());
        $response = $controller->answer($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString(
            'name="openQuestionId" id="openQuestionId" value="7"',
            (string) $response->getContent(),
        );
        self::assertStringContainsString('How do I reset my password?', (string) $response->getContent());
        // The asker is notified from the stored question, which the create endpoint loads by
        // its id. The form used to carry the name and the address in two hidden fields that
        // nothing read; they must not come back.
        self::assertStringNotContainsString('notifyUser', (string) $response->getContent());
        self::assertStringNotContainsString('notifyEmail', (string) $response->getContent());
        self::assertStringNotContainsString('jane@example.com', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testEditPrefillsTheStoredPublicationWindow(): void
    {
        $controller = $this->createControllerForEdit($this->editableFaqRecord([
            'dateStart' => '20260304050607',
            'dateEnd' => '20270809101112',
        ]));
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->edit(new Request([], [], ['faqId' => '1', 'faqLanguage' => 'en']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertMatchesRegularExpression(
            '/name="dateStart" id="dateStart"[^>]*value="2026-03-04T05:06:07"/s',
            (string) $response->getContent(),
        );
        self::assertMatchesRegularExpression(
            '/name="dateEnd" id="dateEnd"[^>]*value="2027-08-09T10:11:12"/s',
            (string) $response->getContent(),
        );
    }

    /**
     * The two sentinels mean "no limit" and are shown as empty inputs, never as a date.
     *
     * @throws \Exception
     */
    public function testEditShowsAnUnlimitedPublicationWindowAsEmptyInputs(): void
    {
        $controller = $this->createControllerForEdit($this->editableFaqRecord([
            'dateStart' => '00000000000000',
            'dateEnd' => '99991231235959',
        ]));
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->edit(new Request([], [], ['faqId' => '1', 'faqLanguage' => 'en']));

        self::assertMatchesRegularExpression(
            '/name="dateStart" id="dateStart"[^>]*value=""/s',
            (string) $response->getContent(),
        );
        self::assertMatchesRegularExpression(
            '/name="dateEnd" id="dateEnd"[^>]*value=""/s',
            (string) $response->getContent(),
        );
    }

    /**
     * The window is part of the publish right. Without the inputs nothing is submitted, and
     * the update endpoint then keeps the stored window.
     *
     * @throws \Exception
     */
    public function testEditOmitsThePublicationWindowWithoutPublishPermission(): void
    {
        $controller = $this->createControllerForEdit($this->editableFaqRecord([
            'dateStart' => '20260304050607',
            'dateEnd' => '20270809101112',
        ]));
        $controller->setContainer($this->createAuthenticatedContainer(deniedRight: PermissionType::FAQ_PUBLISH));

        $response = $controller->edit(new Request([], [], ['faqId' => '1', 'faqLanguage' => 'en']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringNotContainsString('name="dateStart"', (string) $response->getContent());
        self::assertStringNotContainsString('name="dateEnd"', (string) $response->getContent());
    }

    /**
     * A copy or a translation of a scheduled or an expired FAQ starts with the window of its
     * source, so saving it does not publish what the source keeps back.
     *
     * @throws \Exception
     */
    public function testCopyAndTranslatePrefillThePublicationWindowOfTheSource(): void
    {
        $this->relateFaqToCategory(1, 'en', 1);

        foreach (['copy', 'translate'] as $action) {
            $controller = $this->createControllerForEdit($this->editableFaqRecord([
                'dateStart' => '00000000000000',
                'dateEnd' => '20270809101112',
            ]));
            $controller->setContainer($this->createAuthenticatedContainer());

            $response = $controller->{$action}(new Request([], [], ['faqId' => '1', 'faqLanguage' => 'en']));

            self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $action);
            self::assertMatchesRegularExpression(
                '/name="dateStart" id="dateStart"[^>]*value=""/s',
                (string) $response->getContent(),
                $action,
            );
            self::assertMatchesRegularExpression(
                '/name="dateEnd" id="dateEnd"[^>]*value="2027-08-09T10:11:12"/s',
                (string) $response->getContent(),
                $action,
            );
        }
    }

    /**
     * @throws \Exception
     */
    public function testAddOffersAnEmptyPublicationWindow(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->add(new Request());

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertMatchesRegularExpression(
            '/name="dateStart" id="dateStart"[^>]*value=""/s',
            (string) $response->getContent(),
        );
        self::assertMatchesRegularExpression(
            '/name="dateEnd" id="dateEnd"[^>]*value=""/s',
            (string) $response->getContent(),
        );
    }

    /**
     * The editor renders the "allow comments" checkbox from the truthiness of faqData['comment'].
     * The database stores the flag as 'y'/'n' and the string 'n' is truthy in Twig, so the raw
     * record used to render the checkbox as checked for every FAQ (GitHub issue #4751). A stored
     * 'y' must still render as checked.
     *
     * @throws \Exception
     */
    public function testEditChecksAllowCommentsWhenStoredFlagIsYes(): void
    {
        $controller = $this->createControllerForEdit($this->editableFaqRecord(['comment' => 'y']));
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->edit(new Request([], [], ['faqId' => '1', 'faqLanguage' => 'en']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertMatchesRegularExpression(
            '/name="comment" id="comment" value="y"[^>]*\bchecked\b/s',
            (string) $response->getContent(),
        );
    }

    /**
     * Regression guard for #4751: a stored 'n' must render the "allow comments" checkbox unchecked.
     *
     * @throws \Exception
     */
    public function testEditDoesNotCheckAllowCommentsWhenStoredFlagIsNo(): void
    {
        $controller = $this->createControllerForEdit($this->editableFaqRecord(['comment' => 'n']));
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->edit(new Request([], [], ['faqId' => '1', 'faqLanguage' => 'en']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertDoesNotMatchRegularExpression(
            '/name="comment" id="comment" value="y"[^>]*\bchecked\b/s',
            (string) $response->getContent(),
        );
    }

    /**
     * The "Create new revision?" option is the only way to create a FAQ revision, and the update
     * endpoint only honours it while 'records.enableAutoRevisions' is enabled. The editor used to
     * show it in exactly the opposite case (GitHub issue in the 4.1 changelog), so with versioning
     * enabled the option was hidden. It must be shown when editing an existing FAQ and versioning
     * is enabled.
     *
     * @throws \Exception
     */
    public function testEditShowsNewRevisionOptionWhenVersioningEnabled(): void
    {
        $this->configuration->set('records.enableAutoRevisions', true);

        $controller = $this->createControllerForEdit($this->editableFaqRecord());
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->edit(new Request([], [], ['faqId' => '1', 'faqLanguage' => 'en']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('name="revision" id="revision" value="yes"', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testEditHidesNewRevisionOptionWhenVersioningDisabled(): void
    {
        $this->configuration->set('records.enableAutoRevisions', false);

        $controller = $this->createControllerForEdit($this->editableFaqRecord());
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->edit(new Request([], [], ['faqId' => '1', 'faqLanguage' => 'en']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringNotContainsString(
            'name="revision" id="revision" value="yes"',
            (string) $response->getContent(),
        );
    }

    /**
     * Selecting a revision in the editor must load that revision instead of the current record.
     *
     * @throws \Exception
     */
    public function testEditLoadsSelectedRevisionWhenItDiffersFromCurrentOne(): void
    {
        $faq = $this->createMock(Faq::class);
        $faq->faqRecord = $this->editableFaqRecord(['revision_id' => 5]);
        $faq->method('getNextSolutionId')->willReturn(1001);

        $loadedRevisions = [];
        $faq
            ->expects($this->exactly(2))
            ->method('getFaq')
            ->willReturnCallback(static function (int $faqId, ?int $revisionId, bool $isAdmin) use (
                &$loadedRevisions,
            ): bool {
                $loadedRevisions[] = $revisionId;
                return true;
            });

        $tags = $this->createMock(Tags::class);
        $tags->method('getAllTagsById')->willReturn([]);

        $seo = $this->createMock(Seo::class);
        $seo->method('get')->willReturn(new SeoEntity());

        $controller = new FaqController(
            $this->createStub(Comments::class),
            $faq,
            $tags,
            $seo,
            $this->createStub(CategoryHelper::class),
            $this->createStub(UserHelper::class),
            new FaqPermission($this->configuration),
            $this->createStub(Changelog::class),
            $this->createStub(Question::class),
            new FaqTemplateRepository($this->configuration),
        );
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->edit(
            new Request([], ['selectedRevisionId' => '3'], ['faqId' => '1', 'faqLanguage' => 'en']),
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([null, 3], $loadedRevisions);
    }

    private function relateFaqToCategory(int $faqId, string $language, int $categoryId): void
    {
        self::assertNotFalse($this->dbHandle->query(sprintf(
            "INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang)
             VALUES (%d, '%s', %d, '%s')",
            $categoryId,
            $language,
            $faqId,
            $language,
        )));
    }

    /**
     * Returns a stored FAQ record for the editor, with optional overrides merged in.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function editableFaqRecord(array $overrides = []): array
    {
        return [
            'id' => 1,
            'lang' => 'en',
            'title' => 'Prepared FAQ',
            'revision_id' => 0,
            'status' => 'published',
            'author' => 'Test Author',
            'email' => 'test@example.com',
            ...$overrides,
        ];
    }

    /**
     * Builds a controller that can render edit() for the given stored FAQ record.
     *
     * @param array<string, mixed> $faqRecord
     */
    private function createControllerForEdit(array $faqRecord): FaqController
    {
        $faq = $this->createMock(Faq::class);
        $faq->faqRecord = $faqRecord;
        $faq->method('getNextSolutionId')->willReturn(1001);

        $tags = $this->createMock(Tags::class);
        $tags->method('getAllTagsById')->willReturn([]);

        $seo = $this->createMock(Seo::class);
        $seo->method('get')->willReturn(new SeoEntity());

        return new FaqController(
            $this->createStub(Comments::class),
            $faq,
            $tags,
            $seo,
            $this->createStub(CategoryHelper::class),
            $this->createStub(UserHelper::class),
            new FaqPermission($this->configuration),
            $this->createStub(Changelog::class),
            $this->createStub(Question::class),
            new FaqTemplateRepository($this->configuration),
        );
    }

    /**
     * @param list<PermissionType>|null $grantedRights null grants every right except $deniedRight
     * @param RightScope|null $scope the scope every right is granted in, null for an unrestricted one
     */
    private function createAuthenticatedContainer(
        ?PermissionType $deniedRight = null,
        ?array $grantedRights = null,
        ?RightScope $scope = null,
    ): ContainerInterface {
        $grantedValues = $grantedRights === null
            ? null
            : array_map(static fn(PermissionType $type): string => $type->value, $grantedRights);

        $permission = $this->createMock(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(static function (int $userId, mixed $right) use ($deniedRight, $grantedValues): bool {
                if ($grantedValues !== null) {
                    return in_array($right, $grantedValues, true);
                }

                return $deniedRight === null || $right !== $deniedRight && $right !== $deniedRight->value;
            });
        $permission->method('getScopeForRight')->willReturn($scope ?? RightScope::unrestricted());

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);
        $currentUser->method('isSuperAdmin')->willReturn(false);
        $currentUser
            ->method('getUserData')
            ->willReturnMap([
                ['display_name', 'Test User'],
                ['email',        'test@example.com'],
            ]);

        $session = new Session(new MockArraySessionStorage());
        $adminLog = $this->createStub(AdminLog::class);
        $adminHelper = $this->createStub(AdminMenuBuilder::class);
        $adminHelper->method('setUser')->willReturnSelf();
        $adminHelper->method('canAccessContent')->willReturn(true);
        $adminHelper->method('addMenuEntry')->willReturn('');

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(function (string $id) use ($currentUser, $session, $adminLog, $adminHelper): mixed {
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

    /**
     * Regression for GitHub issue #5019: the category tree of the FAQ editor must be built for the
     * logged-in admin. With the anonymous user (-1), categories restricted to the admin were missing,
     * so no category was selected and saving the FAQ failed. Categories restricted to other users
     * stay hidden.
     */
    public function testCreateCategoryForCurrentAdminContainsCategoriesRestrictedToTheAdmin(): void
    {
        $categoryIds = [9321, 9322];
        $setup = new Category($this->configuration, [], false);
        foreach ($categoryIds as $categoryId) {
            $entity = new CategoryEntity();
            $entity
                ->setId($categoryId)
                ->setLang('en')
                ->setParentId(0)
                ->setName('Category ' . $categoryId)
                ->setDescription('')
                ->setUserId(1)
                ->setGroupId(-1)
                ->setActive(true)
                ->setShowHome(false)
                ->setImage('');
            $setup->create($entity);
        }

        $permission = new CategoryPermission($this->configuration);
        $permission->add(CategoryPermission::GROUP, $categoryIds, [-1]);
        // The acting admin built by createAuthenticatedContainer() has the user ID 42.
        $permission->add(CategoryPermission::USER, [9321], [42]);
        $permission->add(CategoryPermission::USER, [9322], [88]);

        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $method = new ReflectionMethod(FaqController::class, 'createCategoryForCurrentAdmin');
        /** @var Category $category */
        $category = $method->invoke($controller);

        $visibleIds = array_map(static fn(array $entry): int => (int) $entry['id'], $category->getCategoryTree());

        $this->assertContains(9321, $visibleIds);
        $this->assertNotContains(9322, $visibleIds);
    }
}
