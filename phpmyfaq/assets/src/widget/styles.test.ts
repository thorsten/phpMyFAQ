import { afterEach, describe, expect, test, vi } from 'vitest';
import { applyStyles, styles } from './styles';

const shadowRoot = (): ShadowRoot => document.createElement('div').attachShadow({ mode: 'open' });

describe('applyStyles', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  test('adopts a constructed stylesheet, which the style-src of the host page does not restrict', () => {
    const shadow = shadowRoot();

    applyStyles(shadow, '.pmf-panel { color: red; }');

    expect(shadow.adoptedStyleSheets).toHaveLength(1);
    expect(shadow.querySelector('style')).toBeNull();
  });

  test('falls back to a style element when the stylesheet cannot be constructed', () => {
    vi.spyOn(CSSStyleSheet.prototype, 'replaceSync').mockImplementation(() => {
      throw new Error('not supported');
    });
    const shadow = shadowRoot();
    shadow.append(document.createElement('section'));

    applyStyles(shadow, '.pmf-panel { color: red; }');

    expect(shadow.firstElementChild?.tagName).toBe('STYLE');
    expect(shadow.firstElementChild?.textContent).toBe('.pmf-panel { color: red; }');
  });
});

describe('styles', () => {
  test('the floating panel is fixed: its rule outranks the position: relative of .pmf-panel', () => {
    expect(styles).toMatch(/\.pmf-panel\.pmf-floating\s*\{\s*position:\s*fixed;/);
    expect(styles).toMatch(/\.pmf-panel\s*\{[^}]*position:\s*relative;/);
  });
});
