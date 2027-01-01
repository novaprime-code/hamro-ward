/**
 * The moderation queue's side of the API (HW-E14-F02; FR-MOD-01..06).
 *
 * Everything here is pure or a single fetch, so the screens stay testable:
 * the components below render what these functions return and own no rules of
 * their own. The rules live in Laravel — `authority` and
 * `available_decisions` come down with every item precisely so that this tier
 * never has to implement D-002 a second time and get it subtly different.
 *
 * The one judgement made here is presentational: what to CALL each state and
 * each reason code, in a sentence a volunteer moderator can act on.
 */

import { fortifyRequest, type FortifyResponse } from '@/lib/fortify';
import type { PendingPhotograph } from '@/lib/photographs';

export type ModerationState = 'pending' | 'approved' | 'rejected' | 'needs_review' | 'flagged' | 'archived';

export type DecisionType =
  | 'approve'
  | 'reject'
  | 'needs_review'
  | 'flag'
  | 'archive'
  | 'request_second_approval'
  | 'confirm'
  | 'decline_confirmation';

export type ReasonCode =
  | 'accuses_named_person'
  | 'personal_data'
  | 'spam'
  | 'duplicate'
  | 'outside_ward_scope'
  | 'unsafe_content'
  | 'not_a_civic_issue'
  | 'other';

export type QueueRow = {
  id: string;
  queue: string;
  subject_type: string;
  subject_id: string;
  state: ModerationState;
  is_restricted: boolean;
  ward_id: string | null;
  priority: number;
  assigned_to: string | null;
  created_at: string | null;
  due_at: string | null;
  overdue: boolean;
  waiting_minutes: number;
  overdue_minutes: number | null;
  /**
   * The row's headline, read for a whole page at once by the API. Null when
   * the subject is of a kind this deployment cannot read yet.
   */
  title: string | null;
  category: string | null;
  ward_number: number | null;
  /** The reporter has appealed the refusal (FR-ISS-15). */
  appealed?: boolean;
};

export type QueueSummary = { open: number; overdue: number; awaiting_confirmation: number };

/**
 * One ward's report rate having jumped (`HW-E14-F05-T01`; docs/12 §16).
 *
 * The numbers travel rather than a sentence built from them: a moderator
 * reading "11 reports from 9 senders against a baseline of about 1 an hour"
 * can judge the alert itself, where "unusual activity" asks them to trust a
 * threshold they cannot see. The screen writes the sentence.
 *
 * There is no reporter and no report here, and the row behind it holds
 * neither — an alert is a statement about a window of time.
 */
export type VelocityAlert = {
  id: string;
  ward_number: number | null;
  reports: number;
  distinct_reporters: number;
  baseline_per_hour: number;
  multiple: number;
  window_started_at: string | null;
  window_ended_at: string | null;
  state: 'open' | 'acknowledged' | 'dismissed';
  note: string | null;
  answered_at: string | null;
  raised_at: string | null;
};

export type IssueSubject = {
  type: 'issue';
  public_id: string;
  title: string;
  description: string;
  language: string;
  category: { key: string; label: { ne: string | null; en: string | null } };
  ward: { number: number | null; name: { ne: string | null; en: string | null } } | null;
  location: { precision: string; text: string | null };
  /*
   * Every photograph on the report, with no URL (HW-E12-F01-T03). A moderator
   * reaches the bytes through the staff media route, which checks their
   * membership on every request; a link in this body would be one that kept
   * working after they lost it.
   */
  photographs: PendingPhotograph[];
  moderation_state: ModerationState;
  lifecycle_status: string;
  /** How many clients said "I see this too". Staff weigh it; it moves nothing itself. */
  confirmations_count: number;
  /** The reporter's own case for looking again (FR-ISS-15). */
  appeal?: { message: string; submitted_at: string } | null;
  submitted_at: string;
  published_at: string | null;
};

