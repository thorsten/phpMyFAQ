/**
 * Suggests FAQs below a text field while the user writes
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

import type { Labels, WidgetApi } from './api';
import { applyStyles } from './styles';

export interface DeflectOptions {
  api: WidgetApi;
  labels: Labels;
  styles: string;
  theme: string;
  categories: number[];
  primaryColor?: string | null;
  onOpen: (faqId: number) => void;
  delay?: number;
}

const MIN_TERM_LENGTH = 3;
const MAX_TERM_LENGTH = 200;
const MAX_SUGGESTIONS = 3;
const WATCHED = 'pmfWidgetWatched';

export const watchField = (field: HTMLInputElement | HTMLTextAreaElement, options: DeflectOptions): void => {
  if (field.dataset[WATCHED] !== undefined) {
    return;
  }

  field.dataset[WATCHED] = '';

  const { api, labels, onOpen } = options;
  const delay = options.delay ?? 400;

  const host = document.createElement('div');
  host.dataset.pmfWidgetSuggestions = '';
  host.dataset.theme = options.theme;
  if (options.primaryColor) {
    host.style.setProperty('--pmf-primary', options.primaryColor);
  }
  const shadow = host.attachShadow({ mode: 'open' });
  const box = document.createElement('div');
  box.className = 'pmf-suggestions';
  box.setAttribute('role', 'region');
  box.setAttribute('aria-live', 'polite');
  box.setAttribute('aria-label', labels.suggestions);
  box.hidden = true;
  applyStyles(shadow, options.styles);
  shadow.append(box);
  field.insertAdjacentElement('afterend', host);

  let timer: ReturnType<typeof setTimeout> | undefined;
  let requestNumber = 0;

  const hide = (): void => {
    box.hidden = true;
    box.replaceChildren();
  };

  const suggest = async (): Promise<void> => {
    const request = ++requestNumber;
    const term = field.value.trim().slice(-MAX_TERM_LENGTH);
    if (term.length < MIN_TERM_LENGTH) {
      hide();
      return;
    }

    try {
      const faqs = (await api.search(term, options.categories)).slice(0, MAX_SUGGESTIONS);
      if (request !== requestNumber) {
        return;
      }

      if (faqs.length === 0) {
        hide();
        return;
      }

      const intro = document.createElement('p');
      intro.textContent = labels.suggestions;
      const list = document.createElement('ul');
      list.className = 'pmf-list';
      faqs.forEach((faq) => {
        const item = document.createElement('li');
        const button = document.createElement('button');
        // Inside a form a button without a type would submit it.
        button.type = 'button';
        button.textContent = faq.question;
        button.addEventListener('click', () => onOpen(faq.id));
        item.append(button);
        list.append(item);
      });
      box.replaceChildren(intro, list);
      box.hidden = false;
    } catch {
      // A helper that fails must not get in the way of writing the message.
      if (request === requestNumber) {
        hide();
      }
    }
  };

  field.addEventListener('input', () => {
    clearTimeout(timer);
    // A response still on its way belongs to the old text and must not be shown any more.
    ++requestNumber;
    timer = setTimeout(() => void suggest(), delay);
  });
};
