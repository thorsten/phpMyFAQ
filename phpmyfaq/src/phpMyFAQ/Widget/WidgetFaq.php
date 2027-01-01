<?php

/**
 * A FAQ as the widget shows it.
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
 * @since     2026-12-17
 */

declare(strict_types=1);

namespace phpMyFAQ\Widget;

final readonly class WidgetFaq
{
    /**
     * @param string    $question    Plain text
     * @param string    $answer      Sanitized HTML with absolute URLs
     * @param string    $excerpt     Plain text
     * @param list<int> $categoryIds The categories a guest may enter, never empty
     */
    public function __construct(
        public int $id,
        public string $language,
        public string $question,
        public string $answer,
        public string $excerpt,
        public string $url,
        public array $categoryIds,
    ) {
    }
}
