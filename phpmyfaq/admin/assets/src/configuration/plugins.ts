/**
 * Plugin management in the administration
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   http://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

import { pushErrorNotification, pushNotification } from '../../../../assets/src/utils';
import { savePluginSettings, transitionPlugin } from '../api/plugin';
import { PluginResponse, PluginTransition } from '../interfaces';

// The messages contain names and paths taken from plugin.json: they are shown as text only.
const errorOf = (response: PluginResponse): string =>
  [response.error ?? 'Unknown error', response.state ?? '', response.detail ?? '']
    .filter((part: string): boolean => part !== '')
    .join(' ');

const messageOf = (error: unknown): string => (error instanceof Error ? error.message : 'Unknown error');

/**
 * A refusal that changed the stored state anyway leaves the row's buttons out of date: they are
 * disabled and a hint asks to reload the page, so the message stays readable.
 */
const markRowAsOutdated = (button: HTMLButtonElement): void => {
  const row = button.closest('tr') ?? button.parentElement;
  row?.querySelectorAll<HTMLButtonElement>('.pmf-plugin-transition').forEach((action: HTMLButtonElement): void => {
    action.disabled = true;
  });
  button.disabled = true;

  const hint = document.createElement('div');
  hint.className = 'small text-body-secondary mt-1';
  hint.setAttribute('role', 'status');
  hint.tabIndex = -1;
  hint.textContent = document.getElementById('pmf-plugin-list')?.dataset.pmfReloadHint ?? '';
  button.parentElement?.append(hint);
  hint.focus();
};

const handleTransitionButton = (button: HTMLButtonElement): void => {
  button.addEventListener('click', async (event: Event): Promise<void> => {
    event.preventDefault();

    const confirmText = button.dataset.pmfConfirm;
    if (confirmText && !window.confirm(confirmText)) {
      return;
    }

    const transition = button.dataset.pmfTransition as PluginTransition;
    const name = button.dataset.pmfPlugin as string;
    const csrfToken = button.dataset.pmfCsrfToken as string;

    // A second click must not start the same transition twice.
    button.disabled = true;

    try {
      const response = await transitionPlugin(transition, name, csrfToken);
      if (typeof response.success === 'string') {
        pushNotification(response.success);
        // The state, the buttons and the notices all change: render the list again.
        window.location.reload();
        return;
      }

      pushErrorNotification(errorOf(response));
      if (typeof response.state === 'string') {
        markRowAsOutdated(button);
        return;
      }
    } catch (error: unknown) {
      pushErrorNotification(messageOf(error));
    }

    button.disabled = false;
    // Keyboard users continue where they were.
    button.focus();
  });
};

const valuesOf = (form: HTMLFormElement): Record<string, string> => {
  const values: Record<string, string> = {};
  form.querySelectorAll<HTMLInputElement>('input[name]').forEach((input: HTMLInputElement): void => {
    values[input.name] = input.type === 'checkbox' ? String(input.checked) : input.value;
  });

  return values;
};

const handleSettingsForm = (form: HTMLFormElement): void => {
  form.addEventListener('submit', async (event: Event): Promise<void> => {
    event.preventDefault();

    // A second submit must not save the same values twice.
    const submit = form.querySelector<HTMLButtonElement>('button[type="submit"]');
    if (submit) {
      submit.disabled = true;
    }

    try {
      const response = await savePluginSettings(
        form.dataset.pmfPlugin as string,
        valuesOf(form),
        form.dataset.pmfCsrfToken as string
      );
      if (typeof response.success === 'string') {
        pushNotification(response.success);
        return;
      }

      pushErrorNotification(errorOf(response));
    } catch (error: unknown) {
      pushErrorNotification(messageOf(error));
    } finally {
      if (submit) {
        submit.disabled = false;
      }
    }
  });
};

export const handlePlugins = (): void => {
  document.querySelectorAll<HTMLButtonElement>('.pmf-plugin-transition').forEach(handleTransitionButton);

  const form = document.getElementById('pmf-plugin-settings-form');
  if (form instanceof HTMLFormElement) {
    handleSettingsForm(form);
  }
};
