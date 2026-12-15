import type { Locale } from '@/i18n/config';
import type { Bilingual } from '@/lib/api';

/**
 * What a published report looks like to a reader, and the few decisions that
 * go with it (09 §5.7; FR-ISS-05, FR-ISS-08).
 *
 * Pure functions, no fetching and no JSX, so the awkward parts — which badge,
 * how long ago, whether a place is worth a line — are testable without a
 * browser. The fetching is in lib/api.ts with every other read.
 */

export type LifecycleStatus =
  | 'open'
  | 'community_confirmed'
  | 'reported_to_authority'
  | 'acknowledged'
  | 'in_progress'
  | 'resolved';

export type IssueRow = {
  public_id: string;
  category: { key: string; label: Bilingual; icon: string | null };
  title: string;
  description: string;
  language: 'ne' | 'en';
  lifecycle_status: LifecycleStatus;
  confirmations_count: number;
  provenance: 'community_report';
  location: {
    precision: 'exact' | 'approximate' | 'ward_only';
    latitude: number | null;
    longitude: number | null;
    text: string | null;
  };
  submitted_at: string;
  published_at: string | null;
};

export type TimelineEntry = {
  from_status: LifecycleStatus | null;
  to_status: LifecycleStatus;
  note: Bilingual;
  at: string;
};

export type IssueDetail = IssueRow & {
  timeline: TimelineEntry[];
  ward: { number: number; name: Bilingual; slug_path: string };
  local_level: { slug_path: string; name: Bilingual; type: string | null };
};

export type IssuePage = { issues: IssueRow[]; total: number; perPage: number; page: number };

/**
 * The word for a lifecycle state.
 *
 * The ICON that goes with it is in components/civic/status-badge, typed as a
 * Record over this union so the compiler requires all six — an exhaustiveness
 * check a test cannot give, and better than one. Colour is never the only
 * signal (NFR-ACC-01), and neither is an icon: every badge draws both the icon
 * and this label.
 */
export function statusLabel(status: LifecycleStatus, copy: Record<string, string>): string {
  return copy[`issue.status.${status}`] ?? status;
}

/** Only a finished repair gets the settled tone; everything else is in hand. */
export function statusTone(status: LifecycleStatus): 'done' | 'working' {
  return status === 'resolved' ? 'done' : 'working';
}

/**
 * "3 days ago", in the reader's language, from Intl rather than from a table
 * of our own: it gets Nepali plurals and Devanagari numerals right, and
 * "yesterday" instead of "1 day ago", which no table of ours would.
 *
 * Relative, not absolute, and that is also what lets this ship: an absolute
 * date on a Nepali page must be Bikram Sambat (§5.7), and converting to BS
 * needs a calendar table this project does not have yet. "३ दिन पहिले" is the
 * same sentence in either calendar. The exact instant is still in the
 * `dateTime` attribute for anyone who needs it.
 */
export function relativeTime(iso: string, locale: Locale, now: Date = new Date()): string {
  const then = new Date(iso);
  const seconds = Math.round((then.getTime() - now.getTime()) / 1000);
  const format = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' });

  const units: [Intl.RelativeTimeFormatUnit, number][] = [
    ['year', 365 * 24 * 3600],
    ['month', 30 * 24 * 3600],
    ['week', 7 * 24 * 3600],
    ['day', 24 * 3600],
    ['hour', 3600],
    ['minute', 60],
  ];

  for (const [unit, size] of units) {
    if (Math.abs(seconds) >= size) {
      return format.format(Math.round(seconds / size), unit);
    }
  }

  // Under a minute. "0 seconds ago" is not something anyone says.
  return format.format(0, 'second');
}

/**
 * The date a reader means by "when was this reported".
 *
 * `published_at` is when a moderator approved it, which is an internal fact
 * about the queue; `submitted_at` is when somebody stood in front of the
 * problem. A report that waited three days for review is three days old to
 * the municipality and three days old to the reader, and saying "published 2
 * hours ago" would hide the wait.
 */
export function reportedAt(issue: IssueRow): string {
  return issue.submitted_at;
}

/**
 * The place line, or null when there is nothing honest to say.
 *
 * Coordinates are deliberately not turned into words here: an approximate
 * point is a 100 m grid square (FR-ISS-09) and reads as false precision when
 * printed as numbers. The map is v0.3. What a reporter typed is shown as they
 * typed it.
 */
export function placeLine(issue: IssueRow): string | null {
  const text = issue.location.text?.trim();

  return text === undefined || text === '' ? null : text;
}

/** Is this report's text in a script the reader did not ask for? */
export function isForeignLanguage(issue: IssueRow, locale: Locale): boolean {
  return issue.language !== locale;
}
