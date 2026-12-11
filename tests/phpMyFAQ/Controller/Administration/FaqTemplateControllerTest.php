<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Administration\AdminMenuBuilder;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\FaqTemplate\FaqTemplate;
use phpMyFAQ\FaqTemplate\FaqTemplateRepository;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\TestDatabaseTrait;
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
#[CoversClass(FaqTemplateController::class)]
#[UsesNamespace('phpMyFAQ')]
final class FaqTemplateControllerTest extends TestCase
{
    use AccessControlTestTrait;
    use TestDatabaseTrait;

    private const array ALL_RIGHTS = [
        PermissionType::FAQ_TEMPLATE_ADD,
        PermissionType::FAQ_TEMPLATE_EDIT,
        PermissionType::FAQ_TEMPLATE_DELETE,
    ];

    private Configuration $configuration;

    private FaqTemplateRepository $repository;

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

        $this->configuration = $this->createTestConfiguration();
        $language = new Language($this->configuration, new Session(new MockArraySessionStorage()));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);

        $this->configuration->getDb()->query('DELETE FROM faqtemplates');
        $this->repository = new FaqTemplateRepository($this->configuration);
    }

    protected function tearDown(): void
    {
        Token::resetInstanceForTests();

        parent::tearDown();
    }

    private ContainerInterface $container;

    /**
     * @param list<PermissionType> $rights the rights of the user
     */
    private function controller(array $rights): FaqTemplateController
    {
        $granted = array_map(static fn(PermissionType $right): string => $right->value, $rights);
        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(static fn(int $userId, mixed $right): bool => in_array(
                $right instanceof PermissionType ? $right->value : $right,
                $granted,
                strict: true,
            ));

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);
        $currentUser
            ->method('getUserData')
            ->willReturnMap([
                ['display_name', 'Admin User'],
                ['email', 'admin@example.com'],
            ]);

        $session = new Session(new MockArraySessionStorage());
        $adminHelper = $this->createStub(AdminMenuBuilder::class);
        $adminHelper->method('canAccessContent')->willReturn(true);
        $adminHelper->method('addMenuEntry')->willReturn('');
        $adminHelper->method('setUser')->willReturnSelf();
        $adminLog = $this->createStub(AdminLog::class);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(fn(string $id) => match ($id) {
                'phpmyfaq.configuration' => $this->configuration,
                'phpmyfaq.user.current_user' => $currentUser,
                'session' => $session,
                'phpmyfaq.admin.admin-log' => $adminLog,
                'phpmyfaq.admin.helper' => $adminHelper,
                default => null,
            });

        $this->container = $container;
        $controller = new FaqTemplateController($this->repository);
        $controller->setContainer($container);

        return $controller;
    }

    private function listRequest(): Request
    {
        return Request::create('https://localhost/admin/faq-templates');
    }

    /**
     * @throws \Exception
     */
    public function testTheListShowsTheTemplatesWithTheirActions(): void
    {
        $this->repository->add(FaqTemplate::unsaved('Recipes & <more>', '<h2>Ingredients</h2>'));

        $response = $this->controller(self::ALL_RIGHTS)->index($this->listRequest());
        $content = (string) $response->getContent();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertStringContainsString('Recipes &amp; &lt;more&gt;', $content);
        $this->assertStringNotContainsString('<more>', $content);
        $this->assertStringContainsString('href="./faq-template/add"', $content);
        $this->assertStringContainsString('href="./faq-template/edit/1"', $content);
        $this->assertStringContainsString('data-pmf-faq-template-id="1"', $content);
        $this->assertMatchesRegularExpression('/id="pmf-delete-faq-template-csrf-token" value="[^"]+"/', $content);
    }

    /**
     * @throws \Exception
     */
    public function testTheListOffersOnlyTheActionsTheUserMayTake(): void
    {
        $this->repository->add(FaqTemplate::unsaved('Recipe', '<h2>Ingredients</h2>'));

        $response = $this->controller([PermissionType::FAQ_TEMPLATE_EDIT])->index($this->listRequest());
        $content = (string) $response->getContent();

        $this->assertStringContainsString('href="./faq-template/edit/1"', $content);
        $this->assertStringNotContainsString('href="./faq-template/add"', $content);
        $this->assertStringNotContainsString('pmf-delete-faq-template', $content);
    }

    /**
     * @throws \Exception
     */
    public function testAnEmptyListSaysSo(): void
    {
        $response = $this->controller(self::ALL_RIGHTS)->index($this->listRequest());

        $this->assertStringContainsString('There are no FAQ templates yet.', (string) $response->getContent());
    }

    /**
     * @throws \Exception
     */
    public function testTheListNeedsOneOfTheRights(): void
    {
        $controller = $this->controller([PermissionType::FAQ_ADD]);

        $this->expectException(ForbiddenException::class);
        $this->callWithAccessControl($controller, 'index', $this->container, $this->listRequest());
    }

    /**
     * @throws \Exception
     */
    public function testTheAddFormIsEmpty(): void
    {
        $response = $this
            ->controller([PermissionType::FAQ_TEMPLATE_ADD])
            ->add(Request::create('https://localhost/admin/faq-template/add'));
        $content = (string) $response->getContent();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertStringContainsString('id="pmf-faq-template-id" value=""', $content);
        $this->assertMatchesRegularExpression('/id="pmf-faq-template-csrf-token" value="[^"]+"/', $content);
    }

    /**
     * @throws \Exception
     */
    public function testTheAddFormNeedsTheRightToAdd(): void
    {
        $controller = $this->controller([PermissionType::FAQ_TEMPLATE_EDIT, PermissionType::FAQ_TEMPLATE_DELETE]);

        $this->expectException(ForbiddenException::class);
        $this->callWithAccessControl(
            $controller,
            'add',
            $this->container,
            Request::create('https://localhost/admin/faq-template/add'),
        );
    }

    private function editRequest(int $templateId): Request
    {
        $request = Request::create('https://localhost/admin/faq-template/edit/' . $templateId);
        $request->attributes->set('templateId', (string) $templateId);

        return $request;
    }

    /**
     * @throws \Exception
     */
    public function testTheEditFormShowsTheStoredTemplate(): void
    {
        $this->repository->add(FaqTemplate::unsaved('Recipe "A"', '<h2>Ingredients</h2>'));

        $response = $this->controller([PermissionType::FAQ_TEMPLATE_EDIT])->edit($this->editRequest(1));
        $content = (string) $response->getContent();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertStringContainsString('id="pmf-faq-template-id" value="1"', $content);
        $this->assertStringContainsString('value="Recipe &quot;A&quot;"', $content);
        // The content is the text of a textarea, so its markup arrives escaped.
        $this->assertStringContainsString('&lt;h2&gt;Ingredients&lt;/h2&gt;</textarea>', $content);
    }

    /**
     * @throws \Exception
     */
    public function testTheEditFormOfAMissingTemplateIsNotFound(): void
    {
        $response = $this->controller([PermissionType::FAQ_TEMPLATE_EDIT])->edit($this->editRequest(9));

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    /**
     * @throws \Exception
     */
    public function testTheEditFormNeedsTheRightToEdit(): void
    {
        $this->repository->add(FaqTemplate::unsaved('Recipe', '<h2>Ingredients</h2>'));

        $controller = $this->controller([PermissionType::FAQ_TEMPLATE_ADD]);

        $this->expectException(ForbiddenException::class);
        $this->callWithAccessControl($controller, 'edit', $this->container, $this->editRequest(1));
    }

    /**
     * @throws \Exception
     */
    public function testTheFormTellsTheScriptWhetherTheWysiwygEditorIsEnabled(): void
    {
        $this->configuration->set('main.enableWysiwygEditor', 'false');
        $this->configuration->getAll();
        $withoutEditor = $this
            ->controller([PermissionType::FAQ_TEMPLATE_ADD])
            ->add(Request::create('https://localhost/admin/faq-template/add'));

        $this->configuration->set('main.enableWysiwygEditor', 'true');
        $this->configuration->getAll();
        $withEditor = $this
            ->controller([PermissionType::FAQ_TEMPLATE_ADD])
            ->add(Request::create('https://localhost/admin/faq-template/add'));

        $this->assertStringContainsString('data-pmf-enable-editor="false"', (string) $withoutEditor->getContent());
        $this->assertStringContainsString('data-pmf-enable-editor="true"', (string) $withEditor->getContent());
    }
}
