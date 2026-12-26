import type { LucideIcon } from 'lucide-react';
import { CircleCheck, CircleDot, Eye, Hammer, Send, Users } from 'lucide-react';

import { Badge } from '@workspace/ui/components/badge';
import type { Locale } from '@/i18n/config';
import { type LifecycleStatus, statusLabel, statusTone } from '@/lib/issues';

/**
 * Where a reported problem has got to (09 §5.7, FR-ISS-08).
 *
 * Typed as a Record over the union, so adding a state to LifecycleStatus
 * fails the build here until it has an icon — an exhaustiveness check the
 * compiler gives for free, and a better one than a test.
 */
const STATUS_ICONS: Record<LifecycleStatus, LucideIcon> = {
  open: CircleDot,
  community_confirmed: Users,
  reported_to_authority: Send,
  acknowledged: Eye,
  in_progress: Hammer,
  resolved: CircleCheck,
};

/**
 * Icon and word together, in the product's own badge vocabulary rather than
 * colours invented here: `verified` is what this palette already means by
 * "confirmed", in all five themes and in dark mode, and a second green chosen
 * at this call site would be a second answer to a settled question.
 *
 * Only `resolved` is drawn as settled. Everything else, "in progress"
 * included, reads as in hand but not done: a citizen who sees a finished
 * colour beside an unrepaired drain learns that this site cannot be trusted
 * about the rest of what it says.
 */
export function StatusBadge({
  status,
  copy,
  locale,
}: {
  status: LifecycleStatus;
  copy: Record<string, string>;
  locale: Locale;
}) {
  const Icon = STATUS_ICONS[status];

  return (
    <Badge variant={statusTone(status) === 'done' ? 'verified' : 'neutral'} lang={locale}>
      <Icon aria-hidden="true" />
      {statusLabel(status, copy)}
    </Badge>
  );
}
