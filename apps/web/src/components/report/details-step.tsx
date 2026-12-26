'use client';

import { PhotographPicker } from '@/components/report/photograph-picker';
import { Input } from '@/components/ui/input';
import { formatNumber, LOCALES } from '@/i18n/config';
import type { Locale } from '@/i18n/config';
import type { DraftPhoto } from '@/lib/photos';
import { type Draft, fill, type Limits, problemMessage, problems, remaining } from '@/lib/report';

/*
 * The one place a script appears outside its own page: an English reader
 * still picks "नेपाली" by its own name. font-incidental renders it with the
 * device's Devanagari rather than downloading 370 KB of webfont for six
 * glyphs (`D-109`, globals.css).
 */
const LANGUAGE_NAMES: Record<Locale, string> = { ne: 'नेपाली', en: 'English' };

/**
 * Step 3 — the words (09 §5.5).
 *
 * Live counters, and the guidance that matters most on this screen:
 * "Describe the problem, not a person." A report that accuses somebody by
 * name is the single most likely thing to be rejected (04's reason codes), so
 * saying it here, before it is written, saves the citizen the rejection.
 *
 * A field is only marked wrong once something has been typed into it. The
 * server's own message, when it comes back from a refused submission, is shown
 * in preference to this screen's: it is about the value that was actually
 * sent.
 */
export function DetailsStep({
  copy,
  locale,
  draft,
  limits,
  fieldErrors,
  onChange,
  onPhotos,
}: {
  copy: Record<string, string>;
  locale: Locale;
  draft: Draft;
  limits: Limits;
  fieldErrors: Record<string, string>;
  onChange: (change: Partial<Draft>) => void;
  /** Separate from onChange: the uploads land one at a time (see the picker). */
  onPhotos: (update: (current: DraftPhoto[]) => DraftPhoto[]) => void;
}) {
  const found = problems(draft, limits);
  const messageFor = (field: 'title' | 'description') => {
    if (fieldErrors[field] !== undefined) {
      return fieldErrors[field];
    }

    const problem = found.find((candidate) => candidate.field === field && candidate.code !== 'required');

    return problem === undefined ? null : problemMessage(problem, copy);
  };

  return (
    <div className="space-y-4">
      <h2 className="font-display text-[20px] font-bold">{copy['details.title']}</h2>
      <p className="text-sm text-muted-foreground">{copy['details.guidance']}</p>

      <div className="space-y-1.5">
        <label htmlFor="report_title" className="block text-sm font-medium">
          {copy['details.titleLabel']}
        </label>
        <Input
          id="report_title"
          value={draft.title}
          maxLength={limits.title_max}
          placeholder={copy['details.titlePlaceholder']}
          onChange={(event) => onChange({ title: event.target.value })}
        />
        <Counter
          copy={copy}
          locale={locale}
          left={remaining(draft.title, limits.title_max)}
          error={messageFor('title')}
        />
      </div>

      <div className="space-y-1.5">
        <label htmlFor="report_description" className="block text-sm font-medium">
          {copy['details.descriptionLabel']}
        </label>
        <textarea
          id="report_description"
          value={draft.description}
          maxLength={limits.description_max}
          placeholder={copy['details.descriptionPlaceholder']}
          onChange={(event) => onChange({ description: event.target.value })}
          className="flex min-h-32 w-full rounded-control border border-input bg-card px-3 py-2 text-base text-foreground"
        />
        <Counter
          copy={copy}
          locale={locale}
          left={remaining(draft.description, limits.description_max)}
          error={messageFor('description')}
        />
      </div>

      <div className="space-y-1.5">
        <label htmlFor="report_language" className="block text-sm font-medium">
          {copy['details.language']}
        </label>
        <select
          id="report_language"
          value={draft.language}
          onChange={(event) => onChange({ language: event.target.value as Locale })}
          className="flex h-12 w-full rounded-control border border-input bg-card px-3 py-2 text-base font-incidental text-foreground"
        >
          {LOCALES.map((option) => (
            <option key={option} value={option} lang={option}>
              {LANGUAGE_NAMES[option]}
            </option>
          ))}
        </select>
      </div>

      {/*
        Photographs — §5.5's third field (HW-E12). The municipality's path,
        not the ward's: an upload belongs to the municipality that will hold
        it, and is attached to a report only when that report is filed.
      */}
      <PhotographPicker
        copy={copy}
        locale={locale}
        slugPath={draft.ward?.slugPath ?? null}
        photos={draft.photos}
        onChange={onPhotos}
      />

      {fieldErrors.media_ids !== undefined && (
        <p className="text-sm text-destructive">{fieldErrors.media_ids}</p>
      )}
    </div>
  );
}

function Counter({
  copy,
  locale,
  left,
  error,
}: {
  copy: Record<string, string>;
  locale: Locale;
  left: number;
  error: string | null;
}) {
  return (
    <div className="flex items-baseline justify-between gap-3">
      {error === null ? <span /> : <p className="text-sm font-medium text-destructive">{error}</p>}
      <p className="text-sm text-muted-foreground" aria-live="polite">
        {fill(copy['details.remaining'], { n: formatNumber(Math.max(0, left), locale) })}
      </p>
    </div>
  );
}
