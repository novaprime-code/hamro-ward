import { ModerationQueue } from '@/components/staff/moderation-queue';

/** The moderation queue of one municipality (HW-E14-F02-T01). */
export const metadata = { title: 'Queue' };

export default async function ModerationQueuePage({ params }: { params: Promise<{ tenant: string }> }) {
  const { tenant } = await params;

  return <ModerationQueue tenantKey={tenant} />;
}
