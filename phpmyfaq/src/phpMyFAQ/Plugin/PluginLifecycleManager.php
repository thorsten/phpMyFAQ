<?php

/**
 * Moves a plugin through its lifecycle: install, activate, deactivate, update, uninstall.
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

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Configuration;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

/**
 * phpMyFAQ has no database transactions before 5.0. The steps of every transition are ordered so
 * that a failure in between leaves the safer state: on the way up a plugin becomes installed or
 * active only after every step succeeded; on the way down it is switched off before its code runs.
 * A refused transition names the failed step and can be repeated.
 *
 * No code of a plugin is included before its plugin.json is valid and the integrity check passed.
 * Whatever the plugin's code throws is logged and returned as a refusal.
 */
final readonly class PluginLifecycleManager implements PluginLifecycleActions
{
    private PluginDirectory $directory;

    private PluginRequirements $requirements;

    private PluginRemoval $removal;

    /* @mago-expect lint:excessive-parameter-list - the constructor shared with services.php and later tasks; each collaborator is one lifecycle concern */
    public function __construct(
        private Configuration $configuration,
        private PluginRepository $repository,
        private PluginIntegrityCheck $integrity,
        private PluginLoader $loader,
        private PluginMigrations $migrations,
        private PluginRightsStore $rights,
        Filesystem $filesystem,
        private LoggerInterface $logger,
        string $pluginDirectory,
        string $phpMyFaqVersion,
    ) {
        $this->directory = new PluginDirectory($pluginDirectory, $filesystem);
        $this->requirements = new PluginRequirements($repository, $integrity, $this->directory, $phpMyFaqVersion);
        $this->removal = new PluginRemoval(
            $configuration,
            $repository,
            $migrations,
            $rights,
            $this->directory,
            $logger,
        );
    }

    public function install(string $name): LifecycleOutcome
    {
        $manifest = $this->directory->manifest($name);
        if (!$manifest instanceof PluginManifest) {
            return LifecycleOutcome::refused(LifecycleStep::Unknown, $manifest);
        }

        $refusal = $this->requirements->refuseIfInstalled($manifest) ?? $this->requirements->refuseBeforeLoading(
            $manifest,
            requireActive: false,
        );
        if ($refusal instanceof LifecycleOutcome) {
            return $refusal;
        }

        $loaded = $this->load($manifest);
        if ($loaded instanceof LifecycleOutcome) {
            return $loaded;
        }

        $refusal = $this->prepareDatabase($loaded) ?? $this->callHook($loaded, 'install', static fn(
            PluginLifecycle $plugin,
            PluginContext $context,
        ) => $plugin->install($context));
        if ($refusal instanceof LifecycleOutcome) {
            return $refusal;
        }

        if (!$this->repository->add($name, $manifest->version, $manifest->hash())) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf(
                'Plugin "%s" was set up, but could not be recorded in faqplugins. Install it again.',
                $name,
            ));
        }

        $this->logger->info('Plugin installed.', ['plugin' => $name, 'version' => $manifest->version]);

        return LifecycleOutcome::done();
    }

    public function activate(string $name): LifecycleOutcome
    {
        $installed = $this->repository->find($name);
        if (!$installed instanceof InstalledPlugin) {
            return $this->notInstalled($name);
        }

        if ($installed->state === PluginState::Active) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf('Plugin "%s" is already active.', $name));
        }

        $manifest = $this->directory->manifest($name);
        if (!$manifest instanceof PluginManifest) {
            return LifecycleOutcome::refused(LifecycleStep::Unknown, $manifest);
        }

        if ($manifest->version !== $installed->version) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf(
                'The files of plugin "%s" are version %s, but version %s is installed. Run the plugin update first.',
                $name,
                $manifest->version,
                $installed->version,
            ));
        }

        $refusal = $this->requirements->refuseBeforeLoading($manifest, requireActive: true);
        if ($refusal instanceof LifecycleOutcome) {
            return $refusal;
        }

        $loaded = $this->load($manifest);
        if ($loaded instanceof LifecycleOutcome) {
            return $loaded;
        }

        $refusal = $this->callHook($loaded, 'activate', static fn(
            PluginLifecycle $plugin,
            PluginContext $context,
        ) => $plugin->activate($context));
        if ($refusal instanceof LifecycleOutcome) {
            return $refusal;
        }

        // The state is written last: if a write fails, the plugin stays switched off
        $stored =
            $this->repository->changeVersion($name, $manifest->version, $manifest->hash())
            && $this->repository->resetLoadFailures($name)
            && $this->repository->changeState($name, PluginState::Active);
        if (!$stored) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf(
                'The state of plugin "%s" could not be stored; it is not active. Activate it again.',
                $name,
            ));
        }

        $this->logger->info('Plugin activated.', ['plugin' => $name, 'version' => $manifest->version]);

        return LifecycleOutcome::done();
    }

    public function deactivate(string $name, string $reason = ''): LifecycleOutcome
    {
        $installed = $this->repository->find($name);
        if (!$installed instanceof InstalledPlugin) {
            return $this->notInstalled($name);
        }

        if ($installed->state !== PluginState::Active) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf('Plugin "%s" is not active.', $name));
        }

        $refusal = $this->requirements->refuseIfRequired($name, 'deactivated');
        if ($refusal instanceof LifecycleOutcome) {
            return $refusal;
        }

        if (!$this->repository->changeState($name, PluginState::Deactivated, $reason)) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf(
                'The state of plugin "%s" could not be stored. It is still active.',
                $name,
            ));
        }

        $this->logger->info('Plugin deactivated.', ['plugin' => $name, 'reason' => $reason]);

        $manifest = $this->directory->manifest($name);
        if (!$manifest instanceof PluginManifest) {
            // The files are gone or unreadable: there is no hook to call
            return LifecycleOutcome::done();
        }

        // The deactivate() hook is plugin code: it runs only for files that pass the integrity check
        $integrity = $this->integrity->verify($manifest);
        if (!$integrity->passed()) {
            return LifecycleOutcome::refused(LifecycleStep::Integrity, sprintf(
                'Plugin "%s" is deactivated, but its deactivate() hook was not called: %s',
                $name,
                $this->requirements->describeViolations($manifest, $integrity),
            ));
        }

        $loaded = $this->load($manifest);
        if ($loaded instanceof LifecycleOutcome) {
            return $loaded;
        }

        return $this->callHook($loaded, 'deactivate', static fn(
            PluginLifecycle $plugin,
            PluginContext $context,
        ) => $plugin->deactivate($context)) ?? LifecycleOutcome::done();
    }

    public function update(string $name): LifecycleOutcome
    {
        $installed = $this->repository->find($name);
        if (!$installed instanceof InstalledPlugin) {
            return $this->notInstalled($name);
        }

        $manifest = $this->directory->manifest($name);
        if (!$manifest instanceof PluginManifest) {
            return LifecycleOutcome::refused(LifecycleStep::Unknown, $manifest);
        }

        $refusal = $this->requirements->refuseIfNotNewer(
            $manifest,
            $installed,
        ) ?? $this->requirements->refuseBeforeLoading(
            $manifest,
            requireActive: $installed->state === PluginState::Active,
        );
        if ($refusal instanceof LifecycleOutcome) {
            return $refusal;
        }

        $loaded = $this->load($manifest);
        if ($loaded instanceof LifecycleOutcome) {
            return $loaded;
        }

        $fromVersion = $installed->version;
        $refusal = $this->prepareDatabase($loaded) ?? $this->callHook($loaded, 'update', static fn(
            PluginLifecycle $plugin,
            PluginContext $context,
        ) => $plugin->update($context, $fromVersion));
        if ($refusal instanceof LifecycleOutcome) {
            return $refusal;
        }

        if (!$this->repository->changeVersion($name, $manifest->version, $manifest->hash())) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf(
                'Plugin "%s" was updated, but the new version could not be stored. Run the update again.',
                $name,
            ));
        }

        $this->logger->info('Plugin updated.', ['plugin' => $name, 'from' => $fromVersion, 'to' => $manifest->version]);

        return LifecycleOutcome::done();
    }

    public function uninstall(string $name): LifecycleOutcome
    {
        $installed = $this->repository->find($name);
        if (!$installed instanceof InstalledPlugin) {
            return $this->notInstalled($name);
        }

        $refusal = $this->requirements->refuseIfRequired($name, 'uninstalled');
        if ($refusal instanceof LifecycleOutcome) {
            return $refusal;
        }

        $wasActive = $installed->state === PluginState::Active;
        if ($wasActive && !$this->repository->changeState($name, PluginState::Deactivated, 'Uninstalling.')) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf(
                'The state of plugin "%s" could not be stored. It is still active.',
                $name,
            ));
        }

        $manifest = $this->directory->manifest($name);
        if ($manifest instanceof PluginManifest) {
            $refusal = $this->runUninstallCode($manifest, $wasActive);
            if ($refusal instanceof LifecycleOutcome) {
                return $refusal;
            }
        }

        return $this->removal->removeEverythingStoredFor($name);
    }

    /**
     * The plugin's own part of an uninstallation: its hooks and the down() of its migrations.
     */
    private function runUninstallCode(PluginManifest $manifest, bool $wasActive): ?LifecycleOutcome
    {
        $byHand = sprintf(
            ' To drop the plugin without running its code, remove the directory "%s" by hand and uninstall again; its tables then stay in the database.',
            $manifest->directory,
        );

        $integrity = $this->integrity->verify($manifest);
        if (!$integrity->passed()) {
            return LifecycleOutcome::refused(
                LifecycleStep::Integrity,
                $this->requirements->describeViolations($manifest, $integrity) . $byHand,
            );
        }

        $loaded = $this->load($manifest);
        if ($loaded instanceof LifecycleOutcome) {
            return LifecycleOutcome::refused(LifecycleStep::Hook, (string) $loaded->refusal()?->detail . $byHand);
        }

        $refusal = $wasActive ? $this->callHook($loaded, 'deactivate', static fn(
                PluginLifecycle $plugin,
                PluginContext $context,
            ) => $plugin->deactivate($context)) : null;
        $refusal ??= $this->callHook($loaded, 'uninstall', static fn(
            PluginLifecycle $plugin,
            PluginContext $context,
        ) => $plugin->uninstall($context));
        if ($refusal instanceof LifecycleOutcome) {
            return $refusal;
        }

        $error = $this->migrations->down($manifest, $loaded->registrations->migrations);

        return $error === null ? null : LifecycleOutcome::refused(LifecycleStep::Migrations, $error);
    }

    private function notInstalled(string $name): LifecycleOutcome
    {
        return LifecycleOutcome::refused(LifecycleStep::Unknown, sprintf('Plugin "%s" is not installed.', $name));
    }

    private function load(PluginManifest $manifest): LoadedPlugin|LifecycleOutcome
    {
        try {
            return $this->loader->load($manifest);
        } catch (Throwable $throwable) {
            $this->logger->error('A plugin failed while it was loaded.', [
                'plugin' => $manifest->name,
                'exception' => $throwable,
            ]);

            return LifecycleOutcome::refused(LifecycleStep::Hook, sprintf(
                'Plugin "%s" failed while it was loaded or in register(): %s',
                $manifest->name,
                $throwable->getMessage(),
            ));
        }
    }

    /**
     * Runs the migrations that are not applied yet and makes sure the plugin's rights exist.
     */
    private function prepareDatabase(LoadedPlugin $loaded): ?LifecycleOutcome
    {
        $error = $this->migrations->up($loaded->manifest, $loaded->registrations->migrations);
        if ($error !== null) {
            return LifecycleOutcome::refused(LifecycleStep::Migrations, $error);
        }

        foreach ($loaded->registrations->permissions as $permission) {
            if (!$this->rights->add($permission)) {
                return LifecycleOutcome::refused(LifecycleStep::Permissions, sprintf(
                    'The right "%s" of plugin "%s" could not be added.',
                    $permission->rightName(),
                    $loaded->manifest->name,
                ));
            }
        }

        return null;
    }

    /**
     * @param callable(PluginLifecycle, PluginContext): void $call
     */
    private function callHook(LoadedPlugin $loaded, string $hook, callable $call): ?LifecycleOutcome
    {
        if (!$loaded->plugin instanceof PluginLifecycle) {
            return null;
        }

        try {
            $call($loaded->plugin, new DatabasePluginContext($this->configuration, $loaded->manifest, $this->logger));
        } catch (Throwable $throwable) {
            $this->logger->error('A plugin lifecycle hook failed.', [
                'plugin' => $loaded->manifest->name,
                'hook' => $hook,
                'exception' => $throwable,
            ]);

            return LifecycleOutcome::refused(LifecycleStep::Hook, sprintf(
                'The %s() hook of plugin "%s" failed: %s',
                $hook,
                $loaded->manifest->name,
                $throwable->getMessage(),
            ));
        }

        return null;
    }
}
