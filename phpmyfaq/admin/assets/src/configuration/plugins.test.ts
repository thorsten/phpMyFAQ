import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { handlePlugins } from './plugins';
import * as api from '../api/plugin';
import * as notifications from '../../../../assets/src/utils';

vi.mock('../../../../assets/src/utils', () => ({
  pushNotification: vi.fn(),
  pushErrorNotification: vi.fn(),
}));

const button = (transition: string, confirmText?: string): HTMLButtonElement => {
  const element = document.createElement('button');
  element.className = 'pmf-plugin-transition';
  element.dataset.pmfPlugin = 'ReadingTime';
  element.dataset.pmfTransition = transition;
  element.dataset.pmfCsrfToken = 'token';
  if (confirmText) {
    element.dataset.pmfConfirm = confirmText;
  }
  document.body.append(element);

  return element;
};

const flush = async (): Promise<void> => {
  await Promise.resolve();
  await Promise.resolve();
  await Promise.resolve();
};

describe('handlePlugins', () => {
  let reload: ReturnType<typeof vi.fn>;

  beforeEach(() => {
    document.body.innerHTML = '';
    reload = vi.fn();
    vi.stubGlobal('location', { ...window.location, reload });
    vi.clearAllMocks();
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  it('does nothing on a page without plugin controls', () => {
    expect(() => handlePlugins()).not.toThrow();
  });

  it('requests the transition, reports success and reloads the list', async () => {
    const transition = vi.spyOn(api, 'transitionPlugin').mockResolvedValue({ success: 'The plugin was installed.' });
    const element = button('install');
    handlePlugins();

    element.click();
    await flush();

    expect(transition).toHaveBeenCalledWith('install', 'ReadingTime', 'token');
    expect(notifications.pushNotification).toHaveBeenCalledWith('The plugin was installed.');
    expect(reload).toHaveBeenCalledOnce();
  });

  it('disables the button while the request runs and enables it after a refusal', async () => {
    vi.spyOn(api, 'transitionPlugin').mockResolvedValue({
      error: 'The plugin reported an error.',
      detail: 'Table exists.',
    });
    const element = button('activate');
    handlePlugins();

    element.click();
    expect(element.disabled).toBe(true);
    await flush();

    expect(element.disabled).toBe(false);
    expect(notifications.pushErrorNotification).toHaveBeenCalledWith('The plugin reported an error. Table exists.');
    expect(reload).not.toHaveBeenCalled();
    // Keyboard users continue where they were.
    expect(document.activeElement).toBe(element);
  });

  it('names the state a refused transition left the plugin in', async () => {
    vi.spyOn(api, 'transitionPlugin').mockResolvedValue({
      error: 'The plugin reported an error.',
      detail: 'deactivate() threw.',
      state: 'The plugin is deactivated, but its deactivation code did not run.',
    });
    const element = button('deactivate');
    handlePlugins();

    element.click();
    await flush();

    expect(notifications.pushErrorNotification).toHaveBeenCalledWith(
      'The plugin reported an error. The plugin is deactivated, but its deactivation code did not run. deactivate() threw.'
    );
    expect(document.activeElement?.getAttribute('role')).toBe('status');
  });

  it('shows server strings as text only', async () => {
    const hostile = '<img src=x onerror=alert(1)>';
    vi.spyOn(api, 'transitionPlugin').mockResolvedValue({ error: hostile, detail: hostile, state: hostile });
    const element = button('activate');
    handlePlugins();

    element.click();
    await flush();

    expect(notifications.pushErrorNotification).toHaveBeenCalledWith(`${hostile} ${hostile} ${hostile}`);
    expect(document.querySelector('img')).toBeNull();
  });

  it('disables the actions of a row whose state changed and asks to reload', async () => {
    document.body.innerHTML = `
      <table id="pmf-plugin-list" data-pmf-reload-hint="Reload the page.">
        <tbody><tr><td id="actions"></td></tr></tbody>
      </table>`;
    const actions = document.getElementById('actions') as HTMLElement;
    const deactivate = button('deactivate');
    const other = button('update');
    actions.append(other, deactivate);
    vi.spyOn(api, 'transitionPlugin').mockResolvedValue({
      error: 'The plugin reported an error.',
      state: 'The plugin is deactivated, but its deactivation code did not run.',
    });
    handlePlugins();

    deactivate.click();
    await flush();

    expect(deactivate.disabled).toBe(true);
    expect(other.disabled).toBe(true);
    const hint = actions.querySelector('[role="status"]') as HTMLElement;
    expect(hint.textContent).toBe('Reload the page.');
    expect(document.activeElement).toBe(hint);
    expect(reload).not.toHaveBeenCalled();
  });

  it('reports a failed request and enables the button again', async () => {
    vi.spyOn(api, 'transitionPlugin').mockRejectedValue(new Error('Network down'));
    const element = button('activate');
    handlePlugins();

    element.click();
    await flush();

    expect(element.disabled).toBe(false);
    expect(notifications.pushErrorNotification).toHaveBeenCalledWith('Network down');
  });

  it('asks before uninstalling and does nothing when the administrator declines', async () => {
    const transition = vi.spyOn(api, 'transitionPlugin');
    const fetch = vi.fn();
    vi.stubGlobal('fetch', fetch);
    const confirm = vi.fn(() => false);
    vi.stubGlobal('confirm', confirm);
    const element = button('uninstall', 'Really uninstall?');
    handlePlugins();

    element.click();
    await flush();

    expect(confirm).toHaveBeenCalledWith('Really uninstall?');
    expect(transition).not.toHaveBeenCalled();
    expect(fetch).not.toHaveBeenCalled();
    expect(element.disabled).toBe(false);
  });

  it('uninstalls after the administrator confirmed', async () => {
    const transition = vi.spyOn(api, 'transitionPlugin').mockResolvedValue({ success: 'The plugin was uninstalled.' });
    vi.stubGlobal(
      'confirm',
      vi.fn(() => true)
    );
    const element = button('uninstall', 'Really uninstall?');
    handlePlugins();

    element.click();
    await flush();

    expect(transition).toHaveBeenCalledWith('uninstall', 'ReadingTime', 'token');
  });

  it('saves the settings form: text as typed, a switch as true or false', async () => {
    const save = vi.spyOn(api, 'savePluginSettings').mockResolvedValue({ success: 'The plugin settings were saved.' });
    document.body.innerHTML = `
      <form id="pmf-plugin-settings-form" data-pmf-plugin="ReadingTime" data-pmf-csrf-token="token">
        <input type="number" name="wordsPerMinute" value="250">
        <input type="text" name="label" value="min">
        <input type="checkbox" name="showIcon" checked>
        <input type="checkbox" name="compact">
        <button type="submit">Save</button>
      </form>`;
    handlePlugins();

    (document.getElementById('pmf-plugin-settings-form') as HTMLFormElement).dispatchEvent(
      new Event('submit', { cancelable: true, bubbles: true })
    );
    await flush();

    expect(save).toHaveBeenCalledWith(
      'ReadingTime',
      { wordsPerMinute: '250', label: 'min', showIcon: 'true', compact: 'false' },
      'token'
    );
    expect(notifications.pushNotification).toHaveBeenCalledWith('The plugin settings were saved.');
    expect(reload).not.toHaveBeenCalled();
  });

  it('disables the save button while the settings are saved', async () => {
    let finish: (response: { success: string }) => void = () => undefined;
    vi.spyOn(api, 'savePluginSettings').mockReturnValue(
      new Promise((resolve) => {
        finish = resolve;
      })
    );
    document.body.innerHTML = `
      <form id="pmf-plugin-settings-form" data-pmf-plugin="ReadingTime" data-pmf-csrf-token="token">
        <input type="text" name="label" value="min">
        <button type="submit">Save</button>
      </form>`;
    handlePlugins();
    const submit = document.querySelector('button[type="submit"]') as HTMLButtonElement;

    (document.getElementById('pmf-plugin-settings-form') as HTMLFormElement).dispatchEvent(
      new Event('submit', { cancelable: true, bubbles: true })
    );
    expect(submit.disabled).toBe(true);

    finish({ success: 'The plugin settings were saved.' });
    await flush();

    expect(submit.disabled).toBe(false);
  });

  it('reports a refused settings save', async () => {
    vi.spyOn(api, 'savePluginSettings').mockResolvedValue({ error: 'The value of "wordsPerMinute" is not valid.' });
    document.body.innerHTML = `
      <form id="pmf-plugin-settings-form" data-pmf-plugin="ReadingTime" data-pmf-csrf-token="token">
        <input type="number" name="wordsPerMinute" value="">
      </form>`;
    handlePlugins();

    (document.getElementById('pmf-plugin-settings-form') as HTMLFormElement).dispatchEvent(
      new Event('submit', { cancelable: true, bubbles: true })
    );
    await flush();

    expect(notifications.pushErrorNotification).toHaveBeenCalledWith('The value of "wordsPerMinute" is not valid.');
  });

  it('reports a settings save that failed to reach the server', async () => {
    vi.spyOn(api, 'savePluginSettings').mockRejectedValue(new Error('Network down'));
    document.body.innerHTML = `
      <form id="pmf-plugin-settings-form" data-pmf-plugin="ReadingTime" data-pmf-csrf-token="token">
        <input type="text" name="label" value="min">
      </form>`;
    handlePlugins();

    (document.getElementById('pmf-plugin-settings-form') as HTMLFormElement).dispatchEvent(
      new Event('submit', { cancelable: true, bubbles: true })
    );
    await flush();

    expect(notifications.pushErrorNotification).toHaveBeenCalledWith('Network down');
  });
});
