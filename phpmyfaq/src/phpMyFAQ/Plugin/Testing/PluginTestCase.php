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
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin\Testing;

use phpMyFAQ\Event\DomainEvent;
use phpMyFAQ\Plugin\Plugin;
use phpMyFAQ\Plugin\PluginEvent;
use phpMyFAQ\Plugin\PluginManifest;
use phpMyFAQ\Plugin\PluginRegistrar;
use phpMyFAQ\Plugin\PluginRegistrations;
use phpMyFAQ\Plugin\TemplateExtensionSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Plugin classes are loaded WITHOUT the integrity gate of PluginLoader: a plugin author does not
 * have to re-hash the "files" of plugin.json after every edit to run a test. This autoloader lives
 * only in this class, which production code never loads; installing and activating a plugin still
 * verifies every file. Run `phpmyfaq:plugin:hash` before you ship.
 *
 * An exception thrown by a listener is not caught and fails the test; in production it is logged.
 * PHPUnit is a development dependency: nothing in the application references this class.
 */
abstract class PluginTestCase extends TestCase
{
    private ?PluginManifest $manifest = null;

    private ?InMemoryPluginContext $context = null;

    private ?PluginRegistrations $registrations = null;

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
        self::autoload($manifest);

        $entry = $manifest->entry;
        self::assertTrue(
            is_subclass_of($entry, Plugin::class),
            sprintf('The entry class %s does not exist or does not implement %s.', $entry, Plugin::class),
        );

        $registrar = new PluginRegistrar($manifest, $this->context());
        /* @mago-expect analysis:unsafe-instantiation - the manifest guarantees a class-string<Plugin> */
        new $entry()->register($registrar);

        return $this->registrations = $registrar->registrations();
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

    /** As phpMyFAQ does: template extension subscribers and domain subscribers are wired apart. */
    private function dispatcher(bool $template): EventDispatcher
    {
        $eventDispatcher = new EventDispatcher();
        foreach ($this->registrations()->subscribers as $subscriber) {
            if ($subscriber instanceof TemplateExtensionSubscriber !== $template) {
                continue;
            }

            $eventDispatcher->addSubscriber($subscriber);
        }

        return $eventDispatcher;
    }

    /** Maps the namespace of the entry class to the plugin directory, as the plugin loader does. */
    private static function autoload(PluginManifest $manifest): void
    {
        $prefix = $manifest->namespacePrefix();
        $directory = $manifest->directory;

        spl_autoload_register(static function (string $class) use ($prefix, $directory): void {
            if (!str_starts_with($class, $prefix)) {
                return;
            }

            $file =
                $directory . '/' . str_replace('\\', replace: '/', subject: substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });
    }
}