/**
 * A correction, as the review screen receives it (`HW-E15-F02-T01`).
 *
 * No contact and no submitter: the API does not send them, and the reason is
 * worth repeating where the type is read rather than only where it is built.
 * Reading the queue is open to every role in a municipality, so an address
 * left by a signed-out reader would reach the widest audience in the system
 * to answer a question nothing is built to ask yet. `has_contact` says that
 * somebody could be asked, which is what a moderator deciding whether to
 * reject something unclear actually needs.
 */
export type CorrectionSubject = {
  type: 'correction';
  public_id: string;
  page_url: string;
  message: string;
  suggested_source_url: string | null;
  /** What the server made of the page URL, where it named a record. */
  subject: { type: string; id: string } | null;
  ward: { number: number | null; name: { ne: string | null; en: string | null } } | null;
  has_contact: boolean;
  from_account: boolean;
  moderation_state: ModerationState;
  resolution_note: string | null;
  /** When its sender was told, if they could be. */
  reply_sent_at: string | null;
  /** About a ward or a person: a page the public note can go on. */
  can_carry_note: boolean;
  public_note: { summary_ne: string; summary_en: string; written_at: string } | null;
  submitted_at: string;
};

export type FlagReason = 'inaccurate' | 'personal_data' | 'abusive' | 'spam' | 'other';

/**
 * What readers objected to, and the report they objected to (HW-E11-F03-T02).
 * Every open flag on one report is one item, so one ruling answers them all.
 */
export type FlagSubject = {
  type: 'content_flag';
  /** How many there are; `flags` holds the newest of them. */
  total: number;
  flags: { id: string; reason: FlagReason; details: string | null; submitted_at: string }[];
  report: IssueSubject | null;
};

export type Subject = IssueSubject | CorrectionSubject | FlagSubject;

export type DecisionRow = {
  id: string;
  decision: DecisionType;
  proposes: DecisionType | null;
  reason_code: ReasonCode | null;
  note: string | null;
  actor_staff_id: string;
  created_at: string;
};

export type Authority = {
  has_declared: boolean;
  recused: boolean;
  may_decide: boolean;
  needs_confirmation: boolean;
  needs_confirmation_because: string | null;
  awaiting_confirmation: boolean;
  proposed: DecisionType | null;
  proposed_by_me: boolean;
  may_confirm: boolean;
};

export type ItemDetail = QueueRow & {
  subject: Subject | null;
  decisions: DecisionRow[];
  authority: Authority;
  available_decisions: DecisionType[];
};

export type AuditRow = {
  id: number;
  actor_type: string;
  actor_id: string | null;
  action: string;
  subject_type: string | null;
  subject_id: string | null;
  changes: Record<string, unknown> | null;
  request_id: string | null;
  occurred_at: string | null;
};

/* -------------------------------------------------------------------------
 | Words
 * ---------------------------------------------------------------------- */

const STATE_LABELS: Record<ModerationState, string> = {
  pending: 'Waiting for review',
  needs_review: 'Needs another look',
  flagged: 'Flagged',
  approved: 'Published',
  rejected: 'Not published',
  archived: 'Archived',
};

/**
 * A flag is a question about a report, not something that gets published, so
 * the settled states and the settling decisions need words of their own:
 * "Publish" on a flag would read as the opposite of what it does.
 */
const FLAG_STATE_LABELS: Partial<Record<ModerationState, string>> = {
  approved: 'Upheld',
  rejected: 'Dismissed',
  archived: 'Closed',
};

const FLAG_DECISION_LABELS: Partial<Record<DecisionType, string>> = {
  approve: 'Uphold: take the report down for review',
  reject: 'Dismiss: leave the report up',
  archive: 'Close without ruling',
};

/** A correction is accepted, not published: nothing it says is ever shown. */
const CORRECTION_STATE_LABELS: Partial<Record<ModerationState, string>> = {
  approved: 'Accepted',
  rejected: 'Not accepted',
  archived: 'Closed',
};

const CORRECTION_DECISION_LABELS: Partial<Record<DecisionType, string>> = {
  approve: 'Accept the correction',
  reject: 'Do not accept',
  archive: 'Close without a change',
};

