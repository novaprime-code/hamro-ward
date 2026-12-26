'use client';

import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { useEffect } from 'react';

import { Button } from '@workspace/ui/components/button';
import { StaffShell } from '@/components/staff/staff-shell';
import { tenantName, type StaffTenant } from '@/lib/staff-auth';

/**
 * Which municipality's queue (HW-E14-F02-T01).
 *
 * A moderator usually belongs to exactly one, so this screen is normally a
 * redirect nobody sees. It exists for the ones who belong to several, and for
 * operator admins, who belong to all of them.
 */
export function MunicipalityChoice() {
  return (
    <StaffShell tenantKey={null} title="Queue">
      {({ me }) => <Choice tenants={me.tenants} />}
    </StaffShell>
  );
}

function Choice({ tenants }: { tenants: StaffTenant[] }) {
  const router = useRouter();
  const only = tenants.length === 1 ? tenants[0] : null;

  useEffect(() => {
    if (only !== null) {
      router.replace(`/moderation/${only.tenant_key}`);
    }
  }, [only, router]);

  if (tenants.length === 0) {
    return (
      <p className="text-sm text-muted-foreground">
        You hold no role in any municipality yet. An operator admin grants one.{' '}
        <Link href="/" className="underline">
          Back to your account
        </Link>
        .
      </p>
    );
  }

  if (only !== null) {
    return <p className="text-sm text-muted-foreground">Opening your queue…</p>;
  }

  return (
    <div className="space-y-3">
      <p className="text-sm text-muted-foreground">Choose a municipality to work.</p>
      <ul className="space-y-2">
        {tenants.map((tenant) => (
          <li key={tenant.tenant_key}>
            <Button asChild variant="outline" className="w-full justify-start">
              <Link href={`/moderation/${tenant.tenant_key}`}>
                {tenantName(tenant)}
                <span className="ml-2 text-muted-foreground">
                  {tenant.role === null ? 'operator admin' : tenant.role.replace('_', ' ')}
                </span>
              </Link>
            </Button>
          </li>
        ))}
      </ul>
    </div>
  );
}
