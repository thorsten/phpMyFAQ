/**
 * Drives a queued job from the browser
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   http://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-06
 */

import { advanceJob, JobProgress } from '../api/jobs';
import { JobRequestError } from '../api/job-request-error';

export interface DriveJobOptions {
  pauseMs?: number;
  maxConsecutiveErrors?: number;
  wait?: (ms: number) => Promise<void>;
}

const sleep = (ms: number): Promise<void> => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * Pushes a queued job forward chunk by chunk until it has finished or failed.
 * A running worker may process the same job; the server decides who runs each chunk.
 */
export const driveJob = async (
  jobId: number,
  csrf: string,
  onProgress: (progress: JobProgress) => void,
  options: DriveJobOptions = {}
): Promise<'finished' | 'failed'> => {
  const pauseMs = options.pauseMs ?? 500;
  const maxConsecutiveErrors = options.maxConsecutiveErrors ?? 5;
  const wait = options.wait ?? sleep;
  let consecutiveErrors = 0;

  for (;;) {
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

    await wait(pauseMs);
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
