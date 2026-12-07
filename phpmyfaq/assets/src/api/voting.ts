/**
 * Private Voting API functionality
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-03-09
 */

import { ApiResponse } from '../interfaces';
import { parseJsonResponse } from './response';

export const saveVoting = async (
  votingId: string,
  votingLanguage: string,
  selectedIndex: number,
  csrfToken: string
): Promise<ApiResponse> => {
  const response: Response = await fetch('api/voting', {
    method: 'POST',
    cache: 'no-cache',
    headers: {
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      id: votingId,
      lang: votingLanguage,
      value: selectedIndex,
      csrfToken: csrfToken,
    }),
    redirect: 'follow',
    referrerPolicy: 'no-referrer',
  });

  return await parseJsonResponse(response);
};

export const saveRatingFeedback = async (
  faqId: string,
  language: string,
  reason: string,
  comment: string,
  csrfToken: string
): Promise<ApiResponse> => {
  const response: Response = await fetch('api/voting/feedback', {
    method: 'POST',
    cache: 'no-cache',
    headers: {
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      id: faqId,
      lang: language,
      reason: reason,
      comment: comment,
      csrfToken: csrfToken,
    }),
    redirect: 'follow',
    referrerPolicy: 'no-referrer',
  });

  return await parseJsonResponse(response);
};
