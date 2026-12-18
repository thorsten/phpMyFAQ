<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Controller\Frontend\PluginAssetController;
use phpMyFAQ\Security\AccessRequirement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;

#[CoversClass(PluginRouteRules::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginRouteRulesTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function assetPaths(): iterable
    {
        yield 'a file' => ['/plugin/demo/assets/style.css'];
        yield 'a wildcard' => ['/plugin/demo/assets/{anything}'];
        yield 'the directory' => ['/plugin/demo/assets'];
    }

    /**
     * /plugin/{plugin}/assets/{path} belongs to PluginAssetController: a plugin route below it
     * would answer a different request than the one the asset URL promises.
     */
    #[DataProvider('assetPaths')]
    public function testAPublicRouteBelowTheAssetPathIsRefused(string $path): void
    {
        $rules = new PluginRouteRules('demo', RouteContext::PublicPages, []);

        $violation = $rules->violation('plugin.demo.asset', new Route($path), $this->publicRequirement());

        self::assertNotNull($violation);
        self::assertStringContainsString('assets', $violation);
    }

    public function testAPublicRouteNextToTheAssetPathIsAccepted(): void
    {
        $rules = new PluginRouteRules('demo', RouteContext::PublicPages, []);

        self::assertNull($rules->violation(
            'plugin.demo.assets-page',
            new Route('/plugin/demo/assets-page'),
            $this->publicRequirement(),
        ));
        self::assertNull($rules->violation(
            'plugin.demo.page',
            new Route('/plugin/demo/page/assets'),
            $this->publicRequirement(),
        ));
    }

    public function testTheAdminContextMayUseTheWordAssets(): void
    {
        $rules = new PluginRouteRules('demo', RouteContext::Admin, []);
        $requirement = AccessRequirement::ofControllerMethod(PluginAssetController::class, 'asset');

        // refused for its access declaration, not for its path
        self::assertStringNotContainsString(
            'its path must',
            (string) $rules->violation('plugin.demo.assets', new Route('/plugins/demo/assets/x'), $requirement),
        );
    }

    private function publicRequirement(): AccessRequirement
    {
        return AccessRequirement::ofControllerMethod(PluginAssetController::class, 'asset');
    }
}
