import { describe, it, expect, vi, afterEach } from 'vitest';
import { savePluginSettings, transitionPlugin } from './plugin';

const headers = {
  Accept: 'application/json, text/plain, */*',
  'Content-Type': 'application/json',
};

const respondWith = (status: number, body: unknown): void => {
  global.fetch = vi.fn(() => Promise.resolve({ status, json: () => Promise.resolve(body) } as Response));
};

afterEach(() => {
  vi.restoreAllMocks();
});

describe('transitionPlugin', () => {
  it('posts the plugin name and the CSRF token to the transition route', async () => {
    respondWith(200, { success: 'The plugin was installed.' });

    const result = await transitionPlugin('install', 'ReadingTime', 'token');

    expect(result).toEqual({ success: 'The plugin was installed.' });
    expect(global.fetch).toHaveBeenCalledWith('./api/plugin/install', {
      method: 'POST',
      headers,
      body: JSON.stringify({ csrf: 'token', name: 'ReadingTime' }),
    });
  });

  it('returns the error and its detail of a refused transition', async () => {
    respondWith(409, { error: 'The plugin reported an error.', detail: 'Table exists.' });

    const result = await transitionPlugin('activate', 'ReadingTime', 'token');

    expect(result).toEqual({ error: 'The plugin reported an error.', detail: 'Table exists.' });
  });
});

describe('savePluginSettings', () => {
  it('posts the values to the settings route', async () => {
    respondWith(200, { success: 'The plugin settings were saved.' });

    const result = await savePluginSettings('ReadingTime', { label: 'min', showIcon: 'true' }, 'token');

    expect(result).toEqual({ success: 'The plugin settings were saved.' });
    expect(global.fetch).toHaveBeenCalledWith('./api/plugin/settings', {
      method: 'POST',
      headers,
      body: JSON.stringify({ csrf: 'token', name: 'ReadingTime', values: { label: 'min', showIcon: 'true' } }),
    });
  });
});
