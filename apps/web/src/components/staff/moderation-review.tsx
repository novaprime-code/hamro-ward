'use client';

import Link from 'next/link';
import { useCallback, useEffect, useState } from 'react';

import { Alert, AlertDescription, AlertTitle } from '@workspace/ui/components/alert';
import { Badge } from '@workspace/ui/components/badge';
import { Button } from '@workspace/ui/components/button';
import { Card } from '@workspace/ui/components/card';
import { NativeSelect, NativeSelectOption } from '@workspace/ui/components/native-select';
import { Separator } from '@workspace/ui/components/separator';
import { Skeleton } from '@workspace/ui/components/skeleton';
import { Textarea } from '@workspace/ui/components/textarea';
import { PendingPhotographs } from '@/components/civic/photographs';
import { PublicNote } from '@/components/staff/public-note';
import { StaffShell } from '@/components/staff/staff-shell';
import { FormField } from '@/components/form/form-field';
import {
  blockedReason,
  type CorrectionSubject,
  type DecisionType,
  decisionLabel,
  fetchItem,
  flagReasonLabel,
  type FlagSubject,
  type IssueSubject,
  type ItemDetail,
  needsNote,
  needsReason,
  PROPOSABLE,
  type ReasonCode,
  reasonLabel,
  reasonsFor,
  refusalMessage,
  releaseItem,
  replyLabel,
  sendDecision,
  stateLabel,
  takeItem,
  waitingLabel,
} from '@/lib/moderation';
import { staffPhotographUrl } from '@/lib/photographs';

/**
 * The review screen (HW-E14-F02-T02; 09 §6, FR-MOD-01..06).
 *
 * Left: what was reported. Right: what may be done about it, and by whom.
 *
 * The screen implements none of D-002 itself. Which decisions are on offer,
 * whether this moderator is recused, and whether a second approval is needed
 * are all read from the item's own `authority` and `available_decisions`,
 * which Laravel computes from the same ModerationAuthority the state machine
 * uses. A second implementation here would be a second thing to get wrong, and
 * the one that mattered — the server's — would still be the one enforced.
 *
 * What the screen does own is honesty before the click: a disabled panel says
 * why it is disabled, rather than letting a moderator write a note and a
 * reason and then refusing them.
 */

type Load = { name: 'loading' } | { name: 'error'; message: string } | { name: 'ready'; item: ItemDetail };

export function ModerationReview({ tenantKey, itemId }: { tenantKey: string; itemId: string }) {
  return (
    <StaffShell tenantKey={tenantKey} title="Review">
      {({ me, mayDecide }) => <ReviewBody tenantKey={tenantKey} itemId={itemId} staffId={me.id} mayDecide={mayDecide} />}
    </StaffShell>
  );
}

function ReviewBody({
  tenantKey,
  itemId,
  staffId,
  mayDecide,
}: {
  tenantKey: string;
  itemId: string;
  staffId: string;
  mayDecide: boolean;
}) {
  const [load, setLoad] = useState<Load>({ name: 'loading' });
  const [notice, setNotice] = useState<string | null>(null);

  const reload = useCallback(async () => {
    const response = await fetchItem(tenantKey, itemId);

    setLoad(
      response.status === 200
        ? { name: 'ready', item: (response.body as { data: ItemDetail }).data }
        : { name: 'error', message: refusalMessage(response.status, response.body) },
    );
  }, [tenantKey, itemId]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- the state is set after an await, not synchronously; see docs/14 §7
    void reload();
  }, [reload]);

  if (load.name === 'loading') {
    return (
      <div className="space-y-3" aria-busy="true">
        <Skeleton className="h-40 w-full" />
        <Skeleton className="h-56 w-full" />
      </div>
    );
  }

  if (load.name === 'error') {
    return (
      <Alert variant="destructive">
        <AlertTitle>This item could not be opened</AlertTitle>
        <AlertDescription>
          {load.message}{' '}
          <Link href={`/moderation/${tenantKey}`} className="underline">
            Back to the queue
          </Link>
          .
        </AlertDescription>
      </Alert>
    );
  }

  const { item } = load;

  return (
    <div className="space-y-5">
      <Link href={`/moderation/${tenantKey}`} className="inline-block text-sm underline underline-offset-4">
        ← Back to the queue
      </Link>

      {notice === null ? null : (
        <Alert>
          <AlertTitle>Recorded</AlertTitle>
          <AlertDescription>{notice}</AlertDescription>
        </Alert>
      )}

      <div className="grid gap-5 lg:grid-cols-[1fr_22rem]">
        <Subject item={item} tenantKey={tenantKey} />
        <div className="space-y-5">
          <Assignment
            item={item}
            staffId={staffId}
            tenantKey={tenantKey}
            onDone={(message) => {
              setNotice(message);
              void reload();
            }}
          />
          <DecisionPanel
            item={item}
            tenantKey={tenantKey}
            mayDecide={mayDecide}
            onDecided={(message) => {
              setNotice(message);
              void reload();
            }}
          />
          {mayDecide && item.subject?.type === 'correction' && item.state === 'approved' && item.subject.can_carry_note ? (
            <PublicNote
              item={item}
              subject={item.subject}
              tenantKey={tenantKey}
              onDone={(message) => {
                setNotice(message);
                void reload();
              }}
            />
          ) : null}
          <History item={item} staffId={staffId} />
        </div>
      </div>
    </div>
  );
}

