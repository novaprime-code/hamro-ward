'use client';

import Link from 'next/link';
import { usePathname, useRouter } from 'next/navigation';
import { useCallback, useEffect, useState } from 'react';
import type { ReactNode } from 'react';

import { Alert, AlertDescription, AlertTitle } from '@workspace/ui/components/alert';
import { Badge } from '@workspace/ui/components/badge';
import { Label } from '@workspace/ui/components/label';
import { NativeSelect, NativeSelectOption } from '@workspace/ui/components/native-select';
import { Skeleton } from '@workspace/ui/components/skeleton';
import { mayModerate, staffRequest, tenantName, type StaffMe, type StaffTenant } from '@/lib/staff-auth';

/**
 * The frame every signed-in staff screen sits in (HW-E14-F02; 09 §6).
 *
 * It does three things so that no screen has to:
 *
 *  1. **Finds out who is signed in.** Each screen needs the account anyway —
 *     to know which municipalities it may address and whether to offer a
 *     decision panel — so it is fetched once here and handed down.
 *  2. **Sends an unauthenticated visitor back to the front door** rather than
 *     rendering an empty queue. The session can lapse mid-shift: both limits
 *     (30 minutes idle, 12 hours absolute) expire while a tab is open.
 *  3. **Keeps the municipality switcher in the top bar**, with the current
 *     name always visible, because a moderator who loses track of which
 *     municipality they are working is a moderator who will approve the wrong
 *     thing. The municipality is in the URL rather than in component state so
 *     that a reload, a bookmark and a link to a colleague all land in the
 *     same place.
 */

type Shell =
  | { name: 'loading' }
  | { name: 'signed-out' }
  | { name: 'ready'; me: StaffMe };

export function StaffShell({
  tenantKey,
  title,
  children,
}: {
  /** The municipality this screen is about, or null for one that is about none. */
  tenantKey: string | null;
  title: string;
  children: (context: { me: StaffMe; tenant: StaffTenant | null; mayDecide: boolean }) => ReactNode;
}) {
  const [shell, setShell] = useState<Shell>({ name: 'loading' });
  const router = useRouter();
  const pathname = usePathname();

  useEffect(() => {
    let live = true;

    void staffRequest('GET', '/api/v1/staff/me').then((response) => {
      if (!live) {
        return;
      }

      setShell(
        response.status === 200
          ? { name: 'ready', me: (response.body as { data: StaffMe }).data }
          : { name: 'signed-out' },
      );
    });

    return () => {
      live = false;
    };
  }, []);

  /** Switching municipality keeps the screen and changes only the place. */
  const switchTo = useCallback(
    (key: string) => {
      /*
       * Stay on the same kind of screen, in the new place: the audit log
       * switches to the audit log, the queue to the queue. Anything deeper
       * than the municipality is dropped, because a particular item does not
       * exist in another municipality — the honest destination is its queue.
       *
       * The leading /staff is stripped first: the middleware rewrites admin
       * requests into /staff, so the path may or may not carry it depending on
       * how the screen was reached.
       */
      const [section] = pathname.replace(/^\/staff/, '').split('/').filter(Boolean);

      router.push(`/${section ?? 'moderation'}/${key}`);
    },
    [pathname, router],
  );

  if (shell.name === 'loading') {
    return (
      <div className="space-y-4" aria-busy="true">
        <Skeleton className="h-8 w-48" />
        <Skeleton className="h-32 w-full" />
      </div>
    );
  }

  if (shell.name === 'signed-out') {
    return (
      <Alert>
        <AlertTitle>Your session has ended</AlertTitle>
        <AlertDescription>
          <Link href="/" className="underline">
            Sign in again
          </Link>{' '}
          to carry on. Staff sessions end after 30 minutes without activity, and after 12 hours in any case.
        </AlertDescription>
      </Alert>
    );
  }

  const { me } = shell;
  const tenant = me.tenants.find((candidate) => candidate.tenant_key === tenantKey) ?? null;

  if (tenantKey !== null && tenant === null) {
    return (
      <Alert>
        <AlertTitle>Not your municipality</AlertTitle>
        <AlertDescription>
          You cannot act in this municipality, or it is not open for staff work. Choose one of yours from{' '}
          <Link href="/moderation" className="underline">
            the queue
          </Link>
          .
        </AlertDescription>
      </Alert>
    );
  }

  return (
    <div className="space-y-6">
      <header className="space-y-3 border-b border-border pb-4">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <Link href="/" className="font-display text-[17px] font-bold">
            हाम्रो वडा · Staff
          </Link>
          <MunicipalitySwitcher tenants={me.tenants} current={tenantKey} onSwitch={switchTo} />
        </div>
        <nav className="flex flex-wrap items-center gap-4 text-sm" aria-label="Staff sections">
          <Link href={tenantKey === null ? '/moderation' : `/moderation/${tenantKey}`} className="underline-offset-4 hover:underline">
            Queue
          </Link>
          {tenantKey === null ? null : (
            <Link href={`/audit/${tenantKey}`} className="underline-offset-4 hover:underline">
              Audit log
            </Link>
          )}
          {/*
            Settings are readable by any role — "reporting is paused here"
            explains an empty queue — and changeable only by an operator
            admin, which the screen itself says rather than the nav hiding
            the link and leaving a moderator to wonder.
          */}
          <Link
            href={tenantKey === null ? '/settings' : `/settings/${tenantKey}`}
            className="underline-offset-4 hover:underline"
          >
            Settings
          </Link>
          <span className="ml-auto text-muted-foreground">{me.name}</span>
        </nav>
        <div className="flex flex-wrap items-baseline gap-3">
          <h1 className="font-display text-[24px] font-bold">{title}</h1>
          {tenant === null ? null : (
            <p className="text-sm text-muted-foreground">
              {tenantName(tenant)}
              {tenant.status === 'active' ? null : ` · ${tenant.status}`}
            </p>
          )}
        </div>
      </header>
      {children({ me, tenant, mayDecide: tenantKey !== null && mayModerate(me, tenantKey) })}
    </div>
  );
}

/**
 * The switcher itself: a plain select, because it is a list of places and
 * nothing more, and a select is the control a phone renders best — staff check
 * the queue on a phone twice a day (09 §6).
 */
function MunicipalitySwitcher({
  tenants,
  current,
  onSwitch,
}: {
  tenants: StaffTenant[];
  current: string | null;
  onSwitch: (key: string) => void;
}) {
  if (tenants.length === 0) {
    return <Badge variant="neutral">No municipality yet</Badge>;
  }

  return (
    <Label className="font-normal">
      <span className="text-muted-foreground">Municipality</span>
      <NativeSelect
        size="sm"
        value={current ?? ''}
        onChange={(event) => onSwitch(event.target.value)}
      >
        {current === null ? <NativeSelectOption value="">Choose…</NativeSelectOption> : null}
        {tenants.map((tenant) => (
          <NativeSelectOption key={tenant.tenant_key} value={tenant.tenant_key}>
            {tenantName(tenant)}
            {tenant.role === null ? '' : ` · ${tenant.role.replace('_', ' ')}`}
          </NativeSelectOption>
        ))}
      </NativeSelect>
    </Label>
  );
}
