<?php

/**
 * Attribute declaring the object actions a route always asks for.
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

namespace phpMyFAQ\Security\Attribute;

use Attribute;
use InvalidArgumentException;
use phpMyFAQ\Security\ObjectAccess\ObjectAction;

/**
 * The route acts on an FAQ, a category or an attachment: every successful request asks, for
 * each of these actions, whether the user may do it with that object.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class ChecksObject
{
    /** @var list<ObjectAction> */
    public array $actions;

    public function __construct(ObjectAction ...$actions)
    {
        if ($actions === []) {
            throw new InvalidArgumentException('#[ChecksObject] needs at least one action.');
        }

        $this->actions = array_values($actions);
    }
}
