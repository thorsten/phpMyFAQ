<?php

/**
 * Loads the active plugins and answers what they registered.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-07-10
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Configuration;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * Loads the active plugins and answers what they registered.
 *
 * A plugin is included only when faqplugins lists it as active and ActivePluginCheck passed: a
 * valid plugin.json, unchanged since the activation, its files present, a supported phpMyFAQ
 * version. An entry file that does not match plugin.json, or a file the autoloader declined while
 * the plugin was loaded, deactivates it when it was tampered with and counts as a load failure
 * when it is only unavailable. A plugin that requires other plugins is loaded after them, and only when they were loaded.
 * Nothing a plugin does while it is loaded can break the request: it is logged and the plugin is
 * skipped. Directories without plugin.json (plugin API v1) are never included.
 *
 * Cost per request: one query when no plugin is active; per active plugin plugin.json and the
 * entry file are read and hashed, the presence check runs (PluginPresenceCheck: no walk, no other
 * hash), and its code is included, each file hashed against plugin.json right before. The full
 * walk of the plugin directory (PluginIntegrity) runs only in lifecycle operations.
 */
class PluginManager
{
    private bool $loaded = false;

    private bool $loading = false;

    /** @var array<string, PluginRegistrations> plugin name => what it registered */
    private array $registrations = [];

    /** @var array<string, true> the points active plugins listen to, by name */
    private array $templatePoints = [];

