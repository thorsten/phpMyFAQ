/**
 * Fetch data for plugin management
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   http://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

import { fetchJson } from './fetch-wrapper';
import { PluginResponse, PluginTransition } from '../interfaces';

const headers = {
  Accept: 'application/json, text/plain, */*',
  'Content-Type': 'application/json',
};

export const transitionPlugin = async (
  transition: PluginTransition,
  name: string,
  csrfToken: string
): Promise<PluginResponse> => {
  return await fetchJson<PluginResponse>(`./api/plugin/${transition}`, {
    method: 'POST',
    headers,
    body: JSON.stringify({ csrf: csrfToken, name: name }),
  });
};

export const savePluginSettings = async (
  name: string,
  values: Record<string, string>,
  csrfToken: string
): Promise<PluginResponse> => {
  return await fetchJson<PluginResponse>('./api/plugin/settings', {
    method: 'POST',
    headers,
    body: JSON.stringify({ csrf: csrfToken, name: name, values: values }),
  });
};
