import { describe, it, expect, vi, beforeEach, afterEach, Mock } from 'vitest';
import { handleFaqTemplateForm, handleFaqTemplatePicker, handleFaqTemplates } from './faq-templates';
import { createFaqTemplate, deleteFaqTemplate, updateFaqTemplate } from '../api';
import { pushErrorNotification, pushNotification } from '../../../../assets/src/utils';
import { getJoditEditor, renderPageEditor } from './editor';

vi.mock('../api');
vi.mock('./editor', () => ({
  getJoditEditor: vi.fn(() => null),
  renderPageEditor: vi.fn(),
}));
vi.mock('../../../../assets/src/utils', async (importOriginal) => {
  const actual = (await importOriginal()) as Record<string, unknown>;
  return {
    ...actual,
    pushNotification: vi.fn(),
    pushErrorNotification: vi.fn(),
  };
});

const showModal = vi.fn();
vi.mock('bootstrap', () => ({
  Modal: vi.fn().mockImplementation(function () {
    return { show: showModal };
  }),
}));

const flushPromises = async (): Promise<void> => {
  await new Promise((resolve) => setTimeout(resolve, 0));
};

const listPage = `
  <table>
    <tbody>
      <tr id="row-1">
        <td>Recipe</td>
        <td>
          <button class="pmf-delete-faq-template" data-pmf-faq-template-id="1"
                  data-pmf-faq-template-name="Recipe &lt;b&gt;"></button>
        </td>
      </tr>
      <tr id="row-2">
        <td>How-to</td>
        <td>
          <button class="pmf-delete-faq-template" data-pmf-faq-template-id="2"
                  data-pmf-faq-template-name="How-to"></button>
        </td>
      </tr>
    </tbody>
  </table>
  <div id="pmf-delete-faq-template-modal">
    <input type="hidden" id="pmf-delete-faq-template-id" value="">
    <input type="hidden" id="pmf-delete-faq-template-csrf-token" value="delete-token">
    <p id="pmf-delete-faq-template-name"></p>
    <button id="pmf-delete-faq-template-action"></button>
  </div>
`;

const formPage = (id: string, enableEditor: boolean): string => `
  <form id="pmf-faq-template-form" data-pmf-enable-editor="${enableEditor ? 'true' : 'false'}">
    <input type="hidden" id="pmf-faq-template-id" value="${id}">
    <input type="hidden" id="pmf-faq-template-csrf-token" value="save-token">
    <input type="text" id="pmf-faq-template-name" value="">
    <div class="mb-3"><textarea id="content"></textarea></div>
    <button type="submit" id="pmf-faq-template-submit"></button>
  </form>
`;

const submit = async (): Promise<void> => {
  const form = document.getElementById('pmf-faq-template-form') as HTMLFormElement;
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  await flushPromises();
};

