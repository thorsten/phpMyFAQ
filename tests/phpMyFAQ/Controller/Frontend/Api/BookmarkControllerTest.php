<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend\Api;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\EventListener\AccessControlListener;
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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(BookmarkController::class)]
#[UsesClass(AccessControlListener::class)]
#[UsesNamespace('phpMyFAQ')]
class BookmarkControllerTest extends TestCase
{
    use AccessControlTestTrait;
    use TestDatabaseTrait;

    private Configuration $configuration;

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

        $this->configuration = $this->createTestConfiguration();
    }

    /**
     * @throws \JsonException
     */
    public function testCreateRequiresAuthentication(): void
    {
        $requestData = json_encode([
            'id' => 1,
            'csrfToken' => 'test-token',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new BookmarkController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'create', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \JsonException
     */
    public function testCreateWithInvalidJsonThrowsException(): void
    {
        $requestData = 'invalid json';

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new BookmarkController();

        $this->expectException(\Exception::class);
        $controller->create($request);
    }

    /**
     * @throws \JsonException
     */
    public function testDeleteRequiresAuthentication(): void
    {
        $requestData = json_encode([
            'id' => 1,
            'csrfToken' => 'test-token',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new BookmarkController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'delete', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \JsonException
     */
    public function testDeleteWithInvalidJsonThrowsException(): void
    {
        $requestData = 'invalid json';

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new BookmarkController();

        $this->expectException(\Exception::class);
        $controller->delete($request);
    }

    /**
     * @throws \JsonException
     */
    public function testDeleteAllRequiresAuthentication(): void
    {
        $requestData = json_encode([
            'csrfToken' => 'test-token',
        ]);

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new BookmarkController();

        $this->expectException(UnauthorizedHttpException::class);
        $this->callWithAccessControl($controller, 'deleteAll', $this->createGuestContainer(), $request);
    }

    /**
     * @throws \JsonException
     */
    public function testDeleteAllWithInvalidJsonThrowsException(): void
    {
        $requestData = 'invalid json';

        $request = new Request([], [], [], [], [], [], $requestData);
        $controller = new BookmarkController();

        $this->expectException(\Exception::class);
        $controller->deleteAll($request);
    }
}
