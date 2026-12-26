import { describe, expect, test } from 'vitest';
import { sanitizeAnswer } from './sanitize';

const html = (input: string): string => {
  const host = document.createElement('div');
  host.append(sanitizeAnswer(input));
  return host.innerHTML;
};

describe('sanitizeAnswer', () => {
  test('keeps formatting, lists, tables and images', () => {
    const input =
      '<h2>Title</h2><p>Some <strong>bold</strong> and <em>emphasised</em> text.</p>' +
      '<ul><li>One</li></ul><table><tbody><tr><td colspan="2">Cell</td></tr></tbody></table>' +
      '<img src="https://faq.example.com/a.png" alt="A" width="10">';

    expect(html(input)).toBe(input);
  });

  test('removes scripts, styles, frames, forms and their content', () => {
    const output = html(
      '<p>Kept</p><script>alert(1)</script><style>p{display:none}</style>' +
        '<iframe src="https://evil.example.com"></iframe><form><input name="a"><button>Go</button></form>' +
        '<object data="x"></object><embed src="x"><svg><script>alert(2)</script></svg><math><mi>x</mi></math>'
    );

    expect(output).toBe('<p>Kept</p>');
  });

  test.each([
    ['<script>alert(1)</script>'],
    ['<style>p{display:none}</style>'],
    ['<iframe src="https://evil.example.com"></iframe>'],
    ['<form action="https://evil.example.com"><input name="a"></form>'],
    ['<svg><script>alert(1)</script></svg>'],
    ['<svg onload="alert(1)"><circle/></svg>'],
    ['<math><mi>x</mi></math>'],
    ['<template><img src="https://evil.example.com/x.png"></template>'],
  ])('drops %s completely', (input) => {
    expect(html(`<p>Kept</p>${input}`)).toBe('<p>Kept</p>');
  });

  test('drops a nested noscript mXSS payload', () => {
    expect(html('<noscript><p title="</noscript><img src=x onerror=alert(1)>">Text</p></noscript>')).toBe(
      '<p>Text</p>'
    );
  });

  test('does not run anything while parsing', () => {
    expect(html('<img src=x onerror="window.pwned=true"><svg onload="window.pwned=true"></svg>')).toBe('<img src="x">');
  });

  test('unwraps unknown elements but keeps their text', () => {
    expect(html('<article><custom-tag>Text <b>bold</b></custom-tag></article>')).toBe('Text <b>bold</b>');
  });

  test('removes event handlers, style and unknown attributes', () => {
    expect(html('<p onclick="x()" style="position:fixed" class="c" id="i" data-x="1">Text</p>')).toBe('<p>Text</p>');
    expect(html('<img src="https://faq.example.com/a.png" onerror="x()" alt="A">')).toBe(
      '<img src="https://faq.example.com/a.png" alt="A">'
    );
  });

  test('drops the onerror attribute of an image without source', () => {
    expect(html('<img src=x onerror=alert(1)>')).toBe('<img src="x">');
  });

  test('removes links and images with a scheme that is not allowed', () => {
    expect(html('<a href="javascript:alert(1)">Click</a>')).toBe('<a>Click</a>');
    expect(html('<a href=" JaVaScRiPt:alert(1)">Click</a>')).toBe('<a>Click</a>');
    expect(html('<a href="data:text/html,<script>alert(1)</script>">Click</a>')).toBe('<a>Click</a>');
    expect(html('<a href="vbscript:x">Click</a>')).toBe('<a>Click</a>');
    expect(html('<img src="data:image/svg+xml,<svg onload=alert(1)>" alt="A">')).toBe('<img alt="A">');
    expect(html('<img src="javascript:alert(1)" alt="A">')).toBe('<img alt="A">');
  });

  test('removes a javascript link hidden by whitespace or control characters', () => {
    expect(html('<a href="java\tscript:alert(1)">Click</a>')).toBe('<a>Click</a>');
    expect(html('<a href="java&#10;script:alert(1)">Click</a>')).toBe('<a>Click</a>');
    expect(html('<a href="&#1;javascript:alert(1)">Click</a>')).toBe('<a>Click</a>');
    expect(html('<a href="\n\t JAVASCRIPT:alert(1)">Click</a>')).toBe('<a>Click</a>');
  });

  test('opens links in a new tab without handing over the opener', () => {
    expect(html('<a href="https://faq.example.com/x" target="_self" rel="opener">Link</a>')).toBe(
      '<a href="https://faq.example.com/x" target="_blank" rel="noopener noreferrer">Link</a>'
    );
    expect(html('<a href="mailto:help@example.com">Mail</a>')).toBe(
      '<a href="mailto:help@example.com" target="_blank" rel="noopener noreferrer">Mail</a>'
    );
  });

  test('keeps text with special characters as text', () => {
    expect(html('<p>1 &lt; 2 &amp; 3 &gt; 2</p>')).toBe('<p>1 &lt; 2 &amp; 3 &gt; 2</p>');
  });

  test('returns an empty fragment for an empty answer', () => {
    expect(sanitizeAnswer('').childNodes).toHaveLength(0);
  });

  test('drops the is attribute so a host page cannot upgrade the element', () => {
    expect(html('<p is="x-evil">t</p>')).toBe('<p>t</p>');
  });

  // 100000 nodes are needed to prove the stack holds; jsdom takes about a second for them, many
  // more when the git hooks run the PHP and JS pipelines side by side.
  const LARGE_TREE_TIMEOUT = 30_000;

  test(
    'handles 100000 siblings at body level',
    () => {
      const host = document.createElement('div');
      host.append(sanitizeAnswer('<br>'.repeat(100000)));

      expect(host.querySelectorAll('br')).toHaveLength(100000);
    },
    LARGE_TREE_TIMEOUT
  );

  test(
    'handles 100000 siblings inside an unwrapped element',
    () => {
      const host = document.createElement('div');
      host.append(sanitizeAnswer('<article>' + '<br>'.repeat(100000) + '</article>'));

      expect(host.querySelectorAll('br')).toHaveLength(100000);
      expect(host.querySelector('article')).toBeNull();
    },
    LARGE_TREE_TIMEOUT
  );

  test('removes comments', () => {
    expect(html('<p>A</p><!-- secret -->')).toBe('<p>A</p>');
  });
});
