import { describe, expect, test, vi } from 'vitest';
import { createApi, WidgetAnswerError, WidgetRequestError } from './api';

const respond = (body: unknown, status = 200): Response =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

const LABELS = Object.fromEntries(
  [
    'open',
    'close',
    'title',
    'searchLabel',
    'startHeading',
    'resultsHeading',
    'resultsCount',
    'noResults',
    'loading',
    'error',
    'notAvailable',
    'back',
    'openInFaq',
    'visitFaq',
    'suggestions',
  ].map((key) => [key, `label ${key}`])
);

describe('createApi', () => {
  test('requests the bootstrap data without credentials', async () => {
    const fetchFn = vi.fn((..._args: unknown[]) =>
      Promise.resolve(respond({ language: 'de', faqUrl: 'https://faq.example.com/', labels: LABELS }))
    );
    const api = createApi('https://faq.example.com/', 'de', fetchFn as unknown as typeof fetch);

    await expect(api.bootstrap()).resolves.toMatchObject({ language: 'de' });
    expect(fetchFn).toHaveBeenCalledWith('https://faq.example.com/api/widget/bootstrap?lang=de', {
      method: 'GET',
      mode: 'cors',
      credentials: 'omit',
    });
  });

  test('sends the context of the start list and returns the FAQs', async () => {
    const faqs = [{ id: 1, language: 'en', question: 'Q', excerpt: 'E', url: 'https://faq.example.com/x' }];
    const fetchFn = vi.fn((..._args: unknown[]) => Promise.resolve(respond({ faqs })));
    const api = createApi('https://faq.example.com/', 'en', fetchFn as unknown as typeof fetch);

    await expect(api.startList({ categories: [1, 2], tags: ['a b', 'c'], search: 'x&y' })).resolves.toEqual(faqs);
    expect(fetchFn.mock.calls[0][0]).toBe(
      'https://faq.example.com/api/widget/faqs?lang=en&categories=1%2C2&tags=a+b%2Cc&q=x%26y'
    );
  });

  test('omits empty parameters', async () => {
    const fetchFn = vi.fn((..._args: unknown[]) => Promise.resolve(respond({ faqs: [] })));
    const api = createApi('https://faq.example.com/', '', fetchFn as unknown as typeof fetch);

    await api.startList({ categories: [], tags: [], search: '' });
    await api.search('reset', []);

    expect(fetchFn.mock.calls[0][0]).toBe('https://faq.example.com/api/widget/faqs');
    expect(fetchFn.mock.calls[1][0]).toBe('https://faq.example.com/api/widget/search?q=reset');
  });

  test('requests one FAQ', async () => {
    const detail = { id: 7, language: 'en', question: 'Q', answer: '<p>A</p>', url: 'https://faq.example.com/x' };
    const fetchFn = vi.fn((..._args: unknown[]) => Promise.resolve(respond(detail)));
    const api = createApi('https://faq.example.com/', 'en', fetchFn as unknown as typeof fetch);

    await expect(api.faq(7)).resolves.toEqual(detail);
    expect(fetchFn.mock.calls[0][0]).toBe('https://faq.example.com/api/widget/faqs/7?lang=en');
  });

  test('maps an error status and a network failure to WidgetRequestError', async () => {
    const forbidden = createApi('https://faq.example.com/', 'en', (() =>
      Promise.resolve(respond({ error: 'no' }, 403))) as unknown as typeof fetch);
    const offline = createApi('https://faq.example.com/', 'en', (() =>
      Promise.reject(new TypeError('Failed to fetch'))) as unknown as typeof fetch);

    await expect(forbidden.bootstrap()).rejects.toMatchObject({ status: 403 });
    await expect(forbidden.bootstrap()).rejects.toBeInstanceOf(WidgetRequestError);
    await expect(offline.faq(1)).rejects.toMatchObject({ status: 0 });
    await expect(offline.faq(1)).rejects.not.toBeInstanceOf(WidgetAnswerError);
    await expect(forbidden.bootstrap()).rejects.not.toBeInstanceOf(WidgetAnswerError);
  });

  test('maps a response that is not JSON to WidgetRequestError', async () => {
    const broken = createApi('https://faq.example.com/', 'en', (() =>
      Promise.resolve({
        ok: true,
        status: 200,
        json: () => Promise.reject(new SyntaxError('x')),
      } as Response)) as unknown as typeof fetch);

    await expect(broken.search('reset', [])).rejects.toBeInstanceOf(WidgetRequestError);
    await expect(broken.search('reset', [])).rejects.toBeInstanceOf(WidgetAnswerError);
  });

  test('logs a search as a form-encoded POST and swallows failures', async () => {
    const fetchFn = vi.fn((..._args: unknown[]) => Promise.reject(new TypeError('offline')));
    const api = createApi('https://faq.example.com/', 'en', fetchFn as unknown as typeof fetch);

    expect(() => api.logSearch('reset password')).not.toThrow();
    await Promise.resolve();

    const [url, init] = fetchFn.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('https://faq.example.com/api/widget/searches');
    expect(init.method).toBe('POST');
    expect(init.credentials).toBe('omit');
    expect(init.body).toBeInstanceOf(URLSearchParams);
    expect((init.body as URLSearchParams).toString()).toBe('term=reset+password&lang=en');
    expect(init.headers).toBeUndefined();
  });

  describe('unexpected answers', () => {
    const apiAnswering = (body: unknown) =>
      createApi('https://faq.example.com/', 'en', (() => Promise.resolve(respond(body))) as unknown as typeof fetch);
    const faq = { id: 1, language: 'en', question: 'Q', excerpt: 'E', url: 'https://faq.example.com/x' };

    test('rejects a null body of the start list', async () => {
      await expect(apiAnswering(null).startList({ categories: [], tags: [], search: '' })).rejects.toMatchObject({
        status: 0,
      });
      await expect(apiAnswering(null).startList({ categories: [], tags: [], search: '' })).rejects.toBeInstanceOf(
        WidgetRequestError
      );
    });

    test('rejects a search body without faqs', async () => {
      await expect(apiAnswering({}).search('reset', [])).rejects.toMatchObject({ status: 0 });
      await expect(apiAnswering({ faqs: 'x' }).search('reset', [])).rejects.toBeInstanceOf(WidgetRequestError);
    });

    test('rejects a FAQ summary without a question', async () => {
      const { question: _question, ...incomplete } = faq;

      await expect(apiAnswering({ faqs: [faq, incomplete] }).search('reset', [])).rejects.toMatchObject({
        status: 0,
      });
    });

    test('rejects a FAQ without an answer', async () => {
      const detail = { id: 7, language: 'en', question: 'Q', url: 'https://faq.example.com/x' };

      await expect(apiAnswering(detail).faq(7)).rejects.toMatchObject({ status: 0 });
      await expect(apiAnswering(detail).faq(7)).rejects.toBeInstanceOf(WidgetRequestError);
    });

    test('rejects a bootstrap with a missing label', async () => {
      const { close: _close, ...labels } = LABELS;
      const body = { language: 'en', faqUrl: 'https://faq.example.com/', labels };

      await expect(apiAnswering(body).bootstrap()).rejects.toMatchObject({ status: 0 });
      await expect(apiAnswering(body).bootstrap()).rejects.toBeInstanceOf(WidgetRequestError);
      await expect(apiAnswering(body).bootstrap()).rejects.toBeInstanceOf(WidgetAnswerError);
    });
  });
});
