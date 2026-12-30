import { afterEach, describe, expect, it, vi } from 'vitest';

const cookieHeader = vi.hoisted(() => ({ value: '' }));

vi.mock('next/headers', () => ({
  cookies: async () => ({ toString: () => cookieHeader.value }),
}));

const { viewerGate } = await import('@/lib/viewer-gate');

function answer(status: number, body: unknown = {}): void {
  vi.stubGlobal(
    'fetch',
    vi.fn(async () => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } })),
  );
}

afterEach(() => {
  vi.unstubAllGlobals();
  cookieHeader.value = '';
});

describe('viewerGate', () => {
  it('says signed out without asking when the visitor carries no cookies', async () => {
    const fetchSpy = vi.fn();
    vi.stubGlobal('fetch', fetchSpy);

    await expect(viewerGate()).resolves.toBe('signed-out');
    // The common arrival — a link from a ward page — costs no round trip.
    expect(fetchSpy).not.toHaveBeenCalled();
  });

  it('says signed out when the API refuses the session', async () => {
    cookieHeader.value = 'hamro-ward-session=abc';
    answer(401, { message: 'Unauthenticated.' });

    await expect(viewerGate()).resolves.toBe('signed-out');
  });

  it('treats an expired CSRF token as signed out too', async () => {
    cookieHeader.value = 'hamro-ward-session=abc';
    answer(419, { message: 'CSRF token mismatch.' });

    await expect(viewerGate()).resolves.toBe('signed-out');
  });

  it('forwards the visitor\u2019s cookies, because the API answers nobody else', async () => {
    cookieHeader.value = 'hamro-ward-session=abc; XSRF-TOKEN=def';
    answer(200, { data: { email_verified: true } });

    await viewerGate();

    const [url, init] = vi.mocked(fetch).mock.calls[0] as [string, RequestInit];

    expect(url).toMatch(/\/api\/v1\/me$/);
    expect((init.headers as Record<string, string>).Cookie).toBe('hamro-ward-session=abc; XSRF-TOKEN=def');
    // A cached answer would be another reader's.
    expect(init.cache).toBe('no-store');
  });

  it('names the verify gatehouse for a reader who has not confirmed their email', async () => {
    cookieHeader.value = 'hamro-ward-session=abc';
    answer(200, { data: { email_verified: false } });

    await expect(viewerGate()).resolves.toBe('unverified');
  });

  it('says nothing for a signed-in reader, whose flow has more to fetch', async () => {
    cookieHeader.value = 'hamro-ward-session=abc';
    answer(200, { data: { email_verified: true } });

    await expect(viewerGate()).resolves.toBeNull();
  });

  it('says nothing when the API cannot be reached, rather than claiming signed out', async () => {
    cookieHeader.value = 'hamro-ward-session=abc';
    vi.stubGlobal('fetch', vi.fn(async () => { throw new TypeError('fetch failed'); }));

    // Showing a reporter a sign-in button because the API blinked is worse
    // than the empty box they get today.
    await expect(viewerGate()).resolves.toBeNull();
  });

  it('says nothing when the API answers 200 with no reader in it', async () => {
    cookieHeader.value = 'hamro-ward-session=abc';
    answer(200, {});

    await expect(viewerGate()).resolves.toBeNull();
  });
});
