<?php

/**
 * Attribute marking a route as open to everyone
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

use Attribute;
use phpMyFAQ\Security\AccessMode;

/**
 * The route is open on purpose.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class PublicAccess implements AccessAttribute
{
    public function mode(): AccessMode
    {
        return AccessMode::Public;
    }

    public function rights(): array
    {
        return [];
    }
}
