/**
 * Drives a queued job from the browser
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

import { advanceJob, JobProgress } from '../api/jobs';
import { JobRequestError } from '../api/job-request-error';

export interface DriveJobOptions {
  pauseMs?: number;
  maxConsecutiveErrors?: number;
  /** Give up when neither the status nor the done counter changed for this long. */
  stallTimeoutMs?: number;
  wait?: (ms: number) => Promise<void>;
  /** Current time in milliseconds; injected by tests. */
  now?: () => number;
}

/** 'stopped' means the page was left before the job ended; the job itself goes on. */
export type DriveJobResult = 'finished' | 'failed' | 'stopped';

const sleep = (ms: number): Promise<void> => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * Pushes a queued job forward chunk by chunk until it has finished or failed.
 * A running worker may process the same job; the server decides who runs each chunk.
 * A job whose progress stands still for stallTimeoutMs counts as failed, and leaving the page stops the loop.
 */
export const driveJob = async (
  jobId: number,
  csrf: string,
  onProgress: (progress: JobProgress) => void,
  options: DriveJobOptions = {}
): Promise<DriveJobResult> => {
  const pauseMs = options.pauseMs ?? 500;
  const maxConsecutiveErrors = options.maxConsecutiveErrors ?? 5;
  const stallTimeoutMs = options.stallTimeoutMs ?? 120000;
  const wait = options.wait ?? sleep;
  const now = options.now ?? Date.now;
  let consecutiveErrors = 0;
  let lastStatus: string | null = null;
  let lastDone: number | null = null;
  let lastChangeAt = now();
  let pageLeft = false;
  const onPageHide = (): void => {
    pageLeft = true;
  };

  window.addEventListener('pagehide', onPageHide);

  try {
    for (;;) {
      if (pageLeft) {
        return 'stopped';
      }

      let progress: JobProgress;
      try {
        progress = await advanceJob(jobId, csrf);
        consecutiveErrors = 0;
      } catch (error) {
        consecutiveErrors += 1;
        if ((error instanceof JobRequestError && error.fatal) || consecutiveErrors >= maxConsecutiveErrors) {
          throw error;
        }

        await wait(pauseMs);
        continue;
      }

      onProgress(progress);

      if (progress.status === 'finished' || progress.status === 'failed') {
        return progress.status;
      }

      if (progress.status !== lastStatus || progress.done !== lastDone) {
        lastStatus = progress.status;
        lastDone = progress.done;
        lastChangeAt = now();
      } else if (now() - lastChangeAt >= stallTimeoutMs) {
        return 'failed';
      }

      await wait(pauseMs);
    }
  } finally {
    window.removeEventListener('pagehide', onPageHide);
  }
};

export const renderProgress = (bar: HTMLElement, progress: JobProgress): void => {
  let percent = 0;
  if (progress.status === 'finished') {
    percent = 100;
  } else if (progress.total > 0) {
    percent = Math.min(100, Math.round((progress.done / progress.total) * 100));
  }

  bar.style.width = `${percent}%`;
  bar.setAttribute('aria-valuenow', String(percent));
  bar.textContent = `${percent}%`;
};
