import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { downloadExport, readDeletionState, refusalReason } from '@/lib/account-settings';

describe('readDeletionState', () => {
  it('reads what the API says about a deletion under way', () => {
    expect(
      readDeletionState({
        data: {
          status: 'deleted_pending',
          requested_at: '2026-12-22T04:00:00+00:00',
          completes_after: '2026-12-29T04:00:00+00:00',
        },
      }),
    ).toEqual({
      status: 'deleted_pending',
      requested_at: '2026-12-22T04:00:00+00:00',
      completes_after: '2026-12-29T04:00:00+00:00',
    });
  });

  /*
   * The screen shows the completion date, so a body that is not what we
   * expect has to come back as nulls rather than as undefined: "Finishes on
   * undefined" is worse than not saying when.
   */
  it('reads nulls rather than undefined when the body is not what we expect', () => {
    expect(readDeletionState({ data: {} })).toEqual({
      status: '',
      requested_at: null,
      completes_after: null,
    });

    expect(readDeletionState(null)).toBeNull();
    expect(readDeletionState({ data: 'nope' })).toBeNull();
    expect(readDeletionState({})).toBeNull();
  });
});

describe('refusalReason', () => {
  /*
   * The screen translates this code. If it ever read the API's `detail`
   * instead, a Nepali form would show an English sentence -- which is what it
   * did until the flow was driven in a browser.
   */
  it('reads the code the screen translates', () => {
    expect(refusalReason({ reason: 'password_incorrect', detail: 'That password is not correct.' })).toBe(
      'password_incorrect',
    );
    expect(refusalReason({ reason: 'too_many_attempts' })).toBe('too_many_attempts');
  });

  it('reads nothing from a body that carries no code', () => {
    expect(refusalReason({ detail: 'Server error' })).toBeNull();
    expect(refusalReason({ reason: '' })).toBeNull();
    expect(refusalReason({ reason: 7 })).toBeNull();
    expect(refusalReason(null)).toBeNull();
  });
});

describe('downloadExport', () => {
  const saved: string[] = [];
  const save = (_blob: Blob, filename: string) => void saved.push(filename);

  beforeEach(() => {
    saved.length = 0;

    // readXsrfToken reads document.cookie, and the suite runs in node.
    vi.stubGlobal('document', { cookie: '' });
  });

  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('saves the file under a name a person can find again', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response('{"profile":{}}', { status: 200 })),
    );

    expect(await downloadExport(save)).toBe(200);
    expect(saved).toEqual(['hamro-ward-account.json']);
  });

  it('reports a refusal and saves nothing', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response('', { status: 401 })),
    );

    expect(await downloadExport(save)).toBe(401);
    expect(saved).toEqual([]);
  });

  it('sends the session cookie, or the API answers every export with a 401', async () => {
    const fetchMock = vi.fn(async () => new Response('{}', { status: 200 }));

    vi.stubGlobal('fetch', fetchMock);

    await downloadExport(save);

    expect(fetchMock).toHaveBeenCalledWith(
      '/api/v1/me/export',
      expect.objectContaining({ credentials: 'same-origin', cache: 'no-store' }),
    );
  });
});
