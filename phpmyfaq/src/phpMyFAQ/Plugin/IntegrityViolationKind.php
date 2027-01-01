<?php

/**
 * Whether a file of a plugin is merely unavailable or does not match plugin.json.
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

enum IntegrityViolationKind
{
    /** Missing or unreadable now; it may be readable again in the next request. */
    case Unavailable;

    /** Read and different from plugin.json, a symbolic link, or outside the plugin directory. */
    case Tampered;
}
