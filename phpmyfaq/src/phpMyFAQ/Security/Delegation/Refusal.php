<?php

/**
 * The reasons a delegation is refused.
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

namespace phpMyFAQ\Security\Delegation;

/**
 * Why a delegation is refused.
 */
enum Refusal
{
    /** The acting user does not hold the right they want to hand out. */
    case RightNotHeld;

    /** The right is held through separate grants that do not add up to one grant. */
    case SeparateGrants;

    /** A new grant would reach beyond the acting user's scope. */
    case HandOutExceedsScope;

    /** A change or removal would touch something outside the acting user's scope. */
    case ChangeExceedsScope;

    /** The target account or group holds a right the acting user does not cover. */
    case TargetRightsNotHeld;

    /** The target is a superadmin or protected account. */
    case TargetPrivileged;

    /** The status may only be assigned by a superadmin. */
    case StatusReserved;

    /** The acting user's permission backend cannot enumerate group rights. */
    case GroupSupportMissing;

    /** The permission store has no groups. */
    case GroupsDisabled;

    /** The group does not exist. */
    case GroupUnknown;

    /** An account to be added to a group does not exist. */
    case AccountUnknown;
}
