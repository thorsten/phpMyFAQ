<?php

/**
 * Writes every plugin lifecycle transition of an administrator to the admin log.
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

use Closure;
use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Enums\AdminLogType;
use phpMyFAQ\User;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Throwable;

/**
 * The admin log holds the transitions an administrator starts in the web administration; the console
 * and phpMyFAQ itself write to the application log instead. The entry is written after the transition
 * has finished, for a refused one as well, and never changes its outcome: when the entry cannot be
 * written, the application log carries the same text.
 */
final readonly class AdminLoggedPluginLifecycle implements PluginLifecycleActions
{
    private const string NO_VERSION = '-';

    private const string INVALID_NAME = '(invalid name)';

    private LoggerInterface $applicationLog;

    public function __construct(
        private PluginLifecycleActions $inner,
        private PluginRepository $pluginRepository,
        private AdminLog $adminLog,
        private User $actor,
        LoggerInterface $logger,
    ) {
        $this->applicationLog = new NonThrowingLogger($logger);
    }

    public function install(string $name): LifecycleOutcome
    {
        return $this->logged(AdminLogType::PLUGIN_INSTALL, $name, fn(): LifecycleOutcome => $this->inner->install(
            $name,
        ));
    }

    public function activate(string $name): LifecycleOutcome
    {
        return $this->logged(AdminLogType::PLUGIN_ACTIVATE, $name, fn(): LifecycleOutcome => $this->inner->activate(
            $name,
        ));
    }

    public function deactivate(string $name, string $reason = ''): LifecycleOutcome
    {
        return $this->logged(AdminLogType::PLUGIN_DEACTIVATE, $name, fn(): LifecycleOutcome => $this->inner->deactivate(
            $name,
            $reason,
        ));
    }

    public function update(string $name): LifecycleOutcome
    {
        return $this->logged(AdminLogType::PLUGIN_UPDATE, $name, fn(): LifecycleOutcome => $this->inner->update($name));
    }

    public function uninstall(string $name): LifecycleOutcome
    {
        return $this->logged(AdminLogType::PLUGIN_UNINSTALL, $name, fn(): LifecycleOutcome => $this->inner->uninstall(
            $name,
        ));
    }

    /**
     * @param Closure(): LifecycleOutcome $transition
     */
    private function logged(AdminLogType $type, string $name, Closure $transition): LifecycleOutcome
    {
        $loggedName = $this->isValidName($name) ? $name : self::INVALID_NAME;
        $versionBefore = $this->versionOf($name);

        try {
            $outcome = $transition();
        } catch (Throwable $throwable) {
            // Only the class name: a message can hold paths or text an attacker influenced.
            $this->record(
                $type,
                $loggedName,
                $versionBefore,
                $this->versionOf($name),
                'failed:' . new ReflectionClass($throwable)->getShortName(),
            );

            throw $throwable;
        }

        $refusal = $outcome->refusal();
        $this->record(
            $type,
            $loggedName,
            $versionBefore,
            $this->versionOf($name),
            $refusal instanceof Refusal ? 'refused:' . $refusal->step->value : 'done',
        );

        return $outcome;
    }

    private function record(
        AdminLogType $type,
        string $loggedName,
        string $versionBefore,
        string $versionAfter,
        string $outcome,
    ): void {
        $logText = sprintf(
            '%s:%s version=%s->%s outcome=%s',
            $type->value,
            $loggedName,
            $versionBefore,
            $versionAfter,
            $outcome,
        );

        try {
            $this->adminLog->log($this->actor, $logText);
        } catch (Throwable $throwable) {
            $this->applicationLog->error(sprintf('The admin log entry could not be written: %s', $logText), [
                'exception' => $throwable,
            ]);
        }
    }

    private function isValidName(string $name): bool
    {
        return preg_match(PluginManifest::NAME_PATTERN, $name) === 1;
    }

    /**
     * An unreadable registry is an unknown version: it must not turn a finished transition into an error.
     */
    private function versionOf(string $name): string
    {
        if (!$this->isValidName($name)) {
            return self::NO_VERSION;
        }

        try {
            return $this->pluginRepository->find($name)->version ?? self::NO_VERSION;
        } catch (PluginRegistryUnreadable) {
            return self::NO_VERSION;
        }
    }
}
