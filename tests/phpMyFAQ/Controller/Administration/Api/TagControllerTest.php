<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Tags;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(TagController::class)]
#[UsesNamespace('phpMyFAQ')]
final class TagControllerTest extends TestCase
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

        Token::resetInstanceForTests();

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

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-admin-tag-controller-');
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
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('tags'), 0, 10)]);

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

    private function createController(?Tags $tags = null): TagController
    {
        return new TagController($tags ?? $this->createStub(Tags::class));
    }

    private function createAuthenticatedContainer(?RightScope $editScope = null): ContainerInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('getScopeForRight')->willReturn($editScope ?? RightScope::unrestricted());
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => $userId === 42
                && in_array($right, [PermissionType::FAQ_EDIT, PermissionType::FAQ_EDIT->value], true),
            );

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

        $session = new Session(new MockArraySessionStorage());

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
     * Builds a container for a logged-in user owning exactly the given permissions.
     */
    private function createContainerForPermissions(PermissionType ...$granted): ContainerInterface
    {
        $grantedValues = array_map(static fn(PermissionType $type): string => $type->value, $granted);

        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => $userId === 42
                && in_array($right instanceof PermissionType ? $right->value : $right, $grantedValues, true),
            );

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('getUserId')->willReturn(42);

        $session = new Session(new MockArraySessionStorage());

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
    private function createValidCsrfToken(Session $session, string $page): string
    {
        Token::resetInstanceForTests();
        $token = Token::getInstance($session)->getTokenString($page);
        $_COOKIE['pmf-csrf-token-' . substr(md5($page), 0, 10)] = $token;

        return $token;
    }

    /**
     * @throws \Exception
     */
    public function testUpdateRequiresAuthentication(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'test-token',
            'id' => 1,
            'tag' => 'foo',
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();

        $this->expectException(\Exception::class);
        $controller->update($request);
    }

    /**
     * @throws \Exception
     */
    public function testSearchRequiresAuthentication(): void
    {
        $request = new Request(['search' => 'foo']);
        $controller = $this->createController();

        $this->expectException(\Exception::class);
        $controller->search($request);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteRequiresAuthentication(): void
    {
        $request = new Request([], [], ['tagId' => 1]);
        $controller = $this->createController();

        $this->expectException(\Exception::class);
        $controller->delete($request);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsUnauthorizedForInvalidCsrfWhenAuthenticated(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => 'invalid-token',
            'id' => 1,
            'tag' => 'foo',
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController();
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->update($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testSearchIsForbiddenWhenAuthenticatedUserCanNeitherAddNorEditFaqs(): void
    {
        $controller = $this->createController();
        $controller->setContainer($this->createContainerForPermissions());

        $this->expectException(ForbiddenException::class);
        $controller->search(new Request(['search' => 'foo']));
    }

    /**
     * @throws \Exception
     */
    public function testSearchReturnsTagSuggestionsWhenAuthenticatedUserCanOnlyAddFaqs(): void
    {
        $tags = $this->createMock(Tags::class);
        $tags
            ->expects($this->once())
            ->method('getAllTags')
            ->with('foo', PMF_TAGS_CLOUD_RESULT_SET_SIZE)
            ->willReturn([
                'foo',
                'foobar',
            ]);

        $controller = $this->createController($tags);
        $controller->setContainer($this->createContainerForPermissions(PermissionType::FAQ_ADD));

        $response = $controller->search(new Request(['search' => 'foo']));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([['id' => '0', 'name' => 'foo'], ['id' => '1', 'name' => 'foobar']], $payload);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsSuccessForValidCsrfWhenAuthenticated(): void
    {
        $tags = $this->createMock(Tags::class);
        $tags->expects($this->once())->method('update')->willReturn(true);

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'tags');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'id' => 1,
            'tag' => 'foo',
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController($tags);
        $controller->setContainer($container);

        $response = $controller->update($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_entryins_suc'), $payload['updated']);
    }

    /**
     * @throws \Exception
     */
    public function testSearchReturnsTagSuggestionsWhenAuthenticatedUserCanEditFaqs(): void
    {
        $tags = $this->createMock(Tags::class);
        $tags
            ->expects($this->once())
            ->method('getAllTags')
            ->with('foo', PMF_TAGS_CLOUD_RESULT_SET_SIZE)
            ->willReturn([
                'foo',
                'foobar',
            ]);

        $controller = $this->createController($tags);
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->search(new Request(['search' => 'foo']));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([['id' => '0', 'name' => 'foo'], ['id' => '1', 'name' => 'foobar']], $payload);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsSuccessWhenAuthenticated(): void
    {
        $tags = $this->createMock(Tags::class);
        $tags->expects($this->once())->method('delete')->with(1)->willReturn(true);

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'tags');

        $controller = $this->createController($tags);
        $controller->setContainer($container);

        $request = new Request([], [], ['tagId' => 1], [], [], [], json_encode(['csrfToken' => $token]));
        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('ad_tag_delete_success'), $payload['success']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsBadRequestWithoutATagId(): void
    {
        $tags = $this->createMock(Tags::class);
        $tags->expects($this->never())->method('update');

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'tags');

        $controller = $this->createController($tags);
        $controller->setContainer($container);

        $response = $controller->update(new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'id' => 'not-a-number',
            'tag' => 'foo',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgErrorOccurred'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testUpdateReturnsBadRequestWhenTheTagCannotBeUpdated(): void
    {
        $tags = $this->createMock(Tags::class);
        $tags->expects($this->once())->method('update')->willReturn(false);

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'tags');

        $controller = $this->createController($tags);
        $controller->setContainer($container);

        $response = $controller->update(new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'id' => 1,
            'tag' => 'foo',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgErrorOccurred'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testSearchUsesTheLastValueOfACommaSeparatedList(): void
    {
        $tags = $this->createMock(Tags::class);
        $tags
            ->expects($this->once())
            ->method('getAllTags')
            ->with('bar', PMF_TAGS_CLOUD_RESULT_SET_SIZE)
            ->willReturn(['bar', 'barbaz']);

        $controller = $this->createController($tags);
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->search(new Request(['search' => 'foo, Bar']));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([['id' => '0', 'name' => 'bar'], ['id' => '1', 'name' => 'barbaz']], $payload);
    }

    /**
     * @throws \Exception
     */
    public function testSearchUsesTheLastValueWhenTheListStartsWithAComma(): void
    {
        $tags = $this->createMock(Tags::class);
        $tags
            ->expects($this->once())
            ->method('getAllTags')
            ->with('bar', PMF_TAGS_CLOUD_RESULT_SET_SIZE)
            ->willReturn(['bar', 'barbaz']);

        $controller = $this->createController($tags);
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->search(new Request(['search' => ', Bar']));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([['id' => '0', 'name' => 'bar'], ['id' => '1', 'name' => 'barbaz']], $payload);
    }

    /**
     * @throws \Exception
     */
    public function testSearchReturnsAllTagsWithoutASearchTerm(): void
    {
        $tags = $this->createMock(Tags::class);
        $tags->expects($this->once())->method('getAllTags')->with()->willReturn(['alpha', 'beta']);

        $controller = $this->createController($tags);
        $controller->setContainer($this->createAuthenticatedContainer());

        $response = $controller->search(new Request());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([['id' => '0', 'name' => 'alpha'], ['id' => '1', 'name' => 'beta']], $payload);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsUnauthorizedForAnInvalidCsrfToken(): void
    {
        $tags = $this->createMock(Tags::class);
        $tags->expects($this->never())->method('delete');

        $controller = $this->createController($tags);
        $controller->setContainer($this->createAuthenticatedContainer());

        $request = new Request([], [], ['tagId' => 1], [], [], [], json_encode(['csrfToken' => 'invalid-token']));
        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('msgNoPermission'), $payload['error']);
    }

    /**
     * @throws \Exception
     */
    public function testDeleteReturnsBadRequestWhenTheTagCannotBeDeleted(): void
    {
        $tags = $this->createMock(Tags::class);
        $tags->expects($this->once())->method('delete')->with(1)->willReturn(false);

        $container = $this->createAuthenticatedContainer();
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'tags');

        $controller = $this->createController($tags);
        $controller->setContainer($container);

        $request = new Request([], [], ['tagId' => 1], [], [], [], json_encode(['csrfToken' => $token]));
        $response = $controller->delete($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('ad_tag_delete_error'), $payload['error']);
    }

    /**
     * @return iterable<string, array{RightScope}>
     */
    public static function restrictedEditScopes(): iterable
    {
        yield 'category restricted' => [RightScope::ofGrants(RightGrant::fromRestrictions([1], []))];
        yield 'language restricted' => [RightScope::ofGrants(RightGrant::fromRestrictions([], ['de']))];
    }

    /**
     * A tag is shared by FAQs of every category and language, so an editor whose right is
     * limited to some of them must not rename it.
     *
     * @throws \Exception
     */
    #[DataProvider('restrictedEditScopes')]
    public function testUpdateIsForbiddenForAnEditorWithARestrictedEditScope(RightScope $editScope): void
    {
        $tags = $this->createMock(Tags::class);
        $tags->expects($this->never())->method('update');

        $container = $this->createAuthenticatedContainer($editScope);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'tags');

        $request = new Request([], [], [], [], [], [], json_encode([
            'csrf' => $token,
            'id' => 1,
            'tag' => 'foo',
        ], JSON_THROW_ON_ERROR));
        $controller = $this->createController($tags);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $controller->update($request);
    }

    /**
     * Deleting a tag removes it from every FAQ, also from those outside a restricted edit scope.
     *
     * @throws \Exception
     */
    #[DataProvider('restrictedEditScopes')]
    public function testDeleteIsForbiddenForAnEditorWithARestrictedEditScope(RightScope $editScope): void
    {
        $tags = $this->createMock(Tags::class);
        $tags->expects($this->never())->method('delete');

        $container = $this->createAuthenticatedContainer($editScope);
        $session = $container->get('session');
        self::assertInstanceOf(Session::class, $session);
        $token = $this->createValidCsrfToken($session, 'tags');

        $controller = $this->createController($tags);
        $controller->setContainer($container);

        $request = new Request([], [], ['tagId' => 1], [], [], [], json_encode(['csrfToken' => $token]));

        $this->expectException(ForbiddenException::class);
        $controller->delete($request);
    }
}
