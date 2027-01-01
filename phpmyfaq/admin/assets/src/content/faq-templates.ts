/**
 * FAQ templates: the administration pages and the picker in the FAQ editor
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-11
 */

import { Modal } from 'bootstrap';
import { createFaqTemplate, deleteFaqTemplate, updateFaqTemplate } from '../api';
import { ApiResponse } from '../interfaces';
import { pushErrorNotification, pushNotification } from '../../../../assets/src/utils';
import { getJoditEditor, renderPageEditor } from './editor';

const REDIRECT_DELAY = 1500;

const fallbackError = 'The request failed. Please try again.';

/**
 * A request that was rejected has an unknown outcome on the server, so it is reported and never repeated.
 */
const attempt = async (request: () => Promise<ApiResponse>): Promise<ApiResponse> => {
  try {
    return await request();
  } catch (error) {
    return { error: error instanceof Error && error.message !== '' ? error.message : fallbackError };
  }
};

/**
 * Deleting a template from the list, after a confirmation.
 */
export const handleFaqTemplates = (): void => {
  const modalElement = document.getElementById('pmf-delete-faq-template-modal');
  const deleteAction = document.getElementById('pmf-delete-faq-template-action');
  const idInput = document.getElementById('pmf-delete-faq-template-id') as HTMLInputElement | null;
  const nameOutput = document.getElementById('pmf-delete-faq-template-name');
  const csrfInput = document.getElementById('pmf-delete-faq-template-csrf-token') as HTMLInputElement | null;
  if (!modalElement || !deleteAction || !idInput || !nameOutput || !csrfInput) {
    return;
  }

  document.querySelectorAll<HTMLButtonElement>('.pmf-delete-faq-template').forEach((button): void => {
    button.addEventListener('click', (): void => {
      idInput.value = button.dataset.pmfFaqTemplateId ?? '';
      nameOutput.textContent = button.dataset.pmfFaqTemplateName ?? '';
      new Modal(modalElement).show();
    });
  });

  deleteAction.addEventListener('click', async (): Promise<void> => {
    // The id of the confirmed template: another row may be chosen before the answer arrives.
    const templateId = idInput.value;
    const response = await attempt(() => deleteFaqTemplate(Number(templateId), csrfInput.value));
    if (typeof response.success !== 'string') {
      pushErrorNotification(response.error || fallbackError);
      return;
    }

    pushNotification(response.success);
    document
      .querySelector(`.pmf-delete-faq-template[data-pmf-faq-template-id="${templateId}"]`)
      ?.closest('tr')
      ?.remove();
  });
};

/**
 * The form that adds or edits a template.
 */
export const handleFaqTemplateForm = (): void => {
  const form = document.getElementById('pmf-faq-template-form') as HTMLFormElement | null;
  const nameInput = document.getElementById('pmf-faq-template-name') as HTMLInputElement | null;
  const contentInput = document.getElementById('content') as HTMLTextAreaElement | null;
  const idInput = document.getElementById('pmf-faq-template-id') as HTMLInputElement | null;
  const csrfInput = document.getElementById('pmf-faq-template-csrf-token') as HTMLInputElement | null;
  if (!form || !nameInput || !contentInput || !idInput || !csrfInput) {
    return;
  }

  const usesEditor = form.dataset.pmfEnableEditor === 'true';
  if (usesEditor) {
    renderPageEditor();
  }

  // Stays set through the redirect, so a second click cannot store the template twice.
  let submitting = false;

  form.addEventListener('submit', async (event: Event): Promise<void> => {
    event.preventDefault();

    const name = nameInput.value.trim();
    const content = (usesEditor ? getJoditEditor()?.value : undefined) ?? contentInput.value;
    nameInput.classList.toggle('is-invalid', name === '');
    if (name === '') {
      nameInput.focus();
      return;
    }

    if (submitting) {
      return;
    }

    submitting = true;
    const response = await attempt(() =>
      idInput.value === ''
        ? createFaqTemplate(name, content, csrfInput.value)
        : updateFaqTemplate(Number(idInput.value), name, content, csrfInput.value)
    );

    if (typeof response.success !== 'string') {
      submitting = false;
      pushErrorNotification(response.error || fallbackError);
      return;
    }

    pushNotification(response.success);
    setTimeout((): void => {
      window.location.href = './faq-templates';
    }, REDIRECT_DELAY);
  });
};

const insertIntoTextarea = (textarea: HTMLTextAreaElement, content: string): void => {
  textarea.setRangeText(content, textarea.selectionStart, textarea.selectionEnd, 'end');
  // Counters, validation and the unsaved-changes guard listen for input.
  textarea.dispatchEvent(new Event('input', { bubbles: true }));
  textarea.focus();
};

/**
 * The picker in the FAQ editor: inserts the chosen template into the answer, at the cursor.
 * An answer that already has text keeps it.
 */
export const handleFaqTemplatePicker = (): void => {
  const picker = document.getElementById('pmf-faq-template') as HTMLSelectElement | null;
  if (!picker) {
    return;
  }

  picker.addEventListener('change', (): void => {
    const content = picker.selectedOptions[0]?.dataset.pmfFaqTemplateContent ?? '';
    // Back to the prompt, so the same template can be inserted again.
    picker.value = '';
    if (content === '') {
      return;
    }

    const joditEditor = getJoditEditor();
    if (joditEditor) {
      joditEditor.s.insertHTML(content);
      return;
    }

    const textarea =
      (document.getElementById('answer-markdown') as HTMLTextAreaElement | null) ??
      (document.getElementById('editor') as HTMLTextAreaElement | null);
    if (textarea) {
      insertIntoTextarea(textarea, content);
    }
  });
};
