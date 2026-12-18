import { beforeEach, describe, expect, test, vi } from 'vitest';
import type { Labels, WidgetApi } from './api';
import { watchField } from './deflect';

const labels = { suggestions: 'These answers might help:' } as Labels;
const hit = (id: number) => ({
  id,
  language: 'en',
  question: `Question ${id}`,
  excerpt: '',
  url: `https://faq.example.com/${id}`,
});

describe('watchField', () => {
  let field: HTMLTextAreaElement;
  let search: ReturnType<typeof vi.fn>;
  let logSearch: ReturnType<typeof vi.fn>;
  let onOpen: ReturnType<typeof vi.fn<(faqId: number) => void>>;

  const host = (): HTMLElement | null => document.querySelector('[data-pmf-widget-suggestions]');
  const box = (): HTMLElement => host()!.shadowRoot!.querySelector<HTMLElement>('.pmf-suggestions')!;
  const type = async (value: string, wait = 400): Promise<void> => {
    field.value = value;
    field.dispatchEvent(new Event('input', { bubbles: true }));
    await vi.advanceTimersByTimeAsync(wait);
    await Promise.resolve();
    await Promise.resolve();
  };

  beforeEach(() => {
    vi.useFakeTimers();
    document.body.innerHTML = '<form><textarea id="message"></textarea><button>Send</button></form>';
    field = document.querySelector('#message')!;
    search = vi.fn(() => Promise.resolve([hit(1), hit(2), hit(3), hit(4)]));
    logSearch = vi.fn();
    onOpen = vi.fn<(faqId: number) => void>();
    watchField(field, {
      api: { search, logSearch } as unknown as WidgetApi,
      labels,
      styles: '.pmf-suggestions{}',
      theme: 'auto',
      categories: [5],
      onOpen,
    });
  });

  test('renders nothing until there is something to suggest', () => {
    expect(host()).not.toBeNull();
    expect(box().hidden).toBe(true);
    expect(host()!.previousElementSibling).toBe(field);
  });

  test('searches after a pause of 400 ms and shows at most three hits below the field', async () => {
    await type('I cannot reset my password', 399);
    expect(search).not.toHaveBeenCalled();

    await vi.advanceTimersByTimeAsync(1);
    await Promise.resolve();
    await Promise.resolve();

    expect(search).toHaveBeenCalledWith('I cannot reset my password', [5]);
    expect(logSearch).not.toHaveBeenCalled();
    expect(box().hidden).toBe(false);
    expect(box().querySelector('p')!.textContent).toBe('These answers might help:');
    expect([...box().querySelectorAll('button')].map((button) => button.textContent)).toEqual([
      'Question 1',
      'Question 2',
      'Question 3',
    ]);
  });

  test('waits for the user to stop typing', async () => {
    await type('pass', 200);
    await type('password', 200);
    await type('password reset', 400);

    expect(search).toHaveBeenCalledTimes(1);
    expect(search).toHaveBeenCalledWith('password reset', [5]);
  });

  test('does not search below three characters and hides old suggestions', async () => {
    await type('password');
    await type('pa');

    expect(search).toHaveBeenCalledTimes(1);
    expect(box().hidden).toBe(true);
  });

  test('searches with the last 200 characters of a long text', async () => {
    await type(`${'x'.repeat(300)} password`);

    expect((search.mock.calls[0][0] as string).length).toBe(200);
    expect(search.mock.calls[0][0]).toMatch(/ password$/);
  });

  test('opening a hit calls onOpen and does not submit the form', async () => {
    const submit = vi.fn((event: Event) => event.preventDefault());
    document.querySelector('form')!.addEventListener('submit', submit);
    await type('password');

    const button = box().querySelector('button')!;
    expect(button.type).toBe('button');
    button.click();

    expect(onOpen).toHaveBeenCalledWith(1);
    expect(submit).not.toHaveBeenCalled();
  });

  test('hides the suggestions when the search fails or finds nothing', async () => {
    await type('password');
    search.mockRejectedValueOnce(new Error('offline'));
    await type('password reset');
    expect(box().hidden).toBe(true);

    search.mockResolvedValueOnce([]);
    await type('something else');
    expect(box().hidden).toBe(true);
  });

  test('ignores a stale response', async () => {
    let resolveFirst: (value: unknown) => void = () => undefined;
    search.mockImplementationOnce(() => new Promise((resolve) => (resolveFirst = resolve)));
    search.mockImplementationOnce(() => Promise.resolve([hit(9)]));

    await type('first term');
    await type('second term');
    resolveFirst([hit(8)]);
    await Promise.resolve();
    await Promise.resolve();

    expect([...box().querySelectorAll('button')].map((button) => button.textContent)).toEqual(['Question 9']);
  });

  test('a response that arrives after the text changed is not shown', async () => {
    let resolveFirst: (value: unknown) => void = () => undefined;
    search.mockImplementationOnce(() => new Promise((resolve) => (resolveFirst = resolve)));

    await type('first term');
    field.value = 'first term, and more';
    field.dispatchEvent(new Event('input', { bubbles: true }));
    resolveFirst([hit(8)]);
    await Promise.resolve();
    await Promise.resolve();

    expect(box().hidden).toBe(true);
  });

  test('watching the same field twice attaches one helper', () => {
    watchField(field, {
      api: { search } as unknown as WidgetApi,
      labels,
      styles: '',
      theme: 'auto',
      categories: [],
      onOpen,
    });

    expect(document.querySelectorAll('[data-pmf-widget-suggestions]')).toHaveLength(1);
  });

  test('shows a server string as text, never as markup', async () => {
    search.mockResolvedValueOnce([{ ...hit(1), question: '<img src=x onerror=alert(1)>' }]);
    await type('password');

    expect(box().querySelector('img')).toBeNull();
    expect(box().querySelector('button')!.textContent).toBe('<img src=x onerror=alert(1)>');
  });

  test('sets the primary colour of the widget on the suggestions host', () => {
    document.body.innerHTML = '<textarea id="other"></textarea>';
    const other = document.querySelector<HTMLTextAreaElement>('#other')!;
    watchField(other, {
      api: { search } as unknown as WidgetApi,
      labels,
      styles: '',
      theme: 'auto',
      categories: [],
      primaryColor: '#198754',
      onOpen,
    });

    expect(host()!.style.getPropertyValue('--pmf-primary')).toBe('#198754');
  });
});
