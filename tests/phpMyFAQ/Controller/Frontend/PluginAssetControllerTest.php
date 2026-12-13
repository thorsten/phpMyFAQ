<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use phpMyFAQ\Controller\Administration\SkipsAuthenticationCheck;
use phpMyFAQ\Plugin\PluginFileHashes;
use phpMyFAQ\Plugin\SealedPluginFixtures;
use phpMyFAQ\Plugin\PluginManifest;
use phpMyFAQ\Plugin\PluginRepository;
use phpMyFAQ\Plugin\PluginState;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(PluginAssetController::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginAssetControllerTest extends TestCase
{
    use AccessControlTestTrait;
    use SealedPluginFixtures;
    use TestDatabaseTrait;

    private string $directory;

    private PluginRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = $this->writeSealedPlugin('Sample', [
            'assets/style.css' => 'body{}',
            'assets/app.js' => 'console.log(1)',
            'assets/logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
            'src/Helper.php' => '<?php',
            'README.md' => 'readme',
            'assets/.hidden.css' => 'a{}',
            'assets/page.html' => '<script>alert(1)</script>',
            'assets/data.json' => '{}',
            'assets/view.twig' => '{{ 1 }}',
            'assets/view.phtml' => '<?php echo 1;',
            'assets/tool.phar' => 'phar',
            'assets/Upper.PHP' => '<?php',
            'assets/Mixed.CSS' => 'b{}',
        ]);
        $this->repository = new PluginRepository($this->createTestConfiguration());
    }

    public function testAGuestMayCallTheRoute(): void
    {
        $this->markActive();

        $this->enforceAccessControl($this->controller(), 'asset', $this->createGuestContainer(), new Request());
        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function servedProvider(): iterable
    {
        yield 'stylesheet' => ['assets/style.css', 'text/css; charset=utf-8'];
        yield 'script' => ['assets/app.js', 'text/javascript; charset=utf-8'];
        yield 'image' => ['assets/logo.svg', 'image/svg+xml'];
    }

    #[DataProvider('servedProvider')]
    public function testADeclaredAssetOfAnActivePluginIsServed(string $path, string $contentType): void
    {
        $this->markActive();

        $response = $this->controller()->asset(new Request(), 'sample', $path);

        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame($contentType, $response->headers->get('Content-Type'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame(realpath($this->directory . '/' . $path), $response->getFile()->getRealPath());
    }

    public function testAnSvgIsSandboxed(): void
    {
        $this->markActive();

        $response = $this->controller()->asset(new Request(), 'sample', 'assets/logo.svg');

        self::assertSame('sandbox', $response->headers->get('Content-Security-Policy'));
    }

    public function testAnUnchangedAssetAnswers304(): void
    {
        $this->markActive();
        $first = $this->controller()->asset(new Request(), 'sample', 'assets/style.css');

        $request = new Request();
        $request->headers->set('If-None-Match', (string) $first->headers->get('ETag'));
        $second = $this->controller()->asset($request, 'sample', 'assets/style.css');

        self::assertSame(Response::HTTP_NOT_MODIFIED, $second->getStatusCode());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedProvider(): iterable
    {
        yield 'php source, although listed' => ['sample', 'src/Helper.php'];
        yield 'entry class' => ['sample', 'SamplePlugin.php'];
        yield 'manifest' => ['sample', 'plugin.json'];
        yield 'type that is not an asset' => ['sample', 'README.md'];
        yield 'file that does not exist' => ['sample', 'assets/missing.css'];
        yield 'traversal' => ['sample', '../Sample/assets/style.css'];
        yield 'traversal out of the root' => ['sample', '../../../../etc/passwd'];
        yield 'encoded traversal' => ['sample', '..%2F..%2Fetc%2Fpasswd'];
        yield 'absolute path' => ['sample', '/etc/passwd'];
        yield 'null byte' => ['sample', "assets/style.css\0.php"];
        yield 'unknown plugin' => ['nobody', 'assets/style.css'];
        yield 'directory name instead of slug' => ['Sample', 'assets/style.css'];
        yield 'html' => ['sample', 'assets/page.html'];
        yield 'json' => ['sample', 'assets/data.json'];
        yield 'twig' => ['sample', 'assets/view.twig'];
        yield 'phtml' => ['sample', 'assets/view.phtml'];
        yield 'phar' => ['sample', 'assets/tool.phar'];
        yield 'php in capitals' => ['sample', 'assets/Upper.PHP'];
        yield 'leading dot, although listed' => ['sample', 'assets/.hidden.css'];
        yield 'empty segment' => ['sample', 'assets//style.css'];
        yield 'dot segment' => ['sample', 'assets/./style.css'];
        yield 'backslash' => ['sample', 'assets\\style.css'];
        yield 'trailing slash' => ['sample', 'assets/style.css/'];
        yield 'directory' => ['sample', 'assets'];
        yield 'control character' => ['sample', "assets/style.css\n"];
        yield 'key compared exactly' => ['sample', 'assets/Style.css'];
        yield 'encoded once more' => ['sample', 'assets%2Fstyle.css'];
        yield 'encoded dot' => ['sample', '%2e%2e/Sample/assets/style.css'];
        yield 'empty path' => ['sample', ''];
        yield 'empty slug' => ['', 'assets/style.css'];
    }

    #[DataProvider('refusedProvider')]
    public function testEverythingElseIsNotFound(string $plugin, string $path): void
    {
        $this->markActive();

        $response = $this->controller()->asset(new Request(), $plugin, $path);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame('', $response->getContent());
    }

    public function testAnInstalledButInactivePluginServesNothing(): void
    {
        $manifest = PluginManifest::fromFile($this->directory . '/plugin.json');
        $this->repository->add($manifest->name, $manifest->version, $manifest->hash());

        $response = $this->controller()->asset(new Request(), 'sample', 'assets/style.css');

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testADeactivatedPluginServesNothing(): void
    {
        $this->markActive();
        $this->repository->changeState('Sample', PluginState::Deactivated, 'test');

        $response = $this->controller()->asset(new Request(), 'sample', 'assets/style.css');

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testAFileAddedAfterTheManifestWasWrittenIsNotServed(): void
    {
        $this->markActive();
        file_put_contents($this->directory . '/assets/extra.js', 'alert(1)');

        $response = $this->controller()->asset(new Request(), 'sample', 'assets/extra.js');

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testAnActivePluginWhoseDirectoryIsGoneServesNothing(): void
    {
        $this->markActive();
        $this->removePluginRoot();

        $response = $this->controller()->asset(new Request(), 'sample', 'assets/style.css');

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testTheExtensionIsMatchedWithoutRegardToCase(): void
    {
        $this->markActive();

        $response = $this->controller()->asset(new Request(), 'sample', 'assets/Mixed.CSS');

        self::assertSame('text/css; charset=utf-8', $response->headers->get('Content-Type'));
    }

    public function testAFileChangedAfterTheManifestWasWrittenIsNotServed(): void
    {
        $this->markActive();
        file_put_contents($this->directory . '/assets/style.css', 'body{display:none}');

        $response = $this->controller()->asset(new Request(), 'sample', 'assets/style.css');

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testAPluginWhoseManifestChangedAfterActivationServesNothing(): void
    {
        $this->markActive();
        $this->seal('Sample', ['version' => '2.0.0']);

        $response = $this->controller()->asset(new Request(), 'sample', 'assets/style.css');

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testAListedSymbolicLinkIsNotServed(): void
    {
        $listed = PluginFileHashes::compute($this->directory);
        if (!symlink($this->directory . '/assets/style.css', $this->directory . '/assets/link.css')) {
            self::markTestSkipped('Symbolic links cannot be created here.');
        }

        $this->writeManifest('Sample', ['files' => [...$listed, 'assets/link.css' => $listed['assets/style.css']]]);
        $this->markActive();

        $response = $this->controller()->asset(new Request(), 'sample', 'assets/link.css');

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testTheResponseCachesByTheListedHashAndSetsNoCookie(): void
    {
        $this->markActive();

        $response = $this->controller()->asset(new Request(), 'sample', 'assets/style.css');

        $hash = hash('sha256', 'body{}');
        self::assertSame('"' . $hash . '"', $response->headers->get('ETag'));
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertTrue($response->headers->hasCacheControlDirective('must-revalidate'));
        self::assertSame([], $response->headers->getCookies());
    }

    public function testAHeadRequestIsAnswered(): void
    {
        $this->markActive();
        $request = Request::create('/plugin/sample/assets/assets/style.css', 'HEAD');

        $response = $this->controller()->asset($request, 'sample', 'assets/style.css');
        $response->prepare($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertInstanceOf(BinaryFileResponse::class, $response);
    }

    public function testAnAssetOfALoginOnlyInstallationStaysReachableForTheLoginPage(): void
    {
        self::assertInstanceOf(SkipsAuthenticationCheck::class, $this->controller());
    }

    private function markActive(): void
    {
        $manifest = PluginManifest::fromFile($this->directory . '/plugin.json');
        self::assertTrue($this->repository->add($manifest->name, $manifest->version, $manifest->hash()));
        self::assertTrue($this->repository->changeState($manifest->name, PluginState::Active));
    }

    private function controller(): PluginAssetController
    {
        return new PluginAssetController($this->repository, $this->pluginRoot);
    }
}
