/**
 * Copies the embed snippet of the widget
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   http://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-17
 */

import { pushErrorNotification, pushNotification } from '../../../../assets/src/utils';

/**
 * The tab is loaded on demand, so the listener sits on the document.
 */
export const handleWidgetSnippetCopy = (): void => {
  document.addEventListener('click', async (event: MouseEvent): Promise<void> => {
    const button = (event.target as Element | null)?.closest<HTMLButtonElement>('#pmf-widget-snippet-copy');
    const snippet = document.querySelector<HTMLInputElement>('#pmf-widget-snippet');
    if (!button || !snippet) {
      return;
    }

    try {
      // navigator.clipboard is undefined outside a secure context, and writeText rejects without permission
      await navigator.clipboard.writeText(snippet.value);
    } catch {
      snippet.select();
      pushErrorNotification(button.dataset.pmfCopyFailedMessage ?? '');
      return;
    }

    pushNotification(button.dataset.pmfCopiedMessage ?? '');
  });
};