describe('FAQ templates', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    (getJoditEditor as Mock).mockReturnValue(null);
    document.body.innerHTML = '';
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  describe('handleFaqTemplates', () => {
    it('does nothing on a page without the list', () => {
      expect(() => handleFaqTemplates()).not.toThrow();
    });

    it('asks before it deletes and names the template as text', () => {
      document.body.innerHTML = listPage;
      handleFaqTemplates();

      (document.querySelector('#row-1 button') as HTMLButtonElement).click();

      expect(showModal).toHaveBeenCalledTimes(1);
      expect((document.getElementById('pmf-delete-faq-template-id') as HTMLInputElement).value).toBe('1');
      const name = document.getElementById('pmf-delete-faq-template-name') as HTMLElement;
      expect(name.textContent).toBe('Recipe <b>');
      expect(name.querySelector('b')).toBeNull();
      expect(deleteFaqTemplate).not.toHaveBeenCalled();
    });

    it('deletes the confirmed template and removes only its row', async () => {
      (deleteFaqTemplate as Mock).mockResolvedValue({ success: 'deleted' });
      document.body.innerHTML = listPage;
      handleFaqTemplates();

      (document.querySelector('#row-2 button') as HTMLButtonElement).click();
      (document.getElementById('pmf-delete-faq-template-action') as HTMLButtonElement).click();
      await flushPromises();

      expect(deleteFaqTemplate).toHaveBeenCalledWith(2, 'delete-token');
      expect(pushNotification).toHaveBeenCalledWith('deleted');
      expect(document.getElementById('row-2')).toBeNull();
      expect(document.getElementById('row-1')).not.toBeNull();
    });

    it('keeps the row and reports the error when deleting fails', async () => {
      (deleteFaqTemplate as Mock).mockResolvedValue({ error: 'not deleted' });
      document.body.innerHTML = listPage;
      handleFaqTemplates();

      (document.querySelector('#row-1 button') as HTMLButtonElement).click();
      (document.getElementById('pmf-delete-faq-template-action') as HTMLButtonElement).click();
      await flushPromises();

      expect(pushErrorNotification).toHaveBeenCalledWith('not deleted');
      expect(pushNotification).not.toHaveBeenCalled();
      expect(document.getElementById('row-1')).not.toBeNull();
    });
  });

  describe('rejected and repeated requests', () => {
    it('keeps the row and reports a delete request that was rejected', async () => {
      (deleteFaqTemplate as Mock).mockRejectedValue(new Error('Session expired'));
      document.body.innerHTML = listPage;
      handleFaqTemplates();

      (document.querySelector('#row-1 button') as HTMLButtonElement).click();
      (document.getElementById('pmf-delete-faq-template-action') as HTMLButtonElement).click();
      await flushPromises();

      expect(deleteFaqTemplate).toHaveBeenCalledTimes(1);
      expect(pushErrorNotification).toHaveBeenCalledWith('Session expired');
      expect(document.getElementById('row-1')).not.toBeNull();
    });

    it('removes the row of the deleted template when another one is chosen meanwhile', async () => {
      let answer: (response: { success: string }) => void = () => {};
      (deleteFaqTemplate as Mock).mockReturnValue(new Promise((resolve) => (answer = resolve)));
      document.body.innerHTML = listPage;
      handleFaqTemplates();

      (document.querySelector('#row-1 button') as HTMLButtonElement).click();
      (document.getElementById('pmf-delete-faq-template-action') as HTMLButtonElement).click();
      (document.querySelector('#row-2 button') as HTMLButtonElement).click();
      answer({ success: 'deleted' });
      await flushPromises();

      expect(document.getElementById('row-1')).toBeNull();
      expect(document.getElementById('row-2')).not.toBeNull();
    });

    it('sends a template once while it is being stored and after it was stored', async () => {
      let answer: (response: { success: string }) => void = () => {};
      (createFaqTemplate as Mock).mockReturnValue(new Promise((resolve) => (answer = resolve)));
      document.body.innerHTML = formPage('', false);
      handleFaqTemplateForm();
      (document.getElementById('pmf-faq-template-name') as HTMLInputElement).value = 'Recipe';

      await submit();
      await submit();
      answer({ success: 'saved' });
      await flushPromises();
      await submit();

      expect(createFaqTemplate).toHaveBeenCalledTimes(1);
    });

    it('keeps the form and allows another attempt when storing fails or is rejected', async () => {
      (createFaqTemplate as Mock)
        .mockRejectedValueOnce(new Error('Session expired'))
        .mockResolvedValueOnce({ error: 'not saved' })
        .mockResolvedValueOnce({ success: 'saved' });
      document.body.innerHTML = formPage('', false);
      handleFaqTemplateForm();
      const nameInput = document.getElementById('pmf-faq-template-name') as HTMLInputElement;
      nameInput.value = 'Recipe';

      await submit();
      expect(pushErrorNotification).toHaveBeenCalledWith('Session expired');
      await submit();
      expect(pushErrorNotification).toHaveBeenCalledWith('not saved');
      await submit();

      expect(createFaqTemplate).toHaveBeenCalledTimes(3);
      expect(nameInput.value).toBe('Recipe');
      expect(pushNotification).toHaveBeenCalledWith('saved');
    });
  });

  describe('handleFaqTemplateForm', () => {
    it('does nothing on a page without the form', () => {
      handleFaqTemplateForm();

      expect(renderPageEditor).not.toHaveBeenCalled();
    });

    it('starts the WYSIWYG editor only when it is enabled', () => {
      document.body.innerHTML = formPage('', false);
      handleFaqTemplateForm();
      expect(renderPageEditor).not.toHaveBeenCalled();

      document.body.innerHTML = formPage('', true);
      handleFaqTemplateForm();
      expect(renderPageEditor).toHaveBeenCalledTimes(1);
    });

    it('creates a template from the textarea and goes back to the list', async () => {
      vi.useFakeTimers({ toFake: ['setTimeout'] });
      const location = { href: '' };
      Object.defineProperty(window, 'location', { configurable: true, value: location });
      (createFaqTemplate as Mock).mockResolvedValue({ success: 'saved' });
      document.body.innerHTML = formPage('', false);
      handleFaqTemplateForm();
      (document.getElementById('pmf-faq-template-name') as HTMLInputElement).value = '  Recipe ';
      (document.getElementById('content') as HTMLTextAreaElement).value = '## Ingredients';

      const form = document.getElementById('pmf-faq-template-form') as HTMLFormElement;
      const event = new Event('submit', { cancelable: true });
      form.dispatchEvent(event);
      await vi.advanceTimersByTimeAsync(0);

      expect(event.defaultPrevented).toBe(true);
      expect(createFaqTemplate).toHaveBeenCalledWith('Recipe', '## Ingredients', 'save-token');
      expect(updateFaqTemplate).not.toHaveBeenCalled();
      expect(pushNotification).toHaveBeenCalledWith('saved');
      expect(location.href).toBe('');

      await vi.advanceTimersByTimeAsync(1500);
      expect(location.href).toBe('./faq-templates');
    });

    it('updates a stored template with the content of the WYSIWYG editor', async () => {
      (updateFaqTemplate as Mock).mockResolvedValue({ error: 'not saved' });
      (getJoditEditor as Mock).mockReturnValue({ value: '<h2>Ingredients</h2>' });
      document.body.innerHTML = formPage('7', true);
      handleFaqTemplateForm();
      (document.getElementById('pmf-faq-template-name') as HTMLInputElement).value = 'Recipe';
      (document.getElementById('content') as HTMLTextAreaElement).value = 'stale textarea';

      await submit();

      expect(updateFaqTemplate).toHaveBeenCalledWith(7, 'Recipe', '<h2>Ingredients</h2>', 'save-token');
      expect(createFaqTemplate).not.toHaveBeenCalled();
      expect(pushErrorNotification).toHaveBeenCalledWith('not saved');
      expect(pushNotification).not.toHaveBeenCalled();
    });

    it('does not send a template without a name', async () => {
      document.body.innerHTML = formPage('', false);
      handleFaqTemplateForm();
      (document.getElementById('content') as HTMLTextAreaElement).value = 'content';

      await submit();

      const nameInput = document.getElementById('pmf-faq-template-name') as HTMLInputElement;
      expect(nameInput.classList.contains('is-invalid')).toBe(true);
      expect(document.activeElement).toBe(nameInput);
      expect(createFaqTemplate).not.toHaveBeenCalled();
    });
  });

  describe('handleFaqTemplatePicker', () => {
    const picker = `
      <select id="pmf-faq-template">
        <option value="" selected>Insert a template …</option>
        <option value="1" data-pmf-faq-template-content="&lt;h2&gt;Ingredients&lt;/h2&gt;">Recipe</option>
      </select>
    `;

    const choose = (value: string): void => {
      const select = document.getElementById('pmf-faq-template') as HTMLSelectElement;
      select.value = value;
      select.dispatchEvent(new Event('change'));
    };

    it('does nothing on a page without the picker', () => {
      expect(() => handleFaqTemplatePicker()).not.toThrow();
    });

    it('inserts the template into the WYSIWYG editor and returns to the prompt', () => {
      const insertHTML = vi.fn();
      (getJoditEditor as Mock).mockReturnValue({ s: { insertHTML } });
      document.body.innerHTML = picker + '<textarea id="editor">kept</textarea>';
      handleFaqTemplatePicker();

      choose('1');

      expect(insertHTML).toHaveBeenCalledWith('<h2>Ingredients</h2>');
      expect((document.getElementById('editor') as HTMLTextAreaElement).value).toBe('kept');
      expect((document.getElementById('pmf-faq-template') as HTMLSelectElement).value).toBe('');
    });

    it('inserts the template at the cursor of the Markdown editor and keeps the text around it', () => {
      document.body.innerHTML = picker + '<textarea id="answer-markdown">before after</textarea>';
      const textarea = document.getElementById('answer-markdown') as HTMLTextAreaElement;
      textarea.setSelectionRange(7, 7);
      const onInput = vi.fn();
      textarea.addEventListener('input', onInput);
      handleFaqTemplatePicker();

      choose('1');

      expect(textarea.value).toBe('before <h2>Ingredients</h2>after');
      expect(onInput).toHaveBeenCalledTimes(1);
    });

    it('inserts the template into the plain textarea when no editor is enabled', () => {
      document.body.innerHTML = picker + '<textarea id="editor"></textarea>';
      handleFaqTemplatePicker();

      choose('1');

      expect((document.getElementById('editor') as HTMLTextAreaElement).value).toBe('<h2>Ingredients</h2>');
    });

    it('inserts nothing when the prompt is chosen', () => {
      document.body.innerHTML = picker + '<textarea id="editor">kept</textarea>';
      handleFaqTemplatePicker();

      choose('');

      expect((document.getElementById('editor') as HTMLTextAreaElement).value).toBe('kept');
    });
  });
});
