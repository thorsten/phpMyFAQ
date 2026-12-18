<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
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

    private const array TOKEN_PAGES = ['save-faq-template', 'delete-faq-template'];

    private Configuration $configuration;

    private FaqTemplateRepository $repository;

    private Session $session;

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
        $this->session = new Session(new MockArraySessionStorage());
        $language = new Language($this->configuration, $this->session);
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);

        $this->configuration->getDb()->query('DELETE FROM faqtemplates');
        $this->repository = new FaqTemplateRepository($this->configuration);
    }

    protected function tearDown(): void
    {
        Token::resetInstanceForTests();
        foreach (self::TOKEN_PAGES as $page) {
            unset($_COOKIE[self::cookieName($page)]);
        }

        parent::tearDown();
    }

    private static function cookieName(string $page): string
    {
        return 'pmf-csrf-token-' . substr(md5($page), 0, 10);
    }

    /**
     * @param list<PermissionType> $rights the rights of the user
     */
    private function controller(array $rights): FaqTemplateController
    {
        $controller = new FaqTemplateController($this->repository);
        $controller->setContainer($this->containerFor($rights));

        return $controller;
    }

    /**
     * @param list<PermissionType> $rights
     */
    private function containerFor(array $rights): ContainerInterface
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

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(fn(string $id) => match ($id) {
                'phpmyfaq.configuration' => $this->configuration,
                'phpmyfaq.user.current_user' => $currentUser,
                'session' => $this->session,
                default => null,
            });

        return $container;
    }

    /**
     * @param array<string, mixed> $body
     * @throws \Exception
     */
    private function request(string $method, array $body, ?string $tokenPage): Request
    {
        if ($tokenPage !== null) {
            Token::resetInstanceForTests();
            $token = Token::getInstance($this->session)->getTokenString($tokenPage);
            $_COOKIE[self::cookieName($tokenPage)] = $token;
            $body['csrfToken'] = $token;
        }

        return Request::create('/admin/api/faq-template', $method, content: json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), associative: true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @throws \Exception
     */
    public function testCreateStoresTheTemplate(): void
    {
        $response = $this->controller([PermissionType::FAQ_TEMPLATE_ADD])->create($this->request(
            'POST',
            ['name' => ' Recipe ', 'content' => '<h2>Ingredients</h2><ul><li></li></ul>'],
            'save-faq-template',
        ));

        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        $this->assertArrayHasKey('success', $this->decode($response));
        $this->assertEquals(
            [new FaqTemplate(1, 'Recipe', '<h2>Ingredients</h2><ul><li></li></ul>')],
            $this->repository->fetchAll(),
        );
    }

    /**
     * @throws \Exception
     */
    public function testCreateRemovesScriptsFromTheContentAndTagsFromTheName(): void
    {
        $response = $this->controller([PermissionType::FAQ_TEMPLATE_ADD])->create($this->request(
            'POST',
            [
                'name' => '<b>Recipe</b>',
                'content' => '<h2 onclick="alert(1)">Ingredients</h2><script>alert(2)</script>',
            ],
            'save-faq-template',
        ));

        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        $stored = $this->repository->fetch(1);
        $this->assertNotNull($stored);
        $this->assertSame('Recipe', $stored->name);
        $this->assertStringContainsString('<h2>Ingredients</h2>', $stored->content);
        $this->assertStringNotContainsString('alert', $stored->content);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidBodies(): iterable
    {
        yield 'no name' => [['content' => '<p>content</p>']];
        yield 'blank name' => [['name' => '  ', 'content' => '<p>content</p>']];
        yield 'name too long' => [['name' => str_repeat('a', 256), 'content' => '<p>content</p>']];
        yield 'no content' => [['name' => 'Recipe']];
        yield 'content that is only a script' => [['name' => 'Recipe', 'content' => '<script>alert(1)</script>']];
        yield 'name that is not a string' => [['name' => ['Recipe'], 'content' => '<p>content</p>']];
    }

    /**
     * @param array<string, mixed> $body
     * @throws \Exception
     */
    #[DataProvider('invalidBodies')]
    public function testCreateRefusesAnInvalidTemplate(array $body): void
    {
        $response = $this->controller([PermissionType::FAQ_TEMPLATE_ADD])->create($this->request(
            'POST',
            $body,
            'save-faq-template',
        ));

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertArrayHasKey('error', $this->decode($response));
        $this->assertSame([], $this->repository->fetchAll());
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReplacesTheTemplate(): void
    {
        $this->repository->add(FaqTemplate::unsaved('Recipe', '<p>old</p>'));

        $response = $this->controller([PermissionType::FAQ_TEMPLATE_EDIT])->update($this->request(
            'PUT',
            ['id' => 1, 'name' => 'Recipes', 'content' => '<p>new</p>'],
            'save-faq-template',
        ));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertEquals(new FaqTemplate(1, 'Recipes', '<p>new</p>'), $this->repository->fetch(1));
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRefusesAnInvalidTemplateAndKeepsTheStoredOne(): void
    {
        $this->repository->add(FaqTemplate::unsaved('Recipe', '<p>old</p>'));

        $response = $this->controller([PermissionType::FAQ_TEMPLATE_EDIT])->update($this->request(
            'PUT',
            ['id' => 1, 'name' => '', 'content' => '<p>new</p>'],
            'save-faq-template',
        ));

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertEquals(new FaqTemplate(1, 'Recipe', '<p>old</p>'), $this->repository->fetch(1));
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReportsATemplateThatDoesNotExist(): void
    {
        $response = $this->controller([PermissionType::FAQ_TEMPLATE_EDIT])->update($this->request(
            'PUT',
            ['id' => 5, 'name' => 'Recipe', 'content' => '<p>new</p>'],
            'save-faq-template',
        ));

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertSame([], $this->repository->fetchAll());
    }

    /**
     * @throws \Exception
     */
    public function testDeleteRemovesTheTemplate(): void
    {
        $this->repository->add(FaqTemplate::unsaved('Recipe', '<p>r</p>'));
        $this->repository->add(FaqTemplate::unsaved('How-to', '<p>h</p>'));

        $response = $this->controller([PermissionType::FAQ_TEMPLATE_DELETE])->delete($this->request(
            'DELETE',
            ['id' => 1],
            'delete-faq-template',
        ));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertNull($this->repository->fetch(1));
        $this->assertNotNull($this->repository->fetch(2));
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReportsATemplateThatDoesNotExist(): void
    {
        $response = $this->controller([PermissionType::FAQ_TEMPLATE_DELETE])->delete($this->request(
            'DELETE',
            ['id' => 'abc'],
            'delete-faq-template',
        ));

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    /**
     * Makes the database refuse one kind of statement on the table of the templates.
     */
    private function refuse(string $statement): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "CREATE TRIGGER refuse_%s BEFORE %s ON faqtemplates BEGIN SELECT RAISE(ABORT, 'refused'); END",
                strtolower($statement),
                $statement,
            ));
    }

    /**
     * @throws \Exception
     */
    public function testCreateReportsATemplateThatCouldNotBeStored(): void
    {
        $this->refuse('INSERT');

        $response = $this->controller([PermissionType::FAQ_TEMPLATE_ADD])->create($this->request(
            'POST',
            ['name' => 'Recipe', 'content' => '<p>r</p>'],
            'save-faq-template',
        ));

        $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $this->assertArrayHasKey('error', $this->decode($response));
        $this->assertSame([], $this->repository->fetchAll());
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReportsATemplateThatCouldNotBeStored(): void
    {
        $this->repository->add(FaqTemplate::unsaved('Recipe', '<p>r</p>'));
        $this->refuse('UPDATE');

        $response = $this->controller([PermissionType::FAQ_TEMPLATE_EDIT])->update($this->request(
            'PUT',
            ['id' => 1, 'name' => 'How-to', 'content' => '<p>h</p>'],
            'save-faq-template',
        ));

        $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $this->assertArrayHasKey('error', $this->decode($response));
        $this->assertSame('Recipe', $this->repository->fetch(1)?->name);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateDoesNotReportATemplateAsSavedThatWasDeletedMeanwhile(): void
    {
        $this->repository->add(FaqTemplate::unsaved('Recipe', '<p>r</p>'));
        // Stands in for another administrator who deletes the template between the lookup and the update.
        $this->configuration
            ->getDb()
            ->query(
                'CREATE TRIGGER deleted_meanwhile AFTER UPDATE ON faqtemplates '
                . 'BEGIN DELETE FROM faqtemplates WHERE id = OLD.id; END',
            );

        $response = $this->controller([PermissionType::FAQ_TEMPLATE_EDIT])->update($this->request(
            'PUT',
            ['id' => 1, 'name' => 'How-to', 'content' => '<p>h</p>'],
            'save-faq-template',
        ));

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertArrayNotHasKey('success', $this->decode($response));
    }

    /**
     * @throws \Exception
     */
    public function testALookupThatFailsIsNotAnsweredAsATemplateThatDoesNotExist(): void
    {
        $this->configuration->getDb()->query('DROP TABLE faqtemplates');

        $this->expectException(\phpMyFAQ\Core\Exception::class);
        $this->controller([PermissionType::FAQ_TEMPLATE_EDIT])->update($this->request(
            'PUT',
            ['id' => 1, 'name' => 'How-to', 'content' => '<p>h</p>'],
            'save-faq-template',
        ));
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReportsATemplateThatCouldNotBeDeleted(): void
    {
        $this->repository->add(FaqTemplate::unsaved('Recipe', '<p>r</p>'));
        $this->refuse('DELETE');

        $response = $this->controller([PermissionType::FAQ_TEMPLATE_DELETE])->delete($this->request(
            'DELETE',
            ['id' => 1],
            'delete-faq-template',
        ));

        $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $this->assertArrayHasKey('error', $this->decode($response));
        $this->assertNotNull($this->repository->fetch(1));
    }

    /** @return iterable<string, array{string, string, array<string, mixed>}> */
    public static function actions(): iterable
    {
        yield 'create' => ['create', 'POST', ['name' => 'Recipe', 'content' => '<p>new</p>']];
        yield 'update' => ['update', 'PUT', ['id' => 1, 'name' => 'Recipes', 'content' => '<p>new</p>']];
        yield 'delete' => ['delete', 'DELETE', ['id' => 1]];
    }

    /**
     * @return array{string, string} the token page of the action and the one of another action
     */
    private static function tokenPages(string $action): array
    {
        return $action === 'delete'
            ? ['delete-faq-template', 'save-faq-template']
            : ['save-faq-template', 'delete-faq-template'];
    }

    /**
     * @param array<string, mixed> $body
     * @throws \Exception
     */
    #[DataProvider('actions')]
    public function testEveryActionNeedsItsOwnCsrfToken(string $action, string $method, array $body): void
    {
        [, $otherPage] = self::tokenPages($action);
        $this->repository->add(FaqTemplate::unsaved('Recipe', '<p>old</p>'));
        $controller = $this->controller([
            PermissionType::FAQ_TEMPLATE_ADD,
            PermissionType::FAQ_TEMPLATE_EDIT,
            PermissionType::FAQ_TEMPLATE_DELETE,
        ]);

        $withoutToken = $controller->$action($this->request($method, $body, tokenPage: null));
        $withTokenOfAnotherAction = $controller->$action($this->request($method, $body, $otherPage));

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $withoutToken->getStatusCode());
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $withTokenOfAnotherAction->getStatusCode());
        $this->assertEquals([new FaqTemplate(1, 'Recipe', '<p>old</p>')], $this->repository->fetchAll());
    }

    /**
     * @param array<string, mixed> $body
     * @throws \Exception
     */
    #[DataProvider('actions')]
    public function testEveryActionNeedsItsOwnRight(string $action, string $method, array $body): void
    {
        $this->repository->add(FaqTemplate::unsaved('Recipe', '<p>old</p>'));
        $otherRights = array_values(array_filter(
            [PermissionType::FAQ_TEMPLATE_ADD, PermissionType::FAQ_TEMPLATE_EDIT, PermissionType::FAQ_TEMPLATE_DELETE],
            static fn(PermissionType $right): bool => $right !== match ($action) {
                'create' => PermissionType::FAQ_TEMPLATE_ADD,
                'update' => PermissionType::FAQ_TEMPLATE_EDIT,
                default => PermissionType::FAQ_TEMPLATE_DELETE,
            },
        ));
        [$page] = self::tokenPages($action);

        try {
            $container = $this->containerFor($otherRights);
            $controller = new FaqTemplateController($this->repository);
            $controller->setContainer($container);
            $this->callWithAccessControl($controller, $action, $container, $this->request($method, $body, $page));
            $this->fail('The action must be refused.');
        } catch (ForbiddenException) {
            $this->assertEquals([new FaqTemplate(1, 'Recipe', '<p>old</p>')], $this->repository->fetchAll());
        }
    }
}
