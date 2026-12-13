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

describe('answers the page handles as errors', () => {
  const respondWithJson = (status: number, body: unknown): void => {
    global.fetch = vi.fn(() =>
      Promise.resolve({
        status,
        headers: new Headers({ 'content-type': 'application/json' }),
        json: () => Promise.resolve(body),
      } as Response)
    );
  };

  it.each([
    [401, { error: 'You are not authorized.' }],
    [404, { error: 'This plugin does not exist.' }],
    [500, { error: 'The plugin could not be handled. The error log has the details.' }],
  ])('returns the body of a %i answer', async (status: number, body: { error: string }) => {
    respondWithJson(status, body);

    expect(await transitionPlugin('install', 'ReadingTime', 'token')).toEqual(body);
  });

  it('returns an error for an answer that is not JSON', async () => {
    global.fetch = vi.fn(() =>
      Promise.resolve({
        status: 502,
        statusText: 'Bad Gateway',
        headers: new Headers({ 'content-type': 'text/html' }),
        json: () => Promise.reject(new SyntaxError('Unexpected token <')),
      } as Response)
    );

    expect(await savePluginSettings('ReadingTime', {}, 'token')).toEqual({ error: 'Bad Gateway' });
  });
});
