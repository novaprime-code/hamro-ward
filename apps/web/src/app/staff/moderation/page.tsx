import { MunicipalityChoice } from '@/components/staff/municipality-choice';

/**
 * /moderation with no municipality named (HW-E14-F02-T01).
 *
 * The queue is always a queue OF somewhere, so this screen only asks which —
 * and goes straight there when there is only one answer.
 */
export const metadata = { title: 'Queue' };

export default function ModerationIndex() {
  return <MunicipalityChoice />;
}
