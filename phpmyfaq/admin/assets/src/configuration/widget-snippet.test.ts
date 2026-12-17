import { beforeEach, describe, expect, test, vi } from 'vitest';
import { handleWidgetSnippetCopy } from './widget-snippet';

const pushNotification = vi.hoisted(() => vi.fn());
vi.mock('../../../../assets/src/utils', () => ({ pushNotification }));

describe('handleWidgetSnippetCopy', () => {
  const writeText = vi.fn(() => Promise.resolve());

  beforeEach(() => {
    pushNotification.mockClear();
    writeText.mockClear();
    Object.assign(navigator, { clipboard: { writeText } });
    document.body.innerHTML = '<div id="pane"></div>';
  });

  const renderTab = (): void => {
    document.getElementById('pane')!.innerHTML = `
      <input id="pmf-widget-snippet" value="<script async src=&quot;https://faq.example.com/assets/public/widget.js&quot;></script>">
      <button type="button" id="pmf-widget-snippet-copy" data-pmf-copied-message="Copied"><i></i> Copy</button>`;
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
});
