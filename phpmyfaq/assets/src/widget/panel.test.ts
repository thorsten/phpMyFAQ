import { beforeEach, describe, expect, test, vi } from 'vitest';
import { WidgetRequestError, type Labels, type WidgetApi } from './api';
import { createPanel, type Panel } from './panel';

const labels: Labels = {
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
};

const summary = (id: number, question: string) => ({
  id,
  language: 'en',
  question,
  excerpt: `Excerpt ${id}`,
  url: `https://faq.example.com/content/1/${id}/en/x.html`,
});

const createApiMock = (): { [K in keyof WidgetApi]: ReturnType<typeof vi.fn> } => ({
  bootstrap: vi.fn(),
  startList: vi.fn(() => Promise.resolve([summary(1, 'First question'), summary(2, 'Second question')])),
  search: vi.fn(() => Promise.resolve([summary(3, 'Reset <b>password</b>'), summary(4, 'Change password')])),
  faq: vi.fn(() =>
    Promise.resolve({
      id: 3,
      language: 'en',
      question: 'Reset password',
      answer: '<p>Use the form.</p><script>alert(1)</script>',
      url: 'https://faq.example.com/content/1/3/en/reset-password.html',
    })
  ),
  logSearch: vi.fn(),
});

const flush = async (): Promise<void> => {
  await Promise.resolve();
  await Promise.resolve();
  await Promise.resolve();
};