/** What was reported. Never the reporter: the API does not send one, by design. */
/*
 * `tenantKey` is here only so the photographs can be addressed: the staff
 * media route is scoped to a municipality, as every staff route is.
 */
function Subject({ item, tenantKey }: { item: ItemDetail; tenantKey: string }) {
  const subject = item.subject;

  return (
    <Card asChild className="space-y-4 p-4">
      <article>
        <div className="flex flex-wrap items-center gap-2">
          <Badge variant={item.state === 'pending' ? 'unverified' : 'neutral'}>{stateLabel(item.state, item.subject_type)}</Badge>
          {item.is_restricted ? <Badge variant="neutral">Restricted</Badge> : null}
          <span className={`text-sm ${item.overdue ? 'font-medium text-destructive' : 'text-muted-foreground'}`}>
            {waitingLabel(item)}
          </span>
        </div>

        {subject === null ? (
          <p className="text-sm text-muted-foreground">
            This item is about a <code className="font-mono">{item.subject_type}</code>, which this screen cannot show
            yet.
          </p>
        ) : subject.type === 'correction' ? (
          <Correction subject={subject} />
        ) : subject.type === 'content_flag' ? (
          <Flags subject={subject} tenantKey={tenantKey} />
        ) : (
          <Report subject={subject} tenantKey={tenantKey} />
        )}
      </article>
    </Card>
  );
}

/** A citizen's report, as a moderator reads it. */
function Report({ subject, tenantKey }: { subject: IssueSubject; tenantKey: string }) {
  return (
    <>
      <div>
        <h2 className="font-display text-[20px] font-bold">{subject.title}</h2>
        <p className="text-sm text-muted-foreground">
          <code className="font-mono">{subject.public_id}</code> ·{' '}
          {subject.category.label.ne ?? subject.category.label.en ?? subject.category.key}
          {subject.ward?.number === null || subject.ward === null ? null : ` · Ward ${subject.ward.number}`}
        </p>
      </div>

      {/* First, because it is why this report is back (HW-E15-F02-T03). */}
      {subject.appeal === null || subject.appeal === undefined ? null : (
        <Alert>
          <AlertTitle>The reporter appealed the refusal</AlertTitle>
          <AlertDescription>
            <p className="whitespace-pre-wrap break-words">{subject.appeal.message}</p>
            <p className="text-muted-foreground">{new Date(subject.appeal.submitted_at).toLocaleString('en-GB')}</p>
          </AlertDescription>
        </Alert>
      )}

      <p className="whitespace-pre-wrap">{subject.description}</p>

      <dl className="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
        <Field label="Submitted" value={new Date(subject.submitted_at).toLocaleString('en-GB')} />
        <Field label="Language" value={subject.language} />
        <Field label="Lifecycle" value={subject.lifecycle_status.replaceAll('_', ' ')} />
        <Field label="Seen by others" value={String(subject.confirmations_count)} />
        <Field
          label="Location"
          value={subject.location.text ?? (subject.location.precision === 'none' ? 'Not given' : subject.location.precision)}
        />
      </dl>

      {/*
        The photographs (09 §6; HW-E12). Served by a staff route that
        re-checks this moderator's membership on every request, rather
        than linked — a link would keep working after they lost it, and
        after the report was rejected.

        Every photograph, the unprocessed and the failed included: a
        decision made from a gallery that is quietly short is a
        decision made on the wrong report.
      */}
      {subject.photographs.length > 0 && (
        <div className="space-y-2">
          <h3 className="text-sm font-medium text-muted-foreground">Photographs</h3>
          <PendingPhotographs
            photographs={subject.photographs}
            copy={{
              alt: 'A photograph sent with this report',
              processing: 'Processing',
              failed: 'Could not be read',
            }}
            urlFor={(mediaId) => staffPhotographUrl(tenantKey, mediaId, 'lg')}
          />
        </div>
      )}
    </>
  );
}

