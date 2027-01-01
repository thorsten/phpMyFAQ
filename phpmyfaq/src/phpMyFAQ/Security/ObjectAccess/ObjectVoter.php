<?php

/**
 * Contract of a voter that judges one kind of object action.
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

use phpMyFAQ\Security\AccessVerdict;

/**
 * Decides whether the right behind an action covers one subject. Pure: it neither throws for a
 * denial nor writes anything.
 */
interface ObjectVoter
{
    public function supports(ObjectAction $action, object $subject): bool;

    /**
     * Called only for an action and a subject the voter supports.
     */
    public function decide(RightHolder $holder, ObjectAction $action, object $subject): AccessVerdict;
}
