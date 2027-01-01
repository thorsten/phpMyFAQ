/**
 * Background jobs page: retry, discard and rotate the web cron token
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
 * @since     2026-12-06
 */

import { discardJob, retryJob, rotateWebCronToken } from '../api/jobs';
import { pushErrorNotification, pushNotification } from '../../../../assets/src/utils';

type RowAction = (jobId: number, csrf: string) => Promise<{ success?: boolean; error?: string }>;

const firstActionButton = (row: Element | null | undefined): HTMLElement | null =>
  row?.querySelector<HTMLElement>('button') ?? null;

/**
 * Removes a failed-job row and moves keyboard focus on deliberately: to the next row, else the
 * previous one, else the empty-state text (the table is hidden then).
 */
const removeRow = (root: HTMLElement, row: Element | null): void => {
  if (!row) {
    return;
  }

  const target = firstActionButton(row.nextElementSibling) ?? firstActionButton(row.previousElementSibling);
  row.remove();

  if (target) {
    target.focus();
    return;
  }

  root.querySelector('#pmf-jobs-failed')?.closest('.table-responsive')?.classList.add('d-none');
  const empty = document.getElementById('pmf-jobs-no-failed');
  if (empty) {
    empty.textContent = empty.dataset.pmfEmptyText ?? '';
    empty.focus();
  }
};

const bindRowAction = (
  root: HTMLElement,
  selector: string,
  action: RowAction,
  confirmMessage: string | undefined,
  successMessage: string,
  showFailure: () => void,
  hideFailure: () => void
): void => {
  root.querySelectorAll<HTMLButtonElement>(selector).forEach((button) => {
    button.addEventListener('click', async () => {
      if (button.disabled) {
        return;
      }

      if (confirmMessage !== undefined && !window.confirm(confirmMessage)) {
        return;
      }

      const jobId = Number(button.dataset.pmfJobId);
      const row = root.querySelector(`tr[data-pmf-job-id="${jobId}"]`);
      const rowButtons = row?.querySelectorAll<HTMLButtonElement>('button') ?? [button];
      rowButtons.forEach((rowButton) => (rowButton.disabled = true));

      try {
        const result = await action(jobId, root.dataset.pmfCsrf ?? '');
        if (result?.success !== true) {
          showFailure();
          rowButtons.forEach((rowButton) => (rowButton.disabled = false));
          return;
        }

        removeRow(root, row);
        hideFailure();
        pushNotification(successMessage);
      } catch {
        showFailure();
        rowButtons.forEach((rowButton) => (rowButton.disabled = false));
      }
    });
  });
};

export const handleJobs = (): void => {
  const root = document.getElementById('pmf-jobs');
  if (!root) {
    return;
  }

  const alert = document.getElementById('pmf-jobs-alert') as HTMLElement;
  const showFailure = (): void => {
    const message = root.dataset.pmfActionFailed ?? '';
    alert.textContent = message;
    alert.classList.remove('d-none');
    pushErrorNotification(message);
  };
  const hideFailure = (): void => {
    alert.textContent = '';
    alert.classList.add('d-none');
  };

  bindRowAction(root, '.pmf-job-retry', retryJob, undefined, root.dataset.pmfRetried ?? '', showFailure, hideFailure);
  bindRowAction(
    root,
    '.pmf-job-discard',
    discardJob,
    root.dataset.pmfConfirmDiscard ?? '',
    root.dataset.pmfDiscarded ?? '',
    showFailure,
    hideFailure
  );

  const rotateButton = document.getElementById('pmf-jobs-rotate-token') as HTMLButtonElement | null;
  rotateButton?.addEventListener('click', async () => {
    if (rotateButton.disabled || !window.confirm(root.dataset.pmfConfirmRotate ?? '')) {
      return;
    }

    const input = document.getElementById('pmf-jobs-web-cron-url') as HTMLInputElement;
    rotateButton.disabled = true;

    try {
      const { token } = await rotateWebCronToken(root.dataset.pmfCsrf ?? '');
      if (typeof token !== 'string' || token === '') {
        showFailure();
        return;
      }

      hideFailure();
      input.value = `${input.dataset.pmfUrlPrefix ?? ''}${token}`;
      input.focus();
      input.select();
      pushNotification(root.dataset.pmfTokenRotated ?? '');
    } catch {
      showFailure();
    } finally {
      rotateButton.disabled = false;
    }
  });
};
