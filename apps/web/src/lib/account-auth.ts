import { fieldErrors, firstError, fortifyRequest } from '@/lib/fortify';
import { type Refusal, readRefusal } from '@/lib/refusals';
import { type FieldRule, readFieldRules } from '@/lib/validation';

/**
 * The citizen account screens' side of Fortify (HW-E30-F01-T03; docs/12 §11).
 *
 * The plumbing is shared with the staff dashboard (lib/fortify.ts). What is
 * here is what the public site does differently: it never has a two-step
 * challenge, it has a sign-up, and every one of its answers has to be read
 * through the rule that sign-up follows — the API deliberately gives the same
 * reply whether or not an address already has an account, so these screens
 * must never put words on screen that undo that.
 */

export type Me = {
  display_name: string;
  preferred_locale: 'ne' | 'en';
  email_verified: boolean;
};

/** Who is signed in, or null. 401 is the normal answer for a visitor. */
export async function fetchMe(): Promise<Me | null> {
  const response = await fortifyRequest('GET', '/api/v1/me');

  return response.status === 200 ? ((response.body as { data: Me }).data ?? null) : null;
}

/** What a form submission came back as. */
export type FormOutcome =
  | { kind: 'ok'; body: unknown }
  | { kind: 'invalid'; errors: Record<string, string>; rules: Record<string, FieldRule[]>; message: string; refusal: Refusal }
  | { kind: 'throttled'; retryAfterSeconds: number; refusal: Refusal }
  | { kind: 'failed'; message: string; refusal: Refusal };

/**
 * One reading of a Fortify answer, used by every form on these screens.
 *
 * `fallback` is what to say when the API gives no message of its own, which
 * happens on a 500 or a dropped connection.
 *
 * Both refusal kinds carry a `Refusal` as well as a sentence, so a screen can
 * say what happened in the reader's language (`D-106`). `message` is still
 * the API's English and is still what `refusalSentence` falls back to, so a
 * screen that has not been moved over shows exactly what it showed before.
 */
export function interpret(
  status: number,
  body: unknown,
  retryAfter: string | null,
  fallback: string,
): FormOutcome {
  if (status >= 200 && status < 300) {
    return { kind: 'ok', body };
  }

  if (status === 422) {
    const message = firstError(body) ?? fallback;

    /*
     * A validation error carries a refusal too, so that a screen handling
     * "anything but ok and throttled" in one branch needs no second path. It
     * resolves to this same `message`, Laravel's own English, because a 422
     * has no problem type to key on.
     *
     * `rules` is the per-field answer to the same problem (HW-E15-F03-T02):
     * the whole-form `message` stays English, and a screen that puts a message
     * under each input writes those in the reader's language from the rules.
     */
    return {
      kind: 'invalid',
      errors: fieldErrors(body),
      rules: readFieldRules(body),
      message,
      refusal: readRefusal(body, message),
    };
  }

  if (status === 429) {
    const refusal = readRefusal(body, fallback);

    // The header wins over the body here, unlike in the report flow: these
    // are Fortify's own limits, and Fortify sends Retry-After without a
    // problem document to put it in.
    return {
      kind: 'throttled',
      retryAfterSeconds: Number(retryAfter ?? 0) || refusal.retryAfterSeconds || 60,
      refusal,
    };
  }

  return { kind: 'failed', message: firstError(body) ?? fallback, refusal: readRefusal(body, fallback) };
}

/** "Wait about 3 minutes and try again." — rounded up, never "0 minutes". */
export function waitMessage(retryAfterSeconds: number, template: string): string {
  const minutes = Math.max(1, Math.ceil(retryAfterSeconds / 60));

  return template.replaceAll('{minutes}', String(minutes));
}

/**
 * The token and address a reset link carries.
 *
 * Both come from the query string, so both are attacker-controlled: they are
 * passed straight back to the API, which is the only thing that can say
 * whether the pair is real.
 */
export function resetCredentials(search: URLSearchParams): { token: string; email: string } {
  return { token: search.get('token') ?? '', email: search.get('email') ?? '' };
}

/**
 * Where to send somebody after they sign in, when a screen sent them here.
 *
 * Only a path inside this site, under this locale, is ever returned. An
 * unchecked `?next=` is an open redirect: `?next=https://evil.example` on a
 * page that asks for a password is a phishing kit with our domain on the
 * address bar, and it is exactly the kind of link that gets forwarded in a
 * group chat because it looks official.
 *
 * So the rule is an allowlist, not a denylist. It must begin `/<locale>/`,
 * and nothing else is accepted:
 *
 *  - `//evil.example` and `/\evil.example` are protocol-relative URLs that a
 *    browser treats as another origin, and both start with a slash.
 *  - `https://evil.example` names an origin outright.
 *  - a backslash is read as a slash by some browsers, so it is refused
 *    wherever it appears rather than normalised.
 */
export function safeNext(value: string | null | undefined, locale: string): string | null {
  if (value === null || value === undefined || value === '') {
    return null;
  }

  if (!value.startsWith(`/${locale}/`) || value.includes('\\') || value.startsWith(`/${locale}//`)) {
    return null;
  }

  return value;
}

export { ensureCsrfCookie, fortifyRequest } from '@/lib/fortify';
