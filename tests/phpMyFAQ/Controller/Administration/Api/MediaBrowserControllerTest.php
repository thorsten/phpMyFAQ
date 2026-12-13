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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * In a multisite installation all instances share PMF_CONTENT_DIR, so the media
 * browser must only list and delete the images of the current instance.
 */
#[AllowMockObjectsWithoutExpectations]
class MediaBrowserControllerTest extends TestCase
{
    private const string CLIENT_A = 'a.media-browser.test';
    private const string CLIENT_B = 'b.media-browser.test';

    private string $imagesDir;

    private Session $session;

    /** @var string[] */
    private array $createdFiles = [];

    protected function setUp(): void
    {
        $this->imagesDir = PMF_CONTENT_DIR . '/user/images';
        $this->session = new Session(new MockArraySessionStorage());

        $this->createFile($this->imagesDir . '/media-browser-master.png');
        $this->createFile($this->imagesDir . '/multisite/' . self::CLIENT_A . '/media-browser-a.png');
        $this->createFile($this->imagesDir . '/multisite/' . self::CLIENT_B . '/media-browser-b.png');
    }

    protected function tearDown(): void
    {
        foreach ($this->createdFiles as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }

        foreach ([self::CLIENT_A, self::CLIENT_B] as $client) {
            if (is_dir($this->imagesDir . '/multisite/' . $client)) {
                rmdir($this->imagesDir . '/multisite/' . $client);
            }
        }

        if (is_dir($this->imagesDir . '/multisite') && count(scandir($this->imagesDir . '/multisite')) === 2) {
            rmdir($this->imagesDir . '/multisite');
        }

        Token::resetInstanceForTests();
    }

    private function createFile(string $path): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, 'image');
        $this->createdFiles[] = $path;
    }

    private function buildController(): MediaBrowserController
    {
        $controller = (new ReflectionClass(MediaBrowserController::class))->newInstanceWithoutConstructor();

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

        $parent = (new ReflectionClass(MediaBrowserController::class))->getParentClass();
        $parent->getProperty('container')->setValue($controller, $container);
        $parent->getProperty('currentUser')->setValue($controller, $user);
        $parent->getProperty('configuration')->setValue($controller, $configuration);

        return $controller;
    }

    private function request(array $payload): Request
    {
        return new Request(content: json_encode($payload));
    }

    /**
     * @return array<string, mixed>
     */
    private function listSource(): array
    {
        $response = $this->buildController()->index($this->request(['action' => 'files']));
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());

        return json_decode((string) $response->getContent(), true)['data']['sources'][0];
    }

    private function removeFile(string $name): Response
    {
        // Seed the session token and its cookie directly, setcookie() is not available on the CLI
        $csrfToken = md5(random_bytes(16));
        $token = (new ReflectionClass(Token::class))->newInstanceWithoutConstructor();
        $token
            ->setPage('media-browser')
            ->setExpiry(time() + 3600)
            ->setSessionToken($csrfToken)
            ->setCookieToken($csrfToken);
        $this->session->set(sprintf('%s.%s', Token::PMF_SESSION_NAME, 'media-browser'), $token);
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('media-browser'), 0, 10))] = $csrfToken;
        Token::resetInstanceForTests();

        return $this->buildController()->index($this->request([
            'action' => 'fileRemove',
            'name' => $name,
            'csrfToken' => $csrfToken,
        ]));
    }

    private function actAsClient(string $client): void
    {
        define('PMF_MULTI_INSTANCE_CONFIG_DIR', PMF_ROOT_DIR . '/multisite/' . $client);
    }

    public function testMasterListingDoesNotContainClientFiles(): void
    {
        $source = $this->listSource();
        $files = array_column($source['files'], 'file');

        $this->assertContains('media-browser-master.png', $files);
        $this->assertNotContains('media-browser-a.png', $files);
        $this->assertNotContains('media-browser-b.png', $files);
        $this->assertSame('content/user/images/', $source['path']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testClientListingOnlyContainsOwnFiles(): void
    {
        $this->actAsClient(self::CLIENT_A);

        $source = $this->listSource();

        $this->assertSame(['media-browser-a.png'], array_column($source['files'], 'file'));
        $this->assertSame('content/user/images/multisite/' . self::CLIENT_A . '/', $source['path']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testClientWithoutUploadsGetsEmptyListing(): void
    {
        $this->actAsClient('c.media-browser.test');

        $this->assertSame([], $this->listSource()['files']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testClientCanRemoveOwnFile(): void
    {
        $this->actAsClient(self::CLIENT_A);

        $response = $this->removeFile('media-browser-a.png');

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertFileDoesNotExist($this->imagesDir . '/multisite/' . self::CLIENT_A . '/media-browser-a.png');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testClientCannotRemoveFileOfMasterInstance(): void
    {
        $this->actAsClient(self::CLIENT_A);

        $response = $this->removeFile('media-browser-master.png');

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertFileExists($this->imagesDir . '/media-browser-master.png');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testClientCannotRemoveFileOfAnotherClient(): void
    {
        $this->actAsClient(self::CLIENT_A);

        $response = $this->removeFile('media-browser-b.png');

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertFileExists($this->imagesDir . '/multisite/' . self::CLIENT_B . '/media-browser-b.png');
    }
}
