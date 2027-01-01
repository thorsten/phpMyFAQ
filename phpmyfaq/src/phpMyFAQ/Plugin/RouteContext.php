<?php

/**
 * The routing contexts a plugin can add controllers to.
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
 * The routing contexts a plugin can add controllers to. The value is the context name the Kernel
 * is constructed with.
 */
enum RouteContext: string
{
    case PublicPages = 'public';
    case Admin = 'admin';
    case Api = 'api';
    case AdminApi = 'admin-api';
}
