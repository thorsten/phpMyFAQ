/**
 * Starts the embeddable widget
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

import { createApi, WidgetRequestError } from './api';
import { readConfig, type WidgetConfig, type WidgetContext } from './config';
import { watchField } from './deflect';
import { createPanel } from './panel';
import { styles } from './styles';

export interface WidgetHandle {
  open(): void;
  close(): void;
  setContext(context: Partial<WidgetContext>): void;
  watchField(selector: string): void;
}

type WidgetHost = HTMLElement & { pmfWidget?: WidgetHandle };

const warn = (message: string): void => console.warn(`phpMyFAQ widget: ${message}`);

const documentReady = (): Promise<void> =>
  document.readyState === 'loading'
    ? new Promise((resolve) => document.addEventListener('DOMContentLoaded', () => resolve(), { once: true }))
    : Promise.resolve();

const failureReason = (error: unknown): string => {
  const status = error instanceof WidgetRequestError ? error.status : 0;
  if (status === 403) {
    return 'this origin is not on the list of allowed origins of the phpMyFAQ installation (403).';
  }

  if (status === 404) {
    return 'the widget is not enabled on the phpMyFAQ installation (404).';
  }

  return `the phpMyFAQ installation could not be reached (${status}).`;
};

/** A selector comes from the host page: an invalid one is a mistake to report, not to throw. */
const findElement = (selector: string): Element | null => {
  try {
    return document.querySelector(selector);
  } catch {
    warn(`"${selector}" is not a valid CSS selector.`);
    return null;
  }
};

const configure = (script: HTMLScriptElement | null): WidgetConfig | null => {
  if (script === null || script.src === '') {
    warn('the script tag of the widget has no src attribute, so the phpMyFAQ installation is unknown.');
    return null;
  }

  try {
    return readConfig(script, document, (message) => console.warn(message));
  } catch {
    warn(`the src "${script.src}" of the script tag is not a valid URL.`);
    return null;
  }
};

export const startWidget = async (
  script: HTMLScriptElement | null,
  fetchFn: typeof fetch = fetch
): Promise<WidgetHandle | null> => {
  await documentReady();

  const existing = document.querySelector<WidgetHost>('[data-pmf-widget]');
  if (existing?.pmfWidget) {
    return existing.pmfWidget;
  }

  const config = configure(script);
  if (config === null) {
    return null;
  }

  const bootstrapApi = createApi(config.instanceUrl, config.language, fetchFn);

  let bootstrap;
  try {
    bootstrap = await bootstrapApi.bootstrap();
  } catch (error) {
    warn(failureReason(error));
    return null;
  }

  // From here on every request uses the language the installation resolved.
  const api = createApi(config.instanceUrl, bootstrap.language, fetchFn);
  const { labels, faqUrl } = bootstrap;

  let container: Element | null = null;
  if (config.container !== null) {
    container = findElement(config.container);
    if (container === null) {
      warn(`data-container "${config.container}" matches no element; the floating button is used instead.`);
    }
  }

  const inline = container !== null;
  let context: WidgetContext = { categories: config.categories, tags: config.tags, search: config.search };

  const host: WidgetHost = document.createElement('div');
  host.dataset.pmfWidget = '';
  host.dataset.theme = config.theme;
  host.dataset.position = config.position;
  if (config.primaryColor !== null) {
    host.style.setProperty('--pmf-primary', config.primaryColor);
  }

  const shadow = host.attachShadow({ mode: 'open' });
  const style = document.createElement('style');
  style.textContent = styles;
  shadow.append(style);

  let launcher: HTMLButtonElement | null = null;

  const close = (): void => {
    if (launcher === null) {
      return;
    }

    panel.element.hidden = true;
    launcher.setAttribute('aria-expanded', 'false');
    launcher.focus();
  };

  const panel = createPanel({ api, labels, faqUrl, context, onClose: inline ? undefined : close });

  const open = (): void => {
    panel.element.hidden = false;
    launcher?.setAttribute('aria-expanded', 'true');
    void panel.load();
    panel.focus();
  };

  if (inline) {
    shadow.append(panel.element);
    void panel.load();
  } else {
    launcher = document.createElement('button');
    launcher.type = 'button';
    launcher.className = 'pmf-launcher';
    launcher.textContent = labels.open;
    launcher.setAttribute('aria-expanded', 'false');
    launcher.setAttribute('aria-haspopup', 'dialog');
    launcher.addEventListener('click', () => (panel.element.hidden ? open() : close()));
    panel.element.classList.add('pmf-floating');
    panel.element.hidden = true;
    shadow.append(launcher, panel.element);
  }

  const watch = (selector: string): void => {
    const field = findElement(selector);
    if (!(field instanceof HTMLInputElement) && !(field instanceof HTMLTextAreaElement)) {
      warn(`"${selector}" matches no text field; no suggestions are shown.`);
      return;
    }

    watchField(field, {
      api,
      labels,
      styles,
      theme: config.theme,
      categories: context.categories,
      onOpen: (faqId) => {
        open();
        void panel.showFaq(faqId);
      },
    });
  };

  const handle: WidgetHandle = {
    open,
    close,
    setContext: (partial) => {
      context = { ...context, ...partial };
      void panel.setContext(context);
    },
    watchField: watch,
  };

  host.pmfWidget = handle;
  (container ?? document.body).append(host);

  if (config.deflect !== null) {
    watch(config.deflect);
  }

  return handle;
};
