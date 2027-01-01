<?php

/**
 * Value object for an FAQ as it is stored, across all its translations.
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

/**
 * An FAQ as it is stored, in every language it is translated into. Use it for what all
 * translations share: record permissions, tags, the record itself.
 */
final readonly class StoredFaq
{
    public function __construct(
        public int $id,
    ) {
    }
}