    /** @var array<string, string> plugin name => why it is active but was not loaded */
    private array $skipped = [];

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly Configuration $configuration,
        private readonly string $pluginDirectory,
        private readonly string $phpMyFaqVersion,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly PluginIntegrityCheck $integrityCheck = new PluginPresenceCheck(),
    ) {
        $this->logger = new NonThrowingLogger($configuration->getLogger());
    }

    /**
     * The dispatcher plugin subscribers are added to: the one of Configuration::getEventDispatcher().
     */
    public function eventDispatcher(): EventDispatcherInterface
    {
        return $this->eventDispatcher;
    }

    /**
     * Loads every active plugin once. Safe to call any number of times; never throws.
     */
    public function loadPlugins(): void
    {
        if ($this->loaded) {
            return;
        }

        $this->loaded = true;
        $this->loading = true;

        try {
            $this->loadActivePlugins();
            $this->wireLoadedPlugins();
        } catch (Throwable $throwable) {
            $this->logger->error('The active plugins could not be loaded.', ['exception' => $throwable]);
        } finally {
            $this->loading = false;
        }
    }

    /**
     * True while plugin code runs in loadPlugins(): what registrations() returns is not complete yet.
     */
    public function isLoading(): bool
    {
        return $this->loading;
    }

    /**
     * @return array<string, PluginRegistrations> plugin name => what it registered
     */
    public function registrations(): array
    {
        $this->loadPlugins();

        return $this->registrations;
    }

    /**
     * The active plugins that were not loaded in this request, with the reason. A plugin that was
     * deactivated while loading is listed too; faqplugins has its stored reason.
     *
     * @return array<string, string> plugin name => why it was not loaded, sorted by name
     */
    public function skipped(): array
    {
        $this->loadPlugins();

        $skipped = $this->skipped;
        ksort($skipped, SORT_STRING);

        return $skipped;
    }

    /**
     * Whether a template may ask for this point: a core point, or a point an active plugin listens to.
     * Any other name could be a domain event, whose listeners do not expect a PluginEvent.
     */
    public function definesTemplatePoint(string $eventName): bool
    {
        if (TemplateExtensionPoint::tryFrom($eventName) instanceof TemplateExtensionPoint) {
            return true;
        }

        $this->loadPlugins();

        return array_key_exists($eventName, $this->templatePoints);
    }

    /**
     * Renders a template extension point: every template extension subscriber of an active plugin
     * can add output. A failing listener renders nothing and never breaks the page.
     *
     * @param mixed|null $data
     */
    public function triggerEvent(string $eventName, mixed $data = null): string
    {
        $this->loadPlugins();

        $pluginEvent = new PluginEvent($data);

        try {
            PluginOutput::discard('template', $this->logger, fn() => $this->eventDispatcher->dispatch(
                $pluginEvent,
                $eventName,
            ));
        } catch (Throwable $throwable) {
            $this->logger->error(
                sprintf('The template extension point "%s" failed: %s', $eventName, $throwable->getMessage()),
                ['event' => $eventName, 'exception' => $throwable],
            );

            return '';
        }

        return $pluginEvent->getOutput();
    }

    /**
     * @return string[] CSS paths ready for <link> tags
     */
    public function getAllPluginStylesheets(): array
    {
        $this->loadPlugins();

        return PluginAssets::stylesheets($this->registrations(), $this->logger);
    }

    /**
     * @return string[]
     */
    public function getPluginStylesheets(string $pluginName): array
    {
        $this->loadPlugins();

        return PluginAssets::stylesheets(array_intersect_key($this->registrations(), [
            $pluginName => true,
        ]), $this->logger);
    }

    /**
     * @return string[] JavaScript paths ready for <script> tags
     */
    public function getAllPluginScripts(): array
    {
        $this->loadPlugins();

        return PluginAssets::scripts($this->registrations(), $this->logger);
    }

    /**
     * @return string[]
     */
    public function getPluginScripts(string $pluginName): array
    {
        $this->loadPlugins();

        return PluginAssets::scripts(array_intersect_key($this->registrations(), [$pluginName => true]), $this->logger);
    }

    /**
     * @deprecated since 4.3: plugins of API v2 declare settings with PluginRegistrar::addSetting()
     */
    public function getPluginConfig(string $pluginName): ?PluginConfigurationInterface
    {
        return null;
    }

    private function loadActivePlugins(): void
    {
        // Lenient: no faqplugins table yet (before the update to 4.3) reads as no active plugin
        $repository = new PluginRepository($this->configuration, $this->logger);
        $activePlugins = $repository->active();
        if ($activePlugins === [] || !$this->pluginDirectoryIsReadable()) {
            return;
        }

        $failures = new PluginLoadFailures($repository, $this->logger);
        $check = new ActivePluginCheck($this->pluginDirectory, $this->phpMyFaqVersion, $this->integrityCheck);
        $candidates = [];
        foreach ($activePlugins as $installed) {
            $result = $check->check($installed);
            if ($result instanceof PluginManifest) {
                $candidates[$installed->name] = [$installed, $result];
                continue;
            }

            PluginLoader::forget($installed->name);
            $this->skipped[$installed->name] = $result->reason;
            $this->isolate($installed->name, static fn() => $failures->refused($installed, $result));
        }

        $this->loadInOrder($candidates, new PluginLoader($this->configuration, $this->logger), $failures);
    }

    /**
     * A missing or unreadable plugin directory (a volume that is not mounted) is no failure of
     * the plugins: nothing is loaded or counted.
     */
    private function pluginDirectoryIsReadable(): bool
    {
        if (is_dir($this->pluginDirectory) && is_readable($this->pluginDirectory)) {
            return true;
        }

        $this->logger->warning('The plugin directory cannot be read; no plugin is loaded.', [
            'directory' => $this->pluginDirectory,
        ]);

        return false;
    }

    /**
     * Loads each plugin after the plugins it requires. One whose requirement is not loaded is
     * skipped without a state change: the cause lies in the other plugin.
     *
     * @param array<string, array{InstalledPlugin, PluginManifest}> $candidates
     */
    private function loadInOrder(array $candidates, PluginLoader $loader, PluginLoadFailures $failures): void
    {
        do {
            $progress = false;
            foreach ($candidates as $name => [$installed, $manifest]) {
                if (array_intersect_key($manifest->requires, $candidates) !== []) {
                    continue;
                }

                unset($candidates[$name]);
                $progress = true;
                $unmet = $this->unmetRequirement($manifest);
                if ($unmet === null) {
                    $this->isolate($name, fn() => $this->load($installed, $manifest, $loader, $failures));
                    continue;
                }

                $this->skip($manifest->name, $unmet);
            }
        } while ($progress);

        foreach ($candidates as $name => $candidate) {
            $this->skip($name, 'its required plugins require it in turn');
        }
    }

    /**
     * Runs one step for one plugin; whatever it throws stops neither the other plugins nor the request.
     *
     * @param callable(): void $step
     */
    private function isolate(string $name, callable $step): void
    {
        try {
            $step();
        } catch (Throwable $throwable) {
            PluginLoader::forget($name);
            $this->skipped[$name] ??= $throwable->getMessage();
            $this->logger->error('An active plugin was skipped.', ['plugin' => $name, 'exception' => $throwable]);
        }
    }

    /**
     * Connects what the loaded plugins registered to the parts of the core that cannot ask for it:
     * the template extension subscribers go on the shared dispatcher, the translations go to the
     * translation store. The domain subscribers are added where the domain event dispatcher is built.
     */
    private function wireLoadedPlugins(): void
    {
        $points = new PluginSubscriberWiring($this->logger)->wireTemplateSubscribers(
            $this->registrations,
            $this->eventDispatcher,
        );
        $this->templatePoints = array_fill_keys($points, value: true);
        new PluginTranslations($this->logger)->register($this->registrations);
    }

    private function unmetRequirement(PluginManifest $manifest): ?string
    {
        foreach ($manifest->requires as $requiredName => $constraint) {
            $required = $this->registrations[$requiredName] ?? null;
            if (
                !$required instanceof PluginRegistrations
                || !VersionConstraint::fromString($constraint)->isSatisfiedBy($required->manifest->version)
            ) {
                return sprintf('it requires plugin "%s" %s', $requiredName, $constraint);
            }
        }

        return null;
    }

    private function skip(string $name, string $reason): void
    {
        PluginLoader::forget($name);
        $this->skipped[$name] = $reason;
        $this->logger->warning('An active plugin requires a plugin that is not loaded and was skipped.', [
            'plugin' => $name,
            'reason' => $reason,
        ]);
    }

    private function load(
        InstalledPlugin $installed,
        PluginManifest $manifest,
        PluginLoader $loader,
        PluginLoadFailures $failures,
    ): void {
        try {
            $this->registrations[$installed->name] = PluginOutput::discard(
                $installed->name,
                $this->logger,
                static function () use ($loader, $manifest): PluginRegistrations {
                    $loaded = $loader->load($manifest);
                    $registrations = $loaded->registrations;
                    // The destructor of the plugin runs here, inside the guard
                    unset($loaded);

                    return $registrations;
                },
            );
        } catch (StalePluginCode $stalePluginCode) {
            // Not the plugin's fault and repeated until the process restarts: neither counted nor deactivated
            PluginLoader::forget($installed->name);
            $this->skipped[$installed->name] = $stalePluginCode->getMessage();
            $this->logger->error('An active plugin was skipped: the PHP process has to be restarted.', [
                'plugin' => $installed->name,
                'reason' => $stalePluginCode->getMessage(),
            ]);

            return;
        } catch (PluginFileRefused $pluginFileRefused) {
            // The entry file does not match plugin.json: as if the stored hash had not matched
            PluginLoader::forget($installed->name);
            $this->skipped[$installed->name] = $pluginFileRefused->getMessage();
            $failures->refused(
                $installed,
                $pluginFileRefused->kind === IntegrityViolationKind::Tampered
                    ? LoadRefusal::deactivation($pluginFileRefused->getMessage())
                    : LoadRefusal::failure($pluginFileRefused->getMessage()),
            );

            return;
        } catch (Throwable $throwable) {
            PluginLoader::forget($installed->name);
            $this->skipped[$installed->name] = $throwable->getMessage();
            $failures->failed($installed->name, $throwable->getMessage());

            return;
        }

        $failures->succeeded($installed);
    }
}
