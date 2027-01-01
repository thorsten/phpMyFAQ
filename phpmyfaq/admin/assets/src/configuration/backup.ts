/**
 * Backup page: creates backups as background jobs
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

import { startBackup } from '../api/jobs';
import { driveJob, renderProgress } from '../utils/drive-job';

let running = false;

const setControlsDisabled = (disabled: boolean): void => {
  document.querySelectorAll<HTMLAnchorElement>('.pmf-backup-start').forEach((link) => {
    link.classList.toggle('disabled', disabled);
    if (disabled) {
      link.setAttribute('aria-disabled', 'true');
      return;
    }
    link.removeAttribute('aria-disabled');
  });
};

const runBackup = async (type: 'content' | 'logs', area: HTMLElement): Promise<void> => {
  const csrf = area.dataset.pmfCsrf ?? '';
  const status = document.getElementById('pmf-backup-status') as HTMLElement;
  const bar = document.getElementById('pmf-backup-progress-bar') as HTMLElement;
  const download = document.getElementById('pmf-backup-download') as HTMLAnchorElement;
  const showFailure = (): void => {
    status.textContent = status.dataset.pmfFailed ?? '';
    bar.classList.add('bg-danger');
  };

  if (running) {
    return;
  }

  running = true;
  setControlsDisabled(true);
  status.textContent = status.dataset.pmfInProgress ?? status.textContent;
  area.classList.remove('d-none');
  download.classList.add('d-none');
  bar.classList.remove('bg-danger');
  bar.style.width = '0%';

  try {
    const { jobId, token } = await startBackup(type, csrf);
    if (typeof jobId !== 'number' || typeof token !== 'string') {
      showFailure();
      return;
    }

    const result = await driveJob(jobId, csrf, (progress) => renderProgress(bar, progress));
    if (result === 'stopped') {
      return;
    }

    if (result === 'failed') {
      showFailure();
      return;
    }

    status.textContent = status.dataset.pmfReady ?? '';
    download.href = `./backup/download/${encodeURIComponent(token)}`;
    download.classList.remove('d-none');
    download.focus();
  } catch {
    showFailure();
  } finally {
    running = false;
    setControlsDisabled(false);
  }
};

export const handleBackup = (): void => {
  running = false;
  const area = document.getElementById('pmf-backup-progress');
  if (!area) {
    return;
  }

  document.querySelectorAll<HTMLAnchorElement>('.pmf-backup-start').forEach((link) => {
    link.addEventListener('click', (event) => {
      event.preventDefault();
      const type = link.dataset.pmfBackupType === 'logs' ? 'logs' : 'content';
      void runBackup(type, area);
    });
  });
};
