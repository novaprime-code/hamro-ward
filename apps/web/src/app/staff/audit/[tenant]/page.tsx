import { AuditLog } from '@/components/staff/audit-log';

/** One municipality's audit trail (HW-E14-F02-T03). */
export const metadata = { title: 'Audit log' };

export default async function AuditLogPage({ params }: { params: Promise<{ tenant: string }> }) {
  const { tenant } = await params;

  return <AuditLog tenantKey={tenant} />;
}
