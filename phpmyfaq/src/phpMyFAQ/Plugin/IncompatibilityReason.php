<?php

/**
 * The deactivation reason of a plugin that does not support the running phpMyFAQ version.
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
 * @since     2026-12-14
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

/**
 * Written by both places that switch an incompatible plugin off: the update step and the check that runs
 * when a request loads the plugins (the first request of the new code often comes first). The update
 * recognises the reason, so it reports the plugins deactivated for its version, whichever came first.
 */
final class IncompatibilityReason
{
    private const string FORMAT = 'Requires phpMyFAQ %s; this installation runs %s.';

    private const string PREFIX = 'Requires phpMyFAQ ';

    private const string VERSION_PART = '; this installation runs %s.';

    public static function of(PluginManifest $manifest, string $phpMyFaqVersion): string
    {
        return sprintf(self::FORMAT, $manifest->phpMyFaqRange, $phpMyFaqVersion);
    }

    /**
     * Whether the stored reason says the plugin does not support this phpMyFAQ version.
     */
    public static function isFor(string $reason, string $phpMyFaqVersion): bool
    {
        return (
            str_starts_with($reason, self::PREFIX)
            && str_ends_with($reason, sprintf(self::VERSION_PART, $phpMyFaqVersion))
        );
    }
}
