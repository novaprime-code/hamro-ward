import { SettingsPanel } from '@/components/staff/settings-panel';

/** /settings/{tenant} — one municipality's overrides (HW-E30-F02-T04). */
export const metadata = { title: 'Settings' };

export default async function TenantSettings({ params }: { params: Promise<{ tenant: string }> }) {
  const { tenant } = await params;

  return <SettingsPanel tenantKey={tenant} />;
}
