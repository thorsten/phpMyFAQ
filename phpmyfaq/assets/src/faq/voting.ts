/**
 * FAQ voting function
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2023-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2023-03-20
 */

import { pushErrorNotification, pushNotification } from '../utils';
import { saveVoting } from '../api';
import { NEGATIVE_RATING_THRESHOLD, showRatingFeedbackForm } from './rating-feedback';

export const handleUserVoting = (): void => {
  const votingForm = document.querySelector('.pmf-voting-form') as HTMLFormElement | null;

  if (votingForm) {
    const ratings = document.querySelector('#rating span') as HTMLElement | null;

    if (ratings) {
      const rating = parseInt(ratings.getAttribute('data-rating') || '0', 10);
      const stars = Array.from(votingForm.querySelectorAll('.pmf-voting-star')) as HTMLElement[];

      stars.forEach((star, index) => {
        if (index < rating) {
          star.classList.add('selected');
        } else {
          star.classList.remove('selected');
        }
      });
    }

    votingForm.addEventListener(
      'submit',
      async (event: Event) => {
        event.preventDefault();

        // Safari does not focus a button on click, so the clicked star is the submitter, not the active element.
        const submitter = (event as SubmitEvent).submitter ?? document.activeElement;
        const selectedButton =
          submitter instanceof HTMLElement ? submitter.closest<HTMLElement>('.pmf-voting-star') : null;
        if (!selectedButton || !votingForm.contains(selectedButton)) {
          return;
        }

        const selectedIndex = parseInt(selectedButton.getAttribute('data-star') || '0', 10);
        const stars = Array.from(
          (event.target as HTMLFormElement).querySelectorAll('.pmf-voting-star')
        ) as HTMLElement[];

        stars.forEach((star, index) => {
          if (index < selectedIndex) {
            star.classList.add('selected');
          } else {
            star.classList.remove('selected');
          }
        });

        const previousRating = (event.target as HTMLFormElement).querySelector(
          '.star[aria-pressed="true"]'
        ) as HTMLElement | null;
        if (previousRating) {
          previousRating.removeAttribute('aria-pressed');
        }

        selectedButton.setAttribute('aria-pressed', 'true');

        // Save to backend
        const votingId: string = (document.getElementById('voting-id') as HTMLInputElement).value;
        const votingLanguage: string = (document.getElementById('voting-language') as HTMLInputElement).value;
        const csrfToken: string = (document.getElementById('csrf-token-voting') as HTMLInputElement).value;

        try {
          const response = await saveVoting(votingId, votingLanguage, selectedIndex, csrfToken);

          if (response.success) {
            pushNotification(response.success);

            // The server knows whether it would still accept feedback for this FAQ in this session.
            if (selectedIndex <= NEGATIVE_RATING_THRESHOLD && response.feedbackEligible === true) {
              showRatingFeedbackForm();
            }
          }

          if (response.error) {
            pushErrorNotification(response.error);
          }
        } catch (error) {
          pushErrorNotification((error as Error).message);
        }
      },
      false
    );
  }
};

const highlightStars = (event: Event): void => {
  const star = (event.target as HTMLElement).closest('.pmf-voting-star') as HTMLElement | null;
  const form = (event.target as HTMLElement).closest('.pmf-voting-form') as HTMLFormElement | null;

  if (!star || !form) {
    return;
  }

  const selectedIndex = parseInt(star.getAttribute('data-star') || '0', 10);
  const stars = Array.from(form.querySelectorAll('.pmf-voting-star')) as HTMLElement[];

  stars.forEach((star, index) => {
    if (index < selectedIndex) {
      star.classList.add('selected');
    } else {
      star.classList.remove('selected');
    }
  });
};

const resetSelected = (event: Event): void => {
  if (!(event.target as HTMLElement).closest) {
    return;
  }

  const form = (event.target as HTMLElement).closest('.rating') as HTMLFormElement | null;
  if (!form) {
    return;
  }

  const stars = Array.from(form.querySelectorAll('.pmf-voting-star')) as HTMLElement[];
  const clickedButton = form.querySelector('.star[aria-pressed="true"]') as HTMLElement | null;
  const selectedIndex = clickedButton ? parseInt(clickedButton.getAttribute('data-star') || '0', 10) : 0;

  stars.forEach((star, index) => {
    if (index < selectedIndex) {
      star.classList.add('selected');
    } else {
      star.classList.remove('selected');
    }
  });
};

document.addEventListener('mouseover', highlightStars, false);
document.addEventListener('focus', highlightStars, true);
document.addEventListener('mouseleave', resetSelected, true);
document.addEventListener('blur', resetSelected, true);
