/**
 * API functions for sticky FAQs management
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
 * @since     2026-01-18
 */

import { fetchJson, fetchWrapper } from './fetch-wrapper';

export interface StickyOrderResponse {
  success?: string;
  error?: string;
}

export interface RemoveStickyResponse {
  success?: string;
  error?: string;
}

/**
 * Update the order of sticky FAQs
 *
 * Resolves with the answer of the server, which carries `success` when the order was stored
 * and is a refusal otherwise. Rejects when it is unknown whether the order was stored: the
 * request failed, the server answered with a 5xx status, or the answer cannot be read.
 *
 * @param faqIds Array of FAQ IDs in the new order
 * @param csrf CSRF token
 * @returns Promise with the API response
 */
export const updateStickyFaqsOrder = async (faqIds: string[], csrf: string): Promise<StickyOrderResponse> => {
  const response = await fetchWrapper('./api/faqs/sticky/order', {
    method: 'POST',
    headers: {
      Accept: 'application/json, text/plain, */*',
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      faqIds,
      csrf,
    }),
  });

  if (response.status >= 500) {
    throw new Error(response.statusText || 'The server failed to save the order.');
  }

  try {
    return (await response.json()) as StickyOrderResponse;
  } catch {
    throw new Error('The server sent an unreadable answer.');
  }
};

/**
 * Remove a sticky FAQ
 * @param faqId FAQ ID to remove from sticky
 * @param categoryId Category ID
 * @param csrfToken CSRF token
 * @param lang Language code
 * @returns Promise with the API response
 */
export const removeStickyFaq = async (
  faqId: string,
  categoryId: string,
  csrfToken: string,
  lang: string
): Promise<RemoveStickyResponse> => {
  return (await fetchJson('./api/faq/sticky', {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-PMF-CSRF-Token': csrfToken,
      'X-Requested-With': 'XMLHttpRequest',
    },
    body: JSON.stringify({
      csrf: csrfToken,
      categoryId: categoryId,
      faqIds: [faqId],
      faqLanguage: lang,
      checked: false,
    }),
  })) as RemoveStickyResponse;
};
