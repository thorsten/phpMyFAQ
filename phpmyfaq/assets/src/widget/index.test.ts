import { beforeEach, describe, expect, test, vi } from 'vitest';
import { startWidget } from './index';
import { styles } from './styles';

const bootstrap = {
  language: 'en',
  faqUrl: 'https://faq.example.com/',
  labels: {
    open: 'Help',
    close: 'Close help',
    title: 'Help',
    searchLabel: 'Search the FAQ',
    startHeading: 'Frequently asked questions',
    resultsHeading: 'Search results',
    resultsCount: '%d results',
    noResults: 'No matching FAQs found.',
    loading: 'Loading …',
    error: 'The FAQ could not be loaded.',
    notAvailable: 'This FAQ is not available.',
    back: 'Back',
    openInFaq: 'Open in FAQ',
    visitFaq: 'Go to the FAQ',
    suggestions: 'These answers might help:',
  },
};

const respond = (body: unknown, status = 200): Response =>
  ({ ok: status < 300, status, json: () => Promise.resolve(body) }) as Response;

const createFetch = (status = 200) =>
  vi.fn((url: string) => {
    if (url.includes('/api/widget/bootstrap')) {
      return Promise.resolve(respond(status === 200 ? bootstrap : { error: 'x' }, status));
    }

    return Promise.resolve(
      respond({ faqs: [{ id: 1, language: 'en', question: 'First', excerpt: '', url: 'https://faq.example.com/1' }] })
    );
  });

const script = (attributes: Record<string, string> = {}): HTMLScriptElement => {
  const element = document.createElement('script');
  element.src = 'https://faq.example.com/assets/public/widget.js';
  Object.entries(attributes).forEach(([name, value]) => element.setAttribute(name, value));
  return element;
};

const flush = async (): Promise<void> => {
  for (let turn = 0; turn < 6; turn++) {
    await Promise.resolve();
  }
};

const host = (): HTMLElement | null => document.querySelector('[data-pmf-widget]');