/**
 * Readers' objections, and the report they are about (HW-E11-F03-T02).
 *
 * Objections first, because they are the question; the report in full after
 * them, because it is the evidence, and a moderator who had to go and find it
 * would rule on the objection alone.
 */
function Flags({ subject, tenantKey }: { subject: FlagSubject; tenantKey: string }) {
  return (
    <>
      <div className="space-y-2">
        <h2 className="font-display text-[20px] font-bold">
          {subject.total === 1 ? 'A reader flagged this report' : `${subject.total} readers flagged this report`}
        </h2>
        <ul className="space-y-2 text-sm">
          {subject.flags.map((flag) => (
            <li key={flag.id} className="rounded-control border border-border bg-muted p-3">
              <p className="font-medium">{flagReasonLabel(flag.reason)}</p>
              {flag.details === null ? null : <p className="whitespace-pre-wrap break-words">{flag.details}</p>}
              <p className="text-muted-foreground">{new Date(flag.submitted_at).toLocaleString('en-GB')}</p>
            </li>
          ))}
        </ul>
        {subject.total > subject.flags.length ? (
          <p className="text-sm text-muted-foreground">Showing the newest {subject.flags.length}.</p>
        ) : null}
      </div>

      {subject.report === null ? null : (
        <>
          <Separator />
          <p className="text-sm text-muted-foreground">
            {subject.report.moderation_state === 'approved'
              ? 'This report is public now, and stays public unless you uphold the flag.'
              : 'This report is no longer public.'}
          </p>
          <Report subject={subject.report} tenantKey={tenantKey} />
        </>
      )}
    </>
  );
}

/**
 * A correction, as a moderator reads it (`HW-E15-F02-T01`; FR-COR-02).
 *
 * The page and the record are shown as two separate facts because they are
 * two separate facts: the page is where the reader was standing, and the
 * record is what the server made of that. A correction whose page resolved
 * to no record is one to read more carefully rather than less — it is either
 * about a page that holds no record at all (About, the privacy notice) or
 * about one the server could not place.
 *
 * The suggested source is a link a moderator will click, and it goes
 * wherever the reader said. `rel="noreferrer"` so the destination is not
 * told which municipality's queue sent them, and `nofollow` because a
 * moderation screen is not an endorsement.
 */
function Correction({ subject }: { subject: CorrectionSubject }) {
  return (
    <>
      <div>
        <h2 className="font-display text-[20px] font-bold">Correction</h2>
        <p className="text-sm text-muted-foreground">
          <code className="font-mono">{subject.public_id}</code>
          {subject.ward?.number === null || subject.ward === null ? null : ` · Ward ${subject.ward.number}`}
        </p>
      </div>

      <p className="whitespace-pre-wrap">{subject.message}</p>

      <dl className="grid gap-y-1 text-sm">
        <Field label="Sent" value={new Date(subject.submitted_at).toLocaleString('en-GB')} />
        <Field label="About the page" value={subject.page_url} />
        <Field
          label="Record"
          value={subject.subject === null ? 'None — the page names no record' : subject.subject.type}
        />
        <Field label="Reply to sender" value={replyLabel(subject)} />
      </dl>

      {subject.suggested_source_url === null ? null : (
        <div className="space-y-1">
          <h3 className="text-sm font-medium text-muted-foreground">Where it says otherwise</h3>
          <a
            href={subject.suggested_source_url}
            target="_blank"
            rel="noreferrer nofollow"
            className="break-all text-sm underline underline-offset-4"
          >
            {subject.suggested_source_url}
          </a>
        </div>
      )}

      {subject.resolution_note === null ? null : (
        <div className="space-y-1">
          <h3 className="text-sm font-medium text-muted-foreground">Note from an earlier decision</h3>
          <p className="whitespace-pre-wrap text-sm">{subject.resolution_note}</p>
        </div>
      )}
    </>
  );
}

function Field({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex gap-2">
      <dt className="shrink-0 text-muted-foreground">{label}</dt>
      {/* A page's address is one long word. */}
      <dd className="min-w-0 break-words">{value}</dd>
    </div>
  );
}

