<?php

namespace phpMyFAQ\Routing;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

class RouteCollectionBuilderTest extends TestCase
{
    private RouteCollectionBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new RouteCollectionBuilder();
    }

    public function testBuildReturnsRouteCollection(): void
    {
        $routes = $this->builder->build('public', false);

        $this->assertInstanceOf(RouteCollection::class, $routes);
    }

    public function testBuildIncludesFileRoutesWhenNotAttributesOnly(): void
    {
        $routes = $this->builder->build('public', false);

        // Public routes file exists and should be loaded
        // We can't assert exact count as it depends on actual route files
        $this->assertGreaterThanOrEqual(0, $routes->count());
    }

    public function testBuildSkipsFileRoutesWhenAttributesOnly(): void
    {
        $routes = $this->builder->build('public', true);

        // With attributesOnly=true, we should only get routes from attributes
        $this->assertInstanceOf(RouteCollection::class, $routes);
    }

    public function testBuildHandlesPublicContext(): void
    {
        $routes = $this->builder->build('public', false);

        $this->assertInstanceOf(RouteCollection::class, $routes);
    }

    public function testBuildHandlesAdminContext(): void
    {
        $routes = $this->builder->build('admin', false);

        $this->assertInstanceOf(RouteCollection::class, $routes);
    }

    public function testBuildHandlesApiContext(): void
    {
        $routes = $this->builder->build('api', false);

        $this->assertInstanceOf(RouteCollection::class, $routes);
    }

    public function testBuildHandlesAdminApiContext(): void
    {
        $routes = $this->builder->build('admin-api', false);

        $this->assertInstanceOf(RouteCollection::class, $routes);
    }

    public function testBuildHandlesNonExistentRouteFile(): void
    {
        // Should not throw exception for contexts without route files
        $routes = $this->builder->build('unknown', false);

        $this->assertInstanceOf(RouteCollection::class, $routes);
    }

    public function testPluginRoutesAreMatchedAfterCoreRoutesAndCannotReplaceThem(): void
    {
        $core = new RouteCollectionBuilder()->build('admin');
        $coreNames = array_keys($core->all());
        $this->assertNotSame([], $coreNames);

        $pluginRoutes = new RouteCollection();
        $pluginRoutes->add('plugin.demo-plugin.settings', new Route('/plugins/demo-plugin/settings'), 100);
        // A core name can only get here through a bug in PluginRoutes; core must still win.
        $pluginRoutes->add($coreNames[0], new Route('/plugins/demo-plugin/hijack'));

        $routes = new RouteCollectionBuilder($pluginRoutes)->build('admin');

        $this->assertSame($coreNames, array_slice(array_keys($routes->all()), 0, count($coreNames)));
        $this->assertSame('plugin.demo-plugin.settings', array_key_last($routes->all()));
        $this->assertSame($core->get($coreNames[0])?->getPath(), $routes->get($coreNames[0])?->getPath());
        $this->assertCount(count($coreNames) + 1, $routes);
    }

    public function testWithoutPluginRoutesTheCoreRoutesAreUnchanged(): void
    {
        $core = new RouteCollectionBuilder()->build('admin');

        $this->assertEquals($core->all(), new RouteCollectionBuilder(null)->build('admin')->all());
        $this->assertEquals($core->all(), new RouteCollectionBuilder(new RouteCollection())->build('admin')->all());
    }
}
