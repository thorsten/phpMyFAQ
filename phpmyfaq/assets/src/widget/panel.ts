/**
 * The user interface of the widget: start list, search and FAQ detail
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

import { WidgetRequestError, type FaqSummary, type Labels, type WidgetApi } from './api';
import type { WidgetContext } from './config';
import { sanitizeAnswer } from './sanitize';

export interface PanelOptions {
  api: WidgetApi;
  labels: Labels;
  faqUrl: string;
  context: WidgetContext;
  searchDelay?: number;
  onClose?: () => void;
}

export interface Panel {
  element: HTMLElement;
  load(): Promise<void>;
  setContext(context: WidgetContext): Promise<void>;
  showFaq(id: number): Promise<void>;
  focus(): void;
}

const MIN_TERM_LENGTH = 3;
let panelCount = 0;

/** Text only: nothing that comes from the server is ever set as HTML here. */
const element = <K extends keyof HTMLElementTagNameMap>(
  tag: K,
  className = '',
  text = ''
): HTMLElementTagNameMap[K] => {
  const node = document.createElement(tag);
  if (className !== '') {
    node.className = className;
  }

  if (text !== '') {
    node.textContent = text;
  }

  return node;
};

/** Server-provided, but the page is third-party: only http(s) URLs become a link target. */
const setSafeHref = (link: HTMLAnchorElement, url: string): void => {
  try {
    const parsed = new URL(url);
    if (parsed.protocol === 'http:' || parsed.protocol === 'https:') {
      link.href = parsed.href;
    }
  } catch {
    // No usable URL: the link stays without a target.
  }
};

