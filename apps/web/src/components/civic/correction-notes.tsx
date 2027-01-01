import type { Locale } from '@/i18n/config';
import { pick, type CorrectionNote } from '@/lib/api';
import { longDate } from '@/lib/issues';

/**
 * What has been corrected on this page, and when (FR-COR-03).
 *
 * Nothing at all when nothing has been: "no corrections" would read as a
 * claim that the page has never been wrong.
 */
export function CorrectionNotes({
  notes,
  locale,
  title,
  correctedOn,
}: {
  /** Absent from an API older than this page. */
  notes: CorrectionNote[] | undefined;
  locale: Locale;
  title: string;
  /** "Corrected on {date}" */
  correctedOn: string;
}) {
  if (notes === undefined || notes.length === 0) {
    return null;
  }

  return (
    <section className="space-y-2" aria-labelledby="corrections-heading">
      <h2 id="corrections-heading" className="font-display text-[21px] font-semibold">
        {title}
      </h2>
      <ul className="space-y-2">
        {notes.map((note) => (
          <li key={`${note.corrected_at}-${note.summary.en}`} className="rounded-control border border-border bg-muted p-3">
            <p className="text-[15px]">{pick(note.summary, locale)}</p>
            <p className="text-sm text-muted-foreground">
              <time dateTime={note.corrected_at}>{correctedOn.replace('{date}', longDate(note.corrected_at, locale))}</time>
            </p>
          </li>
        ))}
      </ul>
    </section>
  );
}
