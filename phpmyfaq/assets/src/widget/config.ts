/**
 * Reads the configuration of the widget from its script tag
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne
 * @copyright 2026 phpMyFAQ Team
 * @license   http://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-17
 */

export interface WidgetContext {
  categories: number[];
  tags: string[];
  search: string;
}

export interface WidgetConfig extends WidgetContext {
  instanceUrl: string;
  language: string;
  position: 'bottom-right' | 'bottom-left';
  container: string | null;
  theme: 'auto' | 'light' | 'dark';
  primaryColor: string | null;
  deflect: string | null;
}

const POSITIONS = ['bottom-right', 'bottom-left'] as const;
const THEMES = ['auto', 'light', 'dark'] as const;
const LANGUAGE = /^[a-z]{2}(?:[-_][a-z]{2})?$/i;
const COLOUR = /^(?:#[0-9a-f]{3,8}|[a-z]+|(?:rgb|hsl)a?\([\d\s.,%/]+\))$/i;

/**
 * 'pt-BR' becomes 'pt_br', the form of the installation's language codes. The installation falls
 * back to the base language when it does not offer the regional one.
 */
const toLanguage = (value: string): string => {
  const language = value.trim().toLowerCase();
  if (!LANGUAGE.test(language)) {
    return '';
  }

  return language.replace('-', '_');
};

const toList = (value: string | null): string[] => [
  ...new Set(
    (value ?? '')
      .split(',')
      .map((part) => part.trim())
      .filter((part) => part !== '')
  ),
];

export const readConfig = (
  script: HTMLScriptElement,
  doc: Document = document,
  warn: (message: string) => void = (message) => console.warn(message)
): WidgetConfig => {
  const attribute = (name: string): string | null => {
    const value = script.getAttribute(`data-${name}`);
    return value === null || value.trim() === '' ? null : value.trim();
  };

  const invalid = <T>(name: string, fallback: T): T => {
    warn(`phpMyFAQ widget: the value of data-${name} is not valid and is ignored.`);
    return fallback;
  };

  const oneOf = <T extends string>(name: string, allowed: readonly T[], fallback: T): T => {
    const value = attribute(name);
    if (value === null) {
      return fallback;
    }

    return (allowed as readonly string[]).includes(value) ? (value as T) : invalid(name, fallback);
  };

  const language = (): string => {
    const value = attribute('language');
    if (value !== null) {
      return toLanguage(value) || invalid('language', '');
    }

    return toLanguage(doc.documentElement.lang ?? '');
  };

  const categories = (): number[] => {
    const parts = toList(attribute('categories'));
    const ids = parts.map(Number).filter((id) => Number.isInteger(id) && id > 0);

    return ids.length === parts.length ? ids : invalid('categories', ids);
  };

  const primaryColor = (): string | null => {
    const value = attribute('primary-color');
    if (value === null) {
      return null;
    }

    return COLOUR.test(value) ? value : invalid('primary-color', null);
  };

  return {
    instanceUrl: new URL('../../', script.src).href,
    language: language(),
    categories: categories(),
    tags: toList(attribute('tags')),
    search: attribute('search') ?? '',
    position: oneOf('position', POSITIONS, 'bottom-right'),
    container: attribute('container'),
    theme: oneOf('theme', THEMES, 'auto'),
    primaryColor: primaryColor(),
    deflect: attribute('deflect'),
  };
};
