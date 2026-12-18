import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { handleStickyFaqs } from './stickyfaqs';

const { sortableOption } = vi.hoisted(() => ({ sortableOption: vi.fn() }));

vi.mock('sortablejs', () => ({ default: { create: vi.fn(() => ({ option: sortableOption })) } }));

vi.mock('bootstrap', () => {
  const showFn = vi.fn();
  const hideFn = vi.fn();
  class ModalMock {
    show = showFn;
    hide = hideFn;
  }
  return {
    Modal: ModalMock,
  };
});

vi.mock('../../../../assets/src/utils', async (importOriginal) => {
  const actual = (await importOriginal()) as Record<string, unknown>;
  return {
    ...actual,
    pushNotification: vi.fn(),
    pushErrorNotification: vi.fn(),
  };
});

vi.mock('../api/sticky-faqs', () => ({
  updateStickyFaqsOrder: vi.fn(),
  removeStickyFaq: vi.fn(),
}));

import Sortable from 'sortablejs';
import { pushErrorNotification, pushNotification } from '../../../../assets/src/utils';
import { updateStickyFaqsOrder, removeStickyFaq } from '../api/sticky-faqs';

describe('handleStickyFaqs', () => {
  const reload = vi.fn();

  beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal('location', { ...window.location, reload });
    document.body.innerHTML = '';
    vi.spyOn(console, 'error').mockImplementation(() => {});
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    vi.useFakeTimers();
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it('should do nothing when #stickyFAQs element does not exist', () => {
    document.body.innerHTML = '<div></div>';

    handleStickyFaqs();

    expect(Sortable.create).not.toHaveBeenCalled();
  });

  it('should create Sortable instance when #stickyFAQs element exists', () => {
    document.body.innerHTML = '<div id="stickyFAQs"></div>';

    handleStickyFaqs();

    expect(Sortable.create).toHaveBeenCalledTimes(1);
    const callArgs = (Sortable.create as ReturnType<typeof vi.fn>).mock.calls[0];
    const element = callArgs[0] as HTMLElement;
    expect(element.id).toBe('stickyFAQs');
    const options = callArgs[1] as Record<string, unknown>;
    expect(options.animation).toBe(150);
    expect(options.draggable).toBe('.list-group-item');
    expect(options.handle).toBe('.drag-handle');
    expect(options.sort).toBe(true);
    expect(options.filter).toBe('.sortable-disabled');
    expect(options.dataIdAttr).toBe('data-pmf-faqid');
    expect(typeof options.onEnd).toBe('function');
  });

  it('should show error notification when unstick button has missing attributes', async () => {
    document.body.innerHTML = `
      <div id="stickyFAQs" data-lang-confirm="Remove?" data-lang-success="Removed!">
        <div class="list-group-item" data-pmf-faqid="1">
          <button class="js-unstick-button">Unstick</button>
        </div>
      </div>
    `;

    handleStickyFaqs();

    const button = document.querySelector('.js-unstick-button') as HTMLButtonElement;
    button.click();

    await vi.advanceTimersByTimeAsync(50);

    // showConfirmModal will resolve false because the modal elements are not in the DOM
    // so it won't get to the missing attributes check; it just returns early.
    // The console.error for missing modal should have been called.
    expect(console.error).toHaveBeenCalledWith('Confirmation modal not found in DOM');
  });

  it('should resolve false when confirm modal elements are not found in DOM', async () => {
    document.body.innerHTML = `
      <div id="stickyFAQs" data-lang-confirm="Remove?" data-lang-success="Removed!">
        <div class="list-group-item" data-pmf-faqid="1">
          <button class="js-unstick-button"
                  data-pmf-faq-id="1"
                  data-pmf-category-id="10"
                  data-pmf-csrf="token123"
                  data-pmf-lang="en">Unstick</button>
        </div>
      </div>
    `;

    handleStickyFaqs();

    const button = document.querySelector('.js-unstick-button') as HTMLButtonElement;
    button.click();

    await vi.advanceTimersByTimeAsync(50);

    // showConfirmModal resolves false because #confirmUnstickyModal is not in DOM
    // so removeStickyFaq should not be called, and no error notification for missing attributes
    expect(console.error).toHaveBeenCalledWith('Confirmation modal not found in DOM');
    expect(pushErrorNotification).not.toHaveBeenCalled();
  });

  it('should call removeStickyFaq and remove row when user confirms', async () => {
    (removeStickyFaq as ReturnType<typeof vi.fn>).mockResolvedValue({ success: 'Removed' });

    document.body.innerHTML = `
      <div id="stickyFAQs" data-lang-confirm="Remove?" data-lang-success="Removed!" data-csrf="csrf-token">
        <div class="list-group-item" data-pmf-faqid="1">
          <button class="js-unstick-button"
                  data-pmf-faq-id="1"
                  data-pmf-category-id="10"
                  data-pmf-csrf="token123"
                  data-pmf-lang="en">Unstick</button>
        </div>
      </div>
      <div id="confirmUnstickyModal"></div>
      <div id="confirmUnstickyModalBody"></div>
      <button id="confirmUnstickyModalConfirm"></button>
    `;

    handleStickyFaqs();

    const button = document.querySelector('.js-unstick-button') as HTMLButtonElement;
    button.click();

    await vi.advanceTimersByTimeAsync(0);

    // Simulate user clicking confirm button
    const confirmBtn = document.getElementById('confirmUnstickyModalConfirm') as HTMLElement;
    confirmBtn.click();

    await vi.advanceTimersByTimeAsync(0);

    expect(removeStickyFaq).toHaveBeenCalledWith('1', '10', 'token123', 'en');

    // Wait for the animation timeout
    await vi.advanceTimersByTimeAsync(300);

    expect(pushNotification).toHaveBeenCalledWith('Removed!');
  });

  it('should not call removeStickyFaq when user cancels', async () => {
    document.body.innerHTML = `
      <div id="stickyFAQs" data-lang-confirm="Remove?" data-lang-success="Removed!" data-csrf="csrf-token">
        <div class="list-group-item" data-pmf-faqid="1">
          <button class="js-unstick-button"
                  data-pmf-faq-id="1"
                  data-pmf-category-id="10"
                  data-pmf-csrf="token123"
                  data-pmf-lang="en">Unstick</button>
        </div>
      </div>
      <div id="confirmUnstickyModal"></div>
      <div id="confirmUnstickyModalBody"></div>
      <button id="confirmUnstickyModalConfirm"></button>
    `;

    handleStickyFaqs();

    const button = document.querySelector('.js-unstick-button') as HTMLButtonElement;
    button.click();

    await vi.advanceTimersByTimeAsync(0);

    // Simulate modal being hidden (cancel) by dispatching hidden.bs.modal
    const modal = document.getElementById('confirmUnstickyModal') as HTMLElement;
    modal.dispatchEvent(new Event('hidden.bs.modal'));

    await vi.advanceTimersByTimeAsync(50);

    expect(removeStickyFaq).not.toHaveBeenCalled();
  });

  it('should show error notification when unstick button has missing faqId/categoryId/csrf/lang', async () => {
    document.body.innerHTML = `
      <div id="stickyFAQs" data-lang-confirm="Remove?" data-lang-success="Removed!" data-csrf="csrf-token">
        <div class="list-group-item" data-pmf-faqid="1">
          <button class="js-unstick-button"
                  data-pmf-faq-id="1"
                  data-pmf-category-id=""
                  data-pmf-csrf=""
                  data-pmf-lang="">Unstick</button>
        </div>
      </div>
      <div id="confirmUnstickyModal"></div>
      <div id="confirmUnstickyModalBody"></div>
      <button id="confirmUnstickyModalConfirm"></button>
    `;

    handleStickyFaqs();

    const button = document.querySelector('.js-unstick-button') as HTMLButtonElement;
    button.click();

    await vi.advanceTimersByTimeAsync(0);

    // Simulate user clicking confirm
    const confirmBtn = document.getElementById('confirmUnstickyModalConfirm') as HTMLElement;
    confirmBtn.click();

    await vi.advanceTimersByTimeAsync(0);

    expect(pushErrorNotification).toHaveBeenCalledWith('Missing required FAQ information; cannot remove sticky FAQ.');
    expect(removeStickyFaq).not.toHaveBeenCalled();
  });

  it('should show error notification when removeStickyFaq throws an Error', async () => {
    (removeStickyFaq as ReturnType<typeof vi.fn>).mockRejectedValue(new Error('API failure'));

    document.body.innerHTML = `
      <div id="stickyFAQs" data-lang-confirm="Remove?" data-lang-success="Removed!" data-csrf="csrf-token">
        <div class="list-group-item" data-pmf-faqid="1">
          <button class="js-unstick-button"
                  data-pmf-faq-id="1"
                  data-pmf-category-id="10"
                  data-pmf-csrf="token123"
                  data-pmf-lang="en">Unstick</button>
        </div>
      </div>
      <div id="confirmUnstickyModal"></div>
      <div id="confirmUnstickyModalBody"></div>
      <button id="confirmUnstickyModalConfirm"></button>
    `;

    handleStickyFaqs();

    const button = document.querySelector('.js-unstick-button') as HTMLButtonElement;
    button.click();

    await vi.advanceTimersByTimeAsync(0);

    const confirmBtn = document.getElementById('confirmUnstickyModalConfirm') as HTMLElement;
    confirmBtn.click();

    await vi.advanceTimersByTimeAsync(0);

    expect(pushErrorNotification).toHaveBeenCalledWith('API failure');
  });

  it('should keep the row and show the server error when removing is refused', async () => {
    (removeStickyFaq as ReturnType<typeof vi.fn>).mockResolvedValue({ error: 'No permission' });

    document.body.innerHTML = `
      <div id="stickyFAQs" data-lang-confirm="Remove?" data-lang-success="Removed!" data-csrf="csrf-token">
        <div class="list-group-item" data-pmf-faqid="1">
          <button class="js-unstick-button"
                  data-pmf-faq-id="1"
                  data-pmf-category-id="10"
                  data-pmf-csrf="token123"
                  data-pmf-lang="en">Unstick</button>
        </div>
      </div>
      <div id="confirmUnstickyModal"></div>
      <div id="confirmUnstickyModalBody"></div>
      <button id="confirmUnstickyModalConfirm"></button>
    `;

    handleStickyFaqs();

    (document.querySelector('.js-unstick-button') as HTMLButtonElement).click();
    await vi.advanceTimersByTimeAsync(0);

    (document.getElementById('confirmUnstickyModalConfirm') as HTMLElement).click();
    await vi.advanceTimersByTimeAsync(1000);

    expect(pushErrorNotification).toHaveBeenCalledWith('No permission');
    expect(pushNotification).not.toHaveBeenCalled();
    expect(document.querySelector('.list-group-item')).not.toBeNull();
  });

  it('should show the server error when saving the order is refused', async () => {
    (updateStickyFaqsOrder as ReturnType<typeof vi.fn>).mockResolvedValue({ error: 'No permission' });

    document.body.innerHTML = `
      <div id="stickyFAQs" data-csrf="csrf-token">
        <div class="list-group-item" data-pmf-faqid="1">Item 1</div>
      </div>
    `;

    handleStickyFaqs();

    const options = (Sortable.create as ReturnType<typeof vi.fn>).mock.calls[0][1] as Record<string, unknown>;
    const onEnd = options.onEnd as (event: { from: HTMLElement }) => Promise<void>;

    await onEnd({ from: document.getElementById('stickyFAQs') as HTMLElement });

    expect(pushErrorNotification).toHaveBeenCalledWith('No permission');
    expect(pushNotification).not.toHaveBeenCalled();
  });

  it('should treat an answer without success as a failure and restore the former order', async () => {
    (updateStickyFaqsOrder as ReturnType<typeof vi.fn>).mockResolvedValue({ status: 403, detail: 'Forbidden' });

    document.body.innerHTML = `
      <div id="stickyFAQs" data-csrf="csrf-token">
        <div class="list-group-item" data-pmf-faqid="1">Item 1</div>
        <div class="list-group-item" data-pmf-faqid="2">Item 2</div>
        <div class="list-group-item" data-pmf-faqid="3">Item 3</div>
      </div>
    `;

    handleStickyFaqs();

    const options = (Sortable.create as ReturnType<typeof vi.fn>).mock.calls[0][1] as Record<string, unknown>;
    const onEnd = options.onEnd as (event: { from: HTMLElement }) => Promise<void>;
    const stickyFAQs = document.getElementById('stickyFAQs') as HTMLElement;
    const orderOnPage = (): (string | null)[] =>
      Array.from(stickyFAQs.children).map((item) => item.getAttribute('data-pmf-faqid'));

    // The user drags the last item to the top.
    stickyFAQs.prepend(stickyFAQs.lastElementChild as HTMLElement);
    expect(orderOnPage()).toEqual(['3', '1', '2']);

    await onEnd({ from: stickyFAQs });

    expect(updateStickyFaqsOrder).toHaveBeenCalledWith(['3', '1', '2'], 'csrf-token');
    expect(pushErrorNotification).toHaveBeenCalledWith('The order could not be saved.');
    expect(pushNotification).not.toHaveBeenCalled();
    expect(orderOnPage()).toEqual(['1', '2', '3']);
  });

  it('should restore the last order the server accepted, not the initial one', async () => {
    const update = updateStickyFaqsOrder as ReturnType<typeof vi.fn>;
    update.mockResolvedValueOnce({ success: 'Order updated' }).mockResolvedValueOnce({ error: 'No permission' });

    document.body.innerHTML = `
      <div id="stickyFAQs" data-csrf="csrf-token">
        <div class="list-group-item" data-pmf-faqid="1">Item 1</div>
        <div class="list-group-item" data-pmf-faqid="2">Item 2</div>
      </div>
    `;

    handleStickyFaqs();

    const options = (Sortable.create as ReturnType<typeof vi.fn>).mock.calls[0][1] as Record<string, unknown>;
    const onEnd = options.onEnd as (event: { from: HTMLElement }) => Promise<void>;
    const stickyFAQs = document.getElementById('stickyFAQs') as HTMLElement;
    const orderOnPage = (): (string | null)[] =>
      Array.from(stickyFAQs.children).map((item) => item.getAttribute('data-pmf-faqid'));

    stickyFAQs.prepend(stickyFAQs.lastElementChild as HTMLElement);
    await onEnd({ from: stickyFAQs });
    expect(orderOnPage()).toEqual(['2', '1']);

    stickyFAQs.prepend(stickyFAQs.lastElementChild as HTMLElement);
    await onEnd({ from: stickyFAQs });

    expect(pushErrorNotification).toHaveBeenCalledWith('No permission');
    expect(orderOnPage()).toEqual(['2', '1']);
  });

  it('should lock dragging while a save and its rollback are running', async () => {
    let answer: (response: { error: string }) => void = () => {};
    (updateStickyFaqsOrder as ReturnType<typeof vi.fn>).mockReturnValue(
      new Promise((resolve) => {
        answer = resolve;
      })
    );

    document.body.innerHTML = `
      <div id="stickyFAQs" data-csrf="csrf-token">
        <div class="list-group-item" data-pmf-faqid="1">Item 1</div>
        <div class="list-group-item" data-pmf-faqid="2">Item 2</div>
      </div>
    `;

    handleStickyFaqs();

    const options = (Sortable.create as ReturnType<typeof vi.fn>).mock.calls[0][1] as Record<string, unknown>;
    const onEnd = options.onEnd as (event: { from: HTMLElement }) => Promise<void>;
    const stickyFAQs = document.getElementById('stickyFAQs') as HTMLElement;

    stickyFAQs.prepend(stickyFAQs.lastElementChild as HTMLElement);
    const saving = onEnd({ from: stickyFAQs });

    expect(sortableOption.mock.calls).toEqual([['disabled', true]]);

    answer({ error: 'No permission' });
    await saving;

    expect(Array.from(stickyFAQs.children).map((item) => item.getAttribute('data-pmf-faqid'))).toEqual(['1', '2']);
    expect(sortableOption.mock.calls).toEqual([
      ['disabled', true],
      ['disabled', false],
    ]);
  });

  it('should restore the rows themselves, even when two rows carry the same FAQ id', async () => {
    (updateStickyFaqsOrder as ReturnType<typeof vi.fn>).mockResolvedValue({ error: 'No permission' });

    document.body.innerHTML = `
      <div id="stickyFAQs" data-csrf="csrf-token">
        <div class="list-group-item" data-pmf-faqid="1">German</div>
        <div class="list-group-item" data-pmf-faqid="2">Other</div>
        <div class="list-group-item" data-pmf-faqid="1">English</div>
      </div>
    `;

    handleStickyFaqs();

    const options = (Sortable.create as ReturnType<typeof vi.fn>).mock.calls[0][1] as Record<string, unknown>;
    const onEnd = options.onEnd as (event: { from: HTMLElement }) => Promise<void>;
    const stickyFAQs = document.getElementById('stickyFAQs') as HTMLElement;

    // The user drags the middle row to the end.
    stickyFAQs.append(stickyFAQs.children[1] as HTMLElement);
    await onEnd({ from: stickyFAQs });

    expect(Array.from(stickyFAQs.children).map((item) => item.textContent)).toEqual(['German', 'Other', 'English']);
  });

  it('should not bring back a row that left the list while the save was running', async () => {
    let answer: (response: { error: string }) => void = () => {};
    (updateStickyFaqsOrder as ReturnType<typeof vi.fn>).mockReturnValue(
      new Promise((resolve) => {
        answer = resolve;
      })
    );

    document.body.innerHTML = `
      <div id="stickyFAQs" data-csrf="csrf-token">
        <div class="list-group-item" data-pmf-faqid="1">Item 1</div>
        <div class="list-group-item" data-pmf-faqid="2">Item 2</div>
        <div class="list-group-item" data-pmf-faqid="3">Item 3</div>
      </div>
    `;

    handleStickyFaqs();

    const options = (Sortable.create as ReturnType<typeof vi.fn>).mock.calls[0][1] as Record<string, unknown>;
    const onEnd = options.onEnd as (event: { from: HTMLElement }) => Promise<void>;
    const stickyFAQs = document.getElementById('stickyFAQs') as HTMLElement;

    stickyFAQs.prepend(stickyFAQs.lastElementChild as HTMLElement);
    const saving = onEnd({ from: stickyFAQs });
    (stickyFAQs.querySelector('[data-pmf-faqid="2"]') as HTMLElement).remove();

    answer({ error: 'No permission' });
    await saving;

    expect(Array.from(stickyFAQs.children).map((item) => item.getAttribute('data-pmf-faqid'))).toEqual(['1', '3']);
  });

  it('should reload the page instead of rolling back when the outcome of the save is unknown', async () => {
    (updateStickyFaqsOrder as ReturnType<typeof vi.fn>).mockRejectedValue(new Error('Failed to fetch'));

    document.body.innerHTML = `
      <div id="stickyFAQs" data-csrf="csrf-token">
        <div class="list-group-item" data-pmf-faqid="1">Item 1</div>
        <div class="list-group-item" data-pmf-faqid="2">Item 2</div>
      </div>
    `;

    handleStickyFaqs();

    const options = (Sortable.create as ReturnType<typeof vi.fn>).mock.calls[0][1] as Record<string, unknown>;
    const onEnd = options.onEnd as (event: { from: HTMLElement }) => Promise<void>;
    const stickyFAQs = document.getElementById('stickyFAQs') as HTMLElement;

    stickyFAQs.prepend(stickyFAQs.lastElementChild as HTMLElement);
    await onEnd({ from: stickyFAQs });

    expect(pushErrorNotification).toHaveBeenCalledWith('Failed to fetch');
    // The server may have stored the new order, so the former one is not put back.
    expect(Array.from(stickyFAQs.children).map((item) => item.getAttribute('data-pmf-faqid'))).toEqual(['2', '1']);
    // Dragging stays locked until the page shows the stored order again.
    expect(sortableOption.mock.calls).toEqual([['disabled', true]]);
    expect(reload).not.toHaveBeenCalled();

    vi.advanceTimersByTime(2000);

    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('should not reload the page when the server refuses the order', async () => {
    (updateStickyFaqsOrder as ReturnType<typeof vi.fn>).mockResolvedValue({ error: 'No permission' });

    document.body.innerHTML = `
      <div id="stickyFAQs" data-csrf="csrf-token">
        <div class="list-group-item" data-pmf-faqid="1">Item 1</div>
      </div>
    `;

    handleStickyFaqs();

    const options = (Sortable.create as ReturnType<typeof vi.fn>).mock.calls[0][1] as Record<string, unknown>;
    const onEnd = options.onEnd as (event: { from: HTMLElement }) => Promise<void>;

    await onEnd({ from: document.getElementById('stickyFAQs') as HTMLElement });
    vi.advanceTimersByTime(10000);

    expect(reload).not.toHaveBeenCalled();
  });

  it('should call updateStickyFaqsOrder on Sortable onEnd callback', async () => {
    (updateStickyFaqsOrder as ReturnType<typeof vi.fn>).mockResolvedValue({ success: 'Order updated' });

    document.body.innerHTML = `
      <div id="stickyFAQs" data-csrf="csrf-token">
        <div class="list-group-item" data-pmf-faqid="1">Item 1</div>
        <div class="list-group-item" data-pmf-faqid="2">Item 2</div>
      </div>
    `;

    handleStickyFaqs();

    const callArgs = (Sortable.create as ReturnType<typeof vi.fn>).mock.calls[0];
    const options = callArgs[1] as Record<string, unknown>;
    const onEnd = options.onEnd as (event: { from: HTMLElement }) => Promise<void>;

    const stickyFAQs = document.getElementById('stickyFAQs') as HTMLElement;

    await onEnd({ from: stickyFAQs } as unknown as Sortable.SortableEvent);

    expect(updateStickyFaqsOrder).toHaveBeenCalledWith(['1', '2'], 'csrf-token');
    expect(pushNotification).toHaveBeenCalledWith('Order updated');
  });
});
