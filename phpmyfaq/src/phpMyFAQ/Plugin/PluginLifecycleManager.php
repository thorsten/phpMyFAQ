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
 * No code of a plugin is included before its plugin.json is valid and the integrity check passed;
 * deactivate and uninstall also require the files to be the ones whose hash was stored. Whatever
 * the plugin's code throws, also from a destructor, is logged and returned as a refusal; its output
 * is discarded. After every transition only a plugin that is active stays autoloadable.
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
        return $this->guarded('installation', $name, fn(TransitionProgress $progress) => $this->installPlugin(
            $name,
            $progress,
        ));
    }

    public function activate(string $name): LifecycleOutcome
    {
        return $this->guarded('activation', $name, fn(TransitionProgress $progress) => $this->activatePlugin(
            $name,
            $progress,
        ));
    }

    public function deactivate(string $name, string $reason = ''): LifecycleOutcome
    {
        return $this->guarded('deactivation', $name, fn(TransitionProgress $progress) => $this->deactivatePlugin(
            $name,
            $reason,
            $progress,
        ));
    }

    public function update(string $name): LifecycleOutcome
    {
        return $this->guarded('update', $name, fn(TransitionProgress $progress) => $this->updatePlugin(
            $name,
            $progress,
        ));
    }

    public function uninstall(string $name): LifecycleOutcome
    {
        return $this->guarded('uninstallation', $name, fn(TransitionProgress $progress) => $this->uninstallPlugin(
            $name,
            $progress,
        ));
    }

    /**
     * Runs a transition so that nothing thrown by plugin code leaves the manager. The plugin
     * objects of the transition are destroyed inside the try, so an exception from a destructor is
     * caught as well; cycles are collected here for the same reason.
     *
     * @param callable(TransitionProgress): LifecycleOutcome $body
     */
    private function guarded(string $transition, string $name, callable $body): LifecycleOutcome
    {
        $progress = new TransitionProgress();

        try {
            $outcome = $body($progress);
        } catch (Throwable $throwable) {
            $outcome = $this->failedLate(LifecycleOutcome::done(), $transition, $name, $progress, $throwable);
        }

        try {
            $progress->release();
            gc_collect_cycles();
        } catch (Throwable $throwable) {
            $outcome = $this->failedLate($outcome, $transition, $name, $progress, $throwable);
        }

        $this->forgetUnlessActive($name);

        return $outcome;
    }

    /**
     * Plugin code threw outside the steps that turn its failures into refusals, for example from a
     * destructor. An earlier refusal keeps its step and message; otherwise the message says what
     * had already been stored.
     */
    private function failedLate(
        LifecycleOutcome $outcome,
        string $transition,
        string $name,
        TransitionProgress $progress,
        Throwable $throwable,
    ): LifecycleOutcome {
        $this->logger->error('A plugin failed during a lifecycle transition.', [
            'plugin' => $name,
            'transition' => $transition,
            'exception' => $throwable,
        ]);

        $refusal = $outcome->refusal();
        if ($refusal instanceof Refusal) {
            return LifecycleOutcome::refused(
                $refusal->step,
                sprintf('%s The plugin\'s code also failed afterwards: %s', $refusal->detail, $throwable->getMessage()),
            );
        }

        $stored = $progress->whatWasStored();

        return LifecycleOutcome::refused(
            LifecycleStep::Hook,
            $stored === null
                ? sprintf('The %s of plugin "%s" failed: %s', $transition, $name, $throwable->getMessage())
                : sprintf(
                    'The %s of plugin "%s" was stored (%s), but the plugin\'s code failed afterwards: %s',
                    $transition,
                    $name,
                    $stored,
                    $throwable->getMessage(),
                ),
        );
    }

    private function forgetUnlessActive(string $name): void
    {
        try {
            $active = $this->repository->find($name)?->state === PluginState::Active;
        } catch (Throwable) {
            $active = false;
        }

        if (!$active) {
            PluginLoader::forget($name);
        }
    }

    private function installPlugin(string $name, TransitionProgress $progress): LifecycleOutcome
    {
        $manifest = $this->directory->manifest($name);
        if (!$manifest instanceof PluginManifest) {
            return LifecycleOutcome::refused(LifecycleStep::Unknown, $manifest);
        }

        $hash = $manifest->hash();
        $refusal = $this->requirements->refuseIfInstalled($manifest) ?? $this->requirements->refuseBeforeLoading(
            $manifest,
            requireActive: false,
        );
        if ($refusal instanceof LifecycleOutcome) {
            return $refusal;
        }

        $loaded = $this->load($manifest, $progress);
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

        if (!self::written(fn(): bool => $this->repository->add($name, $manifest->version, $hash))) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf(
                'Plugin "%s" was set up, but could not be recorded in faqplugins. Install it again.',
                $name,
            ));
        }

        $progress->stored('the plugin is recorded as installed');
        $this->logger->info('Plugin installed.', ['plugin' => $name, 'version' => $manifest->version]);

        return LifecycleOutcome::done();
    }

    private function activatePlugin(string $name, TransitionProgress $progress): LifecycleOutcome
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

        $hash = $manifest->hash();
        $refusal = $this->requirements->refuseBeforeLoading($manifest, requireActive: true);
        if ($refusal instanceof LifecycleOutcome) {
            return $refusal;
        }

        $loaded = $this->load($manifest, $progress);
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
            self::written(fn(): bool => $this->repository->changeVersion($name, $manifest->version, $hash))
            && self::written(fn(): bool => $this->repository->resetLoadFailures($name))
            && self::written(fn(): bool => $this->repository->changeState($name, PluginState::Active));
        if (!$stored) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf(
                'The state of plugin "%s" could not be stored; it is not active. Activate it again.',
                $name,
            ));
        }

        $progress->stored('the plugin is recorded as active');
        $this->logger->info('Plugin activated.', ['plugin' => $name, 'version' => $manifest->version]);

        return LifecycleOutcome::done();
    }

    private function deactivatePlugin(string $name, string $reason, TransitionProgress $progress): LifecycleOutcome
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

        if (!self::written(fn(): bool => $this->repository->changeState($name, PluginState::Deactivated, $reason))) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf(
                'The state of plugin "%s" could not be stored. It is still active.',
                $name,
            ));
        }

        $progress->stored('the plugin is recorded as deactivated');
        $this->logger->info('Plugin deactivated.', ['plugin' => $name, 'reason' => $reason]);

        $manifest = $this->directory->manifest($name);
        if (!$manifest instanceof PluginManifest) {
            // The files are gone or unreadable: there is no hook to call
            return LifecycleOutcome::done();
        }

        // The deactivate() hook is plugin code: it runs only for the installed, intact files
        $refusal = $this->refuseFilesOtherThanInstalled($manifest, $installed);
        if ($refusal instanceof LifecycleOutcome) {
            return LifecycleOutcome::refused(LifecycleStep::Integrity, sprintf(
                'Plugin "%s" is deactivated, but its deactivate() hook was not called: %s',
                $name,
                (string) $refusal->refusal()?->detail,
            ));
        }

        $loaded = $this->load($manifest, $progress);
        if ($loaded instanceof LifecycleOutcome) {
            return $loaded;
        }

        return $this->callHook($loaded, 'deactivate', static fn(
            PluginLifecycle $plugin,
            PluginContext $context,
        ) => $plugin->deactivate($context)) ?? LifecycleOutcome::done();
    }

    private function updatePlugin(string $name, TransitionProgress $progress): LifecycleOutcome
    {
        $installed = $this->repository->find($name);
        if (!$installed instanceof InstalledPlugin) {
            return $this->notInstalled($name);
        }

        $manifest = $this->directory->manifest($name);
        if (!$manifest instanceof PluginManifest) {
            return LifecycleOutcome::refused(LifecycleStep::Unknown, $manifest);
        }

        $hash = $manifest->hash();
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

        $loaded = $this->load($manifest, $progress);
        if ($loaded instanceof LifecycleOutcome) {
            return $loaded;
        }

        // From here on the update writes: a refusal switches an active plugin off
        $refusal = $this->writeUpdate($loaded, $installed, $hash);
        if ($refusal instanceof LifecycleOutcome) {
            return $installed->state === PluginState::Active
                ? $this->deactivateAfterFailedUpdate($name, $refusal)
                : $refusal;
        }

        $progress->stored('the new version is recorded');
        $this->logger->info('Plugin updated.', [
            'plugin' => $name,
            'from' => $installed->version,
            'to' => $manifest->version,
        ]);

        return LifecycleOutcome::done();
    }

    private function writeUpdate(LoadedPlugin $loaded, InstalledPlugin $installed, string $hash): ?LifecycleOutcome
    {
        $fromVersion = $installed->version;

        try {
            $refusal = $this->prepareDatabase($loaded) ?? $this->callHook($loaded, 'update', static fn(
                PluginLifecycle $plugin,
                PluginContext $context,
            ) => $plugin->update($context, $fromVersion));
        } catch (Throwable $throwable) {
            $refusal = LifecycleOutcome::refused(LifecycleStep::Hook, sprintf(
                'The update of plugin "%s" failed: %s',
                $installed->name,
                $throwable->getMessage(),
            ));
        }

        if ($refusal instanceof LifecycleOutcome) {
            return $refusal;
        }

        if (!self::written(fn(): bool => $this->repository->changeVersion(
            $installed->name,
            $loaded->manifest->version,
            $hash,
        ))) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf(
                'Plugin "%s" was updated, but the new version could not be stored. Run the update again.',
                $installed->name,
            ));
        }

        return null;
    }

    /**
     * An active plugin whose update failed halfway runs new files against a partly updated
     * database: it is switched off (state only, no hook) until the update is repeated.
     */
    private function deactivateAfterFailedUpdate(string $name, LifecycleOutcome $refusal): LifecycleOutcome
    {
        $detail = (string) $refusal->refusal()?->detail;
        $step = $refusal->refusal()->step ?? LifecycleStep::State;
        $deactivated = self::written(
            fn(): bool => $this->repository->changeState(
                $name,
                PluginState::Deactivated,
                'The update failed; repeat the update and activate the plugin again.',
            ),
        );

        return LifecycleOutcome::refused(
            $step,
            $deactivated
                ? sprintf('%s Plugin "%s" was deactivated; repeat the update, then activate it again.', $detail, $name)
                : sprintf('%s Plugin "%s" could not be deactivated and is still active.', $detail, $name),
        );
    }

    private function uninstallPlugin(string $name, TransitionProgress $progress): LifecycleOutcome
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
        if ($wasActive) {
            if (!self::written(
                fn(): bool => $this->repository->changeState($name, PluginState::Deactivated, 'Uninstalling.'),
            )) {
                return LifecycleOutcome::refused(LifecycleStep::State, sprintf(
                    'The state of plugin "%s" could not be stored. It is still active.',
                    $name,
                ));
            }

            $progress->stored('the plugin is recorded as deactivated');
        }

        $manifest = $this->directory->manifest($name);
        if ($manifest instanceof PluginManifest) {
            $refusal = $this->runUninstallCode($manifest, $installed, $wasActive, $progress);
            if ($refusal instanceof LifecycleOutcome) {
                return $refusal;
            }
        }

        $outcome = $this->removal->removeEverythingStoredFor($name);
        if ($outcome->succeeded() || $outcome->refusal()?->step === LifecycleStep::Files) {
            $progress->stored('the plugin is removed from the database');
        }

        return $outcome;
    }

    /**
     * The plugin's own part of an uninstallation: its hooks and the down() of its migrations.
     */
    private function runUninstallCode(
        PluginManifest $manifest,
        InstalledPlugin $installed,
        bool $wasActive,
        TransitionProgress $progress,
    ): ?LifecycleOutcome {
        $byHand = sprintf(
            ' Either restore the installed files and uninstall again, or remove the directory "%s" by hand and uninstall again: that removes what is stored for the plugin without running its code, and its tables stay in the database.',
            $manifest->directory,
        );

        $refusal = $this->refuseFilesOtherThanInstalled($manifest, $installed);
        if ($refusal instanceof LifecycleOutcome) {
            return LifecycleOutcome::refused(LifecycleStep::Integrity, (string) $refusal->refusal()?->detail . $byHand);
        }

        $loaded = $this->load($manifest, $progress);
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

        $error = PluginOutput::discard($manifest->name, $this->logger, fn(): ?string => $this->migrations->down(
            $manifest,
            $loaded->registrations->migrations,
        ));

        return $error === null ? null : LifecycleOutcome::refused(LifecycleStep::Migrations, $error);
    }

    /**
     * Code is run on the way down only for the files whose hash was stored when the plugin was
     * installed, activated or updated, and only when they pass the integrity check.
     */
    private function refuseFilesOtherThanInstalled(
        PluginManifest $manifest,
        InstalledPlugin $installed,
    ): ?LifecycleOutcome {
        if (!hash_equals($installed->manifestHash, $manifest->hash())) {
            return LifecycleOutcome::refused(LifecycleStep::Integrity, sprintf(
                'The files of plugin "%s" are not the installed ones: plugin.json or the entry file changed since the plugin was installed, activated or updated.',
                $manifest->name,
            ));
        }

        $integrity = $this->integrity->verify($manifest);
        if (!$integrity->passed()) {
            return LifecycleOutcome::refused(LifecycleStep::Integrity, $this->requirements->describeViolations(
                $manifest,
                $integrity,
            ));
        }

        return null;
    }

    private function notInstalled(string $name): LifecycleOutcome
    {
        return LifecycleOutcome::refused(LifecycleStep::Unknown, sprintf('Plugin "%s" is not installed.', $name));
    }

    private function load(PluginManifest $manifest, TransitionProgress $progress): LoadedPlugin|LifecycleOutcome
    {
        try {
            $loaded = $this->loader->load($manifest);
            $progress->hold($loaded);

            return $loaded;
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
        $error = PluginOutput::discard($loaded->manifest->name, $this->logger, fn(): ?string => $this->migrations->up(
            $loaded->manifest,
            $loaded->registrations->migrations,
        ));
        if ($error !== null) {
            return LifecycleOutcome::refused(LifecycleStep::Migrations, $error);
        }

        foreach ($loaded->registrations->permissions as $permission) {
            if (!self::written(fn(): bool => $this->rights->add($permission))) {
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
        $plugin = $loaded->plugin;
        if (!$plugin instanceof PluginLifecycle) {
            return null;
        }

        try {
            PluginOutput::discard($loaded->manifest->name, $this->logger, fn() => $call(
                $plugin,
                new DatabasePluginContext($this->configuration, $loaded->manifest, $this->logger),
            ));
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

    /**
     * A write that throws counts as a failed write. No ordering decision of a transition depends
     * on whether a store returns false or throws.
     *
     * @param callable(): bool $write
     */
    private static function written(callable $write): bool
    {
        try {
            return $write();
        } catch (Throwable) {
            return false;
        }
    }
}
