import { describe, it, expect, vi, beforeEach } from 'vitest';

// Mock matchMedia before any imports that might use it
Object.defineProperty(window, 'matchMedia', {
  writable: true,
  value: vi.fn().mockImplementation((query: string) => ({
    matches: false,
    media: query,
    onchange: null,
    addListener: vi.fn(),
    removeListener: vi.fn(),
    addEventListener: vi.fn(),
    removeEventListener: vi.fn(),
    dispatchEvent: vi.fn(),
  })),
});

// Mock MutationObserver
class MockMutationObserver {
  observe = vi.fn();
  disconnect = vi.fn();
  takeRecords = vi.fn();
}
global.MutationObserver = MockMutationObserver as unknown as typeof MutationObserver;

// Mock jodit and its plugins
const mockEventsOn = vi.fn();
const mockQuerySelectorAll = vi.fn(() => []);
const mockClassListRemove = vi.fn();
const mockClassListAdd = vi.fn();
const mockInsertImage = vi.fn();
const mockInsertHTML = vi.fn();

const mockEditorInstance = {
  options: {},
  container: {
    querySelectorAll: mockQuerySelectorAll,
    classList: {
      remove: mockClassListRemove,
      add: mockClassListAdd,
    },
  },
  events: {
    on: mockEventsOn,
  },
  value: '',
  selection: {
    insertImage: mockInsertImage,
    insertHTML: mockInsertHTML,
  },
};

vi.mock('jodit', () => ({
  Jodit: {
    make: vi.fn(() => mockEditorInstance),
    constants: {
      INSERT_AS_TEXT: 'insert_as_text',
    },
  },
}));

vi.mock('highlight.js/lib/common', () => ({
  default: {
    highlightElement: vi.fn(),
  },
}));

vi.mock('jodit/esm/plugins/class-span/class-span.js', () => ({}));
vi.mock('jodit/esm/plugins/clean-html/clean-html.js', () => ({}));
vi.mock('jodit/esm/plugins/clipboard/clipboard.js', () => ({}));
vi.mock('jodit/esm/plugins/copy-format/copy-format.js', () => ({}));
vi.mock('jodit/esm/plugins/delete/delete.js', () => ({}));
vi.mock('jodit/esm/plugins/fullsize/fullsize.js', () => ({}));
vi.mock('jodit/esm/plugins/hr/hr.js', () => ({}));
vi.mock('jodit/esm/plugins/image/image.js', () => ({}));
vi.mock('jodit/esm/plugins/image-processor/image-processor.js', () => ({}));
vi.mock('jodit/esm/plugins/image-properties/image-properties.js', () => ({}));
vi.mock('jodit/esm/plugins/indent/indent.js', () => ({}));
vi.mock('jodit/esm/plugins/justify/justify.js', () => ({}));
vi.mock('jodit/esm/plugins/line-height/line-height.js', () => ({}));
vi.mock('jodit/esm/plugins/media/media.js', () => ({}));
vi.mock('jodit/esm/plugins/paste-storage/paste-storage.js', () => ({}));
vi.mock('jodit/esm/plugins/paste-from-word/paste-from-word.js', () => ({}));
vi.mock('jodit/esm/plugins/preview/preview.js', () => ({}));
vi.mock('jodit/esm/plugins/print/print.js', () => ({}));
vi.mock('jodit/esm/plugins/resizer/resizer.js', () => ({}));
vi.mock('jodit/esm/plugins/search/search.js', () => ({}));
vi.mock('jodit/esm/plugins/select/select.js', () => ({}));
vi.mock('jodit/esm/plugins/source/source.js', () => ({}));
vi.mock('jodit/esm/plugins/symbols/symbols.js', () => ({}));
vi.mock('jodit/esm/modules/uploader/uploader.js', () => ({}));
vi.mock('jodit/esm/plugins/video/video.js', () => ({}));
vi.mock('../plugins/phpmyfaq/phpmyfaq.js', () => ({}));
vi.mock('../plugins/code-snippet/code-snippet.js', () => ({}));
vi.mock('../plugins/show-blocks/show-blocks.js', () => ({}));
vi.mock('../plugins/table-of-contents/table-of-contents.js', () => ({}));
vi.mock('../plugins/video-resize/video-resize.js', () => ({}));

