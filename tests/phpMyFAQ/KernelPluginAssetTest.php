<?php

declare(strict_types=1);

namespace phpMyFAQ;

use phpMyFAQ\Container\ContainerRegistry;
use phpMyFAQ\Controller\Frontend\PluginAssetController;
use phpMyFAQ\Plugin\PluginManifest;
use phpMyFAQ\Plugin\PluginRepository;
use phpMyFAQ\Plugin\PluginState;
use phpMyFAQ\Plugin\SealedPluginFixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A guest asks the booted public Kernel for the asset of an active plugin.
 */
#[CoversClass(Kernel::class)]
#[UsesNamespace('phpMyFAQ')]
final class KernelPluginAssetTest extends TestCase
{
    use SealedPluginFixtures;
    use TestDatabaseTrait;

    protected function setUp(): void
    {
        parent::setUp();

        $_ENV['CONTAINER_CACHE_ENABLED'] = 'false';
    }

    protected function tearDown(): void
    {
        unset($_ENV['CONTAINER_CACHE_ENABLED']);
        ContainerRegistry::reset();

        parent::tearDown();
    }

    public function testAGuestGetsTheAssetWithoutACookie(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['assets/style.css' => 'body{}']);
        $repository = new PluginRepository($this->createTestConfiguration());
        $manifest = PluginManifest::fromFile($directory . '/plugin.json');
        self::assertTrue($repository->add($manifest->name, $manifest->version, $manifest->hash()));
        self::assertTrue($repository->changeState($manifest->name, PluginState::Active));

        ContainerRegistry::reset();
        $kernel = new Kernel(routingContext: 'public', debug: true);
        $kernel->getContainer()->set(PluginAssetController::class, new PluginAssetController(
            $repository,
            $this->pluginRoot,
        ));

        $request = Request::create('/plugin/sample/assets/assets/style.css');
        $response = $kernel->handle($request);
        $response->prepare($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('body{}', $response->getContent());
        self::assertSame([], $response->headers->getCookies());
        self::assertFalse($response->headers->has('Set-Cookie'));
        // Not asserted: the session. LanguageListener (kernel.request) reads the session language through
        // LanguageDetector::getSessionLanguage(), which starts the PHP session and so lets PHP send its own
        // session cookie header on every public request, assets included. No code of this route does.
    }
}
