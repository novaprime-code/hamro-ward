import { isLocale } from '@/i18n/config';

/**
 * "There is a mistake on this page" (HW-E15-F01-T02, FR-COR-01, FR-COR-02).
 *
 * The pure half of the corrections form, here rather than in the component so
 * that the awkward part — working out which municipality a page belongs to —
 * can be tested without a browser.
 */

/** The longest a correction may be; the API's CHECK says the same. */
export const MAX_MESSAGE = 2000;

/**
 * The municipality a page belongs to, as "{province}/{district}/{localLevel}",
 * or null when the page belongs to none.
 *
 * Four of the public URL shapes carry a municipality in the path, and those
 * are the pages that carry a municipality's facts:
 *
 *   /{locale}/palika/{province}/{district}/{localLevel}
 *   /{locale}/ward/{province}/{district}/{localLevel}/{ward}
 *   /{locale}/person/{province}/{district}/{localLevel}/{slug}
 *   /{locale}/source/{province}/{district}/{localLevel}/...
 *
 * A report page, `/{locale}/issue/{code}`, does NOT, even though its code
 * names a municipality: the mapping from code to municipality lives in the
 * API, and asking for it here would mean a round trip before the form could
 * be drawn. The reader is asked to choose instead, which is one extra tap on
 * the rarest of these pages rather than a slower form on all of them.
 *
 * Everything else — About, the privacy notice, Sources, search, the landing
 * page — belongs to no municipality at all, and the chooser is not a
 * fallback there but the only honest answer: the correction has to go to
 * somebody's queue, and only the reader knows whose.
 */
export function municipalityFromPath(pathname: string): string | null {
  const segments = pathname.split('?')[0].split('#')[0].split('/').filter(Boolean);

  const [locale, kind, province, district, localLevel] = segments;

  if (!isLocale(locale)) {
    return null;
  }

  if (!['palika', 'ward', 'person', 'source'].includes(kind)) {
    return null;
  }

  if (!province || !district || !localLevel) {
    return null;
  }

  return `${province}/${district}/${localLevel}`;
}

/**
 * Where "report an error" goes from a given page.
 *
 * The page travels in the query string so the form can show what is being
 * corrected and send it on to the API, which resolves the record from it. It
 * is a path and never a full URL: the API refuses anything else, because a
 * full URL in a moderator's queue is an off-site link somebody on the rota
 * will click.
 */
export function correctionsHref(locale: string, pathname: string): string {
  const page = pathname.startsWith('/') ? pathname : `/${pathname}`;

  return `/${locale}/corrections?page=${encodeURIComponent(page)}`;
}

/**
 * The page a correction is about, taken from the query string.
 *
 * Attacker-controlled, like every query parameter: anything that is not a
 * path on this site is dropped rather than shown or sent, because the form
 * renders it and the API would refuse it anyway. `//evil.example` is the
 * shape that matters — a browser reads it as a protocol-relative URL, so a
 * leading double slash is not a path however much it looks like one.
 */
export function pageFromQuery(value: string | string[] | undefined): string | null {
  const raw = Array.isArray(value) ? value[0] : value;

  if (typeof raw !== 'string' || raw === '') {
    return null;
  }

  if (!raw.startsWith('/') || raw.startsWith('//') || raw.length > 2048) {
    return null;
  }

  return raw;
}

/** What is left of the message allowance, for the counter under the box. */
export function remainingMessage(value: string): number {
  return MAX_MESSAGE - Array.from(value).length;
}
