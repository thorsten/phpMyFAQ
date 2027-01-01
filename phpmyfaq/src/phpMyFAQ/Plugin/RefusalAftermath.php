<?php

/**
 * What a refused lifecycle transition left behind, for the console and the administration.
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

/**
 * A refused transition may have changed the stored state anyway, so the caller reads the row of
 * the plugin before and after the transition and this decides what to tell the administrator.
 */
enum RefusalAftermath
{
    /** The stored state is the one before the transition. */
    case Unchanged;

    /** The plugin registry could not be read before or after the transition. */
    case StateUnknown;

    /** A refused deactivation switched the plugin off, but its deactivate hook did not run. */
    case DeactivatedWithoutHook;

    /** The plugin is uninstalled, but its directory has to be removed by hand. */
    case UninstalledFilesLeft;

    /** The stored state changed: the row after the transition has the new one. */
    case StateChanged;

    public static function of(
        PluginTransition $transition,
        Refusal $refusal,
        InstalledPlugin|PluginRegistryUnreadable|null $before,
        InstalledPlugin|PluginRegistryUnreadable|null $after,
    ): self {
        if ($before instanceof PluginRegistryUnreadable || $after instanceof PluginRegistryUnreadable) {
            return self::StateUnknown;
        }

        if (!$after instanceof InstalledPlugin) {
            return $transition === PluginTransition::Uninstall && $refusal->step === LifecycleStep::Files
                ? self::UninstalledFilesLeft
                : self::Unchanged;
        }

        if ($before?->state === $after->state) {
            return self::Unchanged;
        }

        $hookNotRun = in_array($refusal->step, [LifecycleStep::Integrity, LifecycleStep::Hook], strict: true);

        return $transition === PluginTransition::Deactivate && $after->state === PluginState::Deactivated && $hookNotRun
            ? self::DeactivatedWithoutHook
            : self::StateChanged;
    }
}
