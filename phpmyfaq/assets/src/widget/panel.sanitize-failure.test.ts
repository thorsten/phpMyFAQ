import { describe, expect, test, vi } from 'vitest';
import type { Labels, WidgetApi } from './api';
import { createPanel } from './panel';

vi.mock('./sanitize', () => ({
  sanitizeAnswer: () => {
    throw new RangeError('Maximum call stack size exceeded');
  },
}));

const labels = {
  title: 'Help',
  close: 'Close help',
  searchLabel: 'Search the FAQ',
  startHeading: 'Frequently asked questions',
  error: 'The FAQ could not be loaded.',
  notAvailable: 'This FAQ is not available.',
  back: 'Back',
  openInFaq: 'Open in FAQ',
  visitFaq: 'Go to the FAQ',
  loading: 'Loading …',
} as Labels;

describe('createPanel when the answer cannot be sanitized', () => {
  test('shows the error state instead of a broken panel', async () => {
    const api = {
      faq: vi.fn(() =>
        Promise.resolve({ id: 3, language: 'en', question: 'Q', answer: '<p>x</p>', url: 'https://faq.example.com/3' })
      ),
    } as unknown as WidgetApi;
    const panel = createPanel({
      api,
      labels,
      faqUrl: 'https://faq.example.com/',
      context: { categories: [], tags: [], search: '' },
    });

    await panel.showFaq(3);

    expect(panel.element.querySelector('.pmf-message')?.textContent).toContain('The FAQ could not be loaded.');
    expect(panel.element.querySelector('.pmf-answer')).toBeNull();
    expect(panel.element.querySelector('.pmf-back')).not.toBeNull();
  });
});
