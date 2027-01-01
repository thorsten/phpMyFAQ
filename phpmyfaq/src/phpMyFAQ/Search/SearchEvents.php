<?php

/**
 * Announces a logged search as a domain event.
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

namespace phpMyFAQ\Search;

use phpMyFAQ\Configuration;
use phpMyFAQ\Event\Search\SearchPerformed;

/**
 * Pass whether the search was logged: nothing is announced for a search that was not stored.
 */
final readonly class SearchEvents
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    public function performed(bool $logged, string $searchTerm, ?int $resultCount, ?int $categoryId): void
    {
        if (!$logged) {
            return;
        }

        $this->configuration
            ->getDomainEventDispatcher()
            ->dispatch(
                new SearchPerformed(
                    $searchTerm,
                    $this->configuration->getLanguage()->getLanguage(),
                    $resultCount === null ? null : max(0, $resultCount),
                    $categoryId === null || $categoryId < 1 ? null : $categoryId,
                ),
            );
    }
}
