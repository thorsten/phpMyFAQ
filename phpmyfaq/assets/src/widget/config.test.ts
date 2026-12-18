import { beforeEach, describe, expect, test, vi } from 'vitest';
import { readConfig } from './config';

const script = (
  attributes: Record<string, string> = {},
  src = 'https://faq.example.com/support/assets/public/widget.js'
): HTMLScriptElement => {
  const element = document.createElement('script');
  element.src = src;
  Object.entries(attributes).forEach(([name, value]) => element.setAttribute(name, value));
  return element;
};

describe('readConfig', () => {
  beforeEach(() => {
    document.documentElement.lang = '';
  });

  test('derives the instance URL from the script source', () => {
    expect(readConfig(script()).instanceUrl).toBe('https://faq.example.com/support/');
    expect(readConfig(script({}, 'https://faq.example.com/assets/public/widget.js?v=4.3.0')).instanceUrl).toBe(
      'https://faq.example.com/'
    );
  });

  test('uses the defaults without attributes', () => {
    expect(readConfig(script())).toEqual({
      instanceUrl: 'https://faq.example.com/support/',
      language: '',
      categories: [],
      tags: [],
      search: '',
      position: 'bottom-right',
      container: null,
      theme: 'auto',
      primaryColor: null,
      deflect: null,
    });
  });

  test('reads every attribute', () => {
    const config = readConfig(
      script({
        'data-language': 'de',
        'data-categories': '3, 5,5',
        'data-tags': ' billing , returns ',
        'data-search': ' invoice ',
        'data-position': 'bottom-left',
        'data-container': '#help',
        'data-theme': 'dark',
        'data-primary-color': '#0d6efd',
        'data-deflect': '#message',
      })
    );

    expect(config).toMatchObject({
      language: 'de',
      categories: [3, 5],
      tags: ['billing', 'returns'],
      search: 'invoice',
      position: 'bottom-left',
      container: '#help',
      theme: 'dark',
      primaryColor: '#0d6efd',
      deflect: '#message',
    });
  });

  test('keeps a regional language code in the form of the installation', () => {
    expect(readConfig(script({ 'data-language': 'pt-BR' })).language).toBe('pt_br');
    expect(readConfig(script({ 'data-language': 'de-DE' })).language).toBe('de_de');
    expect(readConfig(script({ 'data-language': 'PT_br' })).language).toBe('pt_br');
    expect(readConfig(script({ 'data-language': 'DE' })).language).toBe('de');
  });

  test('accepts complete BCP 47 tags and keeps their language and region', () => {
    const warn = vi.fn();
    const language = (tag: string): string => readConfig(script({ 'data-language': tag }), document, warn).language;

    expect(language('sr-Latn')).toBe('sr');
    expect(language('sr-Latn-RS')).toBe('sr_rs');
    expect(language('zh-Hant-TW')).toBe('zh_tw');
    expect(language('es-419')).toBe('es');
    expect(language('de-DE-1996')).toBe('de_de');
    expect(language('en-US-u-ca-gregory')).toBe('en_us');
    expect(language('en-x-custom')).toBe('en');
    expect(language('gsw-CH')).toBe('');
    expect(warn).not.toHaveBeenCalled();
  });

  test('rejects malformed tags', () => {
    ['english', 'en-', 'en--US', 'x-private', 'en-US-x', 'e1-US'].forEach((tag) => {
      const warn = vi.fn();
      expect(readConfig(script({ 'data-language': tag }), document, warn).language).toBe('');
      expect(warn).toHaveBeenCalledTimes(1);
    });
  });

  test('falls back to the language of the host page', () => {
    document.documentElement.lang = 'fr-CA';
    expect(readConfig(script()).language).toBe('fr_ca');
  });

  test('ignores invalid values, warns once per attribute and uses the default', () => {
    const warn = vi.fn();
    const config = readConfig(
      script({
        'data-language': '<script>',
        'data-categories': 'a,-1,0,2',
        'data-position': 'top',
        'data-theme': 'pink',
        'data-primary-color': 'red;background:url(x)',
      }),
      document,
      warn
    );

    expect(config.language).toBe('');
    expect(config.categories).toEqual([2]);
    expect(config.position).toBe('bottom-right');
    expect(config.theme).toBe('auto');
    expect(config.primaryColor).toBeNull();
    expect(warn).toHaveBeenCalledTimes(5);
    expect(warn.mock.calls[0][0]).toContain('data-language');
  });

  test('accepts the common colour notations', () => {
    ['#fff', '#0d6efd', '#0d6efdcc', 'rebeccapurple', 'rgb(13, 110, 253)', 'hsl(216 98% 52%)'].forEach((colour) => {
      expect(readConfig(script({ 'data-primary-color': colour })).primaryColor).toBe(colour);
    });
  });
});