/** Taking an item is how a moderator says "I am on this one". */
function Assignment({
  item,
  staffId,
  tenantKey,
  onDone,
}: {
  item: ItemDetail;
  staffId: string;
  tenantKey: string;
  onDone: (message: string) => void;
}) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const mine = item.assigned_to === staffId;

  const act = async (what: 'take' | 'release') => {
    setBusy(true);
    setError(null);

    const response = await (what === 'take' ? takeItem(tenantKey, item.id) : releaseItem(tenantKey, item.id));

    setBusy(false);

    if (response.status >= 400) {
      setError(refusalMessage(response.status, response.body));

      return;
    }

    onDone(what === 'take' ? 'This item is yours.' : 'This item is back in the queue.');
  };

  return (
    <Card asChild className="space-y-2 p-4">
      <section>
        <h2 className="font-semibold">Assignment</h2>
        <p className="text-sm text-muted-foreground">
          {item.assigned_to === null ? 'Nobody has taken this.' : mine ? 'You have taken this.' : 'Another moderator has taken this.'}
        </p>
        {error === null ? null : <p className="text-sm text-destructive">{error}</p>}
        <Button
          type="button"
          variant="outline"
          disabled={busy}
          onClick={() => void act(item.assigned_to === null ? 'take' : 'release')}
        >
          {item.assigned_to === null ? 'Take this item' : mine ? 'Put it back' : 'Release it'}
        </Button>
      </section>
    </Card>
  );
}

/**
 * The decision panel.
 *
 * Keyboard shortcuts A / R / N are in the spec for desktop. They are bound on
 * the window rather than on the buttons so they work wherever the eye is, and
 * ignored while a field has focus — a moderator typing "An awful lot of rubbish"
 * into the note must not approve the item on the first letter.
 */
