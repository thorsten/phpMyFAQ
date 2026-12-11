import { describe, it, expect, vi, beforeEach } from 'vitest';
import { createFaqTemplate, deleteFaqTemplate, updateFaqTemplate } from './faq-template';

const headers = {
  Accept: 'application/json, text/plain, */*',
  'Content-Type': 'application/json',
};

const respondWith = (status: number, body: unknown): void => {
  global.fetch = vi.fn(() =>
    Promise.resolve({
      status: status,
      headers: new Headers({ 'content-type': 'application/json' }),
      json: () => Promise.resolve(body),
    } as Response)
  );
};

describe('FAQ template API', () => {
  beforeEach(() => {
    vi.restoreAllMocks();
  });

  it('creates a template', async () => {
    respondWith(201, { success: 'saved' });

    const result = await createFaqTemplate('Recipe', '<h2>Ingredients</h2>', 'token');

    expect(result).toEqual({ success: 'saved' });
    expect(global.fetch).toHaveBeenCalledWith('./api/faq-template/create', {
      method: 'POST',
      headers: headers,
      body: JSON.stringify({ name: 'Recipe', content: '<h2>Ingredients</h2>', csrfToken: 'token' }),
    });
  });

  it('updates a template', async () => {
    respondWith(200, { success: 'saved' });

    const result = await updateFaqTemplate(7, 'Recipe', '<h2>Ingredients</h2>', 'token');

    expect(result).toEqual({ success: 'saved' });
    expect(global.fetch).toHaveBeenCalledWith('./api/faq-template/update', {
      method: 'PUT',
      headers: headers,
      body: JSON.stringify({ id: 7, name: 'Recipe', content: '<h2>Ingredients</h2>', csrfToken: 'token' }),
    });
  });

  it('deletes a template', async () => {
    respondWith(200, { success: 'deleted' });

    const result = await deleteFaqTemplate(7, 'token');

    expect(result).toEqual({ success: 'deleted' });
    expect(global.fetch).toHaveBeenCalledWith('./api/faq-template/delete', {
      method: 'DELETE',
      headers: headers,
      body: JSON.stringify({ id: 7, csrfToken: 'token' }),
    });
  });

  it('hands back the error of a refused request', async () => {
    respondWith(400, { error: 'A FAQ template needs a name' });

    expect(await createFaqTemplate('', '', 'token')).toEqual({ error: 'A FAQ template needs a name' });
  });

  it('reports a response that is not JSON', async () => {
    global.fetch = vi.fn(() =>
      Promise.resolve({
        status: 502,
        statusText: 'Bad Gateway',
        headers: new Headers({ 'content-type': 'text/html' }),
        json: () => Promise.reject(new SyntaxError('Unexpected token <')),
      } as Response)
    );

    expect(await deleteFaqTemplate(7, 'token')).toEqual({ error: 'Bad Gateway' });
  });
});
