<?php

/**
 * Access mode of a routed controller method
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
 * @since     2026-12-11
 */

declare(strict_types=1);

namespace phpMyFAQ\Security;

enum AccessMode
{
    /** No requirement on the user. */
    case Public;

    /** Logged in; no right needed. */
    case Authenticated;

    /** Logged in and holding every listed right. */
    case AllOf;

    /** Logged in and holding at least one listed right. */
    case AnyOf;

    /** Logged in and a super admin; no right can replace this. */
    case SuperAdmin;
}
