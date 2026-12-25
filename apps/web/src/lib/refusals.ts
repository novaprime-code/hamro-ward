/**
 * An API refusal, said in the language the reader is reading (`D-106`).
 *
 * Every problem document this API returns writes its `detail` in English
 * (RFC 9457 wants a human-readable sentence, and the logs and non-browser
 * clients are better for having one). The screens then showed that sentence,
 * so a citizen over the daily limit read "You have sent 3 reports about this
 * ward today" in the middle of an otherwise Nepali form — on a platform whose
 * reason for existing is that Nepali comes first.
 *
 * A sentence cannot be translated in the browser. A code and its numbers can,
 * which is why the API carries `type`, `reason`, `limit` and `retry_after`
 * alongside the English: this module turns those into a key, and the page
 * looks the key up in the catalogue it already has.
 *
 * The English `detail` stays as the last resort, for a refusal this build has
 * no key for — a newer API, or one of the refusals not yet swept into this
 * pattern. An English sentence that says what happened beats a translated one
 * that says "something went wrong".
 */

import { formatNumber, type Locale } from '@/i18n/config';

/**
 * Every number in a refusal goes through formatNumber, so a Nepali sentence
 * reads "करिब ३० मिनेट" and not "करिब 30 मिनेट". A Latin digit sitting in the
 * middle of Devanagari is the same inconsistency as the English sentence this
 * module exists to remove, only smaller.
 */

/** What a problem document tells us, once the guessing is done. */
export type Refusal = {
  /** The problem type with its `/problems/` prefix stripped, or '' if absent. */
  type: string;
  /** Which variant of that type, where the API distinguishes them. */
  reason: string | null;
  /** How many the limit allows, where the sentence names a number. */
  limit: number | null;
  /** Seconds until the citizen may try again. */
  retryAfterSeconds: number | null;
  /** The API's own English sentence. The fallback, never the first choice. */
  detail: string;
};

/**
 * Read a problem document without trusting its shape. Everything here crosses
 * the network, so every member is checked rather than asserted: a `limit` that
 * arrives as a string must not reach a template as "NaN".
 */
export function readRefusal(body: unknown, fallback: string): Refusal {
  const payload = (body ?? {}) as Record<string, unknown>;

  const detail =
    typeof payload.detail === 'string' && payload.detail.trim() !== ''
      ? payload.detail
      : typeof payload.message === 'string' && payload.message.trim() !== ''
        ? payload.message
        : fallback;

  return {
    // "/problems/too-many-reports" and "too-many-reports" both reduce to the
    // same key: the prefix is the API's business, not the catalogue's.
    type: typeof payload.type === 'string' ? payload.type.replace(/^.*\/problems\//, '') : '',
    reason: typeof payload.reason === 'string' && payload.reason !== '' ? payload.reason : null,
    limit: typeof payload.limit === 'number' && Number.isFinite(payload.limit) ? payload.limit : null,
    retryAfterSeconds:
      typeof payload.retry_after === 'number' && Number.isFinite(payload.retry_after)
        ? Math.max(0, Math.round(payload.retry_after))
        : null,
    detail,
  };
}

/**
 * The copy key for a refusal, or null when this build has none for it.
 *
 * Type and reason both narrow, because one type carries several sentences:
 * `too-many-reports` is four different things to the person who hit it, and
 * the connection limits in particular must not accuse somebody of spending a
 * limit that the person before them on a shared connection spent.
 */
export function refusalKey(refusal: Refusal): string | null {
  if (refusal.type === '') {
    return null;
  }

  const base = `refusal.${refusal.type}`;

  return refusal.reason === null ? base : `${base}.${refusal.reason}`;
}

/**
 * How long to wait, in words, in the reader's language.
 *
 * Rounded for the same reason the API rounds it: a number to the second
 * invites a retry loop, and "in 2,471 seconds" tells a person less than "in
 * about 40 minutes". Under an hour it counts minutes; above it, hours — a
 * daily limit rendered as "1,440 minutes" is arithmetic, not an answer.
 */
export function waitPhrase(seconds: number | null, copy: Record<string, string>, locale: Locale): string {
  if (seconds === null || seconds <= 0) {
    return copy['refusal.wait.soon'] ?? '';
  }

  if (seconds < 3600) {
    const minutes = Math.max(1, Math.ceil(seconds / 60));

    return (minutes === 1 ? (copy['refusal.wait.minute'] ?? '') : (copy['refusal.wait.minutes'] ?? '')).replaceAll(
      '{count}',
      formatNumber(minutes, locale),
    );
  }

  const hours = Math.max(1, Math.ceil(seconds / 3600));

  return (hours === 1 ? (copy['refusal.wait.hour'] ?? '') : (copy['refusal.wait.hours'] ?? '')).replaceAll(
    '{count}',
    formatNumber(hours, locale),
  );
}

/**
 * The sentence to show a citizen for a refusal.
 *
 * Falls through to the API's English only when the catalogue has no key —
 * including when it has the key but not the translation, which is the state a
 * half-finished locale is in.
 */
export function refusalSentence(refusal: Refusal, copy: Record<string, string>, locale: Locale): string {
  const key = refusalKey(refusal);
  const template = key === null ? undefined : copy[key];

  if (template === undefined || template.trim() === '') {
    return refusal.detail;
  }

  return template
    .replaceAll('{wait}', waitPhrase(refusal.retryAfterSeconds, copy, locale))
    .replaceAll('{limit}', refusal.limit === null ? '' : formatNumber(refusal.limit, locale));
}
