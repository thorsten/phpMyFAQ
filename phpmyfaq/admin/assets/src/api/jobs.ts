/**
 * Admin API client for queued jobs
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

import { fetchJson, fetchWrapper } from './fetch-wrapper';
import { JobRequestError } from './job-request-error';

export interface JobProgress {
  status: 'finished' | 'continue' | 'retry' | 'failed';
  done: number;
  total: number;
}

const jsonHeaders = { 'Content-Type': 'application/json' };

const send = async <T>(url: string, method: 'POST' | 'DELETE', body: Record<string, string>): Promise<T> => {
  return await fetchJson<T>(url, { method, headers: jsonHeaders, body: JSON.stringify(body) });
};

const isJobProgress = (value: unknown): value is JobProgress => {
  const status = (value as Partial<JobProgress> | null)?.status;
  return status === 'finished' || status === 'continue' || status === 'retry' || status === 'failed';
};

/**
 * Advances a job by one chunk. Unlike the other calls it inspects the HTTP status:
 * a driver loop must stop at once on 401/403 and must not mistake an error body for progress.
 */
export const advanceJob = async (jobId: number, csrf: string): Promise<JobProgress> => {
  const response = await fetchWrapper(`./api/jobs/${jobId}/advance`, {
    method: 'POST',
    headers: jsonHeaders,
    body: JSON.stringify({ csrf }),
  });

  if (response.status === 401 || response.status === 403) {
    throw new JobRequestError(`Not allowed to advance job ${jobId} (HTTP ${response.status})`, true);
  }

  const body: unknown = await response.json().catch(() => null);
  if (!response.ok || !isJobProgress(body)) {
    throw new JobRequestError(`Job ${jobId} could not be advanced (HTTP ${response.status})`, false);
  }

  return body;
};

export const fetchJobProgress = async (jobId: number): Promise<JobProgress> => {
  return await fetchJson<JobProgress>(`./api/jobs/${jobId}`, { method: 'GET', headers: jsonHeaders });
};

export const retryJob = async (jobId: number, csrf: string): Promise<{ success: boolean }> => {
  return await send<{ success: boolean }>(`./api/jobs/${jobId}/retry`, 'POST', { csrf });
};

export const discardJob = async (jobId: number, csrf: string): Promise<{ success: boolean }> => {
  return await send<{ success: boolean }>(`./api/jobs/${jobId}`, 'DELETE', { csrf });
};

export const rotateWebCronToken = async (csrf: string): Promise<{ token: string }> => {
  return await send<{ token: string }>('./api/jobs/web-cron-token', 'POST', { csrf });
};

export const startBackup = async (
  type: 'content' | 'logs',
  csrf: string
): Promise<{ jobId: number; token: string }> => {
  return await send<{ jobId: number; token: string }>('./api/backup/start', 'POST', { csrf, type });
};
