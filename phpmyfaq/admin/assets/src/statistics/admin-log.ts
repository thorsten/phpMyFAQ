/**
 * Handle admin log management
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   http://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-04-21
 */

import { deleteAdminLog } from '../api';
import { escape, pushErrorNotification, pushNotification } from '../../../../assets/src/utils';

export const handleExportAdminLog = (): void => {
  const buttonExportAdminLog = document.getElementById('pmf-export-admin-log') as HTMLButtonElement | null;

  if (buttonExportAdminLog) {
    buttonExportAdminLog.addEventListener('click', async (event: Event): Promise<void> => {
      event.preventDefault();
      const target = event.currentTarget as HTMLElement;
      const csrf = target.getAttribute('data-pmf-csrf');

      if (!csrf) {
        pushErrorNotification('Missing CSRF token');
        return;
      }

      try {
        const response = await fetch('./api/statistics/admin-log/export', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
          },
          body: JSON.stringify({ csrf }),
        });

        if (response.ok) {
          const blob = await response.blob();
          const url = window.URL.createObjectURL(blob);
          const contentDisposition = response.headers.get('Content-Disposition');
          const filename = contentDisposition
            ? contentDisposition.split('filename=')[1]?.replace(/"/g, '')
            : 'admin-log-export.csv';

          const a = document.createElement('a');
          a.href = url;
          a.download = filename;
          document.body.appendChild(a);
          a.click();
          document.body.removeChild(a);
          window.URL.revokeObjectURL(url);

          pushNotification('Admin log exported successfully');
        } else {
          const errorData = await response.json();
          pushErrorNotification(errorData.error || 'Export failed');
        }
      } catch (error) {
        pushErrorNotification('Export error: ' + error);
      }
    });
  }
};

export const handleVerifyAdminLog = async (): Promise<void> => {
  const verifyButton = document.getElementById('pmf-button-verify-admin-log') as HTMLButtonElement;
  const resultContainer = document.getElementById('pmf-admin-log-verification-result') as HTMLDivElement;

  if (!verifyButton || !resultContainer) {
    return;
  }

  verifyButton.addEventListener('click', async (event: Event) => {
    event.preventDefault();

    // The label is rendered by the template in the admin's language; it is restored as it was.
    const buttonLabel = verifyButton.innerHTML;

    verifyButton.disabled = true;
    verifyButton.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Checking...';

    resultContainer.classList.add('d-none');

    try {
      const csrfToken = verifyButton.dataset.pmfCsrf;

      if (!csrfToken) {
        throw new Error('CSRF Token not found');
      }

      const response = await fetch('./api/statistics/admin-log/verify', {
        method: 'GET',
        headers: { Accept: 'application/json', 'X-CSRF-Token': csrfToken },
      });

      const data = await response.json();

      resultContainer.classList.remove('d-none');

      if (data.success && data.verification.valid) {
        resultContainer.className = 'alert alert-success';
        resultContainer.innerHTML = `
          <i class="bi bi-check-circle-fill"></i>
          <strong>Integrity verified</strong>
          <p class="mb-0">${data.verification.verified} of ${data.verification.total} entries successfully checked.</p>
        `;
      } else if (data.success && !data.verification.valid) {
        const errors = data.verification.errors.map((err: string) => `<li>${escape(err)}</li>`).join('');
        resultContainer.className = 'alert alert-danger';
        resultContainer.innerHTML = `
          <i class="bi bi-exclamation-triangle-fill"></i>
          <strong>Manipulation detected!</strong>
          <p>${data.verification.verified} verified, ${data.verification.failed} failed</p>
          <ul>${errors}</ul>
        `;
      } else {
        resultContainer.className = 'alert alert-warning';
        resultContainer.textContent = data.error || 'Verification failed';
      }
    } catch (error) {
      resultContainer.classList.remove('d-none');
      resultContainer.className = 'alert alert-danger';
      resultContainer.textContent = `Error: ${error instanceof Error ? error.message : 'Network error'}`;
    } finally {
      verifyButton.disabled = false;
      verifyButton.innerHTML = buttonLabel;
    }
  });
};

export const handleDeleteAdminLog = (): void => {
  const buttonDeleteAdminLog = document.getElementById('pmf-delete-admin-log') as HTMLButtonElement | null;

  if (buttonDeleteAdminLog) {
    buttonDeleteAdminLog.addEventListener('click', async (event: Event): Promise<void> => {
      event.preventDefault();
      const target = event.currentTarget as HTMLElement;
      const csrf = target.getAttribute('data-pmf-csrf');

      if (!csrf) {
        pushErrorNotification('Missing CSRF token');
        return;
      }

      const response = await deleteAdminLog(csrf);

      if (response.success) {
        pushNotification(response.success);
      } else if (response.error) {
        pushErrorNotification(response.error);
      }
    });
  }
};
