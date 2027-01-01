<?php

/**
 * Reasons a visitor gives for rating a FAQ as not helpful.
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

namespace phpMyFAQ\Enums;

/**
 * Why a visitor rated a FAQ as not helpful. The values are stored in faqrating_feedback.reason,
 * so they must never change.
 */
enum RatingFeedbackReason: string
{
    case Outdated = 'outdated';

    case Incomplete = 'incomplete';

    case HardToUnderstand = 'hard_to_understand';

    case DidNotAnswer = 'did_not_answer';

    public function translationKey(): string
    {
        return match ($this) {
            self::Outdated => 'msgRatingFeedbackReasonOutdated',
            self::Incomplete => 'msgRatingFeedbackReasonIncomplete',
            self::HardToUnderstand => 'msgRatingFeedbackReasonHardToUnderstand',
            self::DidNotAnswer => 'msgRatingFeedbackReasonDidNotAnswer',
        };
    }
}
