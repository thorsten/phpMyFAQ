<?php

declare(strict_types=1);

namespace phpMyFAQ\Functional;

use phpMyFAQ\Configuration;
use phpMyFAQ\Event\Search\SearchPerformed;
use phpMyFAQ\Plugin\PluginFileHashes;
use phpMyFAQ\Plugin\PluginLoadFailures;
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
use Symfony\Component\HttpFoundation\Response;

/**
 * Acceptance criterion of issue #4915: a faulty plugin cannot take down frontend or admin.
 * Four active plugins fail in the four places plugin code runs: when its entry file is included,
 * in register(), in a domain event listener and in a template extension point.
 */
#[CoversClass(PluginManager::class)]
#[UsesNamespace('phpMyFAQ')]
final class FaultyPluginIsolationTest extends ControllerWebTestCase
{
    private const string LISTENER_MESSAGE = 'ThrowsInListener: the listener failed';
    private const string HOOK_MESSAGE = 'ThrowsInTemplateHook: the extension point failed';
    private const array MESSAGES = [
        'ThrowsOnLoad: the entry file cannot be included',
        'ThrowsOnRegister: register() failed',
        self::LISTENER_MESSAGE,
        self::HOOK_MESSAGE,
    ];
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
     * Marker: an id attribute only the real page renders. The admin plugin list shows why a plugin
     * was skipped to the super admin, so it may carry the messages of the plugins that fail to
     * load; no other page may carry any message of a fixture.
     *
     * @return iterable<string, array{string, string, string, list<string>}>
     */
    public static function pageProvider(): iterable
    {
        yield 'frontend start page' => ['public', '/', 'id="footer-links"', self::MESSAGES];
        yield 'frontend search, which dispatches search.performed' => [
            'public',
            '/search.html?search=phpmyfaq',
            'id="pmf-main-search"',
            self::MESSAGES,
        ];
        yield 'admin dashboard' => ['admin', '/', 'id="pmf-dashboard-metrics"', self::MESSAGES];
        yield 'admin plugin list' => [
            'admin',
            '/plugins',
            'id="pmf-plugin-list"',
            [self::LISTENER_MESSAGE, self::HOOK_MESSAGE],
        ];
    }

    /**
     * @param list<string> $forbidden
     */
    #[DataProvider('pageProvider')]
    public function testThePageStillRendersWithFourFaultyPluginsActive(
        string $context,
        string $uri,
        string $marker,
        array $forbidden,
    ): void {
        $configuration = $this->activateFaultyPlugins($context);

        $response = $context === 'admin' ? $this->requestAdmin('GET', $uri) : $this->requestPublic('GET', $uri);

        self::assertResponseStatusCodeSame(200, $response);
        self::assertSame(
            1,
            new PluginRepository($configuration)->find('ThrowsOnLoad')?->loadFailures,
            'The request did not load the plugins: the test proves nothing.',
        );
        $this->assertIsTheRealPage($response, $marker, $forbidden);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function healthyPageProvider(): iterable
    {
        yield 'frontend start page' => ['public', '/', 'id="footer-links"'];
        yield 'admin plugin list' => ['admin', '/plugins', 'id="pmf-plugin-list"'];
    }

    #[DataProvider('healthyPageProvider')]
    public function testThePageIsHealthyAfterThePluginsWereDeactivated(
        string $context,
        string $uri,
        string $marker,
    ): void {
        $configuration = $this->activateFaultyPlugins($context);
        $repository = new PluginRepository($configuration);

        foreach ([1, 2, 3] as $ignored) {
            $configuration->getPluginManager()->registrations();
            $configuration->setPluginManager();
        }

        $failed = ['ThrowsOnLoad', 'ThrowsOnRegister'];
        foreach ($failed as $plugin) {
            self::assertSame(PluginState::Deactivated, $repository->find($plugin)?->state, $plugin);
            self::assertSame(PluginLoadFailures::MAX_LOAD_FAILURES, $repository->find($plugin)?->loadFailures, $plugin);
        }

        $response = $context === 'admin' ? $this->requestAdmin('GET', $uri) : $this->requestPublic('GET', $uri);

        self::assertResponseStatusCodeSame(200, $response);
        $this->assertIsTheRealPage($response, $marker, [self::LISTENER_MESSAGE, self::HOOK_MESSAGE]);
        foreach ($failed as $plugin) {
            self::assertSame(
                PluginLoadFailures::MAX_LOAD_FAILURES,
                $repository->find($plugin)?->loadFailures,
                $plugin . ' was loaded again.',
            );
        }

        if ($context === 'admin') {
            $content = (string) $response->getContent();
            self::assertStringContainsString('The plugin &quot;ThrowsOnLoad&quot; is deactivated: ', $content);
            self::assertStringContainsString('The plugin &quot;ThrowsOnRegister&quot; is deactivated: ', $content);
            self::assertStringContainsString('badge text-bg-warning', $content);
            self::assertStringContainsString('Deactivated', $content);
        }
    }

    /**
     * @param list<string> $forbidden
     */
    private function assertIsTheRealPage(Response $response, string $marker, array $forbidden): void
    {
        $content = (string) $response->getContent();

        self::assertStringContainsString($marker, $content, 'The response is not the page that was asked for.');
        foreach ($forbidden as $message) {
            self::assertStringNotContainsString($message, $content);
        }
    }

    public function testTheStartPageRanTheFailingTemplateExtensionPoint(): void
    {
        $this->activateFaultyPlugins('public');
        ThrowingHookSubscriber::$calls = 0;

        $response = $this->requestPublic('GET', '/');

        self::assertResponseStatusCodeSame(200, $response);
        self::assertGreaterThan(
            0,
            ThrowingHookSubscriber::$calls,
            'The listener was not called: the test proves nothing.',
        );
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
        }

        // The reason PluginLoadFailures writes. A file that threw while it was included is recorded by
        // require_once, so a second load in the same PHP process reports a missing entry class
        // instead of the plugin's own message: ThrowsOnLoad is checked on the prefix only.
        $prefix = sprintf('Failed to load %d times in a row: ', PluginLoadFailures::MAX_LOAD_FAILURES);
        self::assertStringStartsWith($prefix, (string) $repository->find('ThrowsOnLoad')?->deactivationReason);
        self::assertSame(
            $prefix . 'ThrowsOnRegister: register() failed.',
            $repository->find('ThrowsOnRegister')?->deactivationReason,
        );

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
            $this->assertFixtureIsSealed($plugin);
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

    /**
     * An edit or a formatter run of a fixture file breaks its committed hash, and the integrity check
     * then refuses the plugin: the page tests would fail with a misleading message.
     */
    private function assertFixtureIsSealed(string $plugin): void
    {
        $directory = PMF_TEST_DIR . '/fixtures/plugins/' . $plugin;
        $committed = PluginManifest::fromFile($directory . '/' . PluginManifest::FILE_NAME)->files;
        $actual = PluginFileHashes::compute($directory);

        $stale = array_keys(array_diff_assoc($actual, $committed) + array_diff_assoc($committed, $actual));
        self::assertSame(
            [],
            $stale,
            sprintf(
                'Fixture plugin %s: the hash of %s in plugin.json is stale. Re-hash with: php bin/console phpmyfaq:plugin:hash %s',
                $plugin,
                implode(', ', $stale),
                'tests/fixtures/plugins/' . $plugin,
            ),
        );
    }
}
