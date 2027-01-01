/**
 * The requests of the widget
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

import type { WidgetContext } from './config';

export interface FaqSummary {
  id: number;
  language: string;
  question: string;
  excerpt: string;
  url: string;
}

export interface FaqDetail {
  id: number;
  language: string;
  question: string;
  answer: string;
  url: string;
}

const LABEL_KEYS = [
  'open',
  'close',
  'title',
  'searchLabel',
  'startHeading',
  'resultsHeading',
  'resultsCount',
  'noResults',
  'loading',
  'error',
  'notAvailable',
  'back',
  'openInFaq',
  'visitFaq',
  'suggestions',
] as const;

export type Labels = Record<(typeof LABEL_KEYS)[number], string>;

export interface Bootstrap {
  language: string;
  faqUrl: string;
  labels: Labels;
}

/** status is the HTTP status, or 0 when no usable response arrived. */
export class WidgetRequestError extends Error {
  readonly status: number;

  constructor(status: number) {
    super(`phpMyFAQ widget: request failed (${status})`);
    this.name = 'WidgetRequestError';
    this.status = status;
  }
}

/**
 * The installation answered, but not with what the widget asked for: a proxy, a portal page or a
 * wrong address. The status stays 0, as for any response the widget cannot use.
 */
export class WidgetAnswerError extends WidgetRequestError {
  constructor() {
    super(0);
    this.message = 'phpMyFAQ widget: unexpected answer from the installation';
    this.name = 'WidgetAnswerError';
  }
}

type Shape = Record<string, unknown>;

const isObject = (value: unknown): value is Shape => typeof value === 'object' && value !== null;

const hasStrings = (value: Shape, keys: readonly string[]): boolean =>
  keys.every((key) => typeof value[key] === 'string');

const isFaqSummary = (value: unknown): value is FaqSummary =>
  isObject(value) && typeof value.id === 'number' && hasStrings(value, ['language', 'question', 'excerpt', 'url']);

const isFaqDetail = (value: unknown): value is FaqDetail =>
  isObject(value) && typeof value.id === 'number' && hasStrings(value, ['language', 'question', 'answer', 'url']);

const isBootstrap = (value: unknown): value is Bootstrap =>
  isObject(value) &&
  hasStrings(value, ['language', 'faqUrl']) &&
  isObject(value.labels) &&
  hasStrings(value.labels, LABEL_KEYS);

const isFaqList = (value: unknown): value is { faqs: FaqSummary[] } =>
  isObject(value) && Array.isArray(value.faqs) && value.faqs.every(isFaqSummary);

export interface WidgetApi {
  bootstrap(): Promise<Bootstrap>;
  startList(context: WidgetContext): Promise<FaqSummary[]>;
  search(term: string, categories: number[]): Promise<FaqSummary[]>;
  faq(id: number): Promise<FaqDetail>;
  logSearch(term: string): void;
}

export const createApi = (instanceUrl: string, language: string, fetchFn: typeof fetch = fetch): WidgetApi => {
  const url = (path: string, parameters: Record<string, string>): string => {
    const query = new URLSearchParams();
    Object.entries(parameters).forEach(([name, value]) => {
      if (value !== '') {
        query.set(name, value);
      }
    });
    const queryString = query.toString();

    return `${instanceUrl}api/widget/${path}${queryString === '' ? '' : `?${queryString}`}`;
  };

  // Only "simple" requests: no custom header, so the browser sends no preflight.
  const get = async <T>(
    path: string,
    parameters: Record<string, string>,
    isValid: (body: unknown) => body is T
  ): Promise<T> => {
    let response: Response;
    try {
      response = await fetchFn(url(path, parameters), { method: 'GET', mode: 'cors', credentials: 'omit' });
    } catch {
      throw new WidgetRequestError(0);
    }

    if (!response.ok) {
      throw new WidgetRequestError(response.status);
    }

    let body: unknown;
    try {
      body = await response.json();
    } catch {
      throw new WidgetAnswerError();
    }

    // A proxy or portal can answer 200 with something else: that is no usable response.
    if (!isValid(body)) {
      throw new WidgetAnswerError();
    }

    return body;
  };

  return {
    bootstrap: () => get('bootstrap', { lang: language }, isBootstrap),

    startList: async (context) =>
      (
        await get(
          'faqs',
          {
            lang: language,
            categories: context.categories.join(','),
            tags: context.tags.join(','),
            q: context.search,
          },
          isFaqList
        )
      ).faqs,

    search: async (term, categories) =>
      (await get('search', { lang: language, q: term, categories: categories.join(',') }, isFaqList)).faqs,

    faq: (id) => get(`faqs/${id}`, { lang: language }, isFaqDetail),

    logSearch: (term) => {
      const body = new URLSearchParams({ term });
      if (language !== '') {
        body.set('lang', language);
      }

      // Statistics only: a failure must never reach the user. A form body keeps the request simple.
      fetchFn(url('searches', {}), { method: 'POST', mode: 'cors', credentials: 'omit', body }).catch(() => undefined);
    },
  };
};