function DecisionPanel({
  item,
  tenantKey,
  mayDecide,
  onDecided,
}: {
  item: ItemDetail;
  tenantKey: string;
  mayDecide: boolean;
  onDecided: (message: string) => void;
}) {
  const [decision, setDecision] = useState<DecisionType | null>(null);
  const [proposes, setProposes] = useState<DecisionType | null>(null);
  const [reason, setReason] = useState<ReasonCode | null>(null);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const available = item.available_decisions;
  const blocked = blockedReason(item.authority);

  const choose = useCallback(
    (next: DecisionType) => {
      if (!available.includes(next)) {
        return;
      }

      setDecision(next);
      setError(null);
      setReason(null);
      setProposes(next === 'request_second_approval' ? 'approve' : null);
    },
    [available],
  );

  useEffect(() => {
    const shortcuts: Record<string, DecisionType> = { a: 'approve', r: 'reject', n: 'needs_review' };

    const onKey = (event: KeyboardEvent) => {
      const target = event.target as HTMLElement | null;
      const typing = target !== null && ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName);

      if (typing || event.metaKey || event.ctrlKey || event.altKey) {
        return;
      }

      const wanted = shortcuts[event.key.toLowerCase()];

      if (wanted !== undefined) {
        choose(wanted);
      }
    };

    window.addEventListener('keydown', onKey);

    return () => window.removeEventListener('keydown', onKey);
  }, [choose]);

  if (!mayDecide) {
    return (
      <Card asChild className="p-4">
        <section>
          <h2 className="font-semibold">Decision</h2>
          <p className="text-sm text-muted-foreground">
            Your role here does not include moderation, so this item is read-only for you.
          </p>
        </section>
      </Card>
    );
  }

  const reasonRequired = decision !== null && needsReason(decision, proposes);
  const noteRequired = reasonRequired && needsNote(reason);
  const ready =
    decision !== null && (!reasonRequired || reason !== null) && (!noteRequired || note.trim().length > 0) && !busy;

  const submit = async () => {
    if (decision === null) {
      return;
    }

    setBusy(true);
    setError(null);

    const response = await sendDecision(tenantKey, item.id, { decision, proposes, reason_code: reason, note });

    setBusy(false);

    if (response.status >= 400) {
      setError(refusalMessage(response.status, response.body));

      return;
    }

    setDecision(null);
    setReason(null);
    setNote('');
    onDecided(`${decisionLabel(decision, item.subject_type)} recorded.`);
  };

  return (
    <Card asChild className="space-y-3 p-4">
      <section>
        <h2 className="font-semibold">Decision</h2>

        {item.authority.awaiting_confirmation && item.authority.proposed !== null ? (
          <Alert>
            <AlertTitle>Second approval needed</AlertTitle>
            <AlertDescription>
              A moderator has proposed: <strong>{decisionLabel(item.authority.proposed, item.subject_type)}</strong>.
            </AlertDescription>
          </Alert>
        ) : null}

        {blocked === null ? null : (
          <Alert variant={item.authority.recused ? 'destructive' : 'default'}>
            <AlertTitle>{item.authority.recused ? 'You cannot act on this item' : 'Before you decide'}</AlertTitle>
            <AlertDescription>{blocked}</AlertDescription>
          </Alert>
        )}

        {available.length === 0 ? (
          <p className="text-sm text-muted-foreground">There is nothing for you to decide here.</p>
        ) : (
          <>
            <div className="flex flex-wrap gap-2">
              {available.map((option) => (
                <Button
                  key={option}
                  type="button"
                  variant={decision === option ? 'default' : 'outline'}
                  aria-pressed={decision === option}
                  // Wraps, as Record below does: "Propose, for a colleague to
                  // confirm" is wider than the panel, and than a small phone.
                  className="h-auto min-h-11 max-w-full whitespace-normal"
                  onClick={() => choose(option)}
                >
                  {decisionLabel(option, item.subject_type)}
                  {option === 'approve' || option === 'reject' || option === 'needs_review' ? (
                    <kbd className="ml-1.5 hidden text-xs opacity-60 sm:inline">
                      {option === 'approve' ? 'A' : option === 'reject' ? 'R' : 'N'}
                    </kbd>
                  ) : null}
                </Button>
              ))}
            </div>

            {decision === 'request_second_approval' ? (
              <FormField label="What are you proposing?" htmlFor="proposes">
                <NativeSelect
                  id="proposes"
                  value={proposes ?? 'approve'}
                  onChange={(event) => {
                    setProposes(event.target.value as DecisionType);
                    setReason(null);
                  }}
                >
                  {PROPOSABLE.map((option) => (
                    <NativeSelectOption key={option} value={option}>
                      {decisionLabel(option, item.subject_type)}
                    </NativeSelectOption>
                  ))}
                </NativeSelect>
              </FormField>
            ) : null}

            {reasonRequired ? (
              <FormField label="Reason (required)" htmlFor="reason">
                <NativeSelect
                  id="reason"
                  value={reason ?? ''}
                  onChange={(event) => setReason((event.target.value || null) as ReasonCode | null)}
                >
                  <NativeSelectOption value="">Choose a reason…</NativeSelectOption>
                  {reasonsFor(item.subject_type).map((code) => (
                    <NativeSelectOption key={code} value={code}>
                      {reasonLabel(code)}
                    </NativeSelectOption>
                  ))}
                </NativeSelect>
              </FormField>
            ) : null}

            {decision === null ? null : (
              <FormField label={`Note ${noteRequired ? '(required)' : '(optional)'} — kept in the decision log, never shown publicly`} htmlFor="note">
                <Textarea
                  id="note"
                  className="min-h-20"
                  maxLength={2000}
                  value={note}
                  onChange={(event) => setNote(event.target.value)}
                />
              </FormField>
            )}

            {error === null ? null : <p className="text-sm text-destructive">{error}</p>}

            <Button
              type="button"
              className="h-auto min-h-11 max-w-full whitespace-normal"
              disabled={!ready}
              onClick={() => void submit()}
            >
              {busy ? 'Recording…' : decision === null ? 'Choose a decision' : `Record: ${decisionLabel(decision, item.subject_type)}`}
            </Button>
          </>
        )}
      </section>
    </Card>
  );
}

/** Every decision ever taken on this item, newest first. Append-only, like the table. */
function History({ item, staffId }: { item: ItemDetail; staffId: string }) {
  if (item.decisions.length === 0) {
    return null;
  }

  return (
    <Card asChild className="space-y-2 p-4">
      <section>
        <h2 className="font-semibold">Decisions so far</h2>
        <ol className="space-y-3 text-sm">
          {[...item.decisions].reverse().map((entry, index) => (
            <li key={entry.id}>
              {index === 0 ? null : <Separator className="mb-3" />}
              <p>
                <strong>{decisionLabel(entry.decision, item.subject_type)}</strong>
                {entry.proposes === null ? null : <> — {decisionLabel(entry.proposes, item.subject_type)}</>}
                {entry.actor_staff_id === staffId ? ' · by you' : ''}
              </p>
              <p className="text-muted-foreground">
                {new Date(entry.created_at).toLocaleString('en-GB')}
                {entry.reason_code === null ? null : ` · ${reasonLabel(entry.reason_code)}`}
              </p>
              {entry.note === null || entry.note === '' ? null : <p className="whitespace-pre-wrap">{entry.note}</p>}
            </li>
          ))}
        </ol>
      </section>
    </Card>
  );
}
