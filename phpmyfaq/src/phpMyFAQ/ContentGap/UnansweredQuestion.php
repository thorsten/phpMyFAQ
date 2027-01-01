<?php

/**
 * An open question without an answer.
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

/**
 * An open question nobody has answered yet. Deliberately without the name and e-mail of the asker.
 */
final readonly class UnansweredQuestion implements JsonSerializable
{
    public function __construct(
        public int $id,
        public string $language,
        public int $categoryId,
        public string $question,
        public string $created,
    ) {
    }

    /**
     * @return array{id: int, language: string, categoryId: int, question: string, created: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'language' => $this->language,
            'categoryId' => $this->categoryId,
            'question' => $this->question,
            'created' => $this->created,
        ];
    }
}
