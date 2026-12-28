/**
 * Reporting an issue, from the browser (HW-E11-F02-T01; docs/09 §5.5).
 *
 * The flow is four steps and a receipt, and almost all of it is decisions
 * rather than markup: which step the draft is ready to leave, what to say
 * about a field that is not, what the API's refusal means, and what body to
 * send. All of that lives here, tested, so the component is the sequence and
 * nothing else.
 *
 * The bounds are NOT hardcoded here. They arrive with the form's own
 * prerequisites, from the same constants the request rules and the database's
 * CHECK constraints use, because a counter that disagrees with the validator
 * is worse than no counter.
 */

import { formatNumber, type Locale } from '@/i18n/config';
import type { SavedWard } from '@/lib/account-wards';
import { fortifyRequest, type FortifyResponse } from '@/lib/fortify';
import { type DraftPhoto, readyIds } from '@/lib/photos';
import { type Refusal, readRefusal } from '@/lib/refusals';
import { type FieldRule, readFieldRules } from '@/lib/validation';

export type CategoryKey = string;

export type Category = {
  key: CategoryKey;
  label: { ne: string | null; en: string | null };
  /** A lucide-react icon name, chosen by the catalogue (05 §6.1). */
  icon: string;
};

export type Limits = {
  title_min: number;
  title_max: number;
  description_min: number;
  description_max: number;
  location_text_max: number;
};

/**
 * The municipality's reporting rule (FR-ACC-09, 12 §12.4).
 *
 * The rule, not this citizen's standing under it: the endpoint that sends it
 * has no session. Whether a given ward is reportable is worked out here, from
 * this plus the saved wards the account screens already hold.
 */
export type Reporting = {
  scope: 'any_ward' | 'saved_wards_only';
  requires_saved_ward: boolean;
  saved_ward_cooldown_hours: number;
};

/** What the form is told before it draws anything. */
export type ReportForm = {
  ward: { number: number | null; name: { ne: string | null; en: string | null }; slug_path: string | null };
  local_level: { slug_path: string; name: { ne: string | null; en: string | null }; type: string | null };
  submissions_paused: boolean;
  review_hours: number;
  reporting: Reporting;
  categories: Category[];
  limits: Limits;
};

export type Receipt = {
  public_id: string;
  moderation_state: string;
  lifecycle_status: string;
  submitted_at: string;
  review_hours: number;
  ward_number: number | null;
};

/** Where the report is going: a saved ward or one the citizen picked. */
export type WardChoice = {
  slugPath: string;
  wardNumber: number;
  localLevelName: { ne: string | null; en: string | null };
  /** Set when this came from My wards, so step 1 can label it. */
  relationship?: string;
};

export type LocationChoice =
  | { kind: 'none' }
  | { kind: 'described'; text: string }
  | { kind: 'coordinates'; latitude: number; longitude: number; precise: boolean };

export type Draft = {
  ward: WardChoice | null;
  category: CategoryKey | null;
  title: string;
  description: string;
  language: 'ne' | 'en';
  location: LocationChoice;
  /*
   * Photographs already uploaded, or on their way (HW-E12). They are part of
   * the draft rather than state inside the picker because the review step has
   * to count them and the submission has to name their ids — and because a
   * person who steps back to fix a title must not lose four uploads.
   */
  photos: DraftPhoto[];
};

export const EMPTY_DRAFT: Draft = {
  ward: null,
  category: null,
  title: '',
  description: '',
  language: 'ne',
  location: { kind: 'none' },
  photos: [],
};

/* -------------------------------------------------------------------------
 | The sequence
 * ---------------------------------------------------------------------- */

export const STEPS = ['ward', 'category', 'details', 'review'] as const;

export type Step = (typeof STEPS)[number];

/**
 * Whether the draft is ready to leave a step.
 *
 * `details` is the only one with real rules, and they are the server's own:
 * a title and a description within the lengths the form was given.
 */
export function stepComplete(step: Step, draft: Draft, limits: Limits): boolean {
  switch (step) {
    case 'ward':
      return draft.ward !== null;
    case 'category':
      return draft.category !== null;
    case 'details':
      return problems(draft, limits).length === 0;
    case 'review':
      return draft.ward !== null && draft.category !== null && problems(draft, limits).length === 0;
  }
}

