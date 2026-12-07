/**
 * Content gap handling
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-07
 */

import { clearContentGaps } from '../api';
import { pushErrorNotification, pushNotification } from '../../../../assets/src/utils';

const TABLE_IDS = ['pmf-table-zero-result-searches', 'pmf-table-low-rated-faqs'];

export const handleClearContentGaps = (): void => {
  const button = document.getElementById('pmf-button-clear-content-gaps') as HTMLButtonElement | null;
  if (!button) {
    return;
  }

  button.addEventListener('click', async (event: Event): Promise<void> => {
    event.preventDefault();

    const csrfToken = button.getAttribute('data-pmf-csrf-token');
    if (!csrfToken) {
      pushErrorNotification('Missing CSRF token');
      return;
    }

    if (!confirm(button.getAttribute('data-pmf-confirm') ?? '')) {
      return;
    }

    try {
      const response = await clearContentGaps(csrfToken);

      if (response.success) {
        TABLE_IDS.forEach((id: string): void => document.getElementById(id)?.remove());
        pushNotification(response.success);
      } else if (response.error) {
        pushErrorNotification(response.error);
      }
    } catch (error) {
      pushErrorNotification((error as Error).message);
    }
  });
};
