<?php

/**
 * Interface turning a stored object into the placements a right has to cover.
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
 * Turns a stored object into the placements a right has to cover. The only place that looks
 * up the categories and languages of an id.
 */
interface ObjectPlacementResolver
{
    /**
     * A StoredFaqInLanguage or StoredAttachment whose row does not exist resolves to a placement
     * without categories (for the attachment: with an empty language), so the caller's rule for
     * uncategorized content decides.
     *
     * @return list<Placement> empty only for a StoredFaq without any translation
     */
    public function placementsOf(StoredFaq|StoredFaqInLanguage|StoredAttachment $subject): array;
}
