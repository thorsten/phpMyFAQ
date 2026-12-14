import { describe, it, expect, vi, beforeEach, afterEach, Mock } from 'vitest';
import { handleAddPage, handleEditPage, handlePages, handleTranslatePage, toggleNewsFields } from './pages';
import { addPage, deletePage, updatePage, activatePage } from '../api';
import { pushErrorNotification, pushNotification } from '../../../../assets/src/utils';

vi.mock('../api');
vi.mock('./editor', () => ({
  renderPageEditor: vi.fn(),
}));
vi.mock('../translation/translator', () => ({
  Translator: vi.fn(),
}));
vi.mock('../../../../assets/src/utils', async (importOriginal) => {
  const actual = (await importOriginal()) as Record<string, unknown>;
  return {
    ...actual,
    pushNotification: vi.fn(),
    pushErrorNotification: vi.fn(),
  };
});
vi.mock('bootstrap', () => {
  const ModalMock = vi.fn();
  ModalMock.prototype.show = vi.fn();
  ModalMock.prototype.hide = vi.fn();
  return { Modal: ModalMock };
});

const flushPromises = async (): Promise<void> => {
  await new Promise((resolve) => setTimeout(resolve, 10));
};

const setupAddPageDom = (): void => {
  document.body.innerHTML = `
    <form id="pmf-add-page-form">
      <input id="pageTitle" value="Test Page" />
      <input id="slug" value="" />
      <textarea id="content">Page content</textarea>
      <input id="authorName" value="Author" />
      <input id="authorEmail" value="author@test.com" />
      <input id="active" type="checkbox" checked />
      <select id="lang"><option value="en" selected>English</option></select>
      <input id="seoTitle" value="SEO Title" />
      <textarea id="seoDescription">SEO Description</textarea>
      <select id="seoRobots"><option value="index,follow" selected>Index, Follow</option></select>
      <input id="pmf-csrf-token" value="test-csrf" />
      <button id="pmf-submit-page">Submit</button>
      <span id="seo-title-counter">0</span>
      <span id="seo-description-counter">0</span>
    </form>
  `;
};

const setupEditPageDom = (): void => {
  document.body.innerHTML = `
    <form id="pmf-edit-page-form">
      <input id="pageId" value="42" />
      <input id="pageTitle" value="Edit Page" />
      <input id="slug" value="edit-page" />
      <textarea id="content">Edit content</textarea>
      <input id="authorName" value="Author" />
      <input id="authorEmail" value="author@test.com" />
      <input id="active" type="checkbox" checked />
      <input id="lang" value="en" />
      <input id="seoTitle" value="SEO Title" />
      <textarea id="seoDescription">SEO Description</textarea>
      <select id="seoRobots"><option value="index,follow" selected>Index, Follow</option></select>
      <input id="pmf-csrf-token" value="test-csrf" />
      <button id="pmf-submit-page">Submit</button>
      <span id="seo-title-counter">0</span>
      <span id="seo-description-counter">0</span>
    </form>
  `;
};

const setupPagesListDom = (): void => {
  document.body.innerHTML = `
    <button id="deletePage" data-pmf-pageid="42" data-pmf-lang="en">Delete</button>
    <div id="confirmDeletePageModal"><div class="modal-dialog"></div></div>
    <input id="pageId" value="" />
    <input id="pageLang" value="" />
    <input id="pmf-csrf-token-delete" value="delete-csrf" />
    <button id="pmf-delete-page-action">Confirm Delete</button>
    <input id="activate" type="checkbox" data-pmf-id="42" data-pmf-csrf-token="activate-csrf" />
  `;
};

const setupTranslatePageDom = (): void => {
  document.body.innerHTML = `
    <form id="pmf-translate-page-form">
      <input id="pageId" value="42" />
      <input id="pageTitle" value="Translated Page" />
      <input id="slug" value="" />
      <textarea id="content">Translated content</textarea>
      <input id="authorName" value="Author" />
      <input id="authorEmail" value="author@test.com" />
      <input id="active" type="checkbox" checked />
      <select id="lang"><option value="de" selected>German</option></select>
      <input id="originalLang" value="en" />
      <input id="seoTitle" value="SEO Title" />
      <textarea id="seoDescription">SEO Description</textarea>
      <select id="seoRobots"><option value="index,follow" selected>Index, Follow</option></select>
      <input id="pmf-csrf-token" value="test-csrf" />
      <button id="pmf-submit-page">Submit</button>
      <button id="btn-translate-page-ai">Translate with AI</button>
      <span id="seo-title-counter">0</span>
      <span id="seo-description-counter">0</span>
    </form>
  `;
};

