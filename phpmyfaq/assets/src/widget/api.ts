/**
 * The requests of the widget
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

export type Labels = Record<
  | 'open'
  | 'close'
  | 'title'
  | 'searchLabel'
  | 'startHeading'
  | 'resultsHeading'
  | 'resultsCount'
  | 'noResults'
  | 'loading'
  | 'error'
  | 'notAvailable'
  | 'back'
  | 'openInFaq'
  | 'visitFaq'
  | 'suggestions',
  string
>;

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
  const get = async <T>(path: string, parameters: Record<string, string>): Promise<T> => {
    let response: Response;
    try {
      response = await fetchFn(url(path, parameters), { method: 'GET', mode: 'cors', credentials: 'omit' });
    } catch {
      throw new WidgetRequestError(0);
    }

    if (!response.ok) {
      throw new WidgetRequestError(response.status);
    }

    try {
      return (await response.json()) as T;
    } catch {
      throw new WidgetRequestError(0);
    }
  };

  return {
    bootstrap: () => get<Bootstrap>('bootstrap', { lang: language }),

    startList: async (context) =>
      (
        await get<{ faqs: FaqSummary[] }>('faqs', {
          lang: language,
          categories: context.categories.join(','),
          tags: context.tags.join(','),
          q: context.search,
        })
      ).faqs,

    search: async (term, categories) =>
      (await get<{ faqs: FaqSummary[] }>('search', { lang: language, q: term, categories: categories.join(',') })).faqs,

    faq: (id) => get<FaqDetail>(`faqs/${id}`, { lang: language }),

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
