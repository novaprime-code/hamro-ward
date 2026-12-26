'use client';

import Link from 'next/link';
import { useCallback, useEffect, useState } from 'react';

import { StaffShell } from '@/components/staff/staff-shell';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import {
  answerAlert,
  fetchQueue,
  type ModerationState,
  type Queue,
  type QueueFilters,
  type QueueRow,
  type QueueSummary,
  refusalMessage,
  stateLabel,
  type VelocityAlert,
  waitingLabel,
} from '@/lib/moderation';

/**
 * The moderation queue (HW-E14-F02-T01; 09 §6, FR-MOD-05).
 *
 * Rows carry age, ward, state, whether the item is restricted and who holds
 * it. Everything a row shows comes from the API: the server computes age and
 * overdueness because only the server knows what "now" is, and only the server
 * knows the target time for a queue.
 *
 * Colour is never the only signal (project instructions §3): overdue is a word
 * and an icon as well as a colour, so it survives a monochrome screen and a
 * colour-blind reader.
 */

const OPEN_STATES: ModerationState[] = ['pending', 'needs_review', 'flagged'];

/**
 * What a row says when its subject could not be read — a subject this
 * deployment does not know, or one deleted between the page and the render.
 * The row still appears and still says what kind of thing it is.
 */
const SUBJECT_WORDS: Record<string, string> = {
  issue: 'Reported issue',
  correction: 'Correction',
  content_flag: 'Flagged content',
  promise_evidence: 'Promise evidence',
};

type Load =
  | { name: 'loading' }
  | { name: 'error'; message: string }
  | {
      name: 'ready';
      rows: QueueRow[];
      summary: QueueSummary;
      alerts: VelocityAlert[];
      page: number;
      perPage: number;
      total: number;
    };

export function ModerationQueue({ tenantKey }: { tenantKey: string }) {
  return (
    <StaffShell tenantKey={tenantKey} title="Queue">
      {() => <QueueBody tenantKey={tenantKey} />}
    </StaffShell>
  );
}

function QueueBody({ tenantKey }: { tenantKey: string }) {
  const [filters, setFilters] = useState<QueueFilters>({ state: OPEN_STATES, assignment: 'any', page: 1 });
  const [load, setLoad] = useState<Load>({ name: 'loading' });

  const reload = useCallback(
    async (next: QueueFilters) => {
      setLoad({ name: 'loading' });

      const response = await fetchQueue(tenantKey, next);

      if (response.status !== 200) {
        setLoad({ name: 'error', message: refusalMessage(response.status, response.body) });

        return;
      }

      const body = response.body as {
        data: QueueRow[];
        meta: {
          page: number;
          per_page: number;
          total: number;
          summary: QueueSummary;
          velocity_alerts?: VelocityAlert[];
        };
      };

      setLoad({
        name: 'ready',
        rows: body.data,
        summary: body.meta.summary,
        alerts: body.meta.velocity_alerts ?? [],
        page: body.meta.page,
        perPage: body.meta.per_page,
        total: body.meta.total,
      });
    },
    [tenantKey],
  );

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- the state is set after an await, not synchronously; see docs/14 §7
    void reload(filters);
  }, [filters, reload]);

  /** Any filter change starts again at page one: page 3 of a new filter is a lie. */
  const apply = (change: Partial<QueueFilters>) => setFilters((current) => ({ ...current, ...change, page: 1 }));

  return (
    <div className="space-y-5">
      {load.name === 'ready' && load.alerts.length > 0 ? (
        <Alerts alerts={load.alerts} tenantKey={tenantKey} onAnswered={() => void reload(filters)} />
      ) : null}

      <Queues queue={filters.queue} onChange={(queue) => apply({ queue })} />

      {load.name === 'ready' ? <Summary summary={load.summary} /> : null}

      <Filters filters={filters} onChange={apply} />

      {load.name === 'loading' ? (
        <div className="space-y-2" aria-busy="true">
          <Skeleton className="h-16 w-full" />
          <Skeleton className="h-16 w-full" />
          <Skeleton className="h-16 w-full" />
        </div>
      ) : null}

      {load.name === 'error' ? (
        <Alert variant="destructive">
          <AlertTitle>The queue could not be loaded</AlertTitle>
          <AlertDescription>{load.message}</AlertDescription>
        </Alert>
      ) : null}

      {load.name === 'ready' ? (
        load.rows.length === 0 ? (
          <p className="rounded-control border border-dashed border-border p-6 text-center text-sm text-muted-foreground">
            Nothing here. Either the queue is clear or no item matches these filters.
          </p>
        ) : (
          <>
            <ul className="space-y-2" aria-label="Items awaiting moderation">
              {load.rows.map((row) => (
                <li key={row.id}>
                  <Row row={row} tenantKey={tenantKey} />
                </li>
              ))}
            </ul>
            <Pager
              page={load.page}
              perPage={load.perPage}
              total={load.total}
              onPage={(page) => setFilters((current) => ({ ...current, page }))}
            />
          </>
        )
      ) : null}
    </div>
  );
}