const STATES_BY_SUBJECT: Record<string, Partial<Record<ModerationState, string>>> = {
  content_flag: FLAG_STATE_LABELS,
  correction: CORRECTION_STATE_LABELS,
};

const DECISIONS_BY_SUBJECT: Record<string, Partial<Record<DecisionType, string>>> = {
  content_flag: FLAG_DECISION_LABELS,
  correction: CORRECTION_DECISION_LABELS,
};

export function stateLabel(state: ModerationState, subjectType?: string): string {
  return STATES_BY_SUBJECT[subjectType ?? '']?.[state] ?? STATE_LABELS[state] ?? state;
}

const FLAG_REASON_LABELS: Record<FlagReason, string> = {
  inaccurate: 'It is not true',
  personal_data: 'It shows someone’s personal details',
  abusive: 'It is abusive or attacks someone',
  spam: 'It is spam or advertising',
  other: 'Something else',
};

export function flagReasonLabel(reason: FlagReason): string {
  return FLAG_REASON_LABELS[reason] ?? reason;
}

/**
 * What each decision button says.
 *
 * `request_second_approval` is deliberately not called "Request second
 * approval" — that is the API's name for the row, not what the moderator is
 * doing. They are proposing something and asking a colleague to agree.
 */
const DECISION_LABELS: Record<DecisionType, string> = {
  approve: 'Publish',
  reject: 'Do not publish',
  needs_review: 'Send back for review',
  flag: 'Flag for attention',
  archive: 'Archive',
  request_second_approval: 'Propose, for a colleague to confirm',
  confirm: 'Confirm this proposal',
  decline_confirmation: 'Do not confirm',
};

export function decisionLabel(decision: DecisionType, subjectType?: string): string {
  return (
    DECISIONS_BY_SUBJECT[subjectType ?? '']?.[decision] ??
    DECISION_LABELS[decision] ??
    decision
  );
}

/** The fixed reasons a refusal may give (FR-MOD-06), in the words of 04. */
const REASON_LABELS: Record<ReasonCode, string> = {
  accuses_named_person: 'Accuses a named person',
  personal_data: 'Contains personal data',
  spam: 'Spam',
  duplicate: 'Duplicate of another report',
  outside_ward_scope: 'Outside this ward',
  unsafe_content: 'Unsafe content',
  not_a_civic_issue: 'Not a civic issue',
  other: 'Other (explain in the note)',
};

export const REASON_CODES = Object.keys(REASON_LABELS) as ReasonCode[];

/**
 * The reasons on offer. Most of the list says what is wrong with a REPORT, so
 * dismissing a flag offers only the ones that can be true of a flag.
 */
export function reasonsFor(subjectType: string): ReasonCode[] {
  return subjectType === 'content_flag' ? ['spam', 'duplicate', 'other'] : REASON_CODES;
}

export function reasonLabel(code: ReasonCode): string {
  return REASON_LABELS[code] ?? code;
}

/** Decisions that cannot be sent without a reason code (FR-MOD-06). */
export function needsReason(decision: DecisionType, proposes: DecisionType | null = null): boolean {
  if (decision === 'request_second_approval') {
    return proposes === 'reject';
  }

  return decision === 'reject' || decision === 'flag' || decision === 'decline_confirmation';
}

/** `other` is only honest if it is explained. */
export function needsNote(code: ReasonCode | null): boolean {
  return code === 'other';
}

/** Which decisions a proposal may propose: the ones that settle an item. */
export const PROPOSABLE: DecisionType[] = ['approve', 'reject', 'archive'];

/**
 * "4 hours" / "2 days" — a duration a person reads, from whole minutes.
 *
 * Minutes come from the API because the server knows what "now" is; the words
 * are chosen here because they are words. Deliberately coarse: a queue that
 * says "3 hours 42 minutes" invites arithmetic nobody needs.
 */
export function humanMinutes(minutes: number): string {
  const whole = Math.max(0, Math.floor(minutes));

  if (whole < 60) {
    return `${whole} min`;
  }

  const hours = Math.floor(whole / 60);

  if (hours < 48) {
    return `${hours} ${hours === 1 ? 'hour' : 'hours'}`;
  }

  const days = Math.floor(hours / 24);

  return `${days} days`;
}

