<?php

/**
 * Voter for attachment actions.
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
 * Attachments inherit the placement of the FAQ they belong to, judged with the attachment
 * right: the global right alone must not reach files of FAQs outside the holder's scope.
 */
final readonly class AttachmentVoter implements ObjectVoter
{
    public function __construct(
        private ObjectPlacementResolver $resolver,
    ) {
    }

    #[\Override]
    public function supports(ObjectAction $action, object $subject): bool
    {
        return (
            $action instanceof AttachmentAction
            && (
                $subject instanceof StoredAttachment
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

        if (!$subject instanceof StoredAttachment && !$subject instanceof StoredFaqInLanguage) {
            return AccessVerdict::forbidden('The attachment voter does not judge this subject.');
        }

        $placements = $this->resolver->placementsOf($subject);

        // No placement at all: only a holder who may act everywhere is let through, as for an
        // FAQ without translation. Anybody else is refused instead of granted without a check.
        if ($placements === []) {
            return $holder->scope->isUnrestricted()
                ? AccessVerdict::granted()
                : AccessVerdict::forbidden(
                    $subject instanceof StoredAttachment
                        ? sprintf('User has no "%s" permission for attachment %d.', $holder->right->name, $subject->id)
                        : sprintf(
                            'User has no "%s" permission for the attachments of FAQ %d.',
                            $holder->right->name,
                            $subject->id,
                        ),
                );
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