/** The furthest step this draft has earned, so a reload or a back button cannot skip one. */
export function furthestStep(draft: Draft, limits: Limits): Step {
  let furthest: Step = 'ward';

  for (const step of STEPS) {
    if (!stepComplete(step, draft, limits)) {
      return furthest;
    }

    const next = STEPS[STEPS.indexOf(step) + 1];

    furthest = next ?? step;
  }

  return furthest;
}

/* -------------------------------------------------------------------------
 | Who may report where
 * ---------------------------------------------------------------------- */

/**
 * Why a ward cannot be reported about, or null when it can.
 *
 * Two reasons, matching the server's two (`ward_not_saved`,
 * `ward_in_cooldown`), because they ask different things of the citizen: save
 * the ward, or wait. A single "blocked" would collapse an action into a
 * shrug.
 */
export type WardBlock =
  | { code: 'not-saved' }
  | { code: 'in-cooldown'; availableFrom: Date };

/**
 * Whether this municipality's rule allows a report about this ward, decided
 * from what the browser already holds: the rule from the form endpoint and
 * the saved wards from the account.
 *
 * This is a copy of a rule the server also applies, which is normally worth
 * avoiding — but here the alternative is a citizen writing a whole report and
 * being refused at the end, which §12.4 rule 5 exists to prevent. The server
 * stays the one that decides; this only decides what to draw.
 *
 * The earliest save of the ward is the one that counts, as on the server: a
 * second relationship added today must not restart a cooldown the first one
 * already served.
 */
export function wardBlock(
  ward: { slugPath: string; wardNumber: number },
  saved: SavedWard[],
  reporting: Reporting | null,
  now: Date = new Date(),
): WardBlock | null {
  if (reporting === null || !reporting.requires_saved_ward) {
    return null;
  }

  const rows = saved.filter(
    (row) => row.slug_path === ward.slugPath && row.ward_number === ward.wardNumber,
  );

  if (rows.length === 0) {
    return { code: 'not-saved' };
  }

  const earliest = rows.reduce((oldest, row) =>
    Date.parse(row.saved_at) < Date.parse(oldest.saved_at) ? row : oldest,
  );

  const availableFrom = new Date(
    Date.parse(earliest.saved_at) + reporting.saved_ward_cooldown_hours * 3_600_000,
  );

  return availableFrom.getTime() <= now.getTime() ? null : { code: 'in-cooldown', availableFrom };
}

/**
 * "2026-12-18, 14:30", in the reader's digits — the "[date, time]" §5.5 asks
 * the cooldown notice to carry.
 *
 * Numeric and not a month name, for the same reason the rest of the site
 * shows relative dates: there is no Bikram Sambat calendar in this project
 * yet (D-054), and a Gregorian month spelled out in English on a Nepali page
 * reads worse than digits that are right in both.
 */
export function whenAvailable(at: Date, locale: Locale): string {
  const pad = (value: number): string => String(value).padStart(2, '0');
  const stamp =
    `${at.getFullYear()}-${pad(at.getMonth() + 1)}-${pad(at.getDate())}, ` +
    `${pad(at.getHours())}:${pad(at.getMinutes())}`;

  return formatNumber(stamp, locale);
}

/* -------------------------------------------------------------------------
 | What is wrong, specifically
 * ---------------------------------------------------------------------- */

export type Problem = { field: 'title' | 'description' | 'location_text'; code: string; values: Record<string, number> };

/**
 * What is wrong with the details, as `09` §5.5 insists: specifically.
 *
 * "Add a few more words to the description (at least 10 characters)", not
 * "invalid input". The codes are message keys; the numbers come from the
 * limits the server sent, so the sentence and the rule can never drift.
 *
 * Nothing is reported for an untouched field: a counter that turns red before
 * anybody has typed is an accusation.
 */
