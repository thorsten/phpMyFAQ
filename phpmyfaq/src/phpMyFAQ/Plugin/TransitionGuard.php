<?php

/**
 * Runs one plugin lifecycle transition so that nothing thrown by plugin code leaves it.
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

namespace phpMyFAQ\Plugin;

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Turns a PluginRegistryUnreadable from a lookup into a refusal at the State step, and any other
 * Throwable (also from a destructor of plugin objects) into a refusal that keeps an earlier
 * refusal or says what had already been stored. Afterwards only an active plugin stays
 * autoloadable.
 */
final readonly class TransitionGuard
{
    public function __construct(
        private PluginRepository $repository,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Runs a transition so that nothing thrown by plugin code leaves the manager. The plugin
     * objects of the transition are destroyed inside the try, so an exception from a destructor is
     * caught as well; cycles are collected here for the same reason.
     *
     * @param callable(TransitionProgress): LifecycleOutcome $body
     */
    public function run(string $transition, string $name, callable $body): LifecycleOutcome
    {
        $progress = new TransitionProgress();

        try {
            $outcome = $body($progress);
        } catch (PluginRegistryUnreadable $pluginRegistryUnreadable) {
            $outcome = $this->registryUnreadable($name, $progress, $pluginRegistryUnreadable->getMessage());
            unset($pluginRegistryUnreadable);
        } catch (Throwable $throwable) {
            // Only strings survive the catch: the exception's trace could reference a plugin object
            // and keep it alive past release(), so a destructor would run outside the try below
            $failure = self::describe($throwable);
            unset($throwable);
            $outcome = $this->failedLate(LifecycleOutcome::done(), $transition, $name, $progress, $failure);
        }

        try {
            $progress->release();
            gc_collect_cycles();
        } catch (Throwable $throwable) {
            $failure = self::describe($throwable);
            unset($throwable);
            $outcome = $this->failedLate($outcome, $transition, $name, $progress, $failure);
        }

        $this->forgetUnlessActive($name);

        return $outcome;
    }

    /**
     * @return array{class: string, message: string, trace: string}
     */
    private static function describe(Throwable $throwable): array
    {
        return [
            'class' => $throwable::class,
            'message' => $throwable->getMessage(),
            'trace' => $throwable->getTraceAsString(),
        ];
    }

    /**
     * Every lookup of a transition runs before any plugin code and any write, so a registry that
     * cannot be read ends the transition with nothing changed.
     */
    private function registryUnreadable(string $name, TransitionProgress $progress, string $message): LifecycleOutcome
    {
        $this->logger->error('The plugin registry could not be read.', ['plugin' => $name, 'error' => $message]);
        $stored = $progress->whatWasStored();

        return LifecycleOutcome::refused(
            LifecycleStep::State,
            $stored === null
                ? sprintf(
                    'The plugin registry (table faqplugins) could not be read, so plugin "%s" was not checked and nothing was changed. Check the database and try again.',
                    $name,
                )
                : sprintf(
                    'The plugin registry (table faqplugins) could not be read after this was stored for plugin "%s": %s. Check the database and repeat the operation.',
                    $name,
                    $stored,
                ),
        );
    }

    /**
     * Plugin code threw outside the steps that turn its failures into refusals, for example from a
     * destructor. An earlier refusal keeps its step and message; otherwise the message says what
     * had already been stored.
     *
     * @param array{class: string, message: string, trace: string} $failure
     */
    private function failedLate(
        LifecycleOutcome $outcome,
        string $transition,
        string $name,
        TransitionProgress $progress,
        array $failure,
    ): LifecycleOutcome {
        $this->logger->error('A plugin failed during a lifecycle transition.', [
            'plugin' => $name,
            'transition' => $transition,
            'exception_class' => $failure['class'],
            'error' => $failure['message'],
            'trace' => $failure['trace'],
        ]);

        $refusal = $outcome->refusal();
        if ($refusal instanceof Refusal) {
            return LifecycleOutcome::refused(
                $refusal->step,
                sprintf('%s The plugin\'s code also failed afterwards: %s', $refusal->detail, $failure['message']),
            );
        }

        $stored = $progress->whatWasStored();

        return LifecycleOutcome::refused(
            LifecycleStep::Hook,
            $stored === null
                ? sprintf('The %s of plugin "%s" failed: %s', $transition, $name, $failure['message'])
                : sprintf(
                    'The %s of plugin "%s" was stored (%s), but the plugin\'s code failed afterwards: %s',
                    $transition,
                    $name,
                    $stored,
                    $failure['message'],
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
}
