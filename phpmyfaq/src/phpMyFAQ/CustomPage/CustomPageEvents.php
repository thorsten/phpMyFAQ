<?php

/**
 * Announces custom page writes that succeeded as domain events.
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

namespace phpMyFAQ\CustomPage;

use phpMyFAQ\Configuration;
use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\Enums\PageType;
use phpMyFAQ\Event\Page\PageCreated;
use phpMyFAQ\Event\Page\PageDeleted;
use phpMyFAQ\Event\Page\PageUpdated;

/**
 * Pass whether the write succeeded: nothing is announced for a failed write.
 */
final readonly class CustomPageEvents
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    public function created(bool $written, int $pageId, CustomPageEntity $page): void
    {
        if (!$written) {
            return;
        }

        $this->configuration
            ->getDomainEventDispatcher()
            ->dispatch(new PageCreated($pageId, $page->getLanguage(), $page->getSlug(), $page->getPageType()->value));
    }

    public function updated(bool $written, CustomPageEntity $page): void
    {
        if (!$written) {
            return;
        }

        $this->configuration
            ->getDomainEventDispatcher()
            ->dispatch(
                new PageUpdated($page->getId(), $page->getLanguage(), $page->getSlug(), $page->getPageType()->value),
            );
    }

    public function deleted(bool $written, int $pageId, string $language, PageType $type): void
    {
        if (!$written) {
            return;
        }

        $this->configuration->getDomainEventDispatcher()->dispatch(new PageDeleted($pageId, $language, $type->value));
    }
}
