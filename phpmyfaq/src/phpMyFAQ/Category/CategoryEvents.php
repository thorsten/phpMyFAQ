<?php

/**
 * Announces category writes that succeeded as domain events.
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

namespace phpMyFAQ\Category;

use phpMyFAQ\Configuration;
use phpMyFAQ\Entity\CategoryEntity;
use phpMyFAQ\Event\Category\CategoryCreated;
use phpMyFAQ\Event\Category\CategoryDeleted;
use phpMyFAQ\Event\Category\CategoryUpdated;

/**
 * Pass whether the write succeeded: nothing is announced for a failed write.
 */
final readonly class CategoryEvents
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    public function created(?int $categoryId, CategoryEntity $categoryEntity): void
    {
        if ($categoryId === null) {
            return;
        }

        $this->configuration
            ->getDomainEventDispatcher()
            ->dispatch(
                new CategoryCreated(
                    $categoryId,
                    $categoryEntity->getLang(),
                    $categoryEntity->getParentId(),
                    $categoryEntity->getName(),
                ),
            );
    }

    public function updated(bool $written, CategoryEntity $categoryEntity): void
    {
        if (!$written) {
            return;
        }

        $this->configuration
            ->getDomainEventDispatcher()
            ->dispatch(
                new CategoryUpdated($categoryEntity->getId(), $categoryEntity->getLang(), $categoryEntity->getName()),
            );
    }

    public function deleted(bool $written, int $categoryId, string $categoryLang): void
    {
        if (!$written) {
            return;
        }

        $this->configuration->getDomainEventDispatcher()->dispatch(new CategoryDeleted($categoryId, $categoryLang));
    }
}