export function problems(draft: Draft, limits: Limits): Problem[] {
  const found: Problem[] = [];
  const title = draft.title.trim();
  const description = draft.description.trim();

  if (title !== '' && title.length < limits.title_min) {
    found.push({ field: 'title', code: 'titleShort', values: { min: limits.title_min } });
  }

  if (title.length > limits.title_max) {
    found.push({ field: 'title', code: 'titleLong', values: { max: limits.title_max } });
  }

  if (description !== '' && description.length < limits.description_min) {
    found.push({ field: 'description', code: 'descriptionShort', values: { min: limits.description_min } });
  }

  if (description.length > limits.description_max) {
    found.push({ field: 'description', code: 'descriptionLong', values: { max: limits.description_max } });
  }

  if (draft.location.kind === 'described' && draft.location.text.length > limits.location_text_max) {
    found.push({ field: 'location_text', code: 'placeLong', values: { max: limits.location_text_max } });
  }

  // Empty is not "too short" — it is simply not filled in, which is what the
  // disabled button says. Only once something is there can it be wrong.
  if (title === '' || description === '') {
    found.push({
      field: title === '' ? 'title' : 'description',
      code: 'required',
      values: {},
    });
  }

  return found;
}

/** How many characters are left, for the live counters §5.5 asks for. */
export function remaining(value: string, max: number): number {
  return max - value.trim().length;
}

/* -------------------------------------------------------------------------
 | Sending
 * ---------------------------------------------------------------------- */

/**
 * The POST body.
 *
 * `location_public_precision` is the citizen's choice and defaults to
 * `approximate` — the exact spot is shown publicly only if they ask for it
 * (§5.5), so "precise" has to be opted into and never inferred from the fact
 * that a coordinate was available.
 */
export function submitBody(draft: Draft, turnstileToken: string | null): Record<string, unknown> {
  const body: Record<string, unknown> = {
    category_key: draft.category,
    title: draft.title.trim(),
    description: draft.description.trim(),
    language: draft.language,
  };

  if (draft.location.kind === 'described' && draft.location.text.trim() !== '') {
    body.location_text = draft.location.text.trim();
  }

  if (draft.location.kind === 'coordinates') {
    body.latitude = draft.location.latitude;
    body.longitude = draft.location.longitude;
    body.location_public_precision = draft.location.precise ? 'precise' : 'approximate';
  }

  /*
   * Only the photographs that actually arrived. One still uploading has no
   * id to send, and one the server refused never will — naming either would
   * refuse the whole report over a picture the person can simply drop.
   */
  const media = readyIds(draft.photos);

  if (media.length > 0) {
    body.media_ids = media;
  }

  if (turnstileToken !== null && turnstileToken !== '') {
    body.turnstile_token = turnstileToken;
  }

  return body;
}

export function fetchReportForm(slugPath: string, wardNumber: number): Promise<FortifyResponse> {
  return fortifyRequest('GET', `/api/v1/wards/${slugPath}/${wardNumber}/issues/new`);
}

export function sendReport(
  slugPath: string,
  wardNumber: number,
  body: Record<string, unknown>,
): Promise<FortifyResponse> {
  return fortifyRequest('POST', `/api/v1/wards/${slugPath}/${wardNumber}/issues`, body);
}

/* -------------------------------------------------------------------------
 | What came back
 * ---------------------------------------------------------------------- */

export type Outcome =
  | { kind: 'sent'; receipt: Receipt }
  | { kind: 'paused' }
  | { kind: 'not-verified' }
  | { kind: 'signed-out' }
  | { kind: 'throttled'; retryAfterSeconds: number; message: string; refusal: Refusal }
  | { kind: 'out-of-scope'; reason: 'not-saved' | 'in-cooldown'; availableFrom: string | null; message: string }
  | { kind: 'invalid'; errors: Record<string, string>; rules: Record<string, FieldRule[]>; message: string }
  | { kind: 'refused'; message: string; refusal: Refusal };

/**
 * What the API's answer means for the screen.
 *
 * Each refusal gets its own kind rather than one "error" string, because §5.5
 * asks for a different screen for each: paused shows no form at all, an
 * unverified address sends the citizen to their inbox, a rate limit says when
 * to come back, and a validation error belongs beside the field. A single
 * message would collapse four different next actions into one dead end.
 */
