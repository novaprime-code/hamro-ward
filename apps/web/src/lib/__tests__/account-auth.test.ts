import { describe, expect, it } from 'vitest';

import { interpret, resetCredentials, safeNext, waitMessage } from '@/lib/account-auth';
import { fieldErrors } from '@/lib/fortify';

describe('interpret', () => {
  it('reads a success, whatever 2xx it is', () => {
    expect(interpret(200, { two_factor: false }, null, 'fallback')).toEqual({
      kind: 'ok',
      body: { two_factor: false },
    });
    expect(interpret(201, { status: 'verification_sent' }, null, 'fallback')).toEqual({
      kind: 'ok',
      body: { status: 'verification_sent' },
    });
    expect(interpret(204, null, null, 'fallback')).toEqual({ kind: 'ok', body: null });
  });

  it('keeps every field error so each can sit beside its own input', () => {
    const outcome = interpret(
      422,
      {
        message: 'The display name must be at least 2 characters.',
        errors: {
          display_name: ['The display name must be at least 2 characters.'],
          email: ['The email has already been taken.'],
        },
      },
      null,
      'fallback',
    );

    // toMatchObject, not toEqual: the outcome also carries a Refusal for the
    // screens that render one sentence for every non-ok kind, and this test
    // is about the field errors.
    expect(outcome).toMatchObject({
      kind: 'invalid',
      message: 'The display name must be at least 2 characters.',
      errors: {
        display_name: 'The display name must be at least 2 characters.',
        email: 'The email has already been taken.',
      },
    });
  });

  it('reads a throttle, defaulting the wait when the header is missing', () => {
    expect(interpret(429, {}, '150', 'fallback')).toMatchObject({ kind: 'throttled', retryAfterSeconds: 150 });
    expect(interpret(429, {}, null, 'fallback')).toMatchObject({ kind: 'throttled', retryAfterSeconds: 60 });
    expect(interpret(429, {}, 'soon', 'fallback')).toMatchObject({ kind: 'throttled', retryAfterSeconds: 60 });

    // The header is missing but the problem document carries the wait, which
    // is how the report and correction endpoints answer.
    expect(interpret(429, { retry_after: 900 }, null, 'fallback')).toMatchObject({
      kind: 'throttled',
      retryAfterSeconds: 900,
    });
  });

  it('falls back to our own words when the API offers none', () => {
    expect(interpret(500, null, null, 'Something went wrong.')).toMatchObject({
      kind: 'failed',
      message: 'Something went wrong.',
    });
    expect(interpret(503, { message: 'Service unavailable' }, null, 'Something went wrong.')).toMatchObject({
      kind: 'failed',
      message: 'Service unavailable',
    });
  });
});

describe('waitMessage', () => {
  it('rounds up to whole minutes and never says zero', () => {
    expect(waitMessage(150, 'Wait about {minutes} minute(s).')).toBe('Wait about 3 minute(s).');
    expect(waitMessage(1, 'Wait about {minutes} minute(s).')).toBe('Wait about 1 minute(s).');
    expect(waitMessage(0, 'Wait about {minutes} minute(s).')).toBe('Wait about 1 minute(s).');
  });
});

describe('resetCredentials', () => {
  it('takes the pair out of the link, and reports an incomplete one as empty', () => {
    expect(resetCredentials(new URLSearchParams('token=abc&email=nabin%40example.com'))).toEqual({
      token: 'abc',
      email: 'nabin@example.com',
    });
    expect(resetCredentials(new URLSearchParams('token=abc'))).toEqual({ token: 'abc', email: '' });
    expect(resetCredentials(new URLSearchParams(''))).toEqual({ token: '', email: '' });
  });
});

describe('fieldErrors', () => {
  it('survives a body that is not the shape Laravel promises', () => {
    expect(fieldErrors(null)).toEqual({});
    expect(fieldErrors({ errors: 'nope' })).toEqual({});
    expect(fieldErrors({ errors: { email: [] } })).toEqual({});
  });
});

describe('where to go after signing in', () => {
  it('accepts a path inside this site and this locale', () => {
    expect(safeNext('/ne/report', 'ne')).toBe('/ne/report');
    expect(safeNext('/en/report?at=bagmati/kathmandu/himtara&ward=4', 'en'))
      .toBe('/en/report?at=bagmati/kathmandu/himtara&ward=4');
  });

  it('refuses anything that could leave this site', () => {
    /*
     * The page this runs on asks for a password. An open redirect there is a
     * phishing kit wearing our domain — and the kind of link that gets
     * forwarded in a group chat precisely because the address bar looks
     * right. So the rule is an allowlist and these are the ways past one.
     */
    for (const hostile of [
      'https://evil.example/ne/report',
      'http://evil.example',
      '//evil.example',           // protocol-relative: another origin, starts with a slash
      '/\\evil.example',            // a backslash some browsers read as a slash
      '/ne//evil.example',        // locale-prefixed, then protocol-relative
      '/ne/\\evil.example',
      'javascript:alert(1)',
      '/en/report',               // the right shape, the wrong locale
      'ne/report',                // no leading slash
      '/nepal/report',            // starts with the locale's letters, is not the locale
    ]) {
      expect(safeNext(hostile, 'ne')).toBeNull();
    }
  });

  it('treats nothing as nothing', () => {
    expect(safeNext(null, 'ne')).toBeNull();
    expect(safeNext(undefined, 'ne')).toBeNull();
    expect(safeNext('', 'ne')).toBeNull();
  });
});