describe('createPanel', () => {
  let api: ReturnType<typeof createApiMock>;
  let panel: Panel;
  let onClose: ReturnType<typeof vi.fn>;

  const $ = <T extends HTMLElement>(selector: string): T => panel.element.querySelector<T>(selector)!;
  const items = (): HTMLButtonElement[] => [...panel.element.querySelectorAll<HTMLButtonElement>('.pmf-list button')];
  const type = async (value: string): Promise<void> => {
    const input = $<HTMLInputElement>('input[type="search"]');
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    await vi.advanceTimersByTimeAsync(300);
    await flush();
  };

  beforeEach(() => {
    vi.useFakeTimers();
    document.body.innerHTML = '';
    api = createApiMock();
    onClose = vi.fn();
    panel = createPanel({
      api: api as unknown as WidgetApi,
      labels,
      faqUrl: 'https://faq.example.com/',
      context: { categories: [1], tags: [], search: '' },
      onClose: onClose as unknown as () => void,
    });
    document.body.append(panel.element);
  });

  test('is a labelled dialog with a labelled search field', () => {
    expect(panel.element.getAttribute('role')).toBe('dialog');
    expect(panel.element.getAttribute('aria-label')).toBe('Help');
    const input = $<HTMLInputElement>('input[type="search"]');
    expect(panel.element.querySelector(`label[for="${input.id}"]`)?.textContent).toBe('Search the FAQ');
  });

  test('loads the start list for the context once', async () => {
    await panel.load();
    await panel.load();

    expect(api.startList).toHaveBeenCalledTimes(1);
    expect(api.startList).toHaveBeenCalledWith({ categories: [1], tags: [], search: '' });
    expect($('.pmf-heading').textContent).toBe('Frequently asked questions');
    expect(items().map((item) => item.textContent)).toEqual(['First question', 'Second question']);
  });

  test('reloads the start list when the context changes', async () => {
    await panel.load();
    await panel.setContext({ categories: [], tags: ['billing'], search: '' });

    expect(api.startList).toHaveBeenCalledTimes(2);
    expect(api.startList).toHaveBeenLastCalledWith({ categories: [], tags: ['billing'], search: '' });
  });

  test('searches after a pause, shows the hits as text and announces the count', async () => {
    await panel.load();
    await type('password');

    expect(api.search).toHaveBeenCalledTimes(1);
    expect(api.search).toHaveBeenCalledWith('password', [1]);
    expect($('.pmf-heading').textContent).toBe('Search results');
    expect(items()[0].textContent).toBe('Reset <b>password</b>');
    expect(items()[0].querySelector('b')).toBeNull();
    expect($('[aria-live]').textContent).toBe('2 results');
    expect(api.logSearch).not.toHaveBeenCalled();
  });

  test('does not search for fewer than three characters and returns to the start list', async () => {
    await panel.load();
    await type('password');
    await type('pa');

    expect(api.search).toHaveBeenCalledTimes(1);
    expect($('.pmf-heading').textContent).toBe('Frequently asked questions');
    expect(items()).toHaveLength(2);
  });

  test('shows the answer of the latest input when responses arrive out of order', async () => {
    await panel.load();
    let resolveFirst: (value: unknown) => void = () => undefined;
    api.search.mockImplementationOnce(() => new Promise((resolve) => (resolveFirst = resolve)));
    api.search.mockImplementationOnce(() => Promise.resolve([summary(9, 'Latest')]));

    await type('first');
    await type('second');
    resolveFirst([summary(8, 'Stale')]);
    await flush();

    expect(items().map((item) => item.textContent)).toEqual(['Latest']);
  });

  test('announces an empty result', async () => {
    api.search.mockResolvedValueOnce([]);
    await panel.load();
    await type('nothing');

    expect(items()).toHaveLength(0);
    expect($('[aria-live]').textContent).toBe('No matching FAQs found.');
  });

  test('logs the search once when Enter is pressed', async () => {
    await panel.load();
    await type('password');
    const input = $<HTMLInputElement>('input[type="search"]');
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));

    expect(api.logSearch).toHaveBeenCalledTimes(1);
    expect(api.logSearch).toHaveBeenCalledWith('password');
  });

  test('moves through the hits with the arrow keys', async () => {
    await panel.load();
    const input = $<HTMLInputElement>('input[type="search"]');
    input.focus();

    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
    expect(document.activeElement).toBe(items()[0]);

    items()[0].dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
    expect(document.activeElement).toBe(items()[1]);

    items()[1].dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
    expect(document.activeElement).toBe(items()[1]);

    items()[1].dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowUp', bubbles: true }));
    items()[0].dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowUp', bubbles: true }));
    expect(document.activeElement).toBe(input);
  });

  test('opens a hit: sanitized answer, link to the FAQ, focus on the heading, search logged', async () => {
    await panel.load();
    await type('password');
    items()[0].click();
    await flush();

    expect(api.faq).toHaveBeenCalledWith(3);
    expect(api.logSearch).toHaveBeenCalledWith('password');
    const heading = $('.pmf-detail h2');
    expect(heading.textContent).toBe('Reset password');
    expect(document.activeElement).toBe(heading);
    expect($('.pmf-answer').innerHTML).toBe('<p>Use the form.</p>');
    const link = $<HTMLAnchorElement>('.pmf-detail a.pmf-open');
    expect(link.href).toBe('https://faq.example.com/content/1/3/en/reset-password.html');
    expect(link.target).toBe('_blank');
    expect(link.rel).toBe('noopener noreferrer');
    expect(link.textContent).toBe('Open in FAQ');
  });

  test('does not log a search when a FAQ of the start list is opened', async () => {
    await panel.load();
    items()[0].click();
    await flush();

    expect(api.logSearch).not.toHaveBeenCalled();
  });

  test('Back returns to the list and to the hit that was opened', async () => {
    await panel.load();
    await type('password');
    items()[1].click();
    await flush();
    $<HTMLButtonElement>('.pmf-back').click();
    await flush();

    expect(panel.element.querySelector('.pmf-detail')).toBeNull();
    expect(items()).toHaveLength(2);
    expect(document.activeElement).toBe(items()[1]);
  });

  test('shows "not available" for a FAQ that is gone or restricted', async () => {
    api.faq.mockRejectedValueOnce(new WidgetRequestError(404));
    await panel.load();
    await panel.showFaq(811);

    expect($('.pmf-message').textContent).toContain('This FAQ is not available.');
    expect(panel.element.querySelector('.pmf-answer')).toBeNull();
  });

  test('shows an error with a link to the FAQ site and retries on the next input', async () => {
    api.startList.mockRejectedValueOnce(new WidgetRequestError(0));
    await panel.load();

    expect($('.pmf-message').textContent).toContain('The FAQ could not be loaded.');
    expect($<HTMLAnchorElement>('.pmf-message a').href).toBe('https://faq.example.com/');
    expect($('[aria-live]').textContent).toBe('The FAQ could not be loaded.');

    await type('password');
    expect(items()).toHaveLength(2);
    expect(panel.element.querySelector('.pmf-message')).toBeNull();
  });

  test('Escape and the close button call onClose', () => {
    panel.element.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    $<HTMLButtonElement>('.pmf-close').click();

    expect(onClose).toHaveBeenCalledTimes(2);
    expect($('.pmf-close').getAttribute('aria-label')).toBe('Close help');
  });

  test('renders no close button and ignores Escape without onClose (inline mode)', () => {
    const inline = createPanel({
      api: api as unknown as WidgetApi,
      labels,
      faqUrl: 'https://faq.example.com/',
      context: { categories: [], tags: [], search: '' },
    });

    expect(inline.element.querySelector('.pmf-close')).toBeNull();
    expect(inline.element.getAttribute('role')).toBe('region');
    expect(() =>
      inline.element.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    ).not.toThrow();
  });

  test('focus() moves the focus to the search field', () => {
    panel.focus();
    expect(document.activeElement).toBe($('input[type="search"]'));
  });
});
