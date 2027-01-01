/**
 * Content gap handling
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

import { clearContentGaps } from '../api';
import { pushErrorNotification, pushNotification } from '../../../../assets/src/utils';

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
        pushNotification(response.success);

        // The lowest-rated list keeps its vote data, so the server renders the page again
        setTimeout((): void => {
          window.location.reload();
        }, 2000);
      } else if (response.error) {
        pushErrorNotification(response.error);
      }
    } catch (error) {
      pushErrorNotification((error as Error).message);
    }
  });
};
