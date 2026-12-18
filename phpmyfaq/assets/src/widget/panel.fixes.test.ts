import { beforeEach, describe, expect, test, vi } from 'vitest';
import type { Labels, WidgetApi } from './api';
import { WidgetRequestError } from './api';
import { createPanel, type Panel } from './panel';
import type { WidgetContext } from './config';

const labels: Labels = {
  open: 'Help',
  close: 'Close help',
  title: 'Help',
  searchLabel: 'Search the FAQ',
  startHeading: 'Questions',
  resultsHeading: 'Questions',
  resultsCount: '%d results',
  noResults: 'No matching FAQs found.',
  loading: 'Loading …',
  error: 'The FAQ could not be loaded.',
  notAvailable: 'This FAQ is not available.',
  back: 'Back',
  openInFaq: 'Open in FAQ',
  visitFaq: 'Go to the FAQ',
  suggestions: 'These answers might help:',
};

const summary = (id: number, question: string) => ({
  id,
  language: 'en',
  question,
  excerpt: '',
  url: `https://faq.example.com/${id}`,
});

const detail = (url: string) => ({ id: 3, language: 'en', question: 'Q', answer: '<p>a</p>', url });

const flush = async (): Promise<void> => {
  for (let i = 0; i < 5; i++) {
    await Promise.resolve();
  }
};