/**
 * The sentence under an item's age (FR-MOD-05): how long it has waited, and
 * whether it is past the target.
 */
export function waitingLabel(row: Pick<QueueRow, 'waiting_minutes' | 'overdue' | 'overdue_minutes'>): string {
  const waited = `Waiting ${humanMinutes(row.waiting_minutes)}`;

  if (!row.overdue || row.overdue_minutes === null) {
    return waited;
  }

  return `${waited} — ${humanMinutes(row.overdue_minutes)} past the target`;
}

/**
 * Why this moderator cannot decide this item, in one sentence, or null.
 *
 * Read off the server's own answer rather than recomputed. The order matches
 * the order the API refuses in, so the sentence a moderator sees before
 * clicking is the sentence they would have got after.
 */
export function blockedReason(authority: Authority): string | null {
  if (!authority.has_declared) {
    return 'Declare whether you have a political affiliation before moderating.';
  }

  if (authority.recused) {
    return 'You have a recusal covering this item, so you cannot decide it. Leave it for another moderator.';
  }

  if (authority.awaiting_confirmation) {
    return authority.proposed_by_me
      ? 'You have proposed a decision. Somebody of a different affiliation or none has to confirm it.'
      : authority.may_confirm
        ? null
        : 'A colleague has proposed a decision. Confirming it needs somebody of a different affiliation or none — and, on an appeal, somebody new to it if they took part in the refusal.';
  }

  if (authority.needs_confirmation) {
    return `You cannot settle this on your own — ${authority.needs_confirmation_because}. Propose it instead, and a colleague will confirm.`;
  }

  return null;
}

/* -------------------------------------------------------------------------
 | Calls
 * ---------------------------------------------------------------------- */

/** The queues an item can sit in, as the API names them. */
export type Queue = 'issues' | 'corrections' | 'flags' | 'evidence';

export type QueueFilters = {
  /** Undefined means every queue, which is the default a small team wants. */
  queue?: Queue;
  state?: ModerationState[];
  ward?: number | null;
  assignment?: 'me' | 'unassigned' | 'any';
  overdue?: boolean;
  restricted?: boolean;
  page?: number;
};

/** The query string for a set of filters, with the empty ones left out. */
export function queueQuery(filters: QueueFilters): string {
  const params = new URLSearchParams();

  if (filters.queue !== undefined) {
    params.set('queue', filters.queue);
  }

  for (const state of filters.state ?? []) {
    params.append('state[]', state);
  }

  if (typeof filters.ward === 'number') {
    params.set('ward', String(filters.ward));
  }

  if (filters.assignment === 'me' || filters.assignment === 'unassigned') {
    params.set('assignment', filters.assignment);
  }

  if (filters.overdue === true) {
    params.set('overdue', '1');
  }

  if (typeof filters.restricted === 'boolean') {
    params.set('restricted', filters.restricted ? '1' : '0');
  }

  if (typeof filters.page === 'number' && filters.page > 1) {
    params.set('page', String(filters.page));
  }

  const query = params.toString();

  return query === '' ? '' : `?${query}`;
}

const base = (tenantKey: string) => `/api/v1/staff/tenants/${tenantKey}`;

export function fetchQueue(tenantKey: string, filters: QueueFilters): Promise<FortifyResponse> {
  return fortifyRequest('GET', `${base(tenantKey)}/moderation/items${queueQuery(filters)}`);
}

export function fetchItem(tenantKey: string, itemId: string): Promise<FortifyResponse> {
  return fortifyRequest('GET', `${base(tenantKey)}/moderation/items/${itemId}`);
}

