<?php

declare(strict_types=1);

namespace phpMyFAQ\Functional;

use phpMyFAQ\Configuration;
use phpMyFAQ\Event\Search\SearchPerformed;
use phpMyFAQ\Plugin\PluginManager;
use phpMyFAQ\Plugin\PluginManifest;
use phpMyFAQ\Plugin\PluginRepository;
use phpMyFAQ\Plugin\PluginState;
use phpMyFAQ\Plugin\TemplateExtensionPoint;
use phpMyFAQ\Plugin\ThrowsInListener\ThrowingSubscriber;
use phpMyFAQ\Plugin\ThrowsInTemplateHook\ThrowingHookSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use ReflectionProperty;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Acceptance criterion of issue #4915: a faulty plugin cannot take down frontend or admin.
 * Four active plugins fail in the four places plugin code runs: when its entry file is included,
 * in register(), in a domain event listener and in a template extension point.
 */
#[CoversClass(PluginManager::class)]
#[UsesNamespace('phpMyFAQ')]
final class FaultyPluginIsolationTest extends ControllerWebTestCase
{
    private const array PLUGINS = ['ThrowsOnLoad', 'ThrowsOnRegister', 'ThrowsInListener', 'ThrowsInTemplateHook'];

    protected function tearDown(): void
    {
        new Filesystem()->remove(array_map(
            static fn(string $plugin): string => PMF_CONTENT_DIR . '/plugins/' . $plugin,
            self::PLUGINS,
        ));

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pageProvider(): iterable
    {
        yield 'frontend start page' => ['public', '/'];
        yield 'frontend search, which dispatches search.performed' => ['public', '/search.html?search=phpmyfaq'];
        yield 'admin dashboard' => ['admin', '/'];
        yield 'admin plugin list' => ['admin', '/plugins'];
    }

    #[DataProvider('pageProvider')]
    public function testThePageStillRendersWithFourFaultyPluginsActive(string $context, string $uri): void
    {
        $configuration = $this->activateFaultyPlugins($context);

        $response = $context === 'admin' ? $this->requestAdmin('GET', $uri) : $this->requestPublic('GET', $uri);

        self::assertResponseStatusCodeSame(200, $response);
        self::assertSame(
            1,
            new PluginRepository($configuration)->find('ThrowsOnLoad')?->loadFailures,
            'The request did not load the plugins: the test proves nothing.',
        );
    }

    public function testTheStartPageRanTheFailingTemplateExtensionPoint(): void
    {
        $this->activateFaultyPlugins('public');
        ThrowingHookSubscriber::$calls = 0;

        $response = $this->requestPublic('GET', '/');

        self::assertResponseStatusCodeSame(200, $response);
        self::assertGreaterThan(0, ThrowingHookSubscriber::$calls, 'The listener was not called: the test proves nothing.');
    }

    public function testTheSearchPageRanTheFailingListener(): void
    {
        $this->activateFaultyPlugins('public');
        ThrowingSubscriber::$calls = 0;

        $response = $this->requestPublic('GET', '/search.html?search=phpmyfaq');

        self::assertResponseStatusCodeSame(200, $response);
        self::assertGreaterThan(0, ThrowingSubscriber::$calls, 'The listener was not called: the test proves nothing.');
    }

    public function testAFailingDomainEventListenerDoesNotReachTheDispatchingCode(): void
    {
        $configuration = $this->activateFaultyPlugins('public');
        ThrowingSubscriber::$calls = 0;

        $configuration->getDomainEventDispatcher()->dispatch(new SearchPerformed('phpmyfaq', 'en', 0, null));

        self::assertSame(1, ThrowingSubscriber::$calls);
    }

    public function testAFailingTemplateExtensionPointRendersNothing(): void
    {
        $configuration = $this->activateFaultyPlugins('public');
        ThrowingHookSubscriber::$calls = 0;

        $output = $configuration->getPluginManager()->triggerEvent(TemplateExtensionPoint::PageFooter->value);

        self::assertSame(1, ThrowingHookSubscriber::$calls);
        self::assertSame('', $output);
    }

    public function testNothingOfAPluginThatFailedInRegisterIsWired(): void
    {
        $configuration = $this->activateFaultyPlugins('public');

        $registrations = $configuration->getPluginManager()->registrations();

        self::assertArrayNotHasKey('ThrowsOnRegister', $registrations);
        self::assertArrayNotHasKey('ThrowsOnLoad', $registrations);
        self::assertArrayHasKey('ThrowsInListener', $registrations);
        self::assertArrayHasKey('ThrowsInTemplateHook', $registrations);
    }

    public function testEachFailedLoadIsCountedAndTheThirdDeactivatesThePlugin(): void
    {
        $configuration = $this->activateFaultyPlugins('public');
        $repository = new PluginRepository($configuration);

        // activateFaultyPlugins() left a manager that has not loaded yet; registrations() loads once.
        $configuration->getPluginManager()->registrations();
        self::assertSame(1, $repository->find('ThrowsOnLoad')?->loadFailures);
        self::assertSame(1, $repository->find('ThrowsOnRegister')?->loadFailures);

        // Asking the same manager again does not load again.
        $configuration->getPluginManager()->registrations();
        self::assertSame(1, $repository->find('ThrowsOnLoad')?->loadFailures);

        // The second request.
        $configuration->setPluginManager();
        $configuration->getPluginManager()->registrations();
        self::assertSame(2, $repository->find('ThrowsOnLoad')?->loadFailures);
        self::assertSame(PluginState::Active, $repository->find('ThrowsOnLoad')?->state);

        // The third request.
        $configuration->setPluginManager();
        $configuration->getPluginManager()->registrations();

        foreach (['ThrowsOnLoad', 'ThrowsOnRegister'] as $plugin) {
            $failed = $repository->find($plugin);
            self::assertSame(PluginState::Deactivated, $failed?->state, $plugin);
            self::assertNotSame('', $failed?->deactivationReason, $plugin);
        }

        // A plugin that loads keeps its counter at zero and stays active: a failing listener is
        // not a failed load.
        foreach (['ThrowsInListener', 'ThrowsInTemplateHook'] as $plugin) {
            self::assertSame(0, $repository->find($plugin)?->loadFailures, $plugin);
            self::assertSame(PluginState::Active, $repository->find($plugin)?->state, $plugin);
        }
    }

    /**
     * Copies the fixtures into the worker-private plugin root and registers them as active in
     * the private database of the client. Nothing is loaded here: the first request, or the first
     * call that needs the plugins, loads them.
     */
    private function activateFaultyPlugins(string $context): Configuration
    {
        $configuration = $this->getConfiguration($context);
        $repository = new PluginRepository($configuration);
        $filesystem = new Filesystem();

        foreach (self::PLUGINS as $plugin) {
            $target = PMF_CONTENT_DIR . '/plugins/' . $plugin;
            $filesystem->remove($target);
            $filesystem->mirror(PMF_TEST_DIR . '/fixtures/plugins/' . $plugin, $target);

            $manifest = PluginManifest::fromFile($target . '/' . PluginManifest::FILE_NAME);
            self::assertTrue($repository->add($manifest->name, $manifest->version, $manifest->hash()));
            self::assertTrue($repository->changeState($manifest->name, PluginState::Active));
        }

        // Booting the Kernel may have asked for the plugins before they existed. Both are built
        // lazily, so drop what was built: a manager that has not loaded, and no domain event
        // dispatcher, so that the next call wires the subscribers of these plugins.
        $configuration->setPluginManager();

        $config = new ReflectionProperty(Configuration::class, 'config');
        $values = $config->getValue($configuration);
        unset($values['core.domainEventDispatcher']);
        $config->setValue($configuration, $values);

        return $configuration;
    }
}
