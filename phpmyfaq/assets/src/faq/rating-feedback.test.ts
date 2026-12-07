import { describe, it, expect, vi, beforeEach } from 'vitest';

vi.mock('../utils', () => ({
  pushNotification: vi.fn(),
  pushErrorNotification: vi.fn(),
}));

vi.mock('../api', () => ({
  saveRatingFeedback: vi.fn(),
}));

import { handleRatingFeedback, showRatingFeedbackForm, NEGATIVE_RATING_THRESHOLD } from './rating-feedback';
import { saveRatingFeedback } from '../api';
import { pushNotification, pushErrorNotification } from '../utils';

const markup = `
  <input type="hidden" id="voting-id" value="42">
  <input type="hidden" id="voting-language" value="en">
  <div class="d-none" id="pmf-rating-feedback" tabindex="-1">
    <form id="pmf-rating-feedback-form">
      <input type="hidden" id="csrf-token-rating-feedback" value="csrf">
      <input type="radio" name="rating-feedback-reason" value="outdated">
      <input type="radio" name="rating-feedback-reason" value="incomplete">
      <textarea id="rating-feedback-comment"></textarea>
      <button type="submit">Send</button>
      <button type="button" id="pmf-rating-feedback-skip">Skip</button>
    </form>
  </div>
`;

const submit = (): void => {
  document.getElementById('pmf-rating-feedback-form')!.dispatchEvent(new Event('submit', { cancelable: true }));
};

describe('rating feedback', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    document.body.innerHTML = markup;
  });

  it('counts one and two stars as negative', () => {
    expect(NEGATIVE_RATING_THRESHOLD).toBe(2);
  });

  it('shows and focuses the form', () => {
    showRatingFeedbackForm();

    const block = document.getElementById('pmf-rating-feedback')!;
    expect(block.classList.contains('d-none')).toBe(false);
    expect(document.activeElement).toBe(block);
  });

  it('does nothing when the page has no feedback block', () => {
    document.body.innerHTML = '<div></div>';

    expect(() => {
      showRatingFeedbackForm();
      handleRatingFeedback();
    }).not.toThrow();
  });

  it('sends the chosen reason and the comment, then hides the form', async () => {
    vi.mocked(saveRatingFeedback).mockResolvedValue({ success: 'Thank you' });
    handleRatingFeedback();
    showRatingFeedbackForm();
    (document.querySelector('input[value="incomplete"]') as HTMLInputElement).checked = true;
    (document.getElementById('rating-feedback-comment') as HTMLTextAreaElement).value = ' Step 3 is missing ';

    submit();
    await vi.waitFor(() => expect(pushNotification).toHaveBeenCalledWith('Thank you'));

    expect(saveRatingFeedback).toHaveBeenCalledWith('42', 'en', 'incomplete', 'Step 3 is missing', 'csrf');
    expect(document.getElementById('pmf-rating-feedback')!.classList.contains('d-none')).toBe(true);
  });

  it('does not send without a reason', () => {
    handleRatingFeedback();

    submit();

    expect(saveRatingFeedback).not.toHaveBeenCalled();
  });

  it('keeps the form open and reports the error when saving fails', async () => {
    vi.mocked(saveRatingFeedback).mockRejectedValue(new Error('Could not be saved'));
    handleRatingFeedback();
    showRatingFeedbackForm();
    (document.querySelector('input[value="outdated"]') as HTMLInputElement).checked = true;

    submit();
    await vi.waitFor(() => expect(pushErrorNotification).toHaveBeenCalledWith('Could not be saved'));

    expect(document.getElementById('pmf-rating-feedback')!.classList.contains('d-none')).toBe(false);
  });

  it('hides the form without sending when skipped', () => {
    handleRatingFeedback();
    showRatingFeedbackForm();

    document.getElementById('pmf-rating-feedback-skip')!.click();

    expect(saveRatingFeedback).not.toHaveBeenCalled();
    expect(document.getElementById('pmf-rating-feedback')!.classList.contains('d-none')).toBe(true);
  });
});
