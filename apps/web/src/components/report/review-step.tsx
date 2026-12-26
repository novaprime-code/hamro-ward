'use client';

import type { FormEvent } from 'react';

import { Alert, AlertDescription } from '@workspace/ui/components/alert';
import { Button } from '@workspace/ui/components/button';
import { formatNumber, type Locale } from '@/i18n/config';
import { uploading } from '@/lib/photos';
import { type Draft, named, type ReportForm, type Step, wardLabel } from '@/lib/report';

/**
 * Step 4 — check and send (09 §5.5).
 *
 * Everything the citizen chose, in one place, each row leading back to the
 * step that set it: a summary nobody can correct from is a summary that makes
 * people start again. The privacy line is not a footnote — "Your name is never
 * shown publicly" is the single thing most likely to stop somebody sending a
 * true report, and it belongs next to the button.
 *
 * The button says exactly "Send report", the same verb as the receipt, because
 * §5.5 says so and because a button and its confirmation disagreeing is how a
 * person comes to doubt what happened.
 */
export function ReviewStep({
  copy,
  locale,
  draft,
  form,
  sending,
  turnstileSiteKey,
  onEdit,
  onSend,
}: {
  copy: Record<string, string>;
  locale: Locale;
  draft: Draft;
  form: ReportForm;
  sending: boolean;
  turnstileSiteKey: string | null;
  onEdit: (step: Step) => void;
  onSend: (turnstileToken: string | null) => void;
}) {
  const category = form.categories.find((candidate) => candidate.key === draft.category) ?? null;

  function send(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();

    const token = String(new FormData(event.currentTarget).get('cf-turnstile-response') ?? '');

    onSend(token === '' ? null : token);
  }

  const place = (): string => {
    switch (draft.location.kind) {
      case 'described':
        return draft.location.text.trim() === '' ? copy['review.placeNone'] : draft.location.text.trim();
      case 'coordinates':
        return draft.location.precise ? copy['review.placePrecise'] : copy['review.placeCoordinates'];
      default:
        return copy['review.placeNone'];
    }
  };

  /*
   * The count, and whether any are still going up. A person who is about to
   * send should know that one of their four has not arrived — sending now
   * would file the report with three (submitBody names only the ready ones),
   * which is a surprise worth not having.
   */
  const photographs = (): string => {
    if (draft.photos.length === 0) {
      return copy['review.photosNone'];
    }

    const count = formatNumber(draft.photos.filter((photo) => photo.status === 'ready').length, locale);

    return uploading(draft.photos)
      ? copy['review.photosUploading'].replace('{count}', count)
      : copy['review.photosCount'].replace('{count}', count);
  };

  return (
    <div className="space-y-4">
      <h2 className="font-display text-[20px] font-bold">{copy['review.title']}</h2>

      <dl className="divide-y divide-border rounded-control border border-border">
        <Row label={copy['review.ward']} value={draft.ward === null ? '' : wardLabel(draft.ward, locale, copy)} onEdit={() => onEdit('ward')} change={copy.change} />
        <Row label={copy['review.category']} value={category === null ? '' : named(category.label, locale)} onEdit={() => onEdit('category')} change={copy.change} />
        <Row label={copy['details.titleLabel']} value={draft.title.trim()} onEdit={() => onEdit('details')} change={copy.change} />
        <Row label={copy['details.descriptionLabel']} value={draft.description.trim()} onEdit={() => onEdit('details')} change={copy.change} />
        <Row label={copy['review.place']} value={place()} onEdit={() => onEdit('ward')} change={copy.change} />
        <Row
          label={copy['details.photosLabel']}
          value={photographs()}
          onEdit={() => onEdit('details')}
          change={copy.change}
        />
      </dl>

      <Alert>
        <AlertDescription>{copy['review.privacy']}</AlertDescription>
      </Alert>

      {/*
        A form, so the token comes out of FormData — Cloudflare's widget writes
        it into a hidden input of its own, which is how every other form on
        this site reads it (components/account/register-form.tsx).
      */}
      <form onSubmit={send} className="space-y-4">
        {turnstileSiteKey === null ? null : (
          <div className="cf-turnstile" data-sitekey={turnstileSiteKey} data-language={locale} />
        )}

        {/*
          Held while a photograph is uploading: the ids are what attach it to
          the report, and sending first would file the report without it.
        */}
        <Button type="submit" className="w-full" disabled={sending || uploading(draft.photos)}>
          {sending ? copy['review.sending'] : copy['review.send']}
        </Button>
      </form>
    </div>
  );
}

function Row({
  label,
  value,
  change,
  onEdit,
}: {
  label: string;
  value: string;
  change: string;
  onEdit: () => void;
}) {
  return (
    <div className="flex items-start justify-between gap-3 p-3">
      <div className="min-w-0">
        <dt className="text-sm text-muted-foreground">{label}</dt>
        <dd className="whitespace-pre-wrap break-words">{value}</dd>
      </div>
      <Button type="button" variant="outline" className="shrink-0" onClick={onEdit}>
        {change}
      </Button>
    </div>
  );
}
