/**
 * FAQ rating feedback form, shown after a negative vote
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

import { pushErrorNotification, pushNotification } from '../utils';
import { saveRatingFeedback } from '../api';

/** A vote of this many stars or fewer counts as "not helpful" and asks for a reason. */
export const NEGATIVE_RATING_THRESHOLD = 2;

const feedbackBlock = (): HTMLElement | null => document.getElementById('pmf-rating-feedback');

const hideRatingFeedbackForm = (): void => {
  feedbackBlock()?.classList.add('d-none');
};

export const showRatingFeedbackForm = (): void => {
  const block = feedbackBlock();
  if (!block) {
    return;
  }

  block.classList.remove('d-none');
  block.focus();
};

export const handleRatingFeedback = (): void => {
  const form = document.getElementById('pmf-rating-feedback-form') as HTMLFormElement | null;
  if (!form) {
    return;
  }

  document.getElementById('pmf-rating-feedback-skip')?.addEventListener('click', (): void => {
    hideRatingFeedbackForm();
  });

  form.addEventListener('submit', async (event: Event): Promise<void> => {
    event.preventDefault();

    const reason = form.querySelector<HTMLInputElement>('input[name="rating-feedback-reason"]:checked');
    if (!reason) {
      return;
    }

    const faqId = (document.getElementById('voting-id') as HTMLInputElement).value;
    const language = (document.getElementById('voting-language') as HTMLInputElement).value;
    const comment = (document.getElementById('rating-feedback-comment') as HTMLTextAreaElement).value.trim();
    const csrfToken = (document.getElementById('csrf-token-rating-feedback') as HTMLInputElement).value;

    try {
      const response = await saveRatingFeedback(faqId, language, reason.value, comment, csrfToken);

      if (response.success) {
        pushNotification(response.success);
        hideRatingFeedbackForm();
      }

      if (response.error) {
        pushErrorNotification(response.error);
      }
    } catch (error) {
      pushErrorNotification((error as Error).message);
    }
  });
};