/**
 * The brigading alerts, above everything (`HW-E14-F05-T01`; FR-MOD-06,
 * docs/12 §16).
 *
 * Above the tabs and above the figures, because this is the one thing on the
 * screen that nobody came looking for. A moderator opens the queue to work
 * through reports; "ward 4 has taken eleven reports from nine senders in six
 * hours" is the thing they would not have thought to ask.
 *
 * It says what happened in numbers and leaves the conclusion open. A jump is
 * not proof of a campaign — a burst water main looks identical from here —
 * so the two answers are "I have looked at this" and "this is normal for
 * this ward", and neither of them decides anything about a report. The
 * reports are in the list below, to be judged one at a time as ever.
 *
 * The escalation, if it is a campaign, is the municipality's kill switch in
 * Settings. Deliberately not a button here: pausing a municipality's
 * submissions is an act with a reason and a confirmation behind it.
 */
function Alerts({
  alerts,
  tenantKey,
  onAnswered,
}: {
  alerts: VelocityAlert[];
  tenantKey: string;
  onAnswered: () => void;
}) {
  const [busy, setBusy] = useState<string | null>(null);

  function answer(alert: VelocityAlert, state: 'acknowledged' | 'dismissed') {
    setBusy(alert.id);

    void (async () => {
      const response = await answerAlert(tenantKey, alert.id, { state });

      setBusy(null);

      // Either way the list is reloaded: an answered alert leaves the banner,
      // and a refusal is shown by the queue's own error path rather than
      // guessed at here.
      if (response.status === 200) {
        onAnswered();
      }
    })();
  }

  return (
    <div className="space-y-2">
      {alerts.map((alert) => (
        <Alert key={alert.id} variant="destructive">
          <AlertTitle>
            {alert.ward_number === null ? 'A ward' : `Ward ${alert.ward_number}`} is taking reports much faster than
            usual
          </AlertTitle>
          <AlertDescription className="space-y-2">
            <p>
              {alert.reports} reports from {alert.distinct_reporters} different senders in the last{' '}
              {windowHours(alert)} hours — about {alert.multiple.toFixed(1)}× this ward&rsquo;s own recent average of{' '}
              {alert.baseline_per_hour.toFixed(2)} an hour.
            </p>
            <p>
              This may be a coordinated run of reports, or it may be one real problem that many neighbours noticed.
              Read them below before deciding. To pause this municipality&rsquo;s submissions entirely, use the kill
              switch in Settings.
            </p>
            <div className="flex flex-wrap gap-2">
              <Button
                type="button"
                variant="outline"
                disabled={busy === alert.id}
                onClick={() => answer(alert, 'acknowledged')}
              >
                I am dealing with this
              </Button>
              <Button
                type="button"
                variant="outline"
                disabled={busy === alert.id}
                onClick={() => answer(alert, 'dismissed')}
              >
                Normal for this ward
              </Button>
            </div>
          </AlertDescription>
        </Alert>
      ))}
    </div>
  );
}