export function interpretSubmission(status: number, body: unknown, fallback: string): Outcome {
  const payload = (body ?? {}) as {
    data?: Receipt;
    type?: unknown;
    detail?: unknown;
    message?: unknown;
    errors?: Record<string, string[]>;
    retry_after?: unknown;
    reason?: unknown;
    available_from?: unknown;
  };

  if (status === 201 && payload.data !== undefined) {
    return { kind: 'sent', receipt: payload.data };
  }

  const type = typeof payload.type === 'string' ? payload.type : '';
  const detail =
    typeof payload.detail === 'string' && payload.detail.trim() !== ''
      ? payload.detail
      : typeof payload.message === 'string' && payload.message.trim() !== ''
        ? payload.message
        : fallback;

  if (status === 401) {
    return { kind: 'signed-out' };
  }

  if (type.endsWith('submissions-paused') || status === 503) {
    return { kind: 'paused' };
  }

  if (type.endsWith('email-not-verified')) {
    return { kind: 'not-verified' };
  }

  /*
   * The reporting scope (§12.4 rule 2). The flow should have caught this at
   * step 1, so reaching it here means the rule changed under the citizen
   * while they were writing — which is exactly when the screen must not say
   * "something went wrong".
   */
  if (type.endsWith('reporting-scope-restricted')) {
    return {
      kind: 'out-of-scope',
      reason: payload.reason === 'ward_in_cooldown' ? 'in-cooldown' : 'not-saved',
      availableFrom: typeof payload.available_from === 'string' ? payload.available_from : null,
      message: detail,
    };
  }

  /*
   * A rate limit, which is the refusal a citizen is most likely to meet and
   * the one that was most plainly broken: the screen showed the API's English
   * sentence on a Nepali form. `refusal` carries the code and the numbers so
   * the screen can write that sentence itself; `message` stays as the English
   * the screen falls back to for a limit this build has no key for.
   */
  if (status === 429) {
    const refusal = readRefusal(body, fallback);

    return {
      kind: 'throttled',
      retryAfterSeconds: refusal.retryAfterSeconds ?? 3600,
      message: detail,
      refusal,
    };
  }

  if (status === 422 && payload.errors !== undefined) {
    const errors: Record<string, string> = {};

    for (const [field, list] of Object.entries(payload.errors)) {
      const first = list[0];

      if (typeof first === 'string') {
        errors[field] = first;
      }
    }

    return { kind: 'invalid', errors, rules: readFieldRules(body), message: detail };
  }

  return { kind: 'refused', message: detail, refusal: readRefusal(body, fallback) };
}

/* -------------------------------------------------------------------------
 | Words
 * ---------------------------------------------------------------------- */

/** A name in the reader's language, falling back to the other rather than to nothing. */
export function named(name: { ne: string | null; en: string | null }, locale: 'ne' | 'en'): string {
  return (locale === 'ne' ? name.ne ?? name.en : name.en ?? name.ne) ?? '';
}

/**
 * Puts numbers into a template, the way the server-side translator does.
 *
 * The copy handed to a client component is a flat record of strings, so there
 * is no translator to call: this is the one line of it these screens need.
 */
export function fill(template: string, values: Record<string, number | string>): string {
  return Object.entries(values).reduce(
    (text, [name, value]) => text.replaceAll(`{${name}}`, String(value)),
    template,
  );
}

/** A problem's sentence, from the copy, with its own numbers in it. */
export function problemMessage(problem: Problem, copy: Record<string, string>): string {
  return fill(copy[`problem.${problem.code}`] ?? problem.code, problem.values);
}

/**
 * "Permanent address · Ward 4, Namuna Nagarpalika" — §5.5's own label for a
 * saved ward, and without the relationship for one that was picked.
 */
export function wardLabel(ward: WardChoice, locale: 'ne' | 'en', copy: Record<string, string>): string {
  /*
   * formatNumber, not the bare number: everywhere else on the site a ward
   * number in Nepali is written in Devanagari, and this label read "वडा 2"
   * in the middle of a Nepali sentence until it did too.
   */
  const place = fill(copy.wardNumber ?? 'Ward {number}', {
    number: formatNumber(ward.wardNumber, locale),
  });
  const where = `${place}, ${named(ward.localLevelName, locale)}`;

  if (ward.relationship === undefined) {
    return where;
  }

  return `${copy[`wards.relationship.${ward.relationship}`] ?? ward.relationship} · ${where}`;
}