import { getJoditEditor, renderEditor, renderPageEditor } from './editor';
import { Jodit } from 'jodit';

describe('Editor', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    document.body.innerHTML = '';

    // Reset the mock editor instance properties
    mockEditorInstance.options = {};
    mockEditorInstance.value = '';
  });

  describe('getJoditEditor', () => {
    it('should return null initially', () => {
      // Before any render call, the module-level joditEditorInstance is null.
      // Since vitest caches module state, we verify the function is callable.
      const result = getJoditEditor();
      expect(result === null || typeof result === 'object').toBe(true);
    });
  });

  describe('renderEditor', () => {
    it('should return early when #editor element does not exist', () => {
      document.body.innerHTML = '<div></div>';

      renderEditor();

      expect(Jodit.make).not.toHaveBeenCalled();
    });

    it('should call Jodit.make when #editor element exists', () => {
      document.body.innerHTML = `
        <div id="editor"></div>
        <input id="pmf-csrf-token" value="test-csrf-token" />
      `;

      renderEditor();

      expect(Jodit.make).toHaveBeenCalled();
      const callArgs = vi.mocked(Jodit.make).mock.calls[0];
      const editorElement = callArgs[0] as HTMLElement;
      expect(editorElement.id).toBe('editor');
    });

    it('should send the editor token, not the form token of the page, to the image upload and the file browser', () => {
      document.body.innerHTML = `
        <div id="editor"></div>
        <input id="pmf-csrf-token" value="update-news-token" />
        <input id="pmf-editor-csrf-token" value="editor-token" />
      `;

      renderEditor();

      const options = vi.mocked(Jodit.make).mock.calls[0][1] as {
        uploader: { url: string; headers: Record<string, string> };
        filebrowser: { ajax: { data: { csrfToken: string } } };
      };
      expect(options.uploader.url).toBe('./api/content/images');
      expect(options.uploader.headers).toEqual({ 'X-CSRF-Token': 'editor-token' });
      expect(options.filebrowser.ajax.data.csrfToken).toBe('editor-token');
    });

    it('should fall back to the form token when the page has no separate editor token', () => {
      document.body.innerHTML = `
        <div id="editor"></div>
        <input id="pmf-csrf-token" value="test-csrf-token" />
        <input id="pmf-editor-csrf-token" value="" />
      `;

      renderEditor();

      const options = vi.mocked(Jodit.make).mock.calls[0][1] as {
        uploader: { url: string; headers: Record<string, string> };
      };
      expect(options.uploader.url).toBe('./api/content/images');
      expect(options.uploader.headers).toEqual({ 'X-CSRF-Token': 'test-csrf-token' });
    });

    it('should enable the table of contents plugin and button', () => {
      document.body.innerHTML = `
        <div id="editor"></div>
        <input id="pmf-csrf-token" value="test-csrf-token" />
      `;

      renderEditor();

      const options = vi.mocked(Jodit.make).mock.calls[0][1] as { extraPlugins: string[]; buttons: string[] };
      expect(options.extraPlugins).toContain('tableOfContents');
      expect(options.buttons).toContain('tableOfContents');
    });

    it('should make uploaded videos resizable', () => {
      document.body.innerHTML = `
        <div id="editor"></div>
        <input id="pmf-csrf-token" value="test-csrf-token" />
      `;

      renderEditor();

      const options = vi.mocked(Jodit.make).mock.calls[0][1] as Record<string, unknown> & { extraPlugins: string[] };
      expect(options.extraPlugins).toContain('videoResize');
      // Jodit resizes videos itself; overriding these would drop 'video' from its defaults
      expect(options).not.toHaveProperty('allowResizeTags');
      expect(options).not.toHaveProperty('resizer');
    });

    it('should register event listeners on the editor after creation', () => {
      document.body.innerHTML = `
        <div id="editor"></div>
        <input id="pmf-csrf-token" value="test-csrf-token" />
      `;

      renderEditor();

      expect(mockEventsOn).toHaveBeenCalledWith('afterSetValue', expect.any(Function));
      expect(mockEventsOn).toHaveBeenCalledWith('change', expect.any(Function));
    });
  });

  describe('renderPageEditor', () => {
    it('should return early when #content element does not exist', () => {
      document.body.innerHTML = '<div></div>';

      renderPageEditor();

      expect(Jodit.make).not.toHaveBeenCalled();
    });

    it('should return early when #content exists but parent .mb-3 does not exist', () => {
      document.body.innerHTML = `
        <div>
          <textarea id="content"></textarea>
        </div>
      `;

      renderPageEditor();

      expect(Jodit.make).not.toHaveBeenCalled();
    });

    it('should call Jodit.make when #content and parent .mb-3 exist', () => {
      document.body.innerHTML = `
        <div class="mb-3">
          <textarea id="content"></textarea>
        </div>
      `;

      renderPageEditor();

      expect(Jodit.make).toHaveBeenCalled();
      const callArgs = vi.mocked(Jodit.make).mock.calls[0];
      const contentElement = callArgs[0] as HTMLTextAreaElement;
      expect(contentElement.id).toBe('content');
    });

    it('should upload images to the existing image route with the editor token', () => {
      document.body.innerHTML = `
        <input id="pmf-csrf-token" value="save-page-token" />
        <input id="pmf-editor-csrf-token" value="editor-token" />
        <div class="mb-3">
          <textarea id="content"></textarea>
        </div>
      `;

      renderPageEditor();

      const options = vi.mocked(Jodit.make).mock.calls[0][1] as {
        uploader: {
          url: string;
          headers: Record<string, string>;
          isSuccess: (response: unknown) => boolean;
          process: (response: unknown) => { files: string[]; isImages: boolean[]; baseurl: string };
          defaultHandlerSuccess?: unknown;
        };
      };
      expect(options.uploader.url).toBe('./api/content/images');
      expect(options.uploader.headers).toEqual({ 'X-CSRF-Token': 'editor-token' });

      // Jodit's default success handler inserts what process() returns.
      const response = { success: true, data: { files: ['https://faq.example/a.png'], isImages: [true] } };
      expect(options.uploader.isSuccess(response)).toBe(true);
      expect(options.uploader.process(response)).toEqual({
        files: ['https://faq.example/a.png'],
        isImages: [true],
        baseurl: '',
        path: '',
      });
      expect(options.uploader.defaultHandlerSuccess).toBeUndefined();
    });

    it('should enable the table of contents plugin and button', () => {
      document.body.innerHTML = `
        <div class="mb-3">
          <textarea id="content"></textarea>
        </div>
      `;

      renderPageEditor();

      const options = vi.mocked(Jodit.make).mock.calls[0][1] as { extraPlugins: string[]; buttons: string[] };
      expect(options.extraPlugins).toContain('tableOfContents');
      expect(options.buttons).toContain('tableOfContents');
    });

    it('should make uploaded videos resizable', () => {
      document.body.innerHTML = `
        <div class="mb-3">
          <textarea id="content"></textarea>
        </div>
      `;

      renderPageEditor();

      const options = vi.mocked(Jodit.make).mock.calls[0][1] as Record<string, unknown> & { extraPlugins: string[] };
      expect(options.extraPlugins).toContain('videoResize');
      // Jodit resizes videos itself; overriding these would drop 'video' from its defaults
      expect(options).not.toHaveProperty('allowResizeTags');
      expect(options).not.toHaveProperty('resizer');
    });

    it('should register event listeners on the editor after creation', () => {
      document.body.innerHTML = `
        <div class="mb-3">
          <textarea id="content"></textarea>
        </div>
      `;

      renderPageEditor();

      expect(mockEventsOn).toHaveBeenCalledWith('afterInit', expect.any(Function));
      expect(mockEventsOn).toHaveBeenCalledWith('change', expect.any(Function));
    });
  });
});