/** How long the window an alert measured actually was, in whole hours. */
function windowHours(alert: VelocityAlert): number {
  if (alert.window_started_at === null || alert.window_ended_at === null) {
    return 0;
  }

  const ms = new Date(alert.window_ended_at).getTime() - new Date(alert.window_started_at).getTime();

  return Math.max(1, Math.round(ms / 3_600_000));
}

/**
 * The queues, as tabs (09 §6; `HW-E15-F02-T01`).
 *
 * "Everything" is first and is the default, because a municipality is two
 * people and a queue each is how one of them goes unread. The tabs are for
 * working one kind at a time, not for splitting the work up.
 *
 * Flags and promise evidence are not offered: nothing creates either yet, so
 * a tab for them would be a tab that is always empty — which teaches a
 * moderator that empty means nothing to do rather than nothing built.
 *
 * Buttons rather than links: the queue is one client screen with filter
 * state, and a tab that navigated would throw away the ward and state a
 * moderator had set.
 *
 * `aria-pressed` on a group rather than `role="tab"` on a tablist, though
 * these look like tabs. A tab promises a `tabpanel` it controls and a roving
 * tabindex to move between them; this list controls a filter, and the rows
 * below are the same list either way. Claiming the role without the panel
 * tells a screen-reader user to look for something that is not there — and
 * the staff screens sit behind a sign-in, so the accessibility gate cannot
 * catch that for us.
 */
function Queues({ queue, onChange }: { queue: Queue | undefined; onChange: (queue: Queue | undefined) => void }) {
  const tabs: { label: string; value: Queue | undefined }[] = [
    { label: 'Everything', value: undefined },
    { label: 'Reports', value: 'issues' },
    { label: 'Corrections', value: 'corrections' },
  ];

  return (
    <div role="group" aria-label="Queue" className="flex flex-wrap gap-2">
      {tabs.map((tab) => {
        const current = tab.value === queue;

        return (
          <button
            key={tab.label}
            type="button"
            aria-pressed={current}
            onClick={() => onChange(tab.value)}
            className={`rounded-control border px-3 py-1.5 text-sm ${
              current
                ? 'border-primary bg-primary text-primary-foreground font-medium'
                : 'border-border bg-card text-foreground hover:border-primary/60'
            }`}
          >
            {tab.label}
          </button>
        );
      })}
    </div>
  );
}

/** Three figures a moderator acts on: how much is open, how much is late, how much is stuck. */
function Summary({ summary }: { summary: QueueSummary }) {
  return (
    <dl className="grid grid-cols-3 gap-3 text-sm">
      {[
        { label: 'Open', value: summary.open },
        { label: 'Past target', value: summary.overdue },
        { label: 'Awaiting confirmation', value: summary.awaiting_confirmation },
      ].map((figure) => (
        <Card key={figure.label} className="p-3">
          <dt className="text-muted-foreground">{figure.label}</dt>
          <dd className="font-display text-[22px] font-bold">{figure.value}</dd>
        </Card>
      ))}
    </dl>
  );
}

function Filters({ filters, onChange }: { filters: QueueFilters; onChange: (change: Partial<QueueFilters>) => void }) {
  const [ward, setWard] = useState('');

  return (
    <Card className="flex flex-wrap items-end gap-3 p-3 text-sm">
      <label className="flex flex-col gap-1">
        <span className="text-muted-foreground">State</span>
        <select
          className="rounded-control border border-border bg-background px-2 py-1"
          value={filters.state?.length === 1 ? filters.state[0] : 'open'}
          onChange={(event) =>
            onChange({ state: event.target.value === 'open' ? OPEN_STATES : [event.target.value as ModerationState] })
          }
        >
          <option value="open">Open</option>
          {(['pending', 'needs_review', 'flagged', 'approved', 'rejected', 'archived'] as ModerationState[]).map((state) => (
            <option key={state} value={state}>
              {stateLabel(state)}
            </option>
          ))}
        </select>
      </label>

      <label className="flex flex-col gap-1">
        <span className="text-muted-foreground">Assigned</span>
        <select
          className="rounded-control border border-border bg-background px-2 py-1"
          value={filters.assignment ?? 'any'}
          onChange={(event) => onChange({ assignment: event.target.value as QueueFilters['assignment'] })}
        >
          <option value="any">Anyone</option>
          <option value="me">Me</option>
          <option value="unassigned">Nobody</option>
        </select>
      </label>

      <label className="flex flex-col gap-1">
        <span className="text-muted-foreground">Ward</span>
        <input
          className="w-20 rounded-control border border-border bg-background px-2 py-1"
          inputMode="numeric"
          value={ward}
          placeholder="any"
          onChange={(event) => {
            const value = event.target.value.replace(/\D/g, '');

            setWard(value);
            onChange({ ward: value === '' ? null : Number(value) });
          }}
        />
      </label>

      <label className="flex items-center gap-2">
        <input
          type="checkbox"
          checked={filters.overdue === true}
          onChange={(event) => onChange({ overdue: event.target.checked })}
        />
        <span>Past target only</span>
      </label>
    </Card>
  );
}

