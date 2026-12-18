/**
 * phpMyFAQ push notifications based on Bootstrap Toasts.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-01-04
 */

import { Toast } from 'bootstrap';

const showToast = (toastId: string, messageId: string, message: string): void => {
  const toast = document.getElementById(toastId) as HTMLElement | null;
  const notificationMessage = document.getElementById(messageId) as HTMLElement | null;

  if (toast && notificationMessage) {
    const notification = Toast.getOrCreateInstance(toast);
    if (message) {
      notificationMessage.innerText = message;
    }
    notification.show();
  }
};

export const pushNotification = (message: string): void => {
  showToast('pmf-notification', 'pmf-notification-message', message);
};

export const pushErrorNotification = (message: string): void => {
  showToast('pmf-notification-error', 'pmf-notification-error-message', message);
};

export const pushWarningNotification = (message: string): void => {
  showToast('pmf-notification-warning', 'pmf-notification-warning-message', message);
};
