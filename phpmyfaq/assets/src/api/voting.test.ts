import { describe, expect, test, vi } from 'vitest';
import { saveRatingFeedback, saveVoting } from './voting';

describe('saveVoting', () => {
  test('saves a vote successfully', async () => {
    global.fetch = vi.fn().mockResolvedValue({
      ok: true,
      status: 200,
      json: () => Promise.resolve({ success: 'Vote saved successfully' }),
    });

    const result = await saveVoting('42', 'en', 4, 'test-csrf-token');

    expect(result).toEqual({ success: 'Vote saved successfully' });
    expect(fetch).toHaveBeenCalledWith('api/voting', {
      method: 'POST',
      cache: 'no-cache',
      headers: {
        'Content-Type': 'application/json',
      },
      body: JSON.stringify({ id: '42', lang: 'en', value: 4, csrfToken: 'test-csrf-token' }),
      redirect: 'follow',
      referrerPolicy: 'no-referrer',
    });
  });

  test('throws an error if request is not ok', async () => {
    global.fetch = vi.fn().mockResolvedValue({
      ok: false,
      status: 400,
      json: () => Promise.resolve({ error: 'Something went wrong' }),
    });

    await expect(saveVoting('42', 'en', 3, 'test-csrf-token')).rejects.toThrow('Something went wrong');
  });

  test('throws on network failure', async () => {
    global.fetch = vi.fn().mockRejectedValue(new Error('Network error'));

    await expect(saveVoting('42', 'en', 5, 'test-csrf-token')).rejects.toThrow('Network error');
  });
});

describe('saveRatingFeedback', () => {
  test('posts the reason and comment for a FAQ', async () => {
    global.fetch = vi.fn().mockResolvedValue({
      ok: true,
      status: 200,
      json: () => Promise.resolve({ success: 'Thank you' }),
    });

    const result = await saveRatingFeedback('42', 'en', 'outdated', 'Prices changed', 'csrf');

    expect(result).toEqual({ success: 'Thank you' });
    expect(fetch).toHaveBeenCalledWith('api/voting/feedback', {
      method: 'POST',
      cache: 'no-cache',
      headers: {
        'Content-Type': 'application/json',
      },
      body: JSON.stringify({ id: '42', lang: 'en', reason: 'outdated', comment: 'Prices changed', csrfToken: 'csrf' }),
      redirect: 'follow',
      referrerPolicy: 'no-referrer',
    });
  });

  test('throws the server error when the feedback is rejected', async () => {
    global.fetch = vi.fn().mockResolvedValue({
      ok: false,
      status: 400,
      json: () => Promise.resolve({ error: 'Please choose one of the reasons' }),
    });

    await expect(saveRatingFeedback('42', 'en', '', '', 'csrf')).rejects.toThrow('Please choose one of the reasons');
  });
});
