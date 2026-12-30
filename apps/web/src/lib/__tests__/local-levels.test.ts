import { afterEach, describe, expect, it, vi } from 'vitest';

import { fetchLocalLevelsInBrowser } from '@/lib/local-levels';

const row = {
  slug_path: 'koshi/district-1/place-1',
  name: { ne: 'स्थानीय तह १', en: 'Local Level 1' },
  type: 'municipality' as const,
  district: { ne: 'जिल्ला १', en: 'District 1' },
  province: { ne: 'कोशी', en: 'Koshi' },
  wards: 10,
};

function answers(body: unknown, { ok = true, status = 200 } = {}) {
  vi.stubGlobal(
    'fetch',
    vi.fn().mockResolvedValue({ ok, status, json: async () => body } as Response),
  );
}

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('fetchLocalLevelsInBrowser', () => {
  it('returns the rows the API sent', async () => {
    answers({ data: [row] });

    await expect(fetchLocalLevelsInBrowser()).resolves.toEqual([row]);
  });

  it('asks the same origin, so no API host is in the bundle (D-015)', async () => {
    answers({ data: [] });

    await fetchLocalLevelsInBrowser();

    expect(fetch).toHaveBeenCalledWith('/api/v1/local-levels', {
      headers: { Accept: 'application/json' },
    });
  });

  /*
   * null, not []: the flow shows "we cannot load this right now" for the one
   * and a picker of nothing for the other, and a refusal read as an empty
   * country would be the wrong sentence on screen.
   */
  it('separates a refusal from an empty country', async () => {
    answers({ message: 'Server Error' }, { ok: false, status: 500 });
    await expect(fetchLocalLevelsInBrowser()).resolves.toBeNull();

    answers({ data: [] });
    await expect(fetchLocalLevelsInBrowser()).resolves.toEqual([]);
  });

  it('answers null when the browser is offline', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')));

    await expect(fetchLocalLevelsInBrowser()).resolves.toBeNull();
  });

  /* A 200 whose body is not the envelope the API promises. */
  it('answers null when the envelope has no data', async () => {
    answers({ meta: { total: 0 } });

    await expect(fetchLocalLevelsInBrowser()).resolves.toBeNull();
  });
});