export const createPanel = (options: PanelOptions): Panel => {
  const { api, labels, faqUrl, onClose } = options;
  const searchDelay = options.searchDelay ?? 300;
  const inputId = `pmf-widget-search-${++panelCount}`;

  let context = options.context;
  let startFaqs: FaqSummary[] | null = null;
  let committedTerm = '';
  let requestNumber = 0;
  let timer: ReturnType<typeof setTimeout> | undefined;
  let openedFrom: number | null = null;
  let displayedTerm = '';
  let focusLost = false;
  /** True while the body shows the result list of displayedTerm, not the start list or a FAQ. */
  let resultsShown = false;

  const root = element('section', 'pmf-panel');
  root.setAttribute('role', onClose ? 'dialog' : 'region');
  root.setAttribute('aria-label', labels.title);

  const header = element('div', 'pmf-header');
  header.append(element('h1', '', labels.title));
  if (onClose) {
    const close = element('button', 'pmf-close', '×');
    close.type = 'button';
    close.setAttribute('aria-label', labels.close);
    close.addEventListener('click', onClose);
    header.append(close);
  }

  const search = element('div', 'pmf-search');
  const label = element('label', '', labels.searchLabel);
  label.htmlFor = inputId;
  const input = element('input');
  input.type = 'search';
  input.id = inputId;
  input.autocomplete = 'off';
  input.maxLength = 255;
  search.append(label, input);

  const body = element('div', 'pmf-body');
  const status = element('div', 'pmf-status');
  status.setAttribute('aria-live', 'polite');
  status.setAttribute('role', 'status');

  root.append(header, search, body, status);

  const term = (): string => input.value.trim();
  const buttons = (): HTMLButtonElement[] => [...body.querySelectorAll<HTMLButtonElement>('.pmf-list button')];

  const activeElement = (): Element | null => (root.getRootNode() as Document | ShadowRoot).activeElement;

  /** Replaces the body; remembers that the focus was inside, because it is lost with the old content. */
  const replaceBody = (...nodes: Node[]): void => {
    const active = activeElement();
    if (active !== null && body.contains(active)) {
      focusLost = true;
    }

    body.replaceChildren(...nodes);
    resultsShown = false;
  };

  const showLoading = (): void => {
    replaceBody(element('p', 'pmf-loading', labels.loading));
    status.textContent = labels.loading;
  };

  const showMessage = (text: string): HTMLElement => {
    const message = element('p', 'pmf-message', `${text} `);
    message.tabIndex = -1;
    const link = element('a', '', labels.visitFaq);
    setSafeHref(link, faqUrl);
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    message.append(link);
    replaceBody(message);
    status.textContent = text;
    if (focusLost) {
      message.focus();
      focusLost = false;
    }

    return message;
  };

  /** Logs the term whose results are displayed, once. */
  const logDisplayedSearch = (): void => {
    if (displayedTerm.length < MIN_TERM_LENGTH || displayedTerm === committedTerm) {
      return;
    }

    committedTerm = displayedTerm;
    api.logSearch(displayedTerm);
  };

  const showList = (heading: string, faqs: FaqSummary[], searchTerm: string | null): void => {
    displayedTerm = searchTerm ?? '';
    focusLost = false;
    const nodes: Node[] = [element('h2', 'pmf-heading', heading)];

    if (faqs.length === 0) {
      nodes.push(element('p', 'pmf-message', labels.noResults));
    } else {
      const list = element('ul', 'pmf-list');
      faqs.forEach((faq, index) => {
        const item = element('li');
        const button = element('button', '', faq.question);
        button.type = 'button';
        button.addEventListener('click', () => {
          openedFrom = index;
          if (searchTerm !== null) {
            logDisplayedSearch();
          }

          void showFaq(faq.id);
        });
        item.append(button);
        list.append(item);
      });
      nodes.push(list);
    }

    replaceBody(...nodes);
    focusLost = false;
    resultsShown = searchTerm !== null;

    if (searchTerm !== null) {
      status.textContent =
        faqs.length === 0 ? labels.noResults : labels.resultsCount.replace('%d', String(faqs.length));
    }
  };

  const showStart = async (): Promise<void> => {
    const request = ++requestNumber;
    if (startFaqs === null) {
      showLoading();
      try {
        const faqs = await api.startList(context);
        if (request !== requestNumber) {
          return;
        }

        startFaqs = faqs;
      } catch {
        if (request === requestNumber) {
          showMessage(labels.error);
        }

        return;
      }
    }

    showList(labels.startHeading, startFaqs, null);
    status.textContent = '';
  };

  const runSearch = async (): Promise<void> => {
    const current = term();
    if (current.length < MIN_TERM_LENGTH) {
      await showStart();
      return;
    }

    const request = ++requestNumber;
    showLoading();
    try {
      const faqs = await api.search(current, context.categories);
      // A slower, older response must not replace the result of the latest input.
      if (request === requestNumber) {
        showList(labels.resultsHeading, faqs, current);
      }
    } catch {
      if (request === requestNumber) {
        showMessage(labels.error);
      }
    }
  };

  /** Enter: show the results of a term that is still waiting for the pause, then count the search. */
  const confirmSearch = async (): Promise<void> => {
    const current = term();
    if (current.length >= MIN_TERM_LENGTH && !(resultsShown && current === displayedTerm)) {
      clearTimeout(timer);
      await runSearch();
    }

    // Only while the results of exactly this term are still shown: a newer request, or a context
    // change during the search, must never be counted for it.
    if (resultsShown && displayedTerm === current) {
      logDisplayedSearch();
    }
  };

  const backToList = async (): Promise<void> => {
    clearTimeout(timer);
    await runSearch();
    (openedFrom === null ? input : (buttons()[openedFrom] ?? input)).focus();
    openedFrom = null;
  };

  const showFaq = async (id: number): Promise<void> => {
    clearTimeout(timer);
    const request = ++requestNumber;
    showLoading();

    const back = element('button', 'pmf-back', labels.back);
    back.type = 'button';
    back.addEventListener('click', () => void backToList());

    try {
      const faq = await api.faq(id);
      if (request !== requestNumber) {
        return;
      }

      const detail = element('article', 'pmf-detail');
      const heading = element('h2', '', faq.question);
      heading.tabIndex = -1;
      const answer = element('div', 'pmf-answer');
      answer.append(sanitizeAnswer(faq.answer));
      const open = element('a', 'pmf-open', labels.openInFaq);
      setSafeHref(open, faq.url);
      open.target = '_blank';
      open.rel = 'noopener noreferrer';
      detail.append(back, heading, answer, open);
      replaceBody(detail);
      focusLost = false;
      status.textContent = '';
      heading.focus();
    } catch (error) {
      if (request !== requestNumber) {
        return;
      }

      const message = showMessage(
        error instanceof WidgetRequestError && error.status === 404 ? labels.notAvailable : labels.error
      );
      body.prepend(back);
      if (activeElement() === message) {
        back.focus();
      }
    }
  };

  input.addEventListener('input', () => {
    clearTimeout(timer);
    // A response still on its way belongs to the old input and must not be shown any more.
    ++requestNumber;
    timer = setTimeout(() => void runSearch(), searchDelay);
  });

  root.addEventListener('keydown', (event: KeyboardEvent) => {
    if (event.key === 'Escape' && onClose) {
      event.stopPropagation();
      onClose();
      return;
    }

    const target = event.target as HTMLElement;
    const list = buttons();
    const index = list.indexOf(target as HTMLButtonElement);

    if (event.key === 'Enter' && target === input) {
      void confirmSearch();
      return;
    }

    if (event.key === 'ArrowDown' && (target === input || index !== -1)) {
      event.preventDefault();
      (list[index + 1] ?? list[index])?.focus();
      return;
    }

    if (event.key === 'ArrowUp' && index !== -1) {
      event.preventDefault();
      (index === 0 ? input : list[index - 1]).focus();
    }
  });

  return {
    element: root,
    load: async () => {
      if (startFaqs === null) {
        await showStart();
      }
    },
    setContext: async (newContext) => {
      clearTimeout(timer);
      context = newContext;
      startFaqs = null;
      committedTerm = '';
      input.value = '';
      await showStart();
    },
    showFaq,
    focus: () => input.focus(),
  };
};
