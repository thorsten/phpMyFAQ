<?php

/**
 * Interface for an action a user takes on an FAQ, a category or an attachment.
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
 * @since     2026-12-12
 */

declare(strict_types=1);

namespace phpMyFAQ\Security\ObjectAccess;

use phpMyFAQ\Enums\PermissionType;

/**
 * Something a user does with an FAQ, a category or an attachment.
 */
interface ObjectAction
{
    /**
     * The right the action needs; its scope has to cover the object.
     */
    public function permission(): PermissionType;
}