const newsFieldsHtml = (type: 'page' | 'news'): string => `
  <select id="pageType">
    <option value="page"${type === 'page' ? ' selected' : ''}>Page</option>
    <option value="news"${type === 'news' ? ' selected' : ''}>News</option>
  </select>
  <fieldset id="pmf-news-fields" class="d-none" disabled>
    <input id="published" type="datetime-local" value="2026-03-01T08:30" />
    <input id="expires" type="datetime-local" value="2026-04-01T09:00" />
    <input id="link" type="url" value="https://example.org" />
    <input id="linkTitle" value="Read more" />
    <select id="linkTarget"><option value="blank" selected>New window</option></select>
    <input id="allowComments" type="checkbox" checked />
  </fieldset>
`;

const addNewsFields = (type: 'page' | 'news'): void => {
  document.getElementById('pmf-add-page-form')?.insertAdjacentHTML('beforeend', newsFieldsHtml(type));
};

describe('Pages Functions', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    document.body.innerHTML = '';
  });

  describe('handleAddPage', () => {
    it('should do nothing when form is missing', () => {
      document.body.innerHTML = '<div></div>';

      handleAddPage();

      expect(addPage).not.toHaveBeenCalled();
    });

    it('should auto-generate slug from title input', () => {
      setupAddPageDom();

      handleAddPage();

      const titleInput = document.getElementById('pageTitle') as HTMLInputElement;
      const slugInput = document.getElementById('slug') as HTMLInputElement;

      titleInput.value = 'My New Page Title';
      titleInput.dispatchEvent(new Event('input'));

      expect(slugInput.value).toBe('my-new-page-title');
      expect(slugInput.dataset.autoGenerated).toBe('true');
    });

    it('should stop auto-generating when user manually edits slug', () => {
      setupAddPageDom();

      handleAddPage();

      const titleInput = document.getElementById('pageTitle') as HTMLInputElement;
      const slugInput = document.getElementById('slug') as HTMLInputElement;

      // First auto-generate
      titleInput.value = 'Initial Title';
      titleInput.dispatchEvent(new Event('input'));
      expect(slugInput.value).toBe('initial-title');

      // User manually edits slug
      slugInput.value = 'custom-slug';
      slugInput.dispatchEvent(new Event('input'));
      expect(slugInput.dataset.autoGenerated).toBe('false');

      // Typing more in title should not overwrite the manual slug
      titleInput.value = 'Updated Title';
      titleInput.dispatchEvent(new Event('input'));
      expect(slugInput.value).toBe('custom-slug');
    });

    it('should call addPage and show notification on success', async () => {
      setupAddPageDom();

      (addPage as Mock).mockResolvedValue({ success: 'Page added successfully' });

      handleAddPage();

      const button = document.getElementById('pmf-submit-page') as HTMLButtonElement;
      button.click();

      await flushPromises();

      expect(addPage).toHaveBeenCalled();
      expect(pushNotification).toHaveBeenCalledWith('Page added successfully');
    });
  });

  describe('handleEditPage', () => {
    it('should do nothing when form is missing', () => {
      document.body.innerHTML = '<div></div>';

      handleEditPage();

      expect(updatePage).not.toHaveBeenCalled();
    });

    it('should call updatePage with form data on submission', async () => {
      setupEditPageDom();

      (updatePage as Mock).mockResolvedValue({ success: 'Page updated successfully' });

      handleEditPage();

      const button = document.getElementById('pmf-submit-page') as HTMLButtonElement;
      button.click();

      await flushPromises();

      expect(updatePage).toHaveBeenCalled();
      expect(pushNotification).toHaveBeenCalledWith('Page updated successfully');
    });
  });

  describe('failed requests', () => {
    const hrefSetter = vi.fn();
    const reload = vi.fn();
    const originalLocation = window.location;

    beforeEach(() => {
      vi.useFakeTimers();
      hrefSetter.mockClear();
      reload.mockClear();
      Object.defineProperty(window, 'location', {
        configurable: true,
        value: {
          reload,
          get href(): string {
            return 'http://localhost/admin/page/edit/42';
          },
          set href(value: string) {
            hrefSetter(value);
          },
        },
      });
    });

    afterEach(() => {
      vi.useRealTimers();
      Object.defineProperty(window, 'location', { configurable: true, value: originalLocation });
    });

    it('should show the error and stay on the edit form when the update is refused', async () => {
      setupEditPageDom();
      (updatePage as Mock).mockResolvedValue({ error: 'Slug already exists' });

      handleEditPage();
      (document.getElementById('pmf-submit-page') as HTMLButtonElement).click();
      await vi.advanceTimersByTimeAsync(5000);

      expect(pushErrorNotification).toHaveBeenCalledWith('Slug already exists');
      expect(hrefSetter).not.toHaveBeenCalled();
    });

    it('should redirect to the list after a successful update', async () => {
      setupEditPageDom();
      (updatePage as Mock).mockResolvedValue({ success: 'Page updated successfully' });

      handleEditPage();
      (document.getElementById('pmf-submit-page') as HTMLButtonElement).click();
      await vi.advanceTimersByTimeAsync(5000);

      expect(hrefSetter).toHaveBeenCalledWith('./pages');
    });

    it('should show the error and stay on the translation form when adding is refused', async () => {
      setupTranslatePageDom();
      (addPage as Mock).mockResolvedValue({ error: 'Slug already exists' });

      handleTranslatePage();
      (document.getElementById('pmf-submit-page') as HTMLButtonElement).click();
      await vi.advanceTimersByTimeAsync(5000);

      expect(pushErrorNotification).toHaveBeenCalledWith('Slug already exists');
      expect(hrefSetter).not.toHaveBeenCalled();
    });

    it('should show the error and not reload when the deletion is refused', async () => {
      setupPagesListDom();
      (deletePage as Mock).mockResolvedValue({ error: 'No permission' });

      handlePages();
      (document.getElementById('pmf-delete-page-action') as HTMLButtonElement).click();
      await vi.advanceTimersByTimeAsync(5000);

      expect(pushErrorNotification).toHaveBeenCalledWith('No permission');
      expect(reload).not.toHaveBeenCalled();
    });
  });

  describe('handlePages', () => {
    it('should do nothing when no delete buttons exist', () => {
      document.body.innerHTML = '<div></div>';

      handlePages();

      expect(deletePage).not.toHaveBeenCalled();
      expect(activatePage).not.toHaveBeenCalled();
    });

    it('should call activatePage when checkbox is clicked', async () => {
      setupPagesListDom();

      (activatePage as Mock).mockResolvedValue({ success: 'Page activated' });

      handlePages();

      const checkbox = document.getElementById('activate') as HTMLInputElement;
      checkbox.click();

      await flushPromises();

      expect(activatePage).toHaveBeenCalledWith('42', checkbox.checked, 'activate-csrf');
      expect(pushNotification).toHaveBeenCalledWith('Page activated');
    });

    it('should open modal when delete button is clicked', () => {
      setupPagesListDom();

      handlePages();

      const deleteButton = document.getElementById('deletePage') as HTMLButtonElement;
      deleteButton.click();

      const pageIdInput = document.getElementById('pageId') as HTMLInputElement;
      const pageLangInput = document.getElementById('pageLang') as HTMLInputElement;

      expect(pageIdInput.value).toBe('42');
      expect(pageLangInput.value).toBe('en');
    });
  });

  describe('handleTranslatePage', () => {
    it('should do nothing when form is missing', () => {
      document.body.innerHTML = '<div></div>';

      handleTranslatePage();

      expect(addPage).not.toHaveBeenCalled();
    });

    it('should call addPage on form submission', async () => {
      setupTranslatePageDom();

      (addPage as Mock).mockResolvedValue({ success: 'Translation added successfully' });

      handleTranslatePage();

      const button = document.getElementById('pmf-submit-page') as HTMLButtonElement;
      button.click();

      await flushPromises();

      expect(addPage).toHaveBeenCalled();
      expect(pushNotification).toHaveBeenCalledWith('Translation added successfully');
    });
  });

  describe('news fields', () => {
    const fieldset = (): HTMLFieldSetElement => document.getElementById('pmf-news-fields') as HTMLFieldSetElement;

    it('hides and disables the news fields for a plain page', () => {
      document.body.innerHTML = newsFieldsHtml('page');

      toggleNewsFields();

      expect(fieldset().classList.contains('d-none')).toBe(true);
      expect(fieldset().disabled).toBe(true);
    });

    it('shows and enables the news fields when the type changes to news', () => {
      document.body.innerHTML = newsFieldsHtml('page');
      toggleNewsFields();

      const select = document.getElementById('pageType') as HTMLSelectElement;
      select.value = 'news';
      select.dispatchEvent(new Event('change'));

      expect(fieldset().classList.contains('d-none')).toBe(false);
      expect(fieldset().disabled).toBe(false);
    });

    it('shows the news fields at once when the stored type is news', () => {
      document.body.innerHTML = newsFieldsHtml('news');

      toggleNewsFields();

      expect(fieldset().classList.contains('d-none')).toBe(false);
      expect(fieldset().disabled).toBe(false);
    });

    it('does nothing when the form has no type select', () => {
      document.body.innerHTML = '<div></div>';

      expect(() => toggleNewsFields()).not.toThrow();
    });

    it('sends the news fields with a new page', async () => {
      setupAddPageDom();
      addNewsFields('news');
      (addPage as Mock).mockResolvedValue({ success: 'Page added successfully' });

      handleAddPage();
      (document.getElementById('pmf-submit-page') as HTMLButtonElement).click();
      await flushPromises();

      expect(addPage).toHaveBeenCalledWith(
        expect.objectContaining({
          pageType: 'news',
          published: '2026-03-01T08:30',
          expires: '2026-04-01T09:00',
          link: 'https://example.org',
          linkTitle: 'Read more',
          linkTarget: 'blank',
          allowComments: true,
        })
      );
    });

    it('sends the defaults when the form has no news inputs', async () => {
      setupTranslatePageDom();
      (addPage as Mock).mockResolvedValue({ success: 'Translation added successfully' });

      handleTranslatePage();
      (document.getElementById('pmf-submit-page') as HTMLButtonElement).click();
      await flushPromises();

      expect(addPage).toHaveBeenCalledWith(
        expect.objectContaining({
          pageType: 'page',
          published: '',
          expires: '',
          link: '',
          linkTitle: '',
          linkTarget: 'self',
          allowComments: false,
        })
      );
    });

    it('sends the news fields when a page is updated', async () => {
      setupEditPageDom();
      document.getElementById('pmf-edit-page-form')?.insertAdjacentHTML('beforeend', newsFieldsHtml('news'));
      (updatePage as Mock).mockResolvedValue({ success: 'Page updated' });

      handleEditPage();
      (document.getElementById('pmf-submit-page') as HTMLButtonElement).click();
      await flushPromises();

      expect(updatePage).toHaveBeenCalledWith(expect.objectContaining({ pageType: 'news', allowComments: true }));
    });
  });

  describe('type filter', () => {
    it('reloads the list with the chosen type', () => {
      const assign = vi.fn();
      vi.stubGlobal('location', { ...window.location, assign, pathname: '/admin/pages' });
      document.body.innerHTML = `
        <select id="pmf-page-type-filter">
          <option value="">All</option>
          <option value="news">News</option>
        </select>
      `;

      handlePages();
      const select = document.getElementById('pmf-page-type-filter') as HTMLSelectElement;
      select.value = 'news';
      select.dispatchEvent(new Event('change'));

      expect(assign).toHaveBeenCalledWith('./pages?type=news');
      vi.unstubAllGlobals();
    });

    it('reloads the list without a filter for all types', () => {
      const assign = vi.fn();
      vi.stubGlobal('location', { ...window.location, assign });
      document.body.innerHTML = `
        <select id="pmf-page-type-filter">
          <option value="">All</option>
          <option value="news" selected>News</option>
        </select>
      `;

      handlePages();
      const select = document.getElementById('pmf-page-type-filter') as HTMLSelectElement;
      select.value = '';
      select.dispatchEvent(new Event('change'));

      expect(assign).toHaveBeenCalledWith('./pages');
      vi.unstubAllGlobals();
    });
  });
});
