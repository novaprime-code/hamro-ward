'use client';

import { useState } from 'react';
import type { FormEvent } from 'react';

import { Button } from '@workspace/ui/components/button';
import { Card } from '@workspace/ui/components/card';
import { Textarea } from '@workspace/ui/components/textarea';
import { FormField } from '@/components/form/form-field';
import {
  type CorrectionSubject,
  type ItemDetail,
  MAX_PUBLIC_NOTE,
  refusalMessage,
  removePublicNote,
  writePublicNote,
} from '@/lib/moderation';

/**
 * The public "corrected on" line (FR-COR-03, `D-130`).
 *
 * Offered only once a correction is accepted, and as its own step: accepting
 * says the reader was right, and somebody then changes the record. A note
 * published before that would announce a change the page does not show.
 */
export function PublicNote({
  item,
  subject,
  tenantKey,
  onDone,
}: {
  item: ItemDetail;
  subject: CorrectionSubject;
  tenantKey: string;
  onDone: (message: string) => void;
}) {
  const [nepali, setNepali] = useState(subject.public_note?.summary_ne ?? '');
  const [english, setEnglish] = useState(subject.public_note?.summary_en ?? '');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const act = async (what: 'write' | 'remove') => {
    setBusy(true);
    setError(null);

    const response = await (what === 'write'
      ? writePublicNote(tenantKey, item.id, { summary_ne: nepali.trim(), summary_en: english.trim() })
      : removePublicNote(tenantKey, item.id));

    setBusy(false);

    if (response.status >= 400) {
      setError(refusalMessage(response.status, response.body));

      return;
    }

    if (what === 'remove') {
      setNepali('');
      setEnglish('');
    }

    onDone(what === 'write' ? 'The public note is on the page.' : 'The public note has been removed.');
  };

  const save = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    void act('write');
  };

  return (
    <Card asChild className="space-y-3 p-4">
      <section aria-labelledby="public-note-heading">
        <h2 id="public-note-heading" className="font-semibold">
          Public note
        </h2>
        <p className="text-sm text-muted-foreground">
          Tells readers of that page what was corrected, with today’s date. Write it after the record has been changed,
          and do not name who reported it.
        </p>

        <form className="space-y-3" onSubmit={save}>
          <FormField label="In Nepali" htmlFor="note-ne">
            <Textarea
              id="note-ne"
              lang="ne"
              rows={2}
              required
              maxLength={MAX_PUBLIC_NOTE}
              value={nepali}
              onChange={(event) => setNepali(event.target.value)}
            />
          </FormField>
          <FormField label="In English" htmlFor="note-en">
            <Textarea
              id="note-en"
              rows={2}
              required
              maxLength={MAX_PUBLIC_NOTE}
              value={english}
              onChange={(event) => setEnglish(event.target.value)}
            />
          </FormField>

          {error === null ? null : (
            <p role="alert" className="text-sm text-destructive">
              {error}
            </p>
          )}

          <div className="flex flex-wrap gap-2">
            <Button type="submit" disabled={busy || nepali.trim() === '' || english.trim() === ''}>
              {subject.public_note === null ? 'Put it on the page' : 'Replace the note'}
            </Button>
            {subject.public_note === null ? null : (
              <Button type="button" variant="outline" disabled={busy} onClick={() => void act('remove')}>
                Remove it
              </Button>
            )}
          </div>
        </form>
      </section>
    </Card>
  );
}
