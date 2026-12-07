import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';

vi.mock('../api', () => ({
  clearContentGaps: vi.fn(),
}));

vi.mock('../../../../assets/src/utils', () => ({
  pushNotification: vi.fn(),
  pushErrorNotification: vi.fn(),
}));

import { handleClearContentGaps } from './content-gaps';
import { clearContentGaps } from '../api';
import { pushErrorNotification, pushNotification } from '../../../../assets/src/utils';

const button = (attributes = 'data-pmf-csrf-token="csrf" data-pmf-confirm="Really delete?"'): string =>
  `<button id="pmf-button-clear-content-gaps" ${attributes}>Delete</button>
   <table id="pmf-table-zero-result-searches"></table>`;

describe('handleClearContentGaps', () => {
  const reload = vi.fn();

  beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers({ shouldAdvanceTime: true });
    vi.stubGlobal('location', { ...window.location, reload });
    document.body.innerHTML = button();
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  it('does nothing on pages without the button', () => {
    document.body.innerHTML = '<div></div>';

    expect(() => handleClearContentGaps()).not.toThrow();
  });

  it('asks with the translated question and deletes after confirmation', async () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true);
    vi.mocked(clearContentGaps).mockResolvedValue({ success: 'Deleted' });
    handleClearContentGaps();

    document.getElementById('pmf-button-clear-content-gaps')!.click();
    await vi.waitFor(() => expect(pushNotification).toHaveBeenCalledWith('Deleted'));

    expect(confirm).toHaveBeenCalledWith('Really delete?');
    expect(clearContentGaps).toHaveBeenCalledWith('csrf');
    expect(reload).not.toHaveBeenCalled();
    await vi.advanceTimersByTimeAsync(2000);
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('deletes nothing when the question is declined', () => {
    vi.spyOn(window, 'confirm').mockReturnValue(false);
    handleClearContentGaps();

    document.getElementById('pmf-button-clear-content-gaps')!.click();

    expect(clearContentGaps).not.toHaveBeenCalled();
  });

  it('reports a missing CSRF token instead of sending the request', () => {
    document.body.innerHTML = button('data-pmf-confirm="Really delete?"');
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    handleClearContentGaps();

    document.getElementById('pmf-button-clear-content-gaps')!.click();

    expect(clearContentGaps).not.toHaveBeenCalled();
    expect(pushErrorNotification).toHaveBeenCalled();
  });

  it('reports a failed request, keeps the tables and does not reload', async () => {
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    vi.mocked(clearContentGaps).mockRejectedValue(new Error('Server error'));
    handleClearContentGaps();

    document.getElementById('pmf-button-clear-content-gaps')!.click();
    await vi.waitFor(() => expect(pushErrorNotification).toHaveBeenCalledWith('Server error'));

    await vi.advanceTimersByTimeAsync(2000);
    expect(reload).not.toHaveBeenCalled();
    expect(document.getElementById('pmf-table-zero-result-searches')).not.toBeNull();
  });
});
