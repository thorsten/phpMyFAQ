/**
 * Second cleaning of a FAQ answer before the widget shows it on a foreign page
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   http://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-17
 */

/**
 * The server sanitizes every answer. This is the second line: the widget inserts HTML into a
 * page that is not ours, so it does not rely on the response alone.
 */
const ALLOWED_ELEMENTS = new Set([
  'a',
  'abbr',
  'b',
  'blockquote',
  'br',
  'caption',
  'code',
  'col',
  'colgroup',
  'dd',
  'del',
  'div',
  'dl',
  'dt',
  'em',
  'figcaption',
  'figure',
  'h1',
  'h2',
  'h3',
  'h4',
  'h5',
  'h6',
  'hr',
  'i',
  'img',
  'ins',
  'kbd',
  'li',
  'mark',
  'ol',
  'p',
  'pre',
  'q',
  's',
  'small',
  'span',
  'strong',
  'sub',
  'sup',
  'table',
  'tbody',
  'td',
  'tfoot',
  'th',
  'thead',
  'tr',
  'u',
  'ul',
]);

/** Removed together with everything inside; every other unknown element is replaced by its children. */
const DROPPED_ELEMENTS = new Set([
  'script',
  'style',
  'iframe',
  'frame',
  'frameset',
  'object',
  'embed',
  'applet',
  'form',
  'input',
  'button',
  'select',
  'option',
  'textarea',
  'link',
  'meta',
  'base',
  'svg',
  'math',
  'template',
  'noscript',
  'audio',
  'video',
  'source',
  'track',
  'canvas',
  'dialog',
  'head',
  'title',
]);

const ALLOWED_ATTRIBUTES: Record<string, readonly string[]> = {
  a: ['href', 'title'],
  img: ['src', 'alt', 'title', 'width', 'height'],
  td: ['colspan', 'rowspan'],
  th: ['colspan', 'rowspan', 'scope'],
  ol: ['start'],
  col: ['span'],
  colgroup: ['span'],
};

const LINK_PROTOCOLS = ['http:', 'https:', 'mailto:'];
const MEDIA_PROTOCOLS = ['http:', 'https:'];

const hasAllowedProtocol = (value: string, protocols: readonly string[]): boolean => {
  try {
    // The server sends absolute URLs. A relative one resolves to the https base and passes.
    return protocols.includes(new URL(value.trim(), 'https://relative.invalid/').protocol);
  } catch {
    return false;
  }
};

const copyAttributes = (source: Element, target: Element, name: string): void => {
  const allowed = ALLOWED_ATTRIBUTES[name] ?? [];

  for (const attribute of Array.from(source.attributes)) {
    const attributeName = attribute.name.toLowerCase();
    if (!allowed.includes(attributeName)) {
      continue;
    }

    if (attributeName === 'href' && !hasAllowedProtocol(attribute.value, LINK_PROTOCOLS)) {
      continue;
    }

    if (attributeName === 'src' && !hasAllowedProtocol(attribute.value, MEDIA_PROTOCOLS)) {
      continue;
    }

    target.setAttribute(attributeName, attribute.value);
  }

  if (name === 'a' && target.hasAttribute('href')) {
    target.setAttribute('target', '_blank');
    target.setAttribute('rel', 'noopener noreferrer');
  }
};

/**
 * Builds the clean tree in the live document from the inert parsed one: no parsed element is
 * adopted, so nothing but allowed attributes of allowed elements reaches the page. Nodes are
 * moved one at a time; spreading a node list into arguments overflows the stack at some 10^4 nodes.
 */
const build = (source: ParentNode, target: ParentNode): void => {
  for (const node of Array.from(source.childNodes)) {
    if (node.nodeType === Node.TEXT_NODE) {
      target.append(document.createTextNode(node.nodeValue ?? ''));
      continue;
    }

    if (node.nodeType !== Node.ELEMENT_NODE) {
      continue;
    }

    const element = node as Element;
    const name = element.localName.toLowerCase();

    if (DROPPED_ELEMENTS.has(name) || element.namespaceURI !== 'http://www.w3.org/1999/xhtml') {
      continue;
    }

    if (!ALLOWED_ELEMENTS.has(name)) {
      build(element, target);
      continue;
    }

    const copy = document.createElement(name);
    copyAttributes(element, copy, name);
    target.append(copy);
    build(element, copy);
  }
};

export const sanitizeAnswer = (html: string): DocumentFragment => {
  const fragment = document.createDocumentFragment();
  if (html.trim() === '') {
    return fragment;
  }

  // A document made by DOMParser is inert: nothing loads and nothing runs while it is read.
  build(new DOMParser().parseFromString(html, 'text/html').body, fragment);

  return fragment;
};