export function sendDecision(
  tenantKey: string,
  itemId: string,
  payload: { decision: DecisionType; proposes?: DecisionType | null; reason_code?: ReasonCode | null; note?: string | null },
): Promise<FortifyResponse> {
  return fortifyRequest('POST', `${base(tenantKey)}/moderation/items/${itemId}/decisions`, {
    decision: payload.decision,
    ...(payload.proposes ? { proposes: payload.proposes } : {}),
    ...(payload.reason_code ? { reason_code: payload.reason_code } : {}),
    ...(payload.note ? { note: payload.note } : {}),
  });
}

/**
 * Answer an alert: acknowledged ("I have looked, the reports are being dealt
 * with") or dismissed ("this is normal for this ward"). Neither touches a
 * report; the reports are judged in the queue, one at a time, as ever.
 */
export function answerAlert(
  tenantKey: string,
  alertId: string,
  payload: { state: 'acknowledged' | 'dismissed'; note?: string | null },
): Promise<FortifyResponse> {
  return fortifyRequest('PUT', `${base(tenantKey)}/moderation/alerts/${alertId}`, {
    state: payload.state,
    ...(payload.note ? { note: payload.note } : {}),
  });
}

/** The longest a public note may be, in each language; the API's CHECK says the same. */
export const MAX_PUBLIC_NOTE = 300;

export function writePublicNote(
  tenantKey: string,
  itemId: string,
  note: { summary_ne: string; summary_en: string },
): Promise<FortifyResponse> {
  return fortifyRequest('PUT', `${base(tenantKey)}/moderation/items/${itemId}/note`, note);
}

export function removePublicNote(tenantKey: string, itemId: string): Promise<FortifyResponse> {
  return fortifyRequest('DELETE', `${base(tenantKey)}/moderation/items/${itemId}/note`);
}

/** Whether a sender can be told, or was: the address itself is never shown. */
export function replyLabel(
  subject: Pick<CorrectionSubject, 'reply_sent_at' | 'from_account' | 'has_contact'>,
): string {
  if (subject.reply_sent_at !== null) {
    return `Sent ${new Date(subject.reply_sent_at).toLocaleString('en-GB')}`;
  }

  if (subject.from_account || subject.has_contact) {
    return 'Sent by email once you decide';
  }

  return 'No address was left';
}

export function takeItem(tenantKey: string, itemId: string): Promise<FortifyResponse> {
  return fortifyRequest('PUT', `${base(tenantKey)}/moderation/items/${itemId}/assignment`);
}

export function releaseItem(tenantKey: string, itemId: string): Promise<FortifyResponse> {
  return fortifyRequest('DELETE', `${base(tenantKey)}/moderation/items/${itemId}/assignment`);
}

export function setLifecycle(
  tenantKey: string,
  publicId: string,
  payload: { status: string; note_ne?: string; note_en?: string },
): Promise<FortifyResponse> {
  return fortifyRequest('POST', `${base(tenantKey)}/issues/${publicId}/status`, payload);
}

export function fetchAudit(tenantKey: string, options: { action?: string; before?: number | null } = {}): Promise<FortifyResponse> {
  const params = new URLSearchParams();

  if (options.action) {
    params.set('action', options.action);
  }

  if (typeof options.before === 'number') {
    params.set('before', String(options.before));
  }

  const query = params.toString();

  return fortifyRequest('GET', `${base(tenantKey)}/audit${query === '' ? '' : `?${query}`}`);
}

/**
 * What a refusal says, in the moderator's words.
 *
 * Laravel answers these as RFC 9457 problem documents, so `detail` is already
 * a sentence written for the person reading it — this prefers it over
 * anything this tier could compose, and only falls back when the shape is not
 * a problem document (a 500, a proxy error, an offline browser).
 */
export function refusalMessage(status: number, body: unknown): string {
  const problem = (body ?? {}) as { detail?: unknown; message?: unknown; title?: unknown };

  for (const candidate of [problem.detail, problem.message, problem.title]) {
    if (typeof candidate === 'string' && candidate.trim() !== '') {
      return candidate;
    }
  }

  if (status === 404) {
    return 'That item is not in this municipality.';
  }

  if (status === 403) {
    return 'Your role here does not allow that.';
  }

  return 'Something went wrong. Try again in a moment.';
}