describe('startWidget', () => {
  beforeEach(() => {
    delete (document as unknown as Record<symbol, unknown>)[Symbol.for('phpMyFAQ.widget')];
    document.body.innerHTML = '<main><textarea id="message"></textarea><div id="help"></div></main>';
    vi.spyOn(console, 'warn').mockImplementation(() => undefined);
  });

  test('floating mode: a labelled launcher that opens and closes the panel', async () => {
    const fetchFn = createFetch();
    const widget = await startWidget(
      script({ 'data-position': 'bottom-left', 'data-theme': 'dark' }),
      fetchFn as unknown as typeof fetch
    );

    expect(host()!.parentElement).toBe(document.body);
    expect(host()!.dataset.position).toBe('bottom-left');
    expect(host()!.dataset.theme).toBe('dark');

    const shadow = host()!.shadowRoot!;
    const launcher = shadow.querySelector<HTMLButtonElement>('.pmf-launcher')!;
    const panel = shadow.querySelector<HTMLElement>('.pmf-panel')!;
    expect(shadow.adoptedStyleSheets).toHaveLength(1);
    expect(launcher.textContent).toBe('Help');
    expect(launcher.getAttribute('aria-expanded')).toBe('false');
    expect(panel.hidden).toBe(true);
    expect(fetchFn).toHaveBeenCalledTimes(1);

    launcher.click();
    await flush();
    expect(launcher.getAttribute('aria-expanded')).toBe('true');
    expect(panel.hidden).toBe(false);
    expect(shadow.activeElement).toBe(shadow.querySelector('input[type="search"]'));
    expect(shadow.querySelectorAll('.pmf-list button')).toHaveLength(1);

    panel.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    expect(panel.hidden).toBe(true);
    expect(launcher.getAttribute('aria-expanded')).toBe('false');
    expect(shadow.activeElement).toBe(launcher);

    widget!.open();
    expect(panel.hidden).toBe(false);
    widget!.close();
    expect(panel.hidden).toBe(true);
  });

  test('the close button returns the focus to the launcher', async () => {
    await startWidget(script(), createFetch() as unknown as typeof fetch);
    const shadow = host()!.shadowRoot!;
    const launcher = shadow.querySelector<HTMLButtonElement>('.pmf-launcher')!;

    launcher.click();
    await flush();
    shadow.querySelector<HTMLButtonElement>('.pmf-close')!.click();

    expect(shadow.querySelector<HTMLElement>('.pmf-panel')!.hidden).toBe(true);
    expect(shadow.activeElement).toBe(launcher);
  });

  test('inline mode: renders the panel into the container, without launcher', async () => {
    await startWidget(script({ 'data-container': '#help' }), createFetch() as unknown as typeof fetch);
    await flush();

    expect(host()!.parentElement).toBe(document.querySelector('#help'));
    const shadow = host()!.shadowRoot!;
    expect(shadow.querySelector('.pmf-launcher')).toBeNull();
    expect(shadow.querySelector<HTMLElement>('.pmf-panel')!.hidden).toBe(false);
    expect(shadow.querySelector('.pmf-close')).toBeNull();
    expect(shadow.querySelectorAll('.pmf-list button')).toHaveLength(1);
  });

  test('the host renders as a block, because all: initial would make it inline', async () => {
    await startWidget(script({ 'data-container': '#help' }), createFetch() as unknown as typeof fetch);

    expect(host()!.shadowRoot!.adoptedStyleSheets).toHaveLength(1);
    const hostRule = /:host\s*\{([^}]*)\}/.exec(styles)![1];
    expect(hostRule).toMatch(/display:\s*block/);
    expect(hostRule.indexOf('display:')).toBeGreaterThan(hostRule.indexOf('all:'));
  });

  test('a container that does not exist falls back to floating mode with a warning', async () => {
    await startWidget(script({ 'data-container': '#missing' }), createFetch() as unknown as typeof fetch);

    expect(host()!.parentElement).toBe(document.body);
    expect(host()!.shadowRoot!.querySelector('.pmf-launcher')).not.toBeNull();
    expect(console.warn).toHaveBeenCalledWith(expect.stringContaining('#missing'));
  });

  test('an invalid container selector falls back to floating mode with a warning', async () => {
    const widget = await startWidget(script({ 'data-container': '#[' }), createFetch() as unknown as typeof fetch);

    expect(widget).not.toBeNull();
    expect(host()!.parentElement).toBe(document.body);
    expect(host()!.shadowRoot!.querySelector('.pmf-launcher')).not.toBeNull();
    expect(console.warn).toHaveBeenCalledTimes(1);
    expect(console.warn).toHaveBeenCalledWith(expect.stringContaining('#['));
  });

  test('applies a primary colour', async () => {
    await startWidget(script({ 'data-primary-color': '#198754' }), createFetch() as unknown as typeof fetch);

    expect(host()!.style.getPropertyValue('--pmf-primary')).toBe('#198754');
  });

  test.each([
    [403, 'the origin of this page is not in the allowed origins of the phpMyFAQ installation (403).'],
    [404, 'the widget is disabled on the phpMyFAQ installation, or the installation runs in login-only mode (404).'],
    [500, 'the phpMyFAQ installation answered with an error (500).'],
  ])('renders nothing and names the cause when the bootstrap request answers %d', async (status, message) => {
    const widget = await startWidget(script(), createFetch(status) as unknown as typeof fetch);

    expect(widget).toBeNull();
    expect(host()).toBeNull();
    expect(console.warn).toHaveBeenCalledTimes(1);
    expect(console.warn).toHaveBeenCalledWith(`phpMyFAQ widget: ${message}`);
  });

  test('renders nothing when the installation cannot be reached', async () => {
    const fetchFn = vi.fn(() => Promise.reject(new TypeError('Failed to fetch')));

    await expect(startWidget(script(), fetchFn as unknown as typeof fetch)).resolves.toBeNull();
    expect(host()).toBeNull();
    expect(console.warn).toHaveBeenCalledTimes(1);
    expect(console.warn).toHaveBeenCalledWith(
      'phpMyFAQ widget: the phpMyFAQ installation could not be reached (0). Check the address in the src attribute and the Content Security Policy of this page.'
    );
  });

  test('renders nothing when the installation answers with something else than the widget', async () => {
    const fetchFn = vi.fn(() => Promise.resolve(respond('<html>portal</html>')));

    await expect(startWidget(script(), fetchFn as unknown as typeof fetch)).resolves.toBeNull();
    expect(host()).toBeNull();
    expect(console.warn).toHaveBeenCalledTimes(1);
    expect(console.warn).toHaveBeenCalledWith(
      'phpMyFAQ widget: unexpected answer from the phpMyFAQ installation. Check the address in the src attribute.'
    );
  });

  test('returns null with a warning when there is no script or it has no src', async () => {
    const fetchFn = vi.fn();

    await expect(startWidget(null, fetchFn as unknown as typeof fetch)).resolves.toBeNull();
    await expect(startWidget(document.createElement('script'), fetchFn as unknown as typeof fetch)).resolves.toBeNull();

    expect(fetchFn).not.toHaveBeenCalled();
    expect(host()).toBeNull();
    expect(console.warn).toHaveBeenCalledTimes(2);
  });

  test('two script tags started at the same time mount one widget and ask the server once', async () => {
    const fetchFn = createFetch();

    const pending = [
      startWidget(script(), fetchFn as unknown as typeof fetch),
      startWidget(script(), fetchFn as unknown as typeof fetch),
    ];
    const [first, second] = await Promise.all(pending);

    expect(document.querySelectorAll('[data-pmf-widget]')).toHaveLength(1);
    expect(first).not.toBeNull();
    expect(second).toBe(first);
    expect(fetchFn.mock.calls.filter(([url]) => (url as string).includes('/api/widget/bootstrap'))).toHaveLength(1);
  });

  test('a failed start gives the claim back so a later script tag can try again', async () => {
    expect(await startWidget(script(), createFetch(404) as unknown as typeof fetch)).toBeNull();

    const widget = await startWidget(script(), createFetch() as unknown as typeof fetch);

    expect(widget).not.toBeNull();
    expect(document.querySelectorAll('[data-pmf-widget]')).toHaveLength(1);
  });

  test('a second script tag does not create a second widget', async () => {
    const first = await startWidget(script(), createFetch() as unknown as typeof fetch);
    const second = await startWidget(script(), createFetch() as unknown as typeof fetch);

    expect(document.querySelectorAll('[data-pmf-widget]')).toHaveLength(1);
    expect(second).toBe(first);
  });

  test('attaches the contact form helper to data-deflect and opens the panel from a suggestion', async () => {
    vi.useFakeTimers();
    await startWidget(script({ 'data-deflect': '#message' }), createFetch() as unknown as typeof fetch);

    const field = document.querySelector<HTMLTextAreaElement>('#message')!;
    field.value = 'password reset';
    field.dispatchEvent(new Event('input', { bubbles: true }));
    await vi.advanceTimersByTimeAsync(400);
    await flush();

    const suggestions = document.querySelector('[data-pmf-widget-suggestions]')!.shadowRoot!;
    suggestions.querySelector('button')!.click();
    await flush();

    expect(host()!.shadowRoot!.querySelector<HTMLElement>('.pmf-panel')!.hidden).toBe(false);
    vi.useRealTimers();
  });

  test('warns when data-deflect matches no text field', async () => {
    await startWidget(script({ 'data-deflect': '#help' }), createFetch() as unknown as typeof fetch);

    expect(document.querySelector('[data-pmf-widget-suggestions]')).toBeNull();
    expect(console.warn).toHaveBeenCalledWith(expect.stringContaining('#help'));
  });

  test('an invalid data-deflect selector watches nothing and does not throw', async () => {
    const widget = await startWidget(script({ 'data-deflect': '#[' }), createFetch() as unknown as typeof fetch);

    expect(widget).not.toBeNull();
    expect(document.querySelector('[data-pmf-widget-suggestions]')).toBeNull();
    expect(console.warn).toHaveBeenCalledTimes(1);
    expect(console.warn).toHaveBeenCalledWith(expect.stringContaining('#['));
  });

  test('watchField with an invalid selector warns and does not throw', async () => {
    const widget = await startWidget(script(), createFetch() as unknown as typeof fetch);

    expect(() => widget!.watchField('#[')).not.toThrow();
    expect(document.querySelector('[data-pmf-widget-suggestions]')).toBeNull();
    expect(console.warn).toHaveBeenCalledTimes(1);
    expect(console.warn).toHaveBeenCalledWith(expect.stringContaining('#['));
  });

  test('the suggestions carry the primary colour of the widget', async () => {
    vi.useFakeTimers();
    await startWidget(
      script({ 'data-deflect': '#message', 'data-primary-color': '#198754' }),
      createFetch() as unknown as typeof fetch
    );

    expect(
      document.querySelector<HTMLElement>('[data-pmf-widget-suggestions]')!.style.getPropertyValue('--pmf-primary')
    ).toBe('#198754');
    vi.useRealTimers();
  });

  test('setContext reloads the start list with the merged context', async () => {
    const fetchFn = createFetch();
    const widget = await startWidget(script({ 'data-categories': '1' }), fetchFn as unknown as typeof fetch);

    widget!.setContext({ tags: ['billing'] });
    await flush();

    expect(fetchFn.mock.calls.at(-1)![0]).toBe(
      'https://faq.example.com/api/widget/faqs?lang=en&categories=1&tags=billing'
    );
  });

  test('waits for the document when it runs before the body exists', async () => {
    const readyState = vi.spyOn(document, 'readyState', 'get').mockReturnValue('loading');
    const pending = startWidget(script(), createFetch() as unknown as typeof fetch);
    await flush();
    expect(host()).toBeNull();

    readyState.mockReturnValue('interactive');
    document.dispatchEvent(new Event('DOMContentLoaded'));
    await pending;

    expect(host()).not.toBeNull();
  });
});
