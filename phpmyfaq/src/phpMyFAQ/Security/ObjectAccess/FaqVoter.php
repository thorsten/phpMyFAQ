<?php

/**
 * Voter for FAQ actions.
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

use phpMyFAQ\Security\AccessOutcome;
use phpMyFAQ\Security\AccessVerdict;

/**
 * Judges FAQ actions: a stored FAQ in every placement it has, new content in the placement the
 * request names.
 */
final readonly class FaqVoter implements ObjectVoter
{
    public function __construct(
        private ObjectPlacementResolver $resolver,
    ) {
    }

    #[\Override]
    public function supports(ObjectAction $action, object $subject): bool
    {
        return (
            $action instanceof FaqAction
            && (
                $subject instanceof StoredFaq
                || $subject instanceof StoredFaqInLanguage
                || $subject instanceof Placement
            )
        );
    }

    #[\Override]
    public function decide(RightHolder $holder, ObjectAction $action, object $subject): AccessVerdict
    {
        if ($subject instanceof Placement) {
            return $holder->mayActIn($subject);
        }

        if (!$subject instanceof StoredFaq && !$subject instanceof StoredFaqInLanguage) {
            return AccessVerdict::forbidden('The FAQ voter does not judge this subject.');
        }

        $placements = $this->resolver->placementsOf($subject);

        // The translate right is scoped to the target language, which the editor chooses later;
        // the source record is therefore checked by its categories only.
        if ($action === FaqAction::Translate && $subject instanceof StoredFaqInLanguage) {
            $placements = array_map(static fn(Placement $placement): Placement => Placement::inAnyLanguage(
                $placement->categoryIds ?? [],
            ), $placements);
        }

        // No translation at all: only a holder who may act everywhere learns from the
        // controller that the FAQ does not exist. Anybody else could probe ids otherwise.
        if ($placements === []) {
            return $holder->scope->isUnrestricted()
                ? AccessVerdict::granted()
                : AccessVerdict::forbidden(sprintf(
                    'User has no "%s" permission for FAQ %d.',
                    $holder->right->name,
                    $subject->id,
                ));
        }

        foreach ($placements as $placement) {
            $verdict = $holder->mayActIn($placement);
            if ($verdict->outcome !== AccessOutcome::Granted) {
                return $verdict;
            }
        }

        return AccessVerdict::granted();
    }
}
