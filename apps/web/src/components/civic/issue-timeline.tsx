import { StatusBadge } from '@/components/civic/status-badge';
import type { Locale } from '@/i18n/config';
import { pick } from '@/lib/api';
import { type TimelineEntry, relativeTime } from '@/lib/issues';

/**
 * What has been said about this problem, and when (FR-ISS-08, 09 §5.7).
 *
 * The public record of a municipality's own conduct: a report that sat for
 * five weeks before anyone acknowledged it says so here, in the gaps between
 * the entries. That is the point of publishing it, and the reason nothing
 * here rounds a wait away or reorders it kindly.
 *
 * Nobody is named. Who moved a report from one state to the next is staff
 * information (docs/12 §12.3); "the ward office acknowledged this" is the
 * public fact, and the note is where it says so in its own words.
 */
export function IssueTimeline({
  timeline,
  locale,
  copy,
}: {
  timeline: TimelineEntry[];
  locale: Locale;
  copy: Record<string, string>;
}) {
  if (timeline.length === 0) {
    return null;
  }

  return (
    <ol className="space-y-3">
      {timeline.map((entry) => {
        const note = pick(entry.note, locale);

        return (
          <li key={`${entry.to_status}-${entry.at}`} className="border-l-2 border-border pl-3">
            <div className="flex flex-wrap items-center gap-2">
              <StatusBadge status={entry.to_status} copy={copy} locale={locale} />
              <time className="text-sm text-muted-foreground" dateTime={entry.at}>
                {relativeTime(entry.at, locale)}
              </time>
            </div>
            {note === '' ? null : <p className="mt-1 text-[15px]">{note}</p>}
          </li>
        );
      })}
    </ol>
  );
}
