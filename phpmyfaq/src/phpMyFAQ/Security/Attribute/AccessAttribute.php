<?php

/**
 * Access declaration interface for routed controller methods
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

namespace phpMyFAQ\Security\Attribute;

use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Plugin\PluginPermission;
use phpMyFAQ\Security\AccessMode;

/**
 * Declares which user may call a routed controller method. Every route carries exactly one.
 */
interface AccessAttribute
{
    public function mode(): AccessMode;

    /**
     * The rights the mode refers to: core rights and rights registered by plugins.
     *
     * @return list<PermissionType|PluginPermission>
     */
    public function rights(): array;
}
