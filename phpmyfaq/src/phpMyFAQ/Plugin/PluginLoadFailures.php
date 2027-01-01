<?php

/**
 * Records what went wrong while the active plugins were loaded.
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

/**
 * Writes the outcome of loading an active plugin to faqplugins. A state change is a direct write:
 * the lifecycle manager would run code of the plugin. Nothing here throws; a write that fails is
 * logged and the plugin stays as it is.
 */
final readonly class PluginLoadFailures
{
    /** A plugin that fails to load this many requests in a row is deactivated. */
    public const int MAX_LOAD_FAILURES = 3;

    public function __construct(
        private PluginRepository $repository,
        private LoggerInterface $logger,
    ) {
    }

    public function refused(InstalledPlugin $installed, LoadRefusal $refusal): void
    {
        if ($refusal->deactivates) {
            $this->deactivate($installed->name, $refusal->reason);

            return;
        }

        $this->failed($installed->name, $refusal->reason);
    }

    /**
     * Counts one more failure in a row and deactivates the plugin at the threshold.
     */
    public function failed(string $name, string $reason): void
    {
        $this->logger->error('An active plugin failed to load and was skipped.', [
            'plugin' => $name,
            'reason' => $reason,
        ]);

        // 0: the plugin is unknown or the counter could not be written; never "reset"
        $failures = $this->repository->recordLoadFailure($name);
        if ($failures === 0) {
            $this->logger->warning('The load failure of a plugin could not be recorded.', ['plugin' => $name]);

            return;
        }

        if ($failures < self::MAX_LOAD_FAILURES) {
            return;
        }

        $this->deactivate($name, sprintf('Failed to load %d times in a row: %s', self::MAX_LOAD_FAILURES, $reason));
    }

    public function succeeded(InstalledPlugin $installed): void
    {
        if ($installed->loadFailures > 0) {
            $this->repository->resetLoadFailures($installed->name);
        }
    }

    private function deactivate(string $name, string $reason): void
    {
        if (!$this->repository->changeState($name, PluginState::Deactivated, $reason)) {
            $this->logger->error('An active plugin could not be deactivated; it is skipped in this request.', [
                'plugin' => $name,
                'reason' => $reason,
            ]);

            return;
        }

        $this->logger->warning('An active plugin was deactivated.', ['plugin' => $name, 'reason' => $reason]);
    }
}
