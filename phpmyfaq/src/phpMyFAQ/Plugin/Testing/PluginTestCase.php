<?php

/**
 * Base class for the tests of a plugin: reads the manifest, runs register() and exposes the result.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin\Testing;

use Closure;
use phpMyFAQ\Event\DomainEvent;
use phpMyFAQ\Plugin\Plugin;
use phpMyFAQ\Plugin\PluginEvent;
use phpMyFAQ\Plugin\PluginManifest;
use phpMyFAQ\Plugin\PluginRegistrar;
use phpMyFAQ\Plugin\PluginRegistrations;
use phpMyFAQ\Plugin\PluginSubscriberWiring;
use phpMyFAQ\Plugin\TemplateExtensionSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use UnexpectedValueException;

/**
 * Plugin classes are loaded WITHOUT the integrity gate of PluginLoader: a plugin author does not
 * have to re-hash the "files" of plugin.json after every edit to run a test. This autoloader lives
 * only in this class, which production code never loads; installing and activating a plugin still
 * verifies every file. Run `phpmyfaq:plugin:hash` before you ship.
 *
 * Subscribers are validated by the rules of production (PluginSubscriberWiring::declaredListeners()):
 * a subscriber that production refuses, such as a template extension subscriber listening to an unknown
 * name that starts with "template.", fails the test with the refusal text of production.
 *
 * Remaining differences from production: an exception thrown by a listener is not caught and fails
 * the test (production logs it); listeners of an AsynchronousSubscriber run inline (production queues
 * them); the output of a listener is not discarded (production wraps listeners in PluginOutput::discard()).
 *
 * The class loader of the plugin is registered on the first call of registrations() and removed in
 * tearDown(): a test that overrides tearDown() has to call parent::tearDown().
 *
 * PHPUnit is a development dependency: nothing in the application references this class.
 */
abstract class PluginTestCase extends TestCase
{
    private ?PluginManifest $manifest = null;

    private ?InMemoryPluginContext $context = null;

    private ?PluginRegistrations $registrations = null;

    private ?Closure $autoloader = null;

    protected function tearDown(): void
    {
        if ($this->autoloader instanceof Closure) {
            spl_autoload_unregister($this->autoloader);
            $this->autoloader = null;
        }

        parent::tearDown();
    }

    /** Absolute path of the plugin.json under test. */
    abstract protected function manifestFile(): string;

    protected function manifest(): PluginManifest
    {
        return $this->manifest ??= PluginManifest::fromFile($this->manifestFile());
    }

    /** Save settings here before the first call of registrations(). */
    protected function context(): InMemoryPluginContext
    {
        return $this->context ??= new InMemoryPluginContext([], $this->manifest()->directory);
    }

    /** Runs register() once per test and returns what the plugin registered. */
    protected function registrations(): PluginRegistrations
    {
        if ($this->registrations instanceof PluginRegistrations) {
            return $this->registrations;
        }

        $manifest = $this->manifest();
        $this->autoload($manifest);

        $entry = $manifest->entry;
        self::assertTrue(
            is_subclass_of($entry, Plugin::class),
            sprintf('The entry class %s does not exist or does not implement %s.', $entry, Plugin::class),
        );

        $registrar = new PluginRegistrar($manifest, $this->context());
        /* @mago-expect analysis:unsafe-instantiation - the manifest guarantees a class-string<Plugin> */
        new $entry()->register($registrar);

        $registrations = $registrar->registrations();
        $this->refuseWhatProductionRefuses($registrations);

        return $this->registrations = $registrations;
    }

    /** What `{{ phpMyFAQPlugin($name, $data) }}` renders with only this plugin loaded. */
    protected function triggerTemplatePoint(string $name, mixed $data = null): string
    {
        $pluginEvent = new PluginEvent($data);
        $this->dispatcher(template: true)->dispatch($pluginEvent, $name);

        return $pluginEvent->getOutput();
    }

    /** Delivers a domain event to the subscribers of this plugin, in-process and without isolation. */
    protected function deliver(DomainEvent $event): void
    {
        $this->dispatcher(template: false)->dispatch($event, $event->name());
    }

    /** @throws \PHPUnit\Framework\AssertionFailedError when production would not add a subscriber */
    private function refuseWhatProductionRefuses(PluginRegistrations $registrations): void
    {
        foreach ($registrations->subscribers as $subscriber) {
            try {
                PluginSubscriberWiring::declaredListeners(
                    $subscriber,
                    $subscriber instanceof TemplateExtensionSubscriber,
                );
            } catch (UnexpectedValueException $unexpectedValueException) {
                self::fail(sprintf(
                    'The subscriber %s of plugin "%s" would not be added: %s',
                    $subscriber::class,
                    $registrations->manifest->slug(),
                    $unexpectedValueException->getMessage(),
                ));
            }
        }
    }

    /** As phpMyFAQ does: template extension subscribers and domain subscribers are wired apart. */
    private function dispatcher(bool $template): EventDispatcher
    {
        $eventDispatcher = new EventDispatcher();
        foreach ($this->registrations()->subscribers as $subscriber) {
            if ($subscriber instanceof TemplateExtensionSubscriber !== $template) {
                continue;
            }

            foreach (PluginSubscriberWiring::declaredListeners($subscriber, $template) as [$name, $method, $priority]) {
                $eventDispatcher->addListener($name, [$subscriber, $method], $priority);
            }
        }

        return $eventDispatcher;
    }

    /** Maps the namespace of the entry class to the plugin directory, as the plugin loader does. */
    private function autoload(PluginManifest $manifest): void
    {
        if ($this->autoloader instanceof Closure) {
            return;
        }

        $prefix = $manifest->namespacePrefix();
        $directory = $manifest->directory;

        $this->autoloader = static function (string $class) use ($prefix, $directory): void {
            if (!str_starts_with($class, $prefix)) {
                return;
            }

            // Only plain class names: no empty, "." or ".." segment, no "/", so no path leaves the directory
            $relative = substr($class, strlen($prefix));
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $relative) !== 1) {
                return;
            }

            $file = $directory . '/' . str_replace('\\', replace: '/', subject: $relative) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        };
        spl_autoload_register($this->autoloader);
    }
}
