import { beforeEach, describe, expect, test, vi } from 'vitest';
import { handleWidgetSnippetCopy } from './widget-snippet';

const pushNotification = vi.hoisted(() => vi.fn());
const pushErrorNotification = vi.hoisted(() => vi.fn());
vi.mock('../../../../assets/src/utils', () => ({ pushNotification, pushErrorNotification }));

describe('handleWidgetSnippetCopy', () => {
  const writeText = vi.fn(() => Promise.resolve());

  beforeEach(() => {
    pushNotification.mockClear();
    pushErrorNotification.mockClear();
    writeText.mockClear();
    writeText.mockImplementation(() => Promise.resolve());
    Object.assign(navigator, { clipboard: { writeText } });
    document.body.innerHTML = '<div id="pane"></div>';
  });

  const renderTab = (): void => {
    document.getElementById('pane')!.innerHTML = `
      <input id="pmf-widget-snippet" value="<script async src=&quot;https://faq.example.com/assets/public/widget.js&quot;></script>">
      <button type="button" id="pmf-widget-snippet-copy" data-pmf-copied-message="Copied" data-pmf-copy-failed-message="Failed"><i></i> Copy</button>`;
  };

  test('copies the snippet of a tab that is loaded after the handler was registered', async () => {
    handleWidgetSnippetCopy();
    renderTab();

    document.querySelector<HTMLElement>('#pmf-widget-snippet-copy i')!.click();
    await Promise.resolve();

    expect(writeText).toHaveBeenCalledWith(
      '<script async src="https://faq.example.com/assets/public/widget.js"></script>'
    );
    expect(pushNotification).toHaveBeenCalledWith('Copied');
  });

  test('ignores clicks elsewhere', () => {
    handleWidgetSnippetCopy();
    renderTab();

    document.getElementById('pmf-widget-snippet')!.click();

    expect(writeText).not.toHaveBeenCalled();
  });

  test('selects the snippet and reports the failure when the clipboard is not available', async () => {
    Object.assign(navigator, { clipboard: undefined });
    handleWidgetSnippetCopy();
    renderTab();
    const snippet = document.getElementById('pmf-widget-snippet') as HTMLInputElement;
    const select = vi.spyOn(snippet, 'select');

    document.getElementById('pmf-widget-snippet-copy')!.click();
    await Promise.resolve();

    expect(select).toHaveBeenCalled();
    expect(pushErrorNotification).toHaveBeenCalledWith('Failed');
    expect(pushNotification).not.toHaveBeenCalled();
  });

  test('selects the snippet and reports the failure when writing to the clipboard is refused', async () => {
    writeText.mockImplementation(() => Promise.reject(new Error('denied')));
    handleWidgetSnippetCopy();
    renderTab();
    const snippet = document.getElementById('pmf-widget-snippet') as HTMLInputElement;
    const select = vi.spyOn(snippet, 'select');

    document.getElementById('pmf-widget-snippet-copy')!.click();
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(select).toHaveBeenCalled();
    expect(pushErrorNotification).toHaveBeenCalledWith('Failed');
    expect(pushNotification).not.toHaveBeenCalled();
  });
});
