import type { Locale } from '@/i18n/config';
import { pick, type Bilingual } from '@/lib/api';
import { fortifyRequest, type FortifyResponse } from '@/lib/fortify';
import type { LifecycleStatus, TimelineEntry } from '@/lib/issues';
import type { PendingPhotograph } from '@/lib/photographs';

/**
 * A citizen's own reports, from the browser (HW-E30-F03; 09 §5.5, 12 §14).
 *
 * Both calls go to `/api/v1/me/*`, same-origin through the web tier's
 * rewrite, carrying the session cookie like every other account read
 * (lib/fortify.ts). Nothing here is cacheable and nothing here is prefetched:
 * a list of what one person has reported is as identifying as a list of where
 * they live.
 *
 * The pure parts — which group a report belongs in, what to call its state —
 * are functions so they can be tested without a browser, as lib/issues.ts
 * does for the public pages.
 */

/**
 * Where a report is in moderation. Separate from LifecycleStatus, which says
 * what happened to the PROBLEM: a report can be approved and still open, or
 * rejected and therefore nowhere at all.
 */
export type ModerationState =
  | 'pending'
  | 'approved'
  | 'rejected'
  | 'needs_review'
  | 'flagged'
  | 'archived';

export type MyReport = {
  public_id: string;
  title: string;
  language: 'ne' | 'en' | 'other';
  moderation_state: ModerationState;
  lifecycle_status: LifecycleStatus;
  published: boolean;
  ward: { number: number | null; slug_path: string | null };
  local_level: { name: Bilingual; type: string | null };
  submitted_at: string;
  updated_at: string;
};

export type MyReportDetail = {
  public_id: string;
  title: string;
  description: string;
  language: 'ne' | 'en' | 'other';
  category: { key: string; label: Bilingual; icon: string | null };
  moderation_state: ModerationState;
  lifecycle_status: LifecycleStatus;
  published: boolean;
  location_text: string | null;
  ward: { number: number | null; name: Bilingual; slug_path: string | null };
  local_level: { slug_path: string; name: Bilingual; type: string | null };
  submitted_at: string;
  published_at: string | null;
  timeline: TimelineEntry[];
  /*
   * The reporter's own photographs, whatever state they are in — including
   * the ones that failed, so they are not left wondering which of the three
   * did not arrive. No URLs: the bytes come from a route under this report's
   * own address (lib/photographs).
   */
  photographs: PendingPhotograph[];
  refusal: { state: ModerationState; reason: string | null; at: string | null } | null;
  /** Refused, and not appealed before (FR-ISS-15). */
  can_appeal: boolean;
  /** What the reporter argued. The report's own state says what came of it. */
  appeal: { message: string; submitted_at: string } | null;
};

/** The longest an appeal may be; the API's CHECK says the same. */
export const MAX_APPEAL = 1000;

export type MyReportList = { reports: MyReport[]; total: number; page: number; perPage: number };

export function listMyReports(page = 1): Promise<FortifyResponse> {
  return fortifyRequest('GET', `/api/v1/me/issues?page=${page}`);
}

export function getMyReport(code: string): Promise<FortifyResponse> {
  return fortifyRequest('GET', `/api/v1/me/issues/${encodeURIComponent(code)}`);
}

/** Answers with the report as it now stands. */
export function appealReport(code: string, message: string): Promise<FortifyResponse> {
  return fortifyRequest('POST', `/api/v1/me/issues/${encodeURIComponent(code)}/appeal`, { message });
}

/** Reads a list response, whichever call produced it. */
export function readMyReports(body: unknown): MyReportList {
  const payload = (body ?? {}) as {
    data?: unknown;
    meta?: { total?: unknown; page?: unknown; per_page?: unknown };
  };

  return {
    reports: Array.isArray(payload.data) ? (payload.data as MyReport[]) : [],
    total: typeof payload.meta?.total === 'number' ? payload.meta.total : 0,
    page: typeof payload.meta?.page === 'number' ? payload.meta.page : 1,
    perPage: typeof payload.meta?.per_page === 'number' ? payload.meta.per_page : 25,
  };
}