function Row({ row, tenantKey }: { row: QueueRow; tenantKey: string }) {
  return (
    <Card asChild className="space-y-1.5 p-3 hover:border-primary/60">
      <Link href={`/moderation/${tenantKey}/items/${row.id}`}>
        <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1">
          <span className="font-medium">{row.title ?? SUBJECT_WORDS[row.subject_type] ?? row.subject_type}</span>
          <span className={`ml-auto text-sm ${row.overdue ? 'font-medium text-destructive' : 'text-muted-foreground'}`}>
            {row.overdue ? <AlertIcon /> : null}
            {waitingLabel(row)}
          </span>
        </div>

        <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-muted-foreground">
          {row.ward_number === null ? null : <span>Ward {row.ward_number}</span>}
          {row.category === null ? null : <span>{row.category}</span>}

          <Badge variant={row.state === 'pending' ? 'unverified' : 'neutral'}>{stateLabel(row.state)}</Badge>

          {row.is_restricted ? (
            <Badge variant="neutral" title="Needs a second approval">
              <LockIcon /> Restricted
            </Badge>
          ) : null}

          {row.assigned_to === null ? null : <Badge variant="neutral">Assigned</Badge>}
        </div>
      </Link>
    </Card>
  );
}

function Pager({
  page,
  perPage,
  total,
  onPage,
}: {
  page: number;
  perPage: number;
  total: number;
  onPage: (page: number) => void;
}) {
  const pages = Math.max(1, Math.ceil(total / perPage));

  if (pages === 1) {
    return <p className="text-sm text-muted-foreground">{total} items.</p>;
  }

  return (
    <div className="flex items-center justify-between gap-3 text-sm">
      <Button type="button" variant="outline" disabled={page <= 1} onClick={() => onPage(page - 1)}>
        Previous
      </Button>
      <span className="text-muted-foreground">
        Page {page} of {pages} · {total} items
      </span>
      <Button type="button" variant="outline" disabled={page >= pages} onClick={() => onPage(page + 1)}>
        Next
      </Button>
    </div>
  );
}

/* Icons are inline so that colour is never the only signal (NFR-ACC-01). */

function AlertIcon() {
  return (
    <svg aria-hidden="true" viewBox="0 0 16 16" className="mr-1 inline size-3.5" fill="currentColor">
      <path d="M8 1.5 15 14H1L8 1.5Zm0 4.25a.75.75 0 0 0-.75.75v2.5a.75.75 0 0 0 1.5 0v-2.5A.75.75 0 0 0 8 5.75Zm0 5a.9.9 0 1 0 0 1.8.9.9 0 0 0 0-1.8Z" />
    </svg>
  );
}

function LockIcon() {
  return (
    <svg aria-hidden="true" viewBox="0 0 16 16" className="size-3.5" fill="currentColor">
      <path d="M8 1a3 3 0 0 0-3 3v2H4.5A1.5 1.5 0 0 0 3 7.5v6A1.5 1.5 0 0 0 4.5 15h7a1.5 1.5 0 0 0 1.5-1.5v-6A1.5 1.5 0 0 0 11.5 6H11V4a3 3 0 0 0-3-3Zm1.5 5h-3V4a1.5 1.5 0 0 1 3 0v2Z" />
    </svg>
  );
}
