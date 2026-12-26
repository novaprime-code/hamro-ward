'use client';

import { useCallback, useEffect, useState } from 'react';

import { Alert, AlertDescription, AlertTitle } from '@workspace/ui/components/alert';
import { Button } from '@workspace/ui/components/button';
import { Card } from '@workspace/ui/components/card';
import { Input } from '@workspace/ui/components/input';
import { Skeleton } from '@workspace/ui/components/skeleton';
import { StaffShell } from '@/components/staff/staff-shell';
import { FormField } from '@/components/form/form-field';
import { type AuditRow, fetchAudit, refusalMessage } from '@/lib/moderation';

/**
 * The municipality's audit log (HW-E14-F02-T03; 09 §6, FR-AUD-01).
 *
 * Read-only, newest first, and readable by every staff role — a viewer who can
 * see what was done is part of what makes the trail worth keeping. Paged by
 * cursor rather than by page number because the table is append-only and
 * grows while it is being read: an offset would show the same row twice.
 *
 * What the rows show is deliberately narrow. The API sends the recorded
 * `changes` object, which by construction never holds the content of a note,
 * an email or a declaration — only that one existed (docs/05 §9.1). This screen
 * shows those keys as they are rather than prettifying them, so that what a
 * moderator reads here is what an auditor would read from the table.
 */

type Load =
  | { name: 'loading' }
  | { name: 'error'; message: string }
  | { name: 'ready'; rows: AuditRow[]; hasMore: boolean; nextBefore: number | null };

export function AuditLog({ tenantKey }: { tenantKey: string }) {
  return (
    <StaffShell tenantKey={tenantKey} title="Audit log">
      {() => <AuditBody tenantKey={tenantKey} />}
    </StaffShell>
  );
}

function AuditBody({ tenantKey }: { tenantKey: string }) {
  const [action, setAction] = useState('');
  const [pages, setPages] = useState<AuditRow[][]>([]);
  const [load, setLoad] = useState<Load>({ name: 'loading' });

  const read = useCallback(
    async (before: number | null, append: boolean) => {
      setLoad({ name: 'loading' });

      const response = await fetchAudit(tenantKey, { action: action.trim() || undefined, before });

      if (response.status !== 200) {
        setLoad({ name: 'error', message: refusalMessage(response.status, response.body) });

        return;
      }

      const body = response.body as {
        data: AuditRow[];
        meta: { has_more: boolean; next_before: number | null };
      };

      setPages((current) => (append ? [...current, body.data] : [body.data]));
      setLoad({ name: 'ready', rows: body.data, hasMore: body.meta.has_more, nextBefore: body.meta.next_before });
    },
    [tenantKey, action],
  );

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- the state is set after an await, not synchronously; see docs/14 §7
    void read(null, false);
  }, [read]);

  const rows = pages.flat();

  return (
    <div className="space-y-4">
      <div className="sm:max-w-sm">
        <FormField label="Filter by action (e.g. moderation.item.decided)" htmlFor="audit-action">
          <Input
            id="audit-action"
            // The API refuses an action longer than this, so the field does too.
            maxLength={60}
            value={action}
            placeholder="any action"
            onChange={(event) => setAction(event.target.value)}
          />
        </FormField>
      </div>

      {load.name === 'error' ? (
        <Alert variant="destructive">
          <AlertTitle>The audit log could not be loaded</AlertTitle>
          <AlertDescription>{load.message}</AlertDescription>
        </Alert>
      ) : null}

      {rows.length === 0 && load.name === 'ready' ? (
        <p className="rounded-control border border-dashed border-border p-6 text-center text-sm text-muted-foreground">
          Nothing recorded under that action.
        </p>
      ) : null}

      {rows.length === 0 ? null : (
        <>
          {/* A table on a desktop, stacked rows on a phone (09 §6). */}
          <ul className="space-y-2" aria-label="Audit events">
            {rows.map((row) => (
              <Card asChild key={row.id} className="p-3 text-sm">
                <li>
                  <div className="flex flex-wrap items-baseline justify-between gap-2">
                    <code className="font-mono font-medium">{row.action}</code>
                    <span className="text-muted-foreground">
                      {row.occurred_at === null ? 'unknown time' : new Date(row.occurred_at).toLocaleString('en-GB')}
                    </span>
                  </div>
                  <p className="text-muted-foreground">
                    {row.actor_type}
                    {row.actor_id === null ? '' : ` ${row.actor_id.slice(0, 8)}`}
                    {row.subject_type === null ? '' : ` → ${row.subject_type}`}
                    {row.subject_id === null ? '' : ` ${row.subject_id.slice(0, 8)}`}
                  </p>
                  {row.changes === null || Object.keys(row.changes).length === 0 ? null : (
                    <pre className="mt-1 overflow-x-auto rounded-control bg-muted p-2 font-mono text-xs">
                      {JSON.stringify(row.changes, null, 2)}
                    </pre>
                  )}
                </li>
              </Card>
            ))}
          </ul>

          {load.name === 'ready' && load.hasMore ? (
            <Button type="button" variant="outline" onClick={() => void read(load.nextBefore, true)}>
              Load older events
            </Button>
          ) : (
            <p className="text-sm text-muted-foreground">That is the whole trail for this filter.</p>
          )}
        </>
      )}

      {load.name === 'loading' ? (
        <div className="space-y-2" aria-busy="true">
          <Skeleton className="h-14 w-full" />
          <Skeleton className="h-14 w-full" />
        </div>
      ) : null}
    </div>
  );
}
