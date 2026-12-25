import { describe, expect, it } from 'vitest';

import en from '../../../messages/en.json';
import ne from '../../../messages/ne.json';
import { readRefusal, refusalKey, refusalSentence, waitPhrase } from '@/lib/refusals';

const copy = (messages: Record<string, string>): Record<string, string> =>
  Object.fromEntries(Object.entries(messages).filter(([key]) => key.startsWith('refusal.')));

const nepali = copy(ne as Record<string, string>);
const english = copy(en as Record<string, string>);

describe('readRefusal', () => {
  it('strips the problem prefix, so the catalogue needs no knowledge of it', () => {
    expect(readRefusal({ type: '/problems/too-many-reports' }, 'x').type).toBe('too-many-reports');
    expect(readRefusal({ type: 'too-many-reports' }, 'x').type).toBe('too-many-reports');
  });

  it('refuses a number that is not one, so no template renders NaN', () => {
    const refusal = readRefusal({ limit: '3', retry_after: 'soon' }, 'x');

    expect(refusal.limit).toBeNull();
    expect(refusal.retryAfterSeconds).toBeNull();
  });

  it('rounds the wait and never returns a negative one', () => {
    expect(readRefusal({ retry_after: 149.6 }, 'x').retryAfterSeconds).toBe(150);
    expect(readRefusal({ retry_after: -30 }, 'x').retryAfterSeconds).toBe(0);
  });

  it('prefers detail, then message, then our own words', () => {
    expect(readRefusal({ detail: 'A', message: 'B' }, 'C').detail).toBe('A');
    expect(readRefusal({ detail: '  ', message: 'B' }, 'C').detail).toBe('B');
    expect(readRefusal(null, 'C').detail).toBe('C');
  });
});

describe('refusalKey', () => {
  it('narrows by reason, because one type carries several sentences', () => {
    expect(refusalKey(readRefusal({ type: '/problems/too-many-reports', reason: 'ward_daily' }, 'x'))).toBe(
      'refusal.too-many-reports.ward_daily',
    );
    expect(refusalKey(readRefusal({ type: '/problems/submissions-paused' }, 'x'))).toBe('refusal.submissions-paused');
  });

  it('has no key for an answer that is not a problem document', () => {
    expect(refusalKey(readRefusal(null, 'x'))).toBeNull();
  });
});

describe('waitPhrase', () => {
  it('counts in Devanagari for a Nepali reader', () => {
    expect(waitPhrase(1800, nepali, 'ne')).toBe('करिब ३० मिनेट');
    expect(waitPhrase(7200, nepali, 'ne')).toBe('करिब २ घण्टा');
  });

  it('counts minutes under an hour and hours above it', () => {
    expect(waitPhrase(90, english, 'en')).toBe('about 2 minutes');
    expect(waitPhrase(60, english, 'en')).toBe('about a minute');
    expect(waitPhrase(3600, english, 'en')).toBe('about an hour');
    // A daily limit: 1,440 minutes is arithmetic, not an answer.
    expect(waitPhrase(86_400, english, 'en')).toBe('about 24 hours');
  });

  it('says something rather than nothing when there is no wait', () => {
    expect(waitPhrase(null, english, 'en')).toBe('a moment');
    expect(waitPhrase(0, english, 'en')).toBe('a moment');
  });
});

describe('refusalSentence', () => {
  it('answers a Nepali reader in Nepali, which is the whole point', () => {
    const refusal = readRefusal(
      {
        type: '/problems/too-many-reports',
        reason: 'ward_daily',
        limit: 3,
        retry_after: 7200,
        detail: 'You have sent 3 reports about this ward today, which is the limit.',
      },
      'x',
    );

    const sentence = refusalSentence(refusal, nepali, 'ne');

    // The limit and the wait are both Devanagari, like every other number on
    // the page.
    expect(sentence).toContain('३ वटा');
    expect(sentence).toContain('करिब २ घण्टा');
    // Not a word, and not a digit, of the API's English survives.
    expect(sentence).not.toContain('reports');
    expect(sentence).not.toContain('limit');
    expect(sentence).not.toMatch(/[0-9]/);
  });

  it('fills the limit and the wait into the English too', () => {
    const refusal = readRefusal(
      { type: '/problems/too-many-reports', reason: 'ward_daily', limit: 3, retry_after: 1800 },
      'x',
    );

    expect(refusalSentence(refusal, english, 'en')).toBe(
      'You have sent 3 reports about this ward today, which is the limit. You can send another in about 30 minutes.',
    );
  });

  it('tells the connection limits apart from the account ones', () => {
    const connection = readRefusal(
      { type: '/problems/too-many-reports', reason: 'connection_hourly', retry_after: 600 },
      'x',
    );
    const account = readRefusal({ type: '/problems/too-many-reports', reason: 'account_hourly', retry_after: 600 }, 'x');

    /*
     * The distinction matters: the person at the screen may not be the person
     * who spent a connection limit — that is the case those limits exist for —
     * so the sentence must not accuse them of it.
     */
    expect(refusalSentence(connection, english, 'en')).toContain('this connection');
    expect(refusalSentence(account, english, 'en')).toContain('You have sent');
    expect(refusalSentence(connection, nepali, 'ne')).not.toBe(refusalSentence(account, nepali, 'ne'));
  });

  it('falls back to the API English for a refusal this build has no key for', () => {
    const refusal = readRefusal({ type: '/problems/invented-next-year', detail: 'Something specific happened.' }, 'x');

    expect(refusalSentence(refusal, nepali, 'ne')).toBe('Something specific happened.');
  });

  it('falls back when the key exists but the translation is empty', () => {
    const refusal = readRefusal({ type: '/problems/submissions-paused', detail: 'Paused.' }, 'x');

    expect(refusalSentence(refusal, { 'refusal.submissions-paused': '   ' }, 'ne')).toBe('Paused.');
  });
});

describe('the catalogues', () => {
  it('translates every refusal key into Nepali', () => {
    const missing = Object.keys(english).filter((key) => !(key in nepali) || nepali[key].trim() === '');

    expect(missing).toEqual([]);
  });

  it('keeps the placeholders identical in both languages', () => {
    for (const [key, text] of Object.entries(english)) {
      const placeholders = (pattern: string): string[] => (pattern.match(/\{[a-z]+\}/g) ?? []).sort();

      expect(placeholders(nepali[key]), key).toEqual(placeholders(text));
    }
  });
});
