import { describe, it, expect, vi, afterEach } from 'vitest';
import { driveJob, renderProgress } from './drive-job';
import * as jobsApi from '../api/jobs';
import { JobRequestError } from '../api/job-request-error';
import type { JobProgress } from '../api/jobs';

vi.mock('../api/jobs', () => ({
  advanceJob: vi.fn(),
}));

const noWait = (): Promise<void> => Promise.resolve();

describe('driveJob', () => {
  afterEach(() => {
    vi.resetAllMocks();
  });

  it('advances until the job has finished and reports every step', async () => {
    const steps: JobProgress[] = [
      { status: 'continue', done: 1, total: 3 },
      { status: 'continue', done: 2, total: 3 },
      { status: 'finished', done: 0, total: 0 },
    ];
    const advance = vi.spyOn(jobsApi, 'advanceJob');
    steps.forEach((step) => advance.mockResolvedValueOnce(step));
    const seen: JobProgress[] = [];

    const result = await driveJob(5, 'csrf', (progress) => seen.push(progress), { wait: noWait });

    expect(result).toBe('finished');
    expect(advance).toHaveBeenCalledTimes(3);
    expect(advance).toHaveBeenCalledWith(5, 'csrf');
    expect(seen).toEqual(steps);
  });

  it('stops when the job has failed', async () => {
    vi.spyOn(jobsApi, 'advanceJob').mockResolvedValue({ status: 'failed', done: 1, total: 3 });

    expect(await driveJob(5, 'csrf', () => undefined, { wait: noWait })).toBe('failed');
    expect(jobsApi.advanceJob).toHaveBeenCalledTimes(1);
  });

  it('keeps going while the job waits for a retry', async () => {
    vi.spyOn(jobsApi, 'advanceJob')
      .mockResolvedValueOnce({ status: 'retry', done: 0, total: 0 })
      .mockResolvedValueOnce({ status: 'finished', done: 0, total: 0 });

    expect(await driveJob(5, 'csrf', () => undefined, { wait: noWait })).toBe('finished');
  });

  it('survives a few network errors', async () => {
    vi.spyOn(jobsApi, 'advanceJob')
      .mockRejectedValueOnce(new Error('offline'))
      .mockRejectedValueOnce(new Error('offline'))
      .mockResolvedValueOnce({ status: 'finished', done: 0, total: 0 });

    expect(await driveJob(5, 'csrf', () => undefined, { wait: noWait, maxConsecutiveErrors: 3 })).toBe('finished');
  });

  it('gives up after too many network errors in a row', async () => {
    vi.spyOn(jobsApi, 'advanceJob').mockRejectedValue(new Error('offline'));

    await expect(driveJob(5, 'csrf', () => undefined, { wait: noWait, maxConsecutiveErrors: 3 })).rejects.toThrow(
      'offline'
    );
    expect(jobsApi.advanceJob).toHaveBeenCalledTimes(3);
  });

  it('stops at once when the server refuses the request', async () => {
    vi.spyOn(jobsApi, 'advanceJob').mockRejectedValue(new JobRequestError('forbidden', true));

    await expect(driveJob(5, 'csrf', () => undefined, { wait: noWait, maxConsecutiveErrors: 3 })).rejects.toThrow(
      'forbidden'
    );
    expect(jobsApi.advanceJob).toHaveBeenCalledTimes(1);
  });

  it('waits between steps', async () => {
    vi.spyOn(jobsApi, 'advanceJob')
      .mockResolvedValueOnce({ status: 'continue', done: 1, total: 2 })
      .mockResolvedValueOnce({ status: 'finished', done: 0, total: 0 });
    const wait = vi.fn(noWait);

    await driveJob(5, 'csrf', () => undefined, { wait, pauseMs: 250 });

    expect(wait).toHaveBeenCalledTimes(1);
    expect(wait).toHaveBeenCalledWith(250);
  });
});

describe('renderProgress', () => {
  const bar = (): HTMLElement => {
    const element = document.createElement('div');
    element.setAttribute('role', 'progressbar');
    return element;
  };

  it('shows the percentage and exposes it to assistive technology', () => {
    const element = bar();

    renderProgress(element, { status: 'continue', done: 1, total: 4 });

    expect(element.style.width).toBe('25%');
    expect(element.getAttribute('aria-valuenow')).toBe('25');
    expect(element.textContent).toBe('25%');
  });

  it('shows 100 % when finished, whatever the counters say', () => {
    const element = bar();

    renderProgress(element, { status: 'finished', done: 0, total: 0 });

    expect(element.style.width).toBe('100%');
  });

  it('shows 0 % while the total is unknown', () => {
    const element = bar();

    renderProgress(element, { status: 'continue', done: 0, total: 0 });

    expect(element.style.width).toBe('0%');
  });
});
