<?php

/**
 * Voter for category actions.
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
 * A category is its own placement: the id (or the parent id of a category about to be created)
 * and the language of the translation. Parent 0 is a root category, which only a right without
 * category restriction covers. The whole category tree is covered only by a right without any
 * restriction, by category or by language.
 */
final readonly class CategoryVoter implements ObjectVoter
{
    #[\Override]
    public function supports(ObjectAction $action, object $subject): bool
    {
        if ($subject instanceof WholeCategoryTree) {
            // Reordering is the only action on the whole tree, and it is an edit.
            return $action === CategoryAction::Edit;
        }

        return $action instanceof CategoryAction && $subject instanceof Placement;
    }

    #[\Override]
    public function decide(RightHolder $holder, ObjectAction $action, object $subject): AccessVerdict
    {
        return match (true) {
            $subject instanceof Placement => $holder->mayActIn($subject),
            $subject instanceof WholeCategoryTree => $holder->mayActInWholeCategoryTree(),
            default => AccessVerdict::forbidden('The category voter does not judge this subject.'),
        };
    }
}