describe('createPanel fixes', () => {
  let api: { [K in keyof WidgetApi]: ReturnType<typeof vi.fn> };
  let panel: Panel;
  let onClose: ReturnType<typeof vi.fn>;
  const context: WidgetContext = { categories: [1], tags: [], search: '' };

  const make = (faqUrl = 'https://faq.example.com/', withClose = true): Panel => {
    panel = createPanel({
      api: api as unknown as WidgetApi,
      labels,
      faqUrl,
      context,
      onClose: withClose ? (onClose as unknown as () => void) : undefined,
    });
    document.body.innerHTML = '';
    document.body.append(panel.element);
    return panel;
  };
  const $ = <T extends HTMLElement>(selector: string): T => panel.element.querySelector<T>(selector)!;
  const items = (): HTMLButtonElement[] => [...panel.element.querySelectorAll<HTMLButtonElement>('.pmf-list button')];
  const input = (): HTMLInputElement => $<HTMLInputElement>('input[type="search"]');
  const typeNow = (value: string): void => {
    input().value = value;
    input().dispatchEvent(new Event('input', { bubbles: true }));
  };
  const type = async (value: string): Promise<void> => {
    typeNow(value);
    await vi.advanceTimersByTimeAsync(300);
    await flush();
  };

  beforeEach(() => {
    vi.useFakeTimers();
    onClose = vi.fn();
    api = {
      bootstrap: vi.fn(),
      startList: vi.fn(() => Promise.resolve([summary(1, 'First'), summary(2, 'Second')])),
      search: vi.fn(() => Promise.resolve([summary(3, 'Hit'), summary(4, 'Other hit')])),
      faq: vi.fn(() => Promise.resolve(detail('https://faq.example.com/3'))),
      logSearch: vi.fn(),
    };
    make();
  });

  test('a pending search does not replace the opened answer', async () => {
    await panel.load();
    typeNow('password');
    items()[0].click();
    await flush();
    await vi.advanceTimersByTimeAsync(300);
    await flush();

    expect(panel.element.querySelector('.pmf-detail')).not.toBeNull();
    expect(api.search).not.toHaveBeenCalled();
  });

  test('a pending search does not replace the start list of a new context', async () => {
    await panel.load();
    let resolveContext: (value: unknown) => void = () => undefined;
    api.startList.mockImplementationOnce(() => new Promise((resolve) => (resolveContext = resolve)));
    typeNow('password');
    const pending = panel.setContext({ categories: [], tags: ['x'], search: '' });
    await vi.advanceTimersByTimeAsync(400);

    expect(api.startList).toHaveBeenCalledTimes(2);
    expect(api.search).not.toHaveBeenCalled();

    resolveContext([summary(7, 'New list')]);
    await pending;
    expect(items().map((item) => item.textContent)).toEqual(['New list']);
  });

  test('Enter before the pause runs the search at once and logs it once', async () => {
    await panel.load();
    typeNow('password');
    input().dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    await flush();
    await vi.advanceTimersByTimeAsync(400);
    await flush();

    expect(api.search).toHaveBeenCalledTimes(1);
    expect(api.logSearch).toHaveBeenCalledTimes(1);
    expect(api.logSearch).toHaveBeenCalledWith('password');
  });

  test('Enter twice on the displayed term logs once', async () => {
    await panel.load();
    await type('password');
    input().dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    input().dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    await flush();

    expect(api.search).toHaveBeenCalledTimes(1);
    expect(api.logSearch).toHaveBeenCalledTimes(1);
  });

  test('a new context during the confirmed search is not logged for the old term', async () => {
    await panel.load();
    await type('password');
    await panel.showFaq(3);

    let resolveSearch: (value: unknown) => void = () => undefined;
    api.search.mockImplementationOnce(() => new Promise((resolve) => (resolveSearch = resolve)));
    api.startList.mockImplementationOnce(() => new Promise(() => undefined));
    input().dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    await flush();
    void panel.setContext({ categories: [2], tags: [], search: '' });
    resolveSearch([summary(3, 'Hit')]);
    await flush();

    expect(api.logSearch).not.toHaveBeenCalled();
  });

  test('a new context lets the same term be logged again', async () => {
    await panel.load();
    await type('password');
    input().dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    await panel.setContext(context);
    await type('password');
    input().dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));

    expect(api.logSearch).toHaveBeenCalledTimes(2);
  });

  test.each(['javascript:alert(1)', 'data:text/html,x', 'not a url'])('no href for the FAQ link %s', async (url) => {
    api.faq.mockResolvedValueOnce(detail(url));
    await panel.showFaq(3);

    const link = $<HTMLAnchorElement>('a.pmf-open');
    expect(link.hasAttribute('href')).toBe(false);
  });

  test('an https FAQ link opens in a new tab', async () => {
    await panel.showFaq(3);

    const link = $<HTMLAnchorElement>('a.pmf-open');
    expect(link.getAttribute('href')).toBe('https://faq.example.com/3');
    expect(link.target).toBe('_blank');
    expect(link.rel).toBe('noopener noreferrer');
  });

  test.each(['javascript:alert(1)', 'data:text/html,x', 'not a url'])('no href for faqUrl %s', async (url) => {
    api.startList.mockRejectedValueOnce(new WidgetRequestError(0));
    make(url);
    await panel.load();

    expect($<HTMLAnchorElement>('.pmf-message a').hasAttribute('href')).toBe(false);
  });

  test('the faqUrl link opens in a new tab', async () => {
    api.startList.mockRejectedValueOnce(new WidgetRequestError(0));
    await panel.load();

    const link = $<HTMLAnchorElement>('.pmf-message a');
    expect(link.getAttribute('href')).toBe('https://faq.example.com/');
    expect(link.target).toBe('_blank');
    expect(link.rel).toBe('noopener noreferrer');
  });

  test('focus goes to the Back button when the opened FAQ fails', async () => {
    await panel.load();
    items()[0].focus();
    api.faq.mockRejectedValueOnce(new WidgetRequestError(404));
    items()[0].click();
    await flush();

    expect(document.activeElement).toBe($('.pmf-back'));
  });

  test('focus goes to the message when a search fails', async () => {
    await panel.load();
    items()[0].focus();
    api.search.mockRejectedValueOnce(new WidgetRequestError(0));
    await type('password');

    expect(document.activeElement).toBe($('.pmf-message'));
    expect($('.pmf-message').getAttribute('tabindex')).toBe('-1');
  });

  test('a hit of the start list is never logged, even with equal headings', async () => {
    await panel.load();
    await type('password');
    await type('pa');
    items()[0].click();
    await flush();

    expect(api.logSearch).not.toHaveBeenCalled();
  });

  test('logs the term of the displayed results, not the current input', async () => {
    await panel.load();
    await type('password');
    typeNow('something else');
    items()[0].click();
    await flush();

    expect(api.logSearch).toHaveBeenCalledWith('password');
  });

  test('Escape does not reach the host page', () => {
    const host = vi.fn();
    document.body.addEventListener('keydown', host);
    panel.element.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));

    expect(onClose).toHaveBeenCalledTimes(1);
    expect(host).not.toHaveBeenCalled();
  });

  test('renders no empty list for an empty result', async () => {
    api.search.mockResolvedValueOnce([]);
    await panel.load();
    await type('nothing');

    expect(panel.element.querySelector('ul')).toBeNull();
    expect($('.pmf-message').textContent).toBe('No matching FAQs found.');
  });

  test('shows the loading label while a request is pending and never leaves it behind', async () => {
    let resolveStart: (value: unknown) => void = () => undefined;
    api.startList.mockImplementationOnce(() => new Promise((resolve) => (resolveStart = resolve)));
    const loading = panel.load();

    expect($('.pmf-loading').textContent).toBe('Loading …');
    expect($('[aria-live]').textContent).toBe('Loading …');
    resolveStart([summary(1, 'First')]);
    await loading;
    expect(panel.element.querySelector('.pmf-loading')).toBeNull();

    let resolveFirst: (value: unknown) => void = () => undefined;
    api.search.mockImplementationOnce(() => new Promise((resolve) => (resolveFirst = resolve)));
    api.search.mockImplementationOnce(() => Promise.resolve([summary(9, 'Latest')]));
    await type('first');
    expect($('.pmf-loading')).not.toBeNull();
    await type('second');
    resolveFirst([summary(8, 'Stale')]);
    await flush();

    expect(panel.element.querySelector('.pmf-loading')).toBeNull();
    expect(items().map((item) => item.textContent)).toEqual(['Latest']);
  });
  test('Enter on the term of an opened FAQ shows its results again', async () => {
    make();
    await panel.load();
    await flush();
    await type('hits');
    items()[0].click();
    await flush();
    expect(panel.element.querySelector('.pmf-detail')).not.toBeNull();

    input().dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    await flush();

    expect(panel.element.querySelector('.pmf-detail')).toBeNull();
    expect(items().map((item) => item.textContent)).toEqual(['Hit', 'Other hit']);
    expect(api.logSearch).toHaveBeenCalledTimes(1);
  });

  test('a search response that arrives after the input changed is not shown', async () => {
    make();
    await panel.load();
    await flush();
    let resolveFirst: (value: unknown) => void = () => undefined;
    api.search.mockImplementationOnce(() => new Promise((resolve) => (resolveFirst = resolve)));

    await type('first');
    typeNow('fi');
    resolveFirst([summary(8, 'Stale')]);
    await flush();

    expect(items().map((item) => item.textContent)).not.toContain('Stale');
  });
});
