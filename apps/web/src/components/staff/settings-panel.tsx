'use client';

import { useCallback, useEffect, useState } from 'react';

import { Alert, AlertDescription, AlertTitle } from '@workspace/ui/components/alert';
import { Badge } from '@workspace/ui/components/badge';
import { Button } from '@workspace/ui/components/button';
import { Card, CardContent } from '@workspace/ui/components/card';
import { Input } from '@workspace/ui/components/input';
import { Skeleton } from '@workspace/ui/components/skeleton';
import { StaffShell } from '@/components/staff/staff-shell';
import { FormField } from '@/components/form/form-field';
import { ensureCsrfCookie, type StaffMe } from '@/lib/staff-auth';
import {
  changePlatformSetting,
  changeTenantSetting,
  effectOf,
  fetchPlatformSettings,
  fetchTenantSettings,
  type PlatformSetting,
  readSettings,
  reasonProblem,
  shapeOf,
  type TenantSetting,
  valueLabel,
} from '@/lib/staff-settings';

/**
 * The settings screen (HW-E30-F02-T04; 09 §6, 12 §12.4).
 *
 * Two of them, really, and the difference is the point: `/settings` is the
 * platform default — what applies wherever nobody has decided otherwise —
 * and `/settings/{tenant}` is one municipality's override. A screen that
 * showed one number per setting could not tell an operator which of the two
 * they were about to change, which is the mistake this screen exists to
 * prevent.
 *
 * Every change passes through the confirmation panel below, which states the
 * exact effect in words and takes a reason. Both are enforced by the API as
 * well; neither is here for decoration.
 *
 * Reading is open to any role with a membership — a moderator seeing that
 * reporting is paused can explain their own empty queue — and changing is
 * the operator admin's. The screen hides the controls it cannot use rather
 * than offering a button that answers 403.
 */

type Pending = { key: string; value: unknown; scope: 'platform' | 'tenant' };

export function SettingsPanel({ tenantKey }: { tenantKey: string | null }) {
  return (
    <StaffShell tenantKey={tenantKey} title="Settings">
      {({ me }) => <Panel me={me} tenantKey={tenantKey} />}
    </StaffShell>
  );
}

function Panel({ me, tenantKey }: { me: StaffMe; tenantKey: string | null }) {
  const [rows, setRows] = useState<(PlatformSetting | TenantSetting)[] | null>(null);
  const [failed, setFailed] = useState(false);
  const [pending, setPending] = useState<Pending | null>(null);
  const [saved, setSaved] = useState<string | null>(null);

  const load = useCallback(() => {
    const request = tenantKey === null ? fetchPlatformSettings() : fetchTenantSettings(tenantKey);

    void request.then((response) => {
      if (response.status === 200) {
        setRows(readSettings<PlatformSetting | TenantSetting>(response.body));
        setFailed(false);
      } else {
        setFailed(true);
      }
    });
  }, [tenantKey]);

  useEffect(load, [load]);

  if (failed) {
    return (
      <Alert variant="destructive">
        <AlertTitle>Settings could not be read</AlertTitle>
        <AlertDescription>
          {tenantKey === null
            ? 'Platform settings are the operator admin’s. Your account may not hold that role.'
            : 'This municipality’s settings could not be read. Try again, or choose another municipality.'}
        </AlertDescription>
      </Alert>
    );
  }

  if (rows === null) {
    return <Skeleton className="h-64 w-full" aria-label="Loading settings" />;
  }

  return (
    <div className="space-y-4">
      <Alert>
        <AlertTitle>{tenantKey === null ? 'Platform defaults' : 'This municipality'}</AlertTitle>
        <AlertDescription>
          {tenantKey === null
            ? 'These apply wherever a municipality has not set its own. Changing one changes every municipality that has not overridden it.'
            : 'An override here applies to this municipality only. Where there is none, the platform default is in force.'}
        </AlertDescription>
      </Alert>

      {me.operator_admin ? null : (
        <Alert>
          <AlertDescription>
            You can read these but not change them. Settings are changed by an operator admin.
          </AlertDescription>
        </Alert>
      )}

      {saved === null ? null : (
        <Alert>
          <AlertDescription>{saved}</AlertDescription>
        </Alert>
      )}

      <ul className="space-y-3">
        {rows.map((row) => (
          <li key={row.key} className="space-y-3">
            <SettingRow
              row={row}
              scope={tenantKey === null ? 'platform' : 'tenant'}
              mayChange={me.operator_admin}
              onChange={(value) => {
                setSaved(null);
                setPending({ key: row.key, value, scope: tenantKey === null ? 'platform' : 'tenant' });
              }}
            />

            {/*
              The confirmation sits under the setting it is about, not at the
              foot of the page. With three settings the difference looks
              cosmetic; with a screenful it is the difference between a click
              that visibly asks something and a click that appears to do
              nothing. The panel is keyed by setting so that choosing a
              second one replaces the first rather than stacking.
            */}
            {pending?.key === row.key ? (
              <Confirm
                key={row.key}
                pending={pending}
                tenantKey={tenantKey}
                onCancel={() => setPending(null)}
                onDone={(message) => {
                  setPending(null);
                  setSaved(message);
                  load();
                }}
              />
            ) : null}
          </li>
        ))}
      </ul>
    </div>
  );
}

