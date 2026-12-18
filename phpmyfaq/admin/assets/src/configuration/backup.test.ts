import { describe, it, expect, vi, beforeEach } from 'vitest';
import { handleBackup } from './backup';
import * as jobsApi from '../api/jobs';
import { JobRequestError } from '../api/job-request-error';
import * as driver from '../utils/drive-job';

vi.mock('../api/jobs', () => ({ startBackup: vi.fn() }));
vi.mock('../utils/drive-job', () => ({ driveJob: vi.fn(), renderProgress: vi.fn() }));

const page = `
  <a class="pmf-backup-start" href="./backup/export/content" data-pmf-backup-type="content">Data</a>
  <a class="pmf-backup-start" href="./backup/export/logs" data-pmf-backup-type="logs">Logs</a>
  <div id="pmf-backup-progress" class="d-none" data-pmf-csrf="csrf-token">
    <p id="pmf-backup-status" data-pmf-failed="Backup failed" data-pmf-ready="Backup ready" data-pmf-in-progress="Working">Working</p>
    <div id="pmf-backup-progress-bar" role="progressbar"></div>
    <a id="pmf-backup-download" class="d-none" href="#">Download</a>
  </div>`;

const controlsDisabled = (): boolean[] =>
  Array.from(document.querySelectorAll('.pmf-backup-start')).map(
    (link) => link.classList.contains('disabled') && link.getAttribute('aria-disabled') === 'true'
  );

const click = async (selector: string): Promise<void> => {
  (document.querySelector(selector) as HTMLElement).click();
  await vi.waitFor(() => expect(driver.driveJob).toHaveBeenCalled());
  await Promise.resolve();
};

describe('handleBackup', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    document.body.innerHTML = page;
  });

  it('starts the job, drives it and offers the download', async () => {
    vi.spyOn(jobsApi, 'startBackup').mockResolvedValue({ jobId: 9, token: 'abc123' });
    vi.spyOn(driver, 'driveJob').mockResolvedValue('finished');

    handleBackup();
    await click('[data-pmf-backup-type="logs"]');

    expect(jobsApi.startBackup).toHaveBeenCalledWith('logs', 'csrf-token');
    expect(driver.driveJob).toHaveBeenCalledWith(9, 'csrf-token', expect.any(Function));
    const download = document.getElementById('pmf-backup-download') as HTMLAnchorElement;
    await vi.waitFor(() => expect(download.classList.contains('d-none')).toBe(false));
    expect(download.getAttribute('href')).toBe('./backup/download/abc123');
    expect(document.getElementById('pmf-backup-progress')?.classList.contains('d-none')).toBe(false);
    expect(document.getElementById('pmf-backup-status')?.textContent).toBe('Backup ready');
    await vi.waitFor(() => expect(controlsDisabled()).toEqual([false, false]));
  });

  it('ignores a second click while a backup is running and disables the controls', async () => {
    let finish: (value: 'finished') => void = () => undefined;
    vi.spyOn(jobsApi, 'startBackup').mockResolvedValue({ jobId: 9, token: 'abc123' });
    vi.spyOn(driver, 'driveJob').mockReturnValue(
      new Promise((resolve) => {
        finish = resolve;
      })
    );

    handleBackup();
    await click('[data-pmf-backup-type="content"]');
    expect(controlsDisabled()).toEqual([true, true]);
    expect(document.querySelector('.pmf-backup-start')?.getAttribute('aria-disabled')).toBe('true');

    (document.querySelector('[data-pmf-backup-type="logs"]') as HTMLElement).click();
    await Promise.resolve();
    expect(jobsApi.startBackup).toHaveBeenCalledTimes(1);

    finish('finished');
    await vi.waitFor(() => expect(controlsDisabled()).toEqual([false, false]));
    expect(document.querySelector('.pmf-backup-start')?.hasAttribute('aria-disabled')).toBe(false);
  });

  it.each([new JobRequestError('forbidden', true), new Error('offline')])(
    'shows the failure text and enables the controls when driving the job throws',
    async (error) => {
      vi.spyOn(jobsApi, 'startBackup').mockResolvedValue({ jobId: 9, token: 'abc123' });
      vi.spyOn(driver, 'driveJob').mockRejectedValue(error);

      handleBackup();
      await click('[data-pmf-backup-type="content"]');

      await vi.waitFor(() => expect(document.getElementById('pmf-backup-status')?.textContent).toBe('Backup failed'));
      await vi.waitFor(() => expect(controlsDisabled()).toEqual([false, false]));
      expect(document.getElementById('pmf-backup-download')?.classList.contains('d-none')).toBe(true);
    }
  );

  it('clears the failure state of the bar on a second run', async () => {
    vi.spyOn(jobsApi, 'startBackup').mockResolvedValue({ jobId: 9, token: 'abc123' });
    vi.spyOn(driver, 'driveJob').mockResolvedValueOnce('failed').mockResolvedValueOnce('finished');

    handleBackup();
    await click('[data-pmf-backup-type="content"]');
    const bar = document.getElementById('pmf-backup-progress-bar') as HTMLElement;
    await vi.waitFor(() => expect(bar.classList.contains('bg-danger')).toBe(true));
    await vi.waitFor(() => expect(controlsDisabled()).toEqual([false, false]));

    (document.querySelector('[data-pmf-backup-type="content"]') as HTMLElement).click();
    await vi.waitFor(() => expect(driver.driveJob).toHaveBeenCalledTimes(2));

    await vi.waitFor(() => expect(bar.classList.contains('bg-danger')).toBe(false));
    await vi.waitFor(() => expect(document.getElementById('pmf-backup-status')?.textContent).toBe('Backup ready'));
  });

  it('shows the failure text and no download when the job fails', async () => {
    vi.spyOn(jobsApi, 'startBackup').mockResolvedValue({ jobId: 9, token: 'abc123' });
    vi.spyOn(driver, 'driveJob').mockResolvedValue('failed');

    handleBackup();
    await click('[data-pmf-backup-type="content"]');

    await vi.waitFor(() => expect(document.getElementById('pmf-backup-status')?.textContent).toBe('Backup failed'));
    expect(document.getElementById('pmf-backup-download')?.classList.contains('d-none')).toBe(true);
  });

  it('shows neither failure nor download when the page is left while the job runs', async () => {
    vi.spyOn(jobsApi, 'startBackup').mockResolvedValue({ jobId: 9, token: 'abc123' });
    vi.spyOn(driver, 'driveJob').mockResolvedValue('stopped');

    handleBackup();
    await click('[data-pmf-backup-type="content"]');

    await vi.waitFor(() => expect(controlsDisabled()).toEqual([false, false]));
    expect(document.getElementById('pmf-backup-status')?.textContent).toBe('Working');
    expect(document.getElementById('pmf-backup-download')?.classList.contains('d-none')).toBe(true);
  });

  it('shows the failure text when the backup cannot be started', async () => {
    vi.spyOn(jobsApi, 'startBackup').mockResolvedValue({ error: 'nope' } as never);

    handleBackup();
    (document.querySelector('[data-pmf-backup-type="content"]') as HTMLElement).click();

    await vi.waitFor(() => expect(document.getElementById('pmf-backup-status')?.textContent).toBe('Backup failed'));
    expect(driver.driveJob).not.toHaveBeenCalled();
    expect(document.getElementById('pmf-backup-download')?.classList.contains('d-none')).toBe(true);
  });

  it('does nothing on pages without the backup progress area', () => {
    document.body.innerHTML = '<p>Another page</p>';

    expect(() => handleBackup()).not.toThrow();
  });
});
