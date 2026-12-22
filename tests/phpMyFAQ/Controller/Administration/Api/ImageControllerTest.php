<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Configuration;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Session\Token;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * In a multisite installation all instances share PMF_CONTENT_DIR, so every
 * client instance must upload into its own image directory.
 */
#[AllowMockObjectsWithoutExpectations]
class ImageControllerTest extends TestCase
{
    private const string CLIENT = 'a.image-upload.test';

    // 1x1 transparent GIF
    private const string GIF = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    private string $imagesDir;

    private Session $session;

    private string $sourceFile;

    protected function setUp(): void
    {
        $this->imagesDir = PMF_CONTENT_DIR . '/user/images';
        $this->session = new Session(new MockArraySessionStorage());

        $this->sourceFile = (string) tempnam(sys_get_temp_dir(), 'pmf-image-upload');
        file_put_contents($this->sourceFile, base64_decode(self::GIF));
    }

    protected function tearDown(): void
    {
        if (file_exists($this->sourceFile)) {
            unlink($this->sourceFile);
        }

        $clientDir = $this->imagesDir . '/multisite/' . self::CLIENT;
        foreach ([
            ...glob($clientDir . '/*_image-upload.gif'),
            ...glob($this->imagesDir . '/*_image-upload.gif'),
        ] as $file) {
            unlink($file);
        }

        if (is_dir($clientDir)) {
            rmdir($clientDir);
        }

        if (is_dir($this->imagesDir . '/multisite') && count(scandir($this->imagesDir . '/multisite')) === 2) {
            rmdir($this->imagesDir . '/multisite');
        }

        Token::resetInstanceForTests();
    }

    private function buildController(): ImageController
    {
        $controller = (new ReflectionClass(ImageController::class))->newInstanceWithoutConstructor();

        $session = $this->session;
        $container = $this->createMock(ContainerBuilder::class);
        $container->method('get')->willReturnCallback(static fn(string $id) => $id === 'session' ? $session : null);

        $perm = $this->createMock(PermissionInterface::class);
        $perm->method('hasPermission')->willReturn(true);

        $user = $this->createMock(CurrentUser::class);
        $user->perm = $perm;
        $user->method('isLoggedIn')->willReturn(true);
        $user->method('getUserId')->willReturn(5);

        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getDefaultUrl')->willReturn('https://faq.test/');

        $parent = (new ReflectionClass(ImageController::class))->getParentClass();
        $parent->getProperty('container')->setValue($controller, $container);
        $parent->getProperty('currentUser')->setValue($controller, $user);
        $parent->getProperty('configuration')->setValue($controller, $configuration);

        return $controller;
    }

    /**
     * Seeds the session token and its cookie directly, setcookie() is not available on the CLI.
     */
    private function seedCsrfToken(): string
    {
        $csrfToken = bin2hex(random_bytes(32));
        $cookieToken = bin2hex(random_bytes(32));
        $token = (new ReflectionClass(Token::class))->newInstanceWithoutConstructor();
        $token
            ->setPage('pmf-csrf-token')
            ->setExpiry(time() + 3600)
            ->setSessionToken($csrfToken)
            ->setCookieToken($cookieToken);
        $this->session->set(sprintf('%s.%s', Token::PMF_SESSION_NAME, 'pmf-csrf-token'), $token);
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('pmf-csrf-token'), 0, 10))] = $cookieToken;
        Token::resetInstanceForTests();

        return $csrfToken;
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $server
     */
    private function buildUploadRequest(array $query = [], array $server = []): Request
    {
        return new Request(query: $query, files: ['files' => [new UploadedFile(
            $this->sourceFile,
            'image-upload.gif',
            'image/gif',
            null,
            true,
        )]], server: $server);
    }

    /**
     * @return array<string, mixed>
     */
    private function upload(): array
    {
        $csrfToken = $this->seedCsrfToken();
        $request = $this->buildUploadRequest(server: ['HTTP_X_PMF_CSRF_TOKEN' => $csrfToken]);

        $response = $this->buildController()->upload($request);
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());

        return json_decode((string) $response->getContent(), true)['data'];
    }

    public function testUploadRejectsCsrfTokenInQueryString(): void
    {
        $csrfToken = $this->seedCsrfToken();
        $request = $this->buildUploadRequest(query: ['csrf' => $csrfToken]);

        $response = $this->buildController()->upload($request);

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    public function testMasterInstanceUploadsIntoSharedImageDirectory(): void
    {
        $data = $this->upload();
        $fileName = $data['sources'][0]['files'][0];

        $this->assertFileExists($this->imagesDir . '/' . $fileName);
        $this->assertSame('content/user/images/', $data['sources'][0]['path']);
        $this->assertSame('https://faq.test/content/user/images/' . $fileName, $data['files'][0]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testClientInstanceUploadsIntoOwnImageDirectory(): void
    {
        define('PMF_MULTI_INSTANCE_CONFIG_DIR', PMF_ROOT_DIR . '/multisite/' . self::CLIENT);

        $data = $this->upload();
        $fileName = $data['sources'][0]['files'][0];
        $urlPath = 'content/user/images/multisite/' . self::CLIENT . '/';

        $this->assertFileExists($this->imagesDir . '/multisite/' . self::CLIENT . '/' . $fileName);
        $this->assertFileDoesNotExist($this->imagesDir . '/' . $fileName);
        $this->assertSame($urlPath, $data['sources'][0]['path']);
        $this->assertSame('https://faq.test/' . $urlPath . $fileName, $data['files'][0]);
    }
}
