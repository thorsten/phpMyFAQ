<?php

/**
 * Announces news writes that succeeded as domain events.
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

namespace phpMyFAQ\News;

use phpMyFAQ\Configuration;
use phpMyFAQ\Entity\NewsMessage;
use phpMyFAQ\Event\News\NewsCreated;
use phpMyFAQ\Event\News\NewsDeleted;
use phpMyFAQ\Event\News\NewsUpdated;

/**
 * Pass whether the write succeeded: nothing is announced for a failed write.
 */
final readonly class NewsEvents
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    public function created(bool $written, NewsMessage $newsMessage): void
    {
        if (!$written) {
            return;
        }

        $this->configuration
            ->getDomainEventDispatcher()
            ->dispatch(new NewsCreated($newsMessage->getId(), $newsMessage->getLanguage()));
    }

    public function updated(bool $written, NewsMessage $newsMessage): void
    {
        if (!$written) {
            return;
        }

        $this->configuration
            ->getDomainEventDispatcher()
            ->dispatch(new NewsUpdated($newsMessage->getId(), $newsMessage->getLanguage()));
    }

    public function deleted(bool $written, int $newsId, string $language): void
    {
        if (!$written) {
            return;
        }

        $this->configuration->getDomainEventDispatcher()->dispatch(new NewsDeleted($newsId, $language));
    }
}
