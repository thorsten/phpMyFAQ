<?php

/**
 * Actions a user takes on an FAQ.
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

enum FaqAction implements ObjectAction
{
    case Create;
    case Edit;
    case Translate;
    case Delete;
    case Publish;

    public function permission(): PermissionType
    {
        return match ($this) {
            self::Create => PermissionType::FAQ_ADD,
            self::Edit => PermissionType::FAQ_EDIT,
            self::Translate => PermissionType::FAQ_TRANSLATE,
            self::Delete => PermissionType::FAQ_DELETE,
            self::Publish => PermissionType::FAQ_PUBLISH,
        };
    }
}
