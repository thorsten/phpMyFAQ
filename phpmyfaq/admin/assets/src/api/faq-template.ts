/**
 * Fetch data for FAQ templates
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
 * @since     2026-12-11
 */

import { fetchJson } from './fetch-wrapper';
import { ApiResponse } from '../interfaces';

const send = async (path: string, method: string, body: Record<string, unknown>): Promise<ApiResponse> => {
  return await fetchJson<ApiResponse>(`./api/faq-template/${path}`, {
    method: method,
    headers: {
      Accept: 'application/json, text/plain, */*',
      'Content-Type': 'application/json',
    },
    body: JSON.stringify(body),
  });
};

export const createFaqTemplate = async (name: string, content: string, csrfToken: string): Promise<ApiResponse> => {
  return await send('create', 'POST', { name, content, csrfToken });
};

export const updateFaqTemplate = async (
  id: number,
  name: string,
  content: string,
  csrfToken: string
): Promise<ApiResponse> => {
  return await send('update', 'PUT', { id, name, content, csrfToken });
};

export const deleteFaqTemplate = async (id: number, csrfToken: string): Promise<ApiResponse> => {
  return await send('delete', 'DELETE', { id, csrfToken });
};
