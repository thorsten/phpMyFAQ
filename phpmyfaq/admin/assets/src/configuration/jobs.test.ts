import { describe, it, expect, vi, beforeEach } from 'vitest';
import { handleJobs } from './jobs';
import * as jobsApi from '../api/jobs';
import * as utils from '../../../../assets/src/utils';

vi.mock('../api/jobs', () => ({
  retryJob: vi.fn(),
  discardJob: vi.fn(),
  rotateWebCronToken: vi.fn(),
}));

vi.mock('../../../../assets/src/utils', () => ({
  pushNotification: vi.fn(),
  pushErrorNotification: vi.fn(),
}));

const page = `
  <div id="pmf-jobs" data-pmf-csrf="csrf-token" data-pmf-action-failed="Action failed"
       data-pmf-confirm-discard="Discard?" data-pmf-confirm-rotate="Rotate?"
       data-pmf-retried="Retried" data-pmf-discarded="Discarded" data-pmf-token-rotated="Rotated">
    <div id="pmf-jobs-alert" class="d-none" role="alert"></div>
    <p id="pmf-jobs-no-failed" class="d-none">No failed jobs.</p>
    <table id="pmf-jobs-failed"><tbody>
      <tr data-pmf-job-id="17">
        <td><button class="pmf-job-retry" data-pmf-job-id="17">Retry</button>
            <button class="pmf-job-discard" data-pmf-job-id="17">Discard</button></td>
      </tr>
    </tbody></table>
    <input id="pmf-jobs-web-cron-url" value="https://faq.example/api/cron/run?token=old"
           data-pmf-url-prefix="https://faq.example/api/cron/run?token=">
    <button id="pmf-jobs-rotate-token">Rotate</button>
  </div>`;

const row = (): Element | null => document.querySelector('tr[data-pmf-job-id="17"]');
const retryButton = (): HTMLButtonElement => document.querySelector('.pmf-job-retry') as HTMLButtonElement;
const discardButton = (): HTMLButtonElement => document.querySelector('.pmf-job-discard') as HTMLButtonElement;
const rotateButton = (): HTMLButtonElement => document.getElementById('pmf-jobs-rotate-token') as HTMLButtonElement;
const alertBox = (): HTMLElement => document.getElementById('pmf-jobs-alert') as HTMLElement;
const urlInput = (): HTMLInputElement => document.getElementById('pmf-jobs-web-cron-url') as HTMLInputElement;

describe('handleJobs', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    vi.restoreAllMocks();
    document.body.innerHTML = page;
    vi.spyOn(window, 'confirm').mockReturnValue(true);
  });

  it('removes the row after a successful retry and shows the empty text', async () => {
    vi.mocked(jobsApi.retryJob).mockResolvedValue({ success: true });

    handleJobs();
    retryButton().click();

    await vi.waitFor(() => expect(row()).toBeNull());
    expect(jobsApi.retryJob).toHaveBeenCalledWith(17, 'csrf-token');
    expect(document.getElementById('pmf-jobs-no-failed')?.classList.contains('d-none')).toBe(false);
    expect(utils.pushNotification).toHaveBeenCalledWith('Retried');
  });

  it('asks before discarding and removes the row after a successful discard', async () => {
    vi.mocked(jobsApi.discardJob).mockResolvedValue({ success: true });

    handleJobs();
    discardButton().click();

    await vi.waitFor(() => expect(row()).toBeNull());
    expect(window.confirm).toHaveBeenCalledWith('Discard?');
    expect(jobsApi.discardJob).toHaveBeenCalledWith(17, 'csrf-token');
  });

  it('does nothing when the discard is not confirmed', () => {
    vi.spyOn(window, 'confirm').mockReturnValue(false);

    handleJobs();
    discardButton().click();

    expect(jobsApi.discardJob).not.toHaveBeenCalled();
    expect(discardButton().disabled).toBe(false);
  });

  it('keeps the row and shows the error when the request throws', async () => {
    vi.mocked(jobsApi.retryJob).mockRejectedValue(new Error('404'));

    handleJobs();
    retryButton().click();

    await vi.waitFor(() => expect(alertBox().classList.contains('d-none')).toBe(false));
    expect(alertBox().textContent).toBe('Action failed');
    expect(utils.pushErrorNotification).toHaveBeenCalledWith('Action failed');
    expect(row()).not.toBeNull();
    expect(retryButton().disabled).toBe(false);
  });

  it('treats an error body as a failure, because the API client swallows the HTTP status', async () => {
    vi.mocked(jobsApi.retryJob).mockResolvedValue({ error: 'not found' } as unknown as { success: boolean });

    handleJobs();
    retryButton().click();

    await vi.waitFor(() => expect(alertBox().classList.contains('d-none')).toBe(false));
    expect(row()).not.toBeNull();
    expect(utils.pushNotification).not.toHaveBeenCalled();
  });

  it('ignores a second click while the request is running', async () => {
    let finish: (value: { success: boolean }) => void = () => undefined;
    vi.mocked(jobsApi.retryJob).mockReturnValue(
      new Promise((resolve) => {
        finish = resolve;
      })
    );

    handleJobs();
    retryButton().click();
    retryButton().click();
    discardButton().click();

    expect(retryButton().disabled).toBe(true);
    expect(discardButton().disabled).toBe(true);
    expect(jobsApi.retryJob).toHaveBeenCalledTimes(1);
    expect(jobsApi.discardJob).not.toHaveBeenCalled();

    finish({ success: true });
    await vi.waitFor(() => expect(row()).toBeNull());
  });

  it('asks before rotating and shows the new URL', async () => {
    vi.mocked(jobsApi.rotateWebCronToken).mockResolvedValue({ token: 'new' });

    handleJobs();
    rotateButton().click();

    await vi.waitFor(() => expect(urlInput().value).toBe('https://faq.example/api/cron/run?token=new'));
    expect(window.confirm).toHaveBeenCalledWith('Rotate?');
    expect(rotateButton().disabled).toBe(false);
  });

  it('does not rotate when the confirmation is declined', () => {
    vi.spyOn(window, 'confirm').mockReturnValue(false);

    handleJobs();
    rotateButton().click();

    expect(jobsApi.rotateWebCronToken).not.toHaveBeenCalled();
  });

  it('keeps the old URL when the rotation answers with an error body', async () => {
    vi.mocked(jobsApi.rotateWebCronToken).mockResolvedValue({ error: 'nope' } as unknown as { token: string });

    handleJobs();
    rotateButton().click();

    await vi.waitFor(() => expect(alertBox().classList.contains('d-none')).toBe(false));
    expect(urlInput().value).toBe('https://faq.example/api/cron/run?token=old');
    expect(rotateButton().disabled).toBe(false);
  });

  it('does nothing on other pages', () => {
    document.body.innerHTML = '<p>Another page</p>';

    expect(() => handleJobs()).not.toThrow();
  });
});
