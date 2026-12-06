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

  it('gives up when the job stands still for the stall timeout', async () => {
    vi.spyOn(jobsApi, 'advanceJob').mockResolvedValue({ status: 'continue', done: 3, total: 4 });
    let clock = 0;
    const wait = vi.fn((ms: number): Promise<void> => {
      clock += ms;
      return Promise.resolve();
    });

    const result = await driveJob(5, 'csrf', () => undefined, {
      wait,
      pauseMs: 500,
      stallTimeoutMs: 120000,
      now: () => clock,
    });

    expect(result).toBe('failed');
    expect(clock).toBe(120000);
    expect(jobsApi.advanceJob).toHaveBeenCalledTimes(241);
  });

  it('counts the time of failed requests towards the stall timeout', async () => {
    const advance = vi.spyOn(jobsApi, 'advanceJob');
    advance.mockResolvedValueOnce({ status: 'continue', done: 3, total: 4 });
    advance.mockRejectedValueOnce(new Error('500'));
    advance.mockResolvedValue({ status: 'continue', done: 3, total: 4 });
    let clock = 0;
    const wait = (ms: number): Promise<void> => {
      clock += ms;
      return Promise.resolve();
    };

    const result = await driveJob(5, 'csrf', () => undefined, {
      wait,
      pauseMs: 60000,
      stallTimeoutMs: 120000,
      now: () => clock,
    });

    expect(result).toBe('failed');
    expect(clock).toBe(120000);
  });

  it('keeps driving a job that progresses slowly', async () => {
    const advance = vi.spyOn(jobsApi, 'advanceJob');
    for (let done = 1; done <= 5; done += 1) {
      advance.mockResolvedValueOnce({ status: 'continue', done, total: 6 });
    }
    advance.mockResolvedValueOnce({ status: 'finished', done: 0, total: 0 });
    let clock = 0;
    const wait = (ms: number): Promise<void> => {
      clock += ms;
      return Promise.resolve();
    };

    const result = await driveJob(5, 'csrf', () => undefined, {
      wait,
      pauseMs: 100000,
      stallTimeoutMs: 120000,
      now: () => clock,
    });

    expect(result).toBe('finished');
    expect(clock).toBe(500000);
  });

  it('stops polling when the page is left', async () => {
    const advance = vi.spyOn(jobsApi, 'advanceJob').mockResolvedValue({ status: 'continue', done: 1, total: 4 });
    const wait = vi.fn((): Promise<void> => {
      window.dispatchEvent(new Event('pagehide'));
      return Promise.resolve();
    });

    expect(await driveJob(5, 'csrf', () => undefined, { wait })).toBe('stopped');
    expect(advance).toHaveBeenCalledTimes(1);
  });

  it('removes its page listener when the loop ends', async () => {
    vi.spyOn(jobsApi, 'advanceJob').mockResolvedValue({ status: 'finished', done: 0, total: 0 });
    const add = vi.spyOn(window, 'addEventListener');
    const remove = vi.spyOn(window, 'removeEventListener');

    await driveJob(5, 'csrf', () => undefined, { wait: noWait });

    const listener = add.mock.calls.find(([type]) => type === 'pagehide')?.[1];
    expect(listener).toBeDefined();
    expect(remove).toHaveBeenCalledWith('pagehide', listener);
    add.mockRestore();
    remove.mockRestore();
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
