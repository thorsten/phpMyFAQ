import { describe, it, expect, vi, afterEach } from 'vitest';
import { advanceJob, discardJob, fetchJobProgress, retryJob, rotateWebCronToken, startBackup } from './jobs';
import * as fetchWrapperModule from './fetch-wrapper';

vi.mock('./fetch-wrapper', () => ({
  fetchJson: vi.fn(),
  fetchWrapper: vi.fn(),
}));

const jsonHeaders = { 'Content-Type': 'application/json' };

const jsonResponse = (body: unknown, status = 200): Response =>
  ({ ok: status >= 200 && status < 300, status, json: async () => body }) as Response;

describe('Jobs API', () => {
  afterEach(() => {
    vi.clearAllMocks();
  });

  it('advanceJob posts the CSRF token to the job', async () => {
    const progress = { status: 'continue', done: 2, total: 9 };
    vi.spyOn(fetchWrapperModule, 'fetchWrapper').mockResolvedValue(jsonResponse(progress));

    const result = await advanceJob(12, 'csrf-token');

    expect(fetchWrapperModule.fetchWrapper).toHaveBeenCalledWith('./api/jobs/12/advance', {
      method: 'POST',
      headers: jsonHeaders,
      body: JSON.stringify({ csrf: 'csrf-token' }),
    });
    expect(result).toEqual(progress);
  });

  it.each([401, 403])('advanceJob raises a fatal error on HTTP %i', async (status) => {
    vi.spyOn(fetchWrapperModule, 'fetchWrapper').mockResolvedValue(jsonResponse({ error: 'no' }, status));

    await expect(advanceJob(12, 'csrf-token')).rejects.toMatchObject({ fatal: true });
  });

  it('advanceJob raises a retryable error on a server error or an unusable body', async () => {
    vi.spyOn(fetchWrapperModule, 'fetchWrapper')
      .mockResolvedValueOnce(jsonResponse({ error: 'boom' }, 500))
      .mockResolvedValueOnce(jsonResponse({ unexpected: true }));

    await expect(advanceJob(12, 'csrf-token')).rejects.toMatchObject({ fatal: false });
    await expect(advanceJob(12, 'csrf-token')).rejects.toMatchObject({ fatal: false });
  });

  it('fetchJobProgress reads without a body', async () => {
    vi.spyOn(fetchWrapperModule, 'fetchJson').mockResolvedValue({ status: 'finished', done: 0, total: 0 });

    await fetchJobProgress(12);

    expect(fetchWrapperModule.fetchJson).toHaveBeenCalledWith('./api/jobs/12', {
      method: 'GET',
      headers: jsonHeaders,
    });
  });

  it('retryJob and discardJob address the job by id', async () => {
    vi.spyOn(fetchWrapperModule, 'fetchJson').mockResolvedValue({ success: true });

    await retryJob(7, 'csrf-token');
    await discardJob(7, 'csrf-token');

    expect(fetchWrapperModule.fetchJson).toHaveBeenNthCalledWith(1, './api/jobs/7/retry', {
      method: 'POST',
      headers: jsonHeaders,
      body: JSON.stringify({ csrf: 'csrf-token' }),
    });
    expect(fetchWrapperModule.fetchJson).toHaveBeenNthCalledWith(2, './api/jobs/7', {
      method: 'DELETE',
      headers: jsonHeaders,
      body: JSON.stringify({ csrf: 'csrf-token' }),
    });
  });

  it('rotateWebCronToken returns the new token', async () => {
    vi.spyOn(fetchWrapperModule, 'fetchJson').mockResolvedValue({ token: 'abc' });

    expect(await rotateWebCronToken('csrf-token')).toEqual({ token: 'abc' });
    expect(fetchWrapperModule.fetchJson).toHaveBeenCalledWith('./api/jobs/web-cron-token', {
      method: 'POST',
      headers: jsonHeaders,
      body: JSON.stringify({ csrf: 'csrf-token' }),
    });
  });

  it('startBackup sends the type', async () => {
    vi.spyOn(fetchWrapperModule, 'fetchJson').mockResolvedValue({ jobId: 3, token: 'abc' });

    await startBackup('logs', 'csrf-token');

    expect(fetchWrapperModule.fetchJson).toHaveBeenCalledWith('./api/backup/start', {
      method: 'POST',
      headers: jsonHeaders,
      body: JSON.stringify({ csrf: 'csrf-token', type: 'logs' }),
    });
  });
});