export type ReportGroup = {
  /** Stable across renders and unique per municipality: the slug path. */
  key: string;
  localLevel: string;
  slugPath: string | null;
  reports: MyReport[];
};

/**
 * The reports grouped by municipality, in the order they first appear
 * (HW-E30-F03-T02: "groups or labels by ward and local level").
 *
 * Grouped by LOCAL LEVEL and not by ward, with the ward number on each row.
 * Somebody who reports a pothole and a streetlight in the same municipality
 * has one heading and two rows; grouping by ward would give them two headings
 * of one row each and bury the thing that actually differs — which
 * municipality is dealing with it.
 *
 * The order of the groups follows the order of the reports, which the API
 * sorted by most recent activity. Sorting the groups by name instead would
 * push a municipality that decided something this morning below one that has
 * been quiet for a month.
 */
export function groupByPlace(reports: MyReport[], locale: Locale, unknown: string): ReportGroup[] {
  const groups: ReportGroup[] = [];
  const byKey = new Map<string, ReportGroup>();

  for (const report of reports) {
    const key = report.ward.slug_path ?? '';
    const existing = byKey.get(key);

    if (existing !== undefined) {
      existing.reports.push(report);

      continue;
    }

    const name = pick(report.local_level.name, locale);

    const group: ReportGroup = {
      key: key === '' ? `unknown-${groups.length}` : key,
      localLevel: name === '' ? unknown : name,
      slugPath: report.ward.slug_path,
      reports: [report],
    };

    byKey.set(key, group);
    groups.push(group);
  }

  return groups;
}

/**
 * What to call a report's moderation state, to the person who filed it.
 *
 * `needs_review` and `flagged` are deliberately told as "still being looked
 * at": they are the queue's own words for why a decision is taking longer,
 * and what they mean to a reporter is the same thing pending means. Telling
 * somebody their report was "flagged" invites them to read an accusation into
 * a workflow state.
 */
export function moderationLabel(state: ModerationState, copy: Record<string, string>): string {
  const waiting: ModerationState[] = ['pending', 'needs_review', 'flagged'];
  const key = waiting.includes(state) ? 'pending' : state;

  return copy[`reports.state.${key}`] ?? state;
}

/**
 * What a screen says about the appeal: that it is waiting, that it was looked
 * at and refused again, or nothing. A published report needs neither.
 */
export function appealStage(report: Pick<MyReportDetail, 'moderation_state' | 'published' | 'appeal'>): 'waiting' | 'refused' | null {
  if (report.appeal === null || report.published) {
    return null;
  }

  return reportStage(report) === 'waiting' ? 'waiting' : 'refused';
}

/** Waiting, published, or refused — the three shapes a row can take. */
export function reportStage(report: Pick<MyReport, 'moderation_state' | 'published'>): 'waiting' | 'published' | 'refused' {
  if (report.published) {
    return 'published';
  }

  const waiting: ModerationState[] = ['pending', 'needs_review', 'flagged'];

  return waiting.includes(report.moderation_state) ? 'waiting' : 'refused';
}

/**
 * Why a report was refused, in plain language.
 *
 * The API sends a reason CODE, so the Nepali site explains itself in Nepali.
 * A code with no copy for it, and a refusal recorded before reasons were
 * required, both fall back to the same sentence: refused, without a reason
 * this screen can state. Saying nothing at all would be worse, and inventing
 * a reason would be worse still.
 */
export function refusalReason(
  refusal: MyReportDetail['refusal'],
  copy: Record<string, string>,
): string {
  if (refusal === null) {
    return '';
  }

  const code = refusal.reason;

  if (code === null) {
    return copy['reports.refusal.unstated'] ?? '';
  }

  return copy[`reports.refusal.${code}`] ?? copy['reports.refusal.unstated'] ?? '';
}

/**
 * The public page for a report, or null when there is not one.
 *
 * Only an approved report has an address the public can open, and `published`
 * is the API's answer to that rather than this screen's guess from a state
 * name — so a state added later cannot quietly start linking to a 404.
 */
export function publicPath(report: Pick<MyReport, 'published' | 'public_id'>, locale: Locale): string | null {
  return report.published ? `/${locale}/issue/${report.public_id}` : null;
}
