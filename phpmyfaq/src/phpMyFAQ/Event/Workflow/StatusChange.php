<?php

/**
 * Decides which events a change of the editorial status of a FAQ produces.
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
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Event\Workflow;

use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Event\DomainEvent;
use phpMyFAQ\Event\Faq\FaqPublished;

final class StatusChange
{
    /**
     * Nothing for an unchanged status; otherwise the transition, followed by the publication when
     * the FAQ enters the status "published".
     *
     * @return list<DomainEvent>
     */
    public static function events(int $faqId, string $language, FaqStatus $from, FaqStatus $to, int $actorUserId): array
    {
        if ($from === $to) {
            return [];
        }

        $events = [new WorkflowTransitioned($faqId, $language, $from, $to, $actorUserId)];

        if ($to === FaqStatus::Published) {
            $events[] = new FaqPublished($faqId, $language);
        }

        return $events;
    }
}
