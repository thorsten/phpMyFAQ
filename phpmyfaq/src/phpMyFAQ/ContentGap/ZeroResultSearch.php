<?php

/**
 * A search term without results.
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
 * @since     2026-12-07
 */

declare(strict_types=1);

namespace phpMyFAQ\ContentGap;

use JsonSerializable;

final readonly class ZeroResultSearch implements JsonSerializable
{
    public function __construct(
        public string $searchTerm,
        public string $language,
        public int $count,
        public string $lastSearched,
    ) {
    }

    /**
     * @return array{searchTerm: string, language: string, count: int, lastSearched: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'searchTerm' => $this->searchTerm,
            'language' => $this->language,
            'count' => $this->count,
            'lastSearched' => $this->lastSearched,
        ];
    }
}
