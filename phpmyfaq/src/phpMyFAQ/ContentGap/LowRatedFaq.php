<?php

/**
 * A FAQ with low ratings.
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

final readonly class LowRatedFaq implements JsonSerializable
{
    /**
     * @param array<string, int> $reasons number of feedback entries per RatingFeedbackReason value
     */
    public function __construct(
        public int $faqId,
        public string $language,
        public string $question,
        public float $averageRating,
        public int $votes,
        public array $reasons,
    ) {
    }

    /**
     * @return array{faqId: int, language: string, question: string, averageRating: float, votes: int, reasons: array<string, int>}
     */
    public function jsonSerialize(): array
    {
        return [
            'faqId' => $this->faqId,
            'language' => $this->language,
            'question' => $this->question,
            'averageRating' => $this->averageRating,
            'votes' => $this->votes,
            'reasons' => $this->reasons,
        ];
    }
}
