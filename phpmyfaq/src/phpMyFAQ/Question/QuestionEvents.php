<?php

/**
 * Announces open question writes that succeeded as domain events.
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

namespace phpMyFAQ\Question;

use phpMyFAQ\Configuration;
use phpMyFAQ\Entity\QuestionEntity;
use phpMyFAQ\Event\Question\QuestionAnswered;
use phpMyFAQ\Event\Question\QuestionDeleted;
use phpMyFAQ\Event\Question\QuestionSubmitted;

/**
 * Pass whether the write succeeded: nothing is announced for a failed write.
 */
final readonly class QuestionEvents
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    /**
     * @param int $questionId the new id, 0 when the insert failed
     */
    public function submitted(int $questionId, QuestionEntity $questionEntity): void
    {
        if ($questionId <= 0) {
            return;
        }

        $this->configuration
            ->getDomainEventDispatcher()
            ->dispatch(
                new QuestionSubmitted(
                    $questionId,
                    $questionEntity->getLanguage(),
                    $questionEntity->getCategoryId(),
                    $questionEntity->isVisible(),
                ),
            );
    }

    public function answered(bool $written, int $questionId, string $language, int $faqId, int $categoryId): void
    {
        if (!$written) {
            return;
        }

        $this->configuration
            ->getDomainEventDispatcher()
            ->dispatch(new QuestionAnswered($questionId, $language, $faqId, $categoryId));
    }

    public function deleted(bool $written, int $questionId, string $language): void
    {
        if (!$written) {
            return;
        }

        $this->configuration->getDomainEventDispatcher()->dispatch(new QuestionDeleted($questionId, $language));
    }
}
