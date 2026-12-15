import { ModerationReview } from '@/components/staff/moderation-review';

/** One item under review (HW-E14-F02-T02). */
export const metadata = { title: 'Review' };

export default async function ModerationReviewPage({
  params,
}: {
  params: Promise<{ tenant: string; item: string }>;
}) {
  const { tenant, item } = await params;

  return <ModerationReview tenantKey={tenant} itemId={item} />;
}
