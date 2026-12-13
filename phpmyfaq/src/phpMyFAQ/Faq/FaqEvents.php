<?php

/**
 * Announces the domain events of the FAQ write paths.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Faq;

use phpMyFAQ\Configuration;
use phpMyFAQ\Entity\FaqEntity;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Event\Faq\FaqCreated;
use phpMyFAQ\Event\Faq\FaqDeleted;
use phpMyFAQ\Event\Faq\FaqPublished;

/**
 * Pass whether the last statement of the write succeeded: nothing is announced for a failed write.
 */
final readonly class FaqEvents
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    public function created(bool $written, FaqEntity $faqEntity): void
    {
        if (!$written) {
            return;
        }

        $events = $this->configuration->getDomainEventDispatcher();
        $events->dispatch(
            new FaqCreated(
                (int) $faqEntity->getId(),
                $faqEntity->getLanguage(),
                (int) $faqEntity->getSolutionId(),
                $faqEntity->getStatus(),
            ),
        );

        if ($faqEntity->getStatus() === FaqStatus::Published) {
            $events->dispatch(new FaqPublished((int) $faqEntity->getId(), $faqEntity->getLanguage()));
        }
    }

    public function deleted(bool $written, int $faqId, string $faqLang, int $solutionId): void
    {
        if (!$written) {
            return;
        }

        $this->configuration->getDomainEventDispatcher()->dispatch(new FaqDeleted($faqId, $faqLang, $solutionId));
    }
}