/** One setting: what it is, what is in force, and where that came from. */
function SettingRow({
  row,
  scope,
  mayChange,
  onChange,
}: {
  row: PlatformSetting | TenantSetting;
  scope: 'platform' | 'tenant';
  mayChange: boolean;
  onChange: (value: unknown) => void;
}) {
  const shape = shapeOf(row.key);
  const tenantRow = 'effective' in row ? row : null;
  const inForce = tenantRow === null ? (row as PlatformSetting).value : tenantRow.effective;
  const overridden = tenantRow !== null && tenantRow.override !== null;

  return (
    <Card>
      <CardContent className="space-y-3">
        <div className="flex flex-wrap items-baseline justify-between gap-2">
          <h2 className="font-display text-[17px] font-semibold">{shape?.label ?? row.key}</h2>
          <div className="flex items-center gap-2">
            <Badge variant={overridden ? 'verified' : 'neutral'}>
              {/*
                Where the value came from, not only what it is. "Saved wards
                only" tells an operator nothing about whether this
                municipality chose it or inherited it — and that is exactly
                what they need to know before changing it.
              */}
              {scope === 'platform' ? 'Platform' : overridden ? 'Set here' : 'Inherited'}
            </Badge>
            <span className="text-sm font-medium">{valueLabel(row.key, inForce)}</span>
          </div>
        </div>

        <p className="text-sm text-muted-foreground">{shape?.help ?? ''}</p>

        {tenantRow === null || !overridden ? null : (
          <p className="text-sm text-muted-foreground">
            Platform default: {valueLabel(row.key, tenantRow.platform)}
          </p>
        )}

        {!mayChange || shape === null ? null : shape.kind === 'choice' ? (
          <div className="flex flex-wrap gap-2">
            {shape.choices.map((choice) => (
              <Button
                key={String(choice.value)}
                type="button"
                variant="outline"
                size="sm"
                disabled={choice.value === inForce}
                onClick={() => onChange(choice.value)}
              >
                {choice.label}
              </Button>
            ))}
          </div>
        ) : (
          <HoursControl
            min={shape.min}
            max={shape.max}
            current={typeof inForce === 'number' ? inForce : shape.min}
            onChange={onChange}
          />
        )}
      </CardContent>
    </Card>
  );
}

function HoursControl({
  min,
  max,
  current,
  onChange,
}: {
  min: number;
  max: number;
  current: number;
  onChange: (value: number) => void;
}) {
  const [hours, setHours] = useState(String(current));
  const parsed = Number(hours);
  const valid = Number.isInteger(parsed) && parsed >= min && parsed <= max;

  return (
    <div className="flex flex-wrap items-center gap-2">
      <Input
        type="number"
        min={min}
        max={max}
        className="w-28"
        aria-label="Hours"
        value={hours}
        onChange={(event) => setHours(event.target.value)}
      />
      <span className="text-sm text-muted-foreground">hours</span>
      <Button
        type="button"
        variant="outline"
        size="sm"
        disabled={!valid || parsed === current}
        onClick={() => onChange(parsed)}
      >
        Change
      </Button>
    </div>
  );
}

/**
 * The confirmation §12.4 asks for: the exact effect in words, and a reason
 * that goes into the audit trail. The API refuses a change without either,
 * so this panel is the screen honouring a rule rather than inventing one.
 */
function Confirm({
  pending,
  tenantKey,
  onCancel,
  onDone,
}: {
  pending: Pending;
  tenantKey: string | null;
  onCancel: () => void;
  onDone: (message: string) => void;
}) {
  const [reason, setReason] = useState('');
  const [sending, setSending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const problem = reasonProblem(reason);

  async function save() {
    setSending(true);
    setError(null);

    try {
      await ensureCsrfCookie();

      const response =
        tenantKey === null
          ? await changePlatformSetting(pending.key, pending.value, reason.trim())
          : await changeTenantSetting(tenantKey, pending.key, pending.value, reason.trim());

      if (response.status === 200) {
        onDone(`${shapeOf(pending.key)?.label ?? pending.key} is now ${valueLabel(pending.key, pending.value)}.`);

        return;
      }

      setError(
        response.status === 403
          ? 'Only an operator admin can change settings.'
          : 'The change was not saved. Check the reason and try again.',
      );
    } catch {
      setError('The change was not saved — the connection failed.');
    } finally {
      setSending(false);
    }
  }

  return (
    <Card>
      <CardContent className="space-y-3">
        <h2 className="font-display text-[17px] font-semibold">Confirm this change</h2>

        <Alert>
          <AlertTitle>
            {shapeOf(pending.key)?.label ?? pending.key} → {valueLabel(pending.key, pending.value)}
          </AlertTitle>
          <AlertDescription className="space-y-1">
            <p>{effectOf(pending.key, pending.value)}</p>
            <p>
              {tenantKey === null
                ? 'This is the platform default: it applies in every municipality that has not set its own.'
                : 'This applies to this municipality only.'}
            </p>
          </AlertDescription>
        </Alert>

        {/*
          One line, which says what is wrong once something is: two hints
          saying "audit trail" in different words is how a form teaches
          people to stop reading its hints.
        */}
        <FormField
          label="Why are you making this change?"
          htmlFor="change-reason"
          help={problem ?? 'Kept in the audit trail with your name and the time.'}
        >
          <Input id="change-reason" value={reason} onChange={(event) => setReason(event.target.value)} />
        </FormField>

        {error === null ? null : (
          <Alert variant="destructive">
            <AlertDescription>{error}</AlertDescription>
          </Alert>
        )}

        <div className="flex flex-wrap gap-2">
          <Button type="button" disabled={problem !== null || sending} onClick={() => void save()}>
            {sending ? 'Saving…' : 'Save change'}
          </Button>
          <Button type="button" variant="outline" disabled={sending} onClick={onCancel}>
            Cancel
          </Button>
        </div>
      </CardContent>
    </Card>
  );
}
